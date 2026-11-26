<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/page-placeholder.php';
require_once __DIR__ . '/../services/student-portal-service.php';
require_once __DIR__ . '/../services/institution-branding-service.php';

require_http_methods(['GET', 'HEAD']);
require_placeholder_route_access();
$db = db_connect();
$context = student_portal_current_context($db);
if ($context === null) {
    http_response_code(403);
    exit('Student access is unavailable.');
}
$institutionBranding = institution_branding_get_for_current_user($db);
$institutionLogoPath = is_array($institutionBranding)
    && is_string($institutionBranding['logo_path'] ?? null)
    ? $institutionBranding['logo_path']
    : null;
$hasInstitutionLogo = $institutionLogoPath !== null
    && institution_branding_logo_file($institutionLogoPath) !== null;
$institutionLogoUrl = $hasInstitutionLogo
    ? route_url('/student/institution-logo')
        . '?v=' . institution_branding_logo_version((string) $institutionLogoPath)
    : null;
$nameParts = preg_split('/\s+/u', trim((string) $context['full_name'])) ?: [];
$monogram = '';
foreach (array_slice($nameParts, 0, 2) as $part) {
    $monogram .= mb_strtoupper(mb_substr($part, 0, 1, 'UTF-8'), 'UTF-8');
}
$placement = is_array($context['placement']) ? $context['placement'] : null;
$primaryGuardian = is_array($context['guardians'][0] ?? null)
    ? $context['guardians'][0]
    : null;
$guardianRelationship = is_array($primaryGuardian)
    ? strtolower((string) ($primaryGuardian['relationship_type'] ?? ''))
    : '';
$guardianNameLabel = match ($guardianRelationship) {
    'father' => "Father's name",
    'mother' => "Mother's name",
    'guardian' => "Guardian's name",
    default => 'Parent / guardian name',
};
$guardianName = is_array($primaryGuardian)
    && is_string($primaryGuardian['full_name'] ?? null)
    && trim($primaryGuardian['full_name']) !== ''
    ? trim($primaryGuardian['full_name'])
    : 'Not provided';
$guardianAddressParts = [];
if (is_array($primaryGuardian)) {
    foreach (['address_line1', 'address_line2', 'city', 'state', 'postal_code'] as $addressField) {
        $addressPart = $primaryGuardian[$addressField] ?? null;
        if (is_string($addressPart) && trim($addressPart) !== '') {
            $guardianAddressParts[] = trim($addressPart);
        }
    }
    if ($guardianAddressParts !== []
        && is_string($primaryGuardian['country'] ?? null)
        && trim($primaryGuardian['country']) !== '') {
        $guardianAddressParts[] = trim($primaryGuardian['country']);
    }
}
$guardianAddress = implode(', ', $guardianAddressParts);
$classAndSection = is_array($placement)
    ? implode(' · ', array_filter(
        [$placement['class_name'] ?? null, $placement['section_name'] ?? null],
        static fn(mixed $value): bool => is_string($value) && trim($value) !== ''
    ))
    : '';
$dateOfBirthTimestamp = is_string($context['date_of_birth']) && $context['date_of_birth'] !== ''
    ? strtotime($context['date_of_birth'])
    : false;
$dateOfBirth = $dateOfBirthTimestamp === false
    ? 'Not provided'
    : date('j M Y', $dateOfBirthTimestamp);
$admissionTimestamp = strtotime((string) $context['admission_date']);
$admissionDate = $admissionTimestamp === false
    ? 'Not provided'
    : date('j M Y', $admissionTimestamp);
$cardFacts = [
    ['Academic year', $placement['academic_year_name'] ?? 'Not assigned', ''],
    ['Programme', $placement['course_name'] ?? 'Not assigned', ''],
    ['Class / section', $classAndSection !== '' ? $classAndSection : 'Not assigned', ''],
    ['Roll number', $placement['roll_number'] ?? 'Not assigned', ''],
    ['Date of birth', $dateOfBirth, ''],
    [$guardianNameLabel, $guardianName, ''],
    ['Guardian address', $guardianAddress !== '' ? $guardianAddress : 'Not provided', 'student-id-fact-address'],
];
$studentStatus = ucfirst((string) $context['student_status']);
$statusClass = $context['student_status'] === 'active' ? 'is-active' : 'is-admitted';

render_app_page_start(
    'Digital Student ID Card',
    'Your institution-branded student identity card and current academic details.',
    'student',
    ['admin-dashboard.css', 'student-portal.css']
);
?>
<script>document.body.classList.add('student-id-print', 'student-id-card-page');</script>
<div class="student-id-actions">
    <p><i class="bi bi-info-circle" aria-hidden="true"></i>Print a clear copy for identification within your institution.</p>
    <button class="btn btn-cobalt" type="button" onclick="window.print()"><i class="bi bi-printer me-1" aria-hidden="true"></i>Print ID card</button>
</div>
<section class="student-id-card" aria-label="Student identification card">
    <header class="student-id-card-header">
        <div class="student-id-institution">
            <span class="student-id-institution-logo" aria-hidden="true">
                <?php if ($institutionLogoUrl !== null): ?>
                    <img src="<?php echo e($institutionLogoUrl); ?>" alt="">
                <?php else: ?>
                    <i class="bi bi-building"></i>
                <?php endif; ?>
            </span>
            <div class="student-id-institution-name">
                <span>Student identity card</span>
                <h2><?php echo e($context['institution_name']); ?></h2>
            </div>
        </div>
        <span class="student-id-status <?php echo e($statusClass); ?>"><i class="bi bi-person-check" aria-hidden="true"></i><?php echo e($studentStatus); ?></span>
    </header>
    <div class="student-id-card-content">
        <div class="student-id-photo">
            <?php if (!empty($context['photo_path'])): ?>
                <img src="<?php echo e(route_url('/student/photo')); ?>" alt="">
            <?php else: ?>
                <span><?php echo e($monogram ?: 'S'); ?></span>
            <?php endif; ?>
        </div>
        <div class="student-id-card-details">
            <span class="student-id-field-label">Student name</span>
            <h3><?php echo e($context['full_name']); ?></h3>
            <div class="student-id-number">
                <span>Student ID</span>
                <strong><?php echo e($context['student_code']); ?></strong>
            </div>
            <dl class="student-id-facts">
                <?php foreach ($cardFacts as [$label, $value, $class]): ?>
                    <div class="<?php echo e($class); ?>"><dt><?php echo e($label); ?></dt><dd><?php echo e((string) ($value ?: 'Not assigned')); ?></dd></div>
                <?php endforeach; ?>
            </dl>
        </div>
    </div>
    <footer class="student-id-card-footer">
        <span><i class="bi bi-calendar-check" aria-hidden="true"></i> Admitted: <?php echo e($admissionDate); ?></span>
        <span>For institution use</span>
    </footer>
</section>
<p class="student-id-note"><i class="bi bi-shield-check" aria-hidden="true"></i>This card reflects your saved student record. QR-based identity verification is not currently available.</p>
<?php render_app_page_end('student'); ?>
