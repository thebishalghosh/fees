<?php
declare(strict_types=1);

$checks = 0;
$failures = [];
$check = static function (bool $condition, string $message) use (&$checks, &$failures): void {
    $checks++;
    if (!$condition) {
        $failures[] = $message;
    }
};

$service = file_get_contents(__DIR__ . '/../services/student-profile-service.php');
$adminPage = file_get_contents(__DIR__ . '/../admin/students/view.php');
$parentPage = file_get_contents(__DIR__ . '/../parent/child-details.php');
$studentPage = file_get_contents(__DIR__ . '/../student/profile.php');
$parentService = file_get_contents(__DIR__ . '/../services/parent-portal-service.php');
$auth = file_get_contents(__DIR__ . '/../includes/auth.php');

$check(str_contains($service, 'user_can_access_institution($institutionId)'), 'Reject profile requests outside the authenticated institution');
$check(str_contains($service, 'user[\'user_type\'] === \'parent\'') && str_contains($service, 'empty($linkedRelationship[\'can_view_academics\'])'), 'Require the linked parent relationship to permit academic access');
$check(str_contains($service, 'user[\'user_type\'] === \'student\'') && str_contains($service, '[\'student_id\'] ?? 0) !== $studentId'), 'Restrict student profiles to the authenticated student record');
$check(str_contains($service, '$staffIdentity[\'role_name\'] === \'teacher\'') && str_contains($service, 'assignment.status = \'active\'') && str_contains($service, 'assignment.academic_group_id'), 'Require teacher profile access to an active assigned academic group');
$check(str_contains($service, 'latest.effective_at DESC, latest.id DESC'), 'Use the student’s latest effective placement for teacher access');
$check(str_contains($adminPage, 'if ($profileAccess[\'can_view_personal\'])') && str_contains($adminPage, 'if ($profileAccess[\'can_view_fees\'])'), 'Gate personal and financial profile sections');
$check(str_contains($parentPage, 'student_profile_access(') && str_contains($studentPage, 'student_profile_access('), 'Use the shared profile access service from parent and student profiles');
$check(str_contains($parentService, 'psr.can_view_academics, psr.can_view_fees') && str_contains($parentService, "'can_view_academics'] = (bool)"), 'Return the relationship capabilities required by shared profile access');
$check(str_contains($auth, '$relativePath === \'students/view.php\'') && str_contains($auth, 'user_has_permission(\'attendance.view\')'), 'Allow existing profile route access through permitted academic roles');

if ($failures !== []) {
    fwrite(STDERR, "FAIL: " . implode("\nFAIL: ", $failures) . "\n");
    exit(1);
}

echo "PASS: {$checks} student profile access checks.\n";
