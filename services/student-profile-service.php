<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';

function student_profile_has_any_permission(array $permissions): bool
{
    foreach ($permissions as $permission) {
        if (is_string($permission) && user_has_permission($permission)) {
            return true;
        }
    }

    return false;
}

function student_profile_access(
    mysqli $db,
    int $institutionId,
    int $studentId,
    ?array $linkedRelationship = null,
    ?array $ownStudentContext = null
): ?array {
    $user = current_user();
    if ($institutionId < 1 || $studentId < 1 || $user === null
        || !user_can_access_institution($institutionId)) {
        return null;
    }

    $access = [
        'can_view_identity' => false,
        'can_view_personal' => false,
        'can_view_guardians' => false,
        'can_view_admission' => false,
        'can_view_academics' => false,
        'can_view_attendance' => false,
        'can_view_examinations' => false,
        'can_view_assignments' => false,
        'can_view_fees' => false,
    ];

    if ($user['user_type'] === 'parent') {
        if (!user_has_permission('students.view')
            || !is_array($linkedRelationship)
            || empty($linkedRelationship['can_view_academics'])) {
            return null;
        }
        $access['can_view_identity'] = true;
        $access['can_view_academics'] = true;
        $access['can_view_attendance'] = true;
        $access['can_view_examinations'] = true;
        $access['can_view_assignments'] = true;
        $access['can_view_fees'] = !empty($linkedRelationship['can_view_fees']);
        return $access;
    }

    if ($user['user_type'] === 'student') {
        if (!user_has_permission('student.profile.view')
            || !is_array($ownStudentContext)
            || (int) ($ownStudentContext['student_id'] ?? 0) !== $studentId
            || (int) ($ownStudentContext['institution_id'] ?? 0) !== $institutionId) {
            return null;
        }
        $access['can_view_identity'] = true;
        $access['can_view_personal'] = true;
        $access['can_view_academics'] = true;
        $access['can_view_attendance'] = true;
        $access['can_view_examinations'] = true;
        $access['can_view_assignments'] = true;
        return $access;
    }

    if (!in_array($user['user_type'], ['admin', 'super_admin', 'staff'], true)) {
        return null;
    }

    $profilePermissions = [
        'students.view', 'students.manage', 'students.edit', 'students.delete',
        'admissions.view', 'academic_years.view', 'academics.manage',
        'attendance.view', 'examinations.view', 'results.view',
        'assignments.view', 'assignments.manage', 'assignments.create',
        'assignments.edit', 'assignments.evaluate', 'study_materials.view',
        'study_materials.manage', 'student_fees.view', 'fees.view', 'fees.manage',
    ];
    if (!student_profile_has_any_permission($profilePermissions)) {
        return null;
    }

    $isInstitutionManager = in_array($user['user_type'], ['admin', 'super_admin'], true)
        || ($user['user_type'] === 'staff'
            && ($user['role_is_system'] ?? false)
            && user_has_permission('students.manage'));
    $isAssignedTeacher = false;
    $isTeacherRole = false;
    if (!$isInstitutionManager && $user['user_type'] === 'staff') {
        $userId = (int) $user['id'];
        $staffIdentityStatement = $db->prepare(
            "SELECT LOWER(role.name) AS role_name,
                    EXISTS(
                        SELECT 1 FROM instructors
                        WHERE institution_id = users.institution_id
                          AND user_id = users.id AND status = 'active'
                    ) AS has_instructor_account
             FROM users
             JOIN roles role ON role.id = users.role_id AND role.is_active = 1
             WHERE users.id = ? AND users.institution_id = ? AND users.status = 'active'
             LIMIT 1"
        );
        $staffIdentityStatement->bind_param('ii', $userId, $institutionId);
        $staffIdentityStatement->execute();
        $staffIdentity = $staffIdentityStatement->get_result()->fetch_assoc();
        $staffIdentityStatement->close();
        $isTeacherRole = is_array($staffIdentity) && $staffIdentity['role_name'] === 'teacher';
        $hasInstructorAccount = is_array($staffIdentity) && (bool) $staffIdentity['has_instructor_account'];

        if ($isTeacherRole || $hasInstructorAccount) {
            $scopeTables = [
                'teacher_group_assignments',
                'student_enrolments',
                'student_enrolment_placements',
            ];
            $schemaStatement = $db->prepare(
                'SELECT COUNT(*) FROM information_schema.tables
                 WHERE table_schema = DATABASE()
                   AND table_name IN (?, ?, ?)'
            );
            $schemaStatement->bind_param('sss', $scopeTables[0], $scopeTables[1], $scopeTables[2]);
            $schemaStatement->execute();
            $scopeSchemaReady = (int) $schemaStatement->get_result()->fetch_column() === count($scopeTables);
            $schemaStatement->close();
            if (!$scopeSchemaReady) {
                return null;
            }

            $teacherStatement = $db->prepare(
                "SELECT EXISTS(
                    SELECT 1
                    FROM instructors instructor
                    JOIN teacher_group_assignments assignment
                      ON assignment.institution_id = instructor.institution_id
                     AND assignment.instructor_id = instructor.id
                     AND assignment.status = 'active'
                    JOIN student_enrolments enrolment
                      ON enrolment.institution_id = assignment.institution_id
                     AND enrolment.academic_year_id = assignment.academic_year_id
                     AND enrolment.student_id = ?
                     AND enrolment.enrolment_status IN ('enrolled', 'active')
                    JOIN student_enrolment_placements placement
                      ON placement.institution_id = enrolment.institution_id
                     AND placement.student_id = enrolment.student_id
                     AND placement.student_enrolment_id = enrolment.id
                     AND placement.academic_year_id = assignment.academic_year_id
                     AND placement.academic_group_id = assignment.academic_group_id
                     AND placement.effective_at <= CURRENT_TIMESTAMP
                    WHERE instructor.institution_id = ?
                      AND instructor.user_id = ?
                      AND instructor.status = 'active'
                      AND placement.id = (
                          SELECT latest.id
                          FROM student_enrolment_placements latest
                          WHERE latest.institution_id = placement.institution_id
                            AND latest.student_enrolment_id = placement.student_enrolment_id
                            AND latest.effective_at <= CURRENT_TIMESTAMP
                          ORDER BY latest.effective_at DESC, latest.id DESC
                          LIMIT 1
                      )
                )"
            );
            $teacherStatement->bind_param('iii', $studentId, $institutionId, $userId);
            $teacherStatement->execute();
            $isAssignedTeacher = (bool) $teacherStatement->get_result()->fetch_column();
            $teacherStatement->close();
            if (!$isAssignedTeacher) {
                return null;
            }
        }
    }

    $access['can_view_identity'] = true;
    $access['can_view_personal'] = $isInstitutionManager
        || student_profile_has_any_permission([
            'students.view', 'students.manage', 'students.edit', 'student_fees.view',
            'fees.view', 'admissions.view',
        ]);
    $access['can_view_guardians'] = $isInstitutionManager || user_has_permission('parents.view');
    $access['can_view_admission'] = $isInstitutionManager
        || student_profile_has_any_permission(['students.view', 'admissions.view']);
    $access['can_view_academics'] = $isInstitutionManager
        || student_profile_has_any_permission([
            'students.view', 'attendance.view', 'examinations.view', 'results.view',
            'academic_years.view', 'academics.manage',
            'assignments.view', 'assignments.manage', 'assignments.create',
            'assignments.edit', 'assignments.evaluate', 'study_materials.view',
            'study_materials.manage',
        ]);
    $access['can_view_attendance'] = $isInstitutionManager
        || user_has_permission('attendance.view');
    $access['can_view_examinations'] = $isInstitutionManager
        || student_profile_has_any_permission(['examinations.view', 'results.view']);
    $access['can_view_assignments'] = $isInstitutionManager
        || student_profile_has_any_permission([
            'assignments.view', 'assignments.manage', 'assignments.create',
            'assignments.edit', 'assignments.evaluate',
        ]);
    $access['can_view_fees'] = $isInstitutionManager
        || student_profile_has_any_permission(['student_fees.view', 'fees.view', 'fees.manage']);

    if ($user['user_type'] === 'staff' && $isAssignedTeacher && !$isInstitutionManager) {
        $access['can_view_personal'] = false;
        $access['can_view_guardians'] = false;
        $access['can_view_admission'] = false;
    }

    return $access;
}
