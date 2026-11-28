<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/page-placeholder.php';
require_once __DIR__ . '/../../services/student-management-service.php';
require_once __DIR__ . '/../../services/student-auth-service.php';
require_once __DIR__ . '/../../services/student-profile-service.php';

require_http_methods(['GET', 'HEAD']);
require_placeholder_route_access();
$institutionId = student_management_institution_id();
$studentId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!is_int($studentId) || $studentId < 1) {
    http_response_code(404);
    exit('Student not found.');
}
$db = db_connect();
$profileAccess = student_profile_access($db, $institutionId, $studentId);
if ($profileAccess === null) {
    http_response_code(404);
    exit('Student not found.');
}
$student = student_management_get_student($db, $institutionId, $studentId);
if ($student === null) {
    http_response_code(404);
    exit('Student not found.');
}
$canManage = user_has_permission('students.edit') || user_has_permission('students.delete')
    || (($user = current_user()) !== null && ($user['role_is_system'] ?? true) && user_has_permission('students.manage'));
$canManageStudentAccount = user_has_permission('students.edit')
    || (($user = current_user()) !== null && ($user['role_is_system'] ?? true) && user_has_permission('students.manage'));
$studentAuthSchemaReady = student_auth_schema_ready($db);
$studentAccount = $studentAuthSchemaReady
    ? student_auth_account_summary($db, $institutionId, $studentId)
    : null;
$statusClass = in_array($student['status'], ['active', 'admitted', 'prospect'], true)
    ? $student['status']
    : 'inactive';

render_app_page_start('Student Details', 'View saved student, academic placement and parent information.', 'admin', ['admin-students.css']);
?>
<?php echo render_flash_messages(); ?>
<nav aria-label="Breadcrumb">
    <ol class="breadcrumb students-breadcrumb">
        <li class="breadcrumb-item"><a href="<?php echo e(route_url('/admin/dashboard')); ?>">Dashboard</a></li>
        <?php if (user_has_permission('students.view')): ?><li class="breadcrumb-item"><a href="<?php echo e(route_url('/admin/students/index')); ?>">Students</a></li><?php endif; ?>
        <li class="breadcrumb-item active" aria-current="page"><?php echo e($student['full_name']); ?></li>
    </ol>
</nav>

<section class="students-detail-panel" aria-labelledby="student-detail-title">
    <div class="students-detail-header">
        <div class="students-detail-identity">
            <?php
            $initials = implode('', array_map(
                static fn (string $part): string => strtoupper(substr($part, 0, 1)),
                array_filter(explode(' ', trim((string) $student['full_name'])))
            ));
            ?>
            <span class="students-avatar students-avatar-large">
                <?php if (!empty($student['photo_path']) && user_has_permission('students.view')): ?>
                    <img src="<?php echo e(route_url('/admin/students/photo') . '?id=' . $studentId); ?>" alt="">
                <?php else: ?>
                    <span aria-hidden="true"><?php echo e($initials); ?></span>
                <?php endif; ?>
            </span>
            <div>
                <span class="students-record-reference">Student #<?php echo e((string) $student['id']); ?> · <?php echo e($student['student_code']); ?></span>
                <h2 id="student-detail-title"><?php echo e($student['full_name']); ?></h2>
                <span class="students-status students-status-<?php echo e($statusClass); ?>"><i aria-hidden="true"></i><?php echo e(ucfirst((string) $student['status'])); ?></span>
            </div>
        </div>
        <div class="students-detail-actions">
            <?php if ($canManage): ?>
                <a class="students-primary-button" href="<?php echo e(route_url('/admin/students/edit') . '?id=' . $studentId); ?>"><i class="bi bi-pencil" aria-hidden="true"></i>Edit Student</a>
                <?php if (in_array($student['status'], ['prospect', 'admitted', 'active', 'inactive'], true)): ?>
                    <form action="<?php echo e(route_url('/admin/students/toggle-status')); ?>" method="post" onsubmit="return confirm('Change this student status? All student and financial history will be preserved.');">
                        <?php echo csrf_field(); ?>
                        <input type="hidden" name="student_id" value="<?php echo e((string) $studentId); ?>">
                        <button class="students-secondary-button" type="submit"><?php echo $student['status'] === 'active' ? 'Deactivate' : 'Activate'; ?></button>
                    </form>
                <?php endif; ?>
            <?php endif; ?>
            <?php if (user_has_permission('students.view')): ?>
                <a class="students-secondary-button" href="<?php echo e(route_url('/admin/students/admission-form') . '?id=' . $studentId); ?>" target="_blank" rel="noopener"><i class="bi bi-file-earmark-pdf" aria-hidden="true"></i>View Registration Form PDF</a>
                <a class="students-secondary-button" href="<?php echo e(route_url('/admin/students/admission-form') . '?id=' . $studentId . '&download=1'); ?>"><i class="bi bi-download" aria-hidden="true"></i>Download Registration Form PDF</a>
            <?php endif; ?>
            <a class="students-secondary-button" href="<?php echo e(route_url(user_has_permission('students.view') ? '/admin/students/index' : '/admin/dashboard')); ?>"><?php echo user_has_permission('students.view') ? 'Back to Students' : 'Back to Dashboard'; ?></a>
        </div>
    </div>

    <div class="students-detail-grid">
        <article class="students-detail-card">
            <h3><i class="bi bi-person-vcard" aria-hidden="true"></i><?php echo $profileAccess['can_view_personal'] ? 'Personal and admission details' : 'Student identification'; ?></h3>
            <dl class="students-detail-list">
                <div><dt>Student ID</dt><dd><?php echo e($student['student_code']); ?></dd></div>
                <?php if ($profileAccess['can_view_personal']): ?>
                    <div><dt>Date of birth</dt><dd><?php echo e($student['date_of_birth'] ? date('j M Y', strtotime((string) $student['date_of_birth'])) : 'Not provided'); ?></dd></div>
                    <div><dt>Gender</dt><dd><?php echo e($student['gender'] !== null ? ucwords(str_replace('_', ' ', (string) $student['gender'])) : 'Not specified'); ?></dd></div>
                    <div><dt>Mobile</dt><dd><?php echo e($student['mobile'] ?? 'Not provided'); ?></dd></div>
                    <div><dt>Email</dt><dd><?php echo e($student['email'] ?? 'Not provided'); ?></dd></div>
                    <?php if ($profileAccess['can_view_admission']): ?>
                        <div><dt>Admission date</dt><dd><?php echo e(date('j M Y', strtotime((string) $student['admission_date']))); ?></dd></div>
                        <div><dt>Previous school</dt><dd><?php echo e($student['previous_school'] ?? 'Not provided'); ?></dd></div>
                        <div><dt>Record created</dt><dd><time datetime="<?php echo e(date('c', strtotime((string) $student['created_at']))); ?>"><?php echo e(date('j M Y, g:i a', strtotime((string) $student['created_at']))); ?></time></dd></div>
                    <?php endif; ?>
                <?php endif; ?>
            </dl>
        </article>
        <?php if ($profileAccess['can_view_academics']): ?>
        <article class="students-detail-card">
            <h3><i class="bi bi-mortarboard" aria-hidden="true"></i>Institution and academic placement</h3>
            <dl class="students-detail-list">
                <?php if ($profileAccess['can_view_personal']): ?><div><dt>Institution</dt><dd><?php echo e((string) $student['institution_name']); ?></dd></div><?php endif; ?>
                <div><dt>Academic year</dt><dd><?php echo e($student['academic_year_name'] ?? 'Not assigned'); ?></dd></div>
                <div><dt>Course</dt><dd><?php echo e($student['course_name'] ?? 'Not assigned'); ?></dd></div>
                <div><dt>Class</dt><dd><?php echo e($student['class_name'] ?? 'Not assigned'); ?></dd></div>
                <div><dt>Batch</dt><dd><?php echo e($student['batch_name'] ?? 'Not assigned'); ?></dd></div>
                <?php if ($profileAccess['can_view_personal']): ?>
                    <div><dt>Address</dt><dd><?php echo e(implode(', ', array_filter([
                        $student['address_line1'],
                        $student['address_line2'],
                        $student['city'],
                        $student['state'],
                        $student['postal_code'],
                        $student['country'],
                    ], static fn (?string $value): bool => $value !== null && $value !== '')) ?: 'Not provided'); ?></dd></div>
                <?php endif; ?>
            </dl>
        </article>
        <?php endif; ?>
    </div>
</section>

<?php if ($canManageStudentAccount): ?>
<section class="students-detail-panel" aria-labelledby="student-portal-account-title">
    <div class="students-related-heading">
        <div><h2 id="student-portal-account-title">Student Portal account</h2><p>Passwords are never shown or returned by this page.</p></div>
    </div>
    <?php if (!$studentAuthSchemaReady): ?>
        <div class="alert alert-warning mb-0" role="status">Apply the student authentication migration before creating Student Portal accounts.</div>
    <?php elseif (is_array($studentAccount)): ?>
        <p class="mb-0">
            Account status: <strong><?php echo e(ucfirst((string) $studentAccount['status'])); ?></strong>.
            <?php echo (bool) $studentAccount['must_change_password']
                ? 'The student must change the temporary password at first sign-in.'
                : 'The student has completed the first-login password change.'; ?>
        </p>
        <?php if ($studentAccount['email_verified_at'] === null): ?><p class="text-muted mt-2 mb-0">No verified recovery email is set.</p><?php endif; ?>
    <?php elseif ($canManageStudentAccount && in_array($student['status'], ['admitted', 'active'], true)): ?>
        <p>Create a login using the Student ID as username. The date of birth is used only as the temporary first-login password.</p>
        <form method="post" action="<?php echo e(route_url('/admin/students/create-account')); ?>">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="student_id" value="<?php echo e((string) $studentId); ?>">
            <button class="btn btn-outline-primary" type="submit">Create Student Portal account</button>
        </form>
    <?php else: ?>
        <p class="text-muted mb-0">A Student Portal account has not been created. Only admitted or active student records are eligible.</p>
    <?php endif; ?>
    <?php if ($studentAuthSchemaReady && is_array($studentAccount) && $canManageStudentAccount): ?>
        <form method="post" action="<?php echo e(route_url('/admin/students/set-account-status')); ?>" class="d-flex flex-wrap gap-2 mt-3">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="student_id" value="<?php echo e((string) $studentId); ?>">
            <label class="visually-hidden" for="student-account-status">Student Portal account status</label>
            <select class="form-select" id="student-account-status" name="status" required>
                <option value="">Change account status</option>
                <?php foreach (['active' => 'Active', 'inactive' => 'Inactive', 'disabled' => 'Disabled'] as $value => $label): ?>
                    <option value="<?php echo e($value); ?>"><?php echo e($label); ?></option>
                <?php endforeach; ?>
            </select>
            <button class="btn btn-outline-secondary" type="submit">Update account status</button>
        </form>
    <?php endif; ?>
</section>
<?php endif; ?>

<?php if ($profileAccess['can_view_guardians']): ?>
<section class="students-detail-panel students-related-panel" aria-labelledby="student-parents-title">
    <div class="students-related-heading">
        <div><h2 id="student-parents-title">Linked parents and guardians</h2><p>Current active relationships recorded for this student.</p></div>
        <span class="students-linked-count"><i class="bi bi-people" aria-hidden="true"></i><?php echo e((string) count($student['parents'])); ?></span>
    </div>
    <?php if ($student['parents'] === []): ?>
        <div class="students-empty-state students-inline-empty"><strong>No active parent links</strong><p>Use Edit Student to link an eligible parent profile from this institution.</p></div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table students-table students-linked-table align-middle">
                <thead><tr><th scope="col">Parent / Guardian</th><th scope="col">Email</th><th scope="col">Mobile</th><th scope="col">Relationship</th><th scope="col">Account</th></tr></thead>
                <tbody>
                    <?php foreach ($student['parents'] as $parent): ?>
                        <tr>
                            <td><?php echo e($parent['full_name']); ?><?php if ((bool) $parent['is_primary']): ?> <span class="students-primary-tag">Primary</span><?php endif; ?></td>
                            <td><?php echo e($parent['email'] ?? 'Not provided'); ?></td>
                            <td><?php echo e($parent['mobile']); ?></td>
                            <td><?php echo e(ucfirst((string) $parent['relationship_type'])); ?></td>
                            <td><span class="students-status students-status-<?php echo $parent['parent_status'] === 'active' ? 'active' : 'inactive'; ?>"><i aria-hidden="true"></i><?php echo e(ucwords(str_replace('_', ' ', (string) $parent['parent_status']))); ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
<?php endif; ?>

<?php if ($profileAccess['can_view_fees']): ?>
<section class="students-detail-panel students-fee-summary" aria-labelledby="student-fees-title">
    <div class="students-related-heading">
        <div><h2 id="student-fees-title">Fee assignment summary</h2><p>Read-only totals from existing fee assignments; no fee operations are performed here.</p></div>
    </div>
    <div class="students-fee-metrics">
        <div><span>Assignments</span><strong><?php echo e(number_format((int) $student['fee_summary']['assignment_count'])); ?></strong></div>
        <div><span>Total paid</span><strong><?php echo e(number_format((float) $student['fee_summary']['total_paid'], 2)); ?></strong></div>
        <div><span>Outstanding</span><strong><?php echo e(number_format((float) $student['fee_summary']['outstanding_amount'], 2)); ?></strong></div>
    </div>
</section>
<?php endif; ?>
<?php render_app_page_end('admin'); ?>
