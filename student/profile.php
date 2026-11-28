<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/page-placeholder.php';
require_once __DIR__ . '/../services/student-portal-service.php';
require_once __DIR__ . '/../services/student-auth-service.php';
require_once __DIR__ . '/../services/student-profile-service.php';

require_http_methods(['GET', 'HEAD']);
require_placeholder_route_access();
$db = db_connect();
$context = student_portal_current_context($db);
if ($context === null) {
    http_response_code(403);
    exit('Student access is unavailable.');
}
$profileAccess = student_profile_access(
    $db,
    (int) $context['institution_id'],
    (int) $context['student_id'],
    null,
    $context
);
if ($profileAccess === null) {
    http_response_code(403);
    exit('Student access is unavailable.');
}
$placement = $context['placement'];
$hasEmail = is_string($context['email']) && validate_email($context['email']);
$emailProfile = student_auth_get_own_profile(
    $db,
    (int) $context['user_id'],
    (int) $context['institution_id']
);

render_app_page_start(
    'My Profile',
    'Your institution’s current student record and academic placement.',
    'student',
    ['admin-dashboard.css', 'student-portal.css']
);
?>
<?php echo render_flash_messages(); ?>
<section class="student-profile-hero" aria-labelledby="student-profile-name">
    <div class="student-profile-identity">
        <div class="student-profile-intro">
            <span class="student-profile-eyebrow">Student record</span>
            <h2 id="student-profile-name"><?php echo e($context['full_name']); ?></h2>
            <div class="student-profile-meta">
                <span class="student-profile-id"><?php echo e($context['student_code']); ?></span>
                <?php if (is_array($placement)): ?>
                    <span><?php echo e($placement['class_name'] ?: $placement['course_name'] ?: 'Current placement'); ?><?php if ($placement['section_name']): ?> · <?php echo e($placement['section_name']); ?><?php endif; ?></span>
                <?php else: ?>
                    <span>No current academic placement</span>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <div class="student-profile-hero-actions">
        <span class="student-profile-status <?php echo $context['student_status'] === 'active' ? 'is-active' : 'is-admitted'; ?>"><span aria-hidden="true"></span><?php echo e(ucfirst((string) $context['student_status'])); ?></span>
        <a class="btn btn-light btn-sm" href="<?php echo e(route_url('/student/id-card')); ?>">View ID card</a>
    </div>
</section>
<section class="student-profile-photo-card" aria-labelledby="student-photo-title">
    <div class="student-profile-photo-avatar">
        <?php if (!empty($context['photo_path'])): ?>
            <img src="<?php echo e(route_url('/student/photo')); ?>" alt="">
        <?php else: ?>
            <i class="bi bi-person" aria-hidden="true"></i>
        <?php endif; ?>
    </div>
    <div class="student-profile-photo-content">
        <div class="student-profile-photo-heading">
            <div>
                <h2 id="student-photo-title">Profile photo</h2>
                <p>Add a clear, recent photo so your institution can identify you.</p>
            </div>
            <span class="student-profile-photo-private"><i class="bi bi-shield-lock" aria-hidden="true"></i> Private to your institution</span>
        </div>
        <form class="student-profile-photo-form" method="post" action="<?php echo e(route_url('/student/photo')); ?>" enctype="multipart/form-data">
            <?php echo csrf_field(); ?>
            <div class="student-profile-photo-field">
                <label for="student-photo">Choose an image</label>
                <input class="form-control" id="student-photo" type="file" name="photo" accept="image/jpeg,image/png" required>
                <span class="student-profile-photo-hint">JPG or PNG · maximum 5 MB</span>
            </div>
            <button class="btn btn-primary" type="submit"><i class="bi bi-cloud-arrow-up me-1" aria-hidden="true"></i>Save photo</button>
        </form>
    </div>
</section>
<div class="student-profile-grid">
    <section class="dashboard-panel student-profile-panel student-profile-panel-personal" aria-labelledby="student-details-title">
        <div class="student-profile-section-heading">
            <span class="student-profile-section-icon" aria-hidden="true"><i class="bi bi-person-vcard"></i></span>
            <div><h2 id="student-details-title">Personal details</h2><p>Your official student information</p></div>
        </div>
        <dl class="student-profile-details mb-0">
            <div><dt>Student ID</dt><dd><?php echo e($context['student_code']); ?></dd></div>
            <div><dt>Full name</dt><dd><?php echo e($context['full_name']); ?></dd></div>
            <div><dt>Date of birth</dt><dd><?php echo e($context['date_of_birth'] ?: 'Not provided'); ?></dd></div>
            <div><dt>Gender</dt><dd><?php echo e($context['gender'] ? ucwords(str_replace('_', ' ', (string) $context['gender'])) : 'Not provided'); ?></dd></div>
            <div><dt>Mobile</dt><dd><?php echo e($context['mobile'] ?: 'Not provided'); ?></dd></div>
            <div><dt>Email</dt><dd><?php echo e($context['email'] ?: 'Not provided'); ?></dd></div>
            <div><dt>Admission date</dt><dd><?php echo e($context['admission_date']); ?></dd></div>
            <div><dt>Student status</dt><dd><?php echo e(ucfirst((string) $context['student_status'])); ?></dd></div>
        </dl>
        <p class="student-profile-note"><i class="bi bi-info-circle" aria-hidden="true"></i> Need a correction? Contact your institution to update the official record.</p>
    </section>
    <section class="dashboard-panel student-profile-panel" aria-labelledby="academic-placement-title">
        <div class="student-profile-section-heading">
            <span class="student-profile-section-icon student-profile-section-icon-academic" aria-hidden="true"><i class="bi bi-mortarboard"></i></span>
            <div><h2 id="academic-placement-title">Academic placement</h2><p>Your current programme details</p></div>
        </div>
        <?php if (!is_array($placement)): ?>
            <div class="student-profile-empty"><i class="bi bi-journal-x" aria-hidden="true"></i><p>No current academic placement is available.</p></div>
        <?php else: ?>
            <dl class="student-profile-details student-profile-details-single mb-0">
                <div><dt>Academic year</dt><dd><?php echo e($placement['academic_year_name']); ?></dd></div>
                <div><dt>Class</dt><dd><?php echo e($placement['class_name'] ?: '—'); ?></dd></div>
                <div><dt>Section</dt><dd><?php echo e($placement['section_name'] ?: '—'); ?></dd></div>
                <div><dt>Course</dt><dd><?php echo e($placement['course_name'] ?: '—'); ?></dd></div>
                <div><dt>Term</dt><dd><?php echo e($placement['term_name'] ?: '—'); ?></dd></div>
                <div><dt>Batch</dt><dd><?php echo e($placement['batch_name'] ?: '—'); ?></dd></div>
                <div><dt>Roll number</dt><dd><?php echo e($placement['roll_number'] ?: '—'); ?></dd></div>
            </dl>
        <?php endif; ?>
    </section>
    <section class="dashboard-panel student-profile-panel" aria-labelledby="guardian-title">
        <div class="student-profile-section-heading">
            <span class="student-profile-section-icon student-profile-section-icon-guardian" aria-hidden="true"><i class="bi bi-people"></i></span>
            <div><h2 id="guardian-title">Parent / guardian</h2><p>Active relationships on file</p></div>
        </div>
        <?php if ($context['guardians'] === []): ?>
            <div class="student-profile-empty"><i class="bi bi-person-exclamation" aria-hidden="true"></i><p>No active parent or guardian relationship is on file.</p></div>
        <?php else: ?>
            <?php foreach ($context['guardians'] as $guardian): ?>
                <div class="student-profile-guardian">
                    <div class="student-profile-guardian-avatar" aria-hidden="true"><i class="bi bi-person"></i></div>
                    <div class="student-profile-guardian-info">
                        <div class="student-profile-guardian-name">
                            <strong><?php echo e($guardian['full_name']); ?></strong>
                            <?php if ((bool) $guardian['is_primary']): ?><span class="student-profile-primary-badge">Primary</span><?php endif; ?>
                        </div>
                        <span class="student-profile-guardian-relation"><?php echo e(ucfirst((string) $guardian['relationship_type'])); ?></span>
                        <?php if ($guardian['mobile'] || $guardian['email']): ?>
                            <div class="student-profile-guardian-contact"><?php echo e($guardian['mobile'] ?: ''); ?><?php if ($guardian['mobile'] && $guardian['email']): ?> <span aria-hidden="true">·</span> <?php endif; ?><?php echo e($guardian['email'] ?: ''); ?></div>
                        <?php else: ?>
                            <div class="student-profile-guardian-contact">No contact details provided</div>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </section>
    <section class="dashboard-panel student-profile-panel student-profile-panel-security" aria-labelledby="recovery-email-title">
        <div class="student-profile-section-heading">
            <span class="student-profile-section-icon student-profile-section-icon-security" aria-hidden="true"><i class="bi bi-shield-lock"></i></span>
            <div><h2 id="recovery-email-title">Account security</h2><p>Keep your account and recovery options up to date</p></div>
        </div>
        <div class="student-profile-security-content">
            <?php if (!$hasEmail): ?>
                <div class="student-profile-security-status"><span class="student-profile-security-mark is-pending"><i class="bi bi-exclamation" aria-hidden="true"></i></span><div><strong>No recovery email</strong><p>Contact your institution to add an email address for account recovery.</p></div></div>
            <?php elseif (is_array($emailProfile) && $emailProfile['email_verified_at'] !== null): ?>
                <div class="student-profile-security-status"><span class="student-profile-security-mark is-verified"><i class="bi bi-check2" aria-hidden="true"></i></span><div><strong>Recovery email verified</strong><p><?php echo e($context['email']); ?> can be used to recover your account.</p></div></div>
            <?php else: ?>
                <div class="student-profile-security-status"><span class="student-profile-security-mark is-pending"><i class="bi bi-exclamation" aria-hidden="true"></i></span><div><strong>Verify your recovery email</strong><p><?php echo e($context['email']); ?> is not yet verified for password recovery.</p></div></div>
            <?php endif; ?>
            <div class="student-profile-security-actions">
                <a class="btn btn-outline-primary" href="<?php echo e(route_url('/student/verify-email')); ?>">Manage recovery email</a>
                <a class="btn btn-primary" href="<?php echo e(route_url('/student/change-password')); ?>"><i class="bi bi-key me-1" aria-hidden="true"></i>Change password</a>
            </div>
        </div>
    </section>
</div>
<?php render_app_page_end('student'); ?>
