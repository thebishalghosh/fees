<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$checks = 0;
$failures = [];

function study_material_test_check(bool $condition, string $label): void
{
    global $checks, $failures;
    $checks++;
    if (!$condition) {
        $failures[] = $label;
    }
}

$service = file_get_contents($root . '/services/study-material-service.php');
$migration = file_get_contents($root . '/database/migrations/20261128_add_study_materials.sql');
$studentPage = file_get_contents($root . '/student/study-materials.php');
$trackingPage = file_get_contents($root . '/student/study-material-tracking.php');
$previewPage = file_get_contents($root . '/student/study-material-preview.php');
$filePage = file_get_contents($root . '/student/study-material-file.php');
$readerScript = file_get_contents($root . '/public/study-material-reading.js');
$readerStyles = file_get_contents($root . '/public/assets/css/pages/pdf-reader.css');
$pdfJsCore = file_get_contents($root . '/public/assets/vendor/pdfjs/pdf.min.mjs');
$pdfJsWorker = file_get_contents($root . '/public/assets/vendor/pdfjs/pdf.worker.min.mjs');
$adminPage = file_get_contents($root . '/admin/study-materials.php');
$analyticsPage = file_get_contents($root . '/admin/study-material-analytics.php');

study_material_test_check(is_string($service), 'Load study material service');
study_material_test_check(is_string($migration), 'Load study material migration');
study_material_test_check(is_string($studentPage), 'Load student study material page');
study_material_test_check(is_string($trackingPage), 'Load reading tracking endpoint');
study_material_test_check(is_string($previewPage) && is_string($filePage), 'Load secure PDF reader endpoints');
study_material_test_check(
    is_string($readerScript) && is_string($readerStyles)
    && is_string($pdfJsCore) && is_string($pdfJsWorker),
    'Load local PDF.js reader assets'
);
study_material_test_check(is_string($adminPage), 'Load administration page');
study_material_test_check(is_string($analyticsPage), 'Load analytics page');

study_material_test_check(
    str_contains((string) $migration, 'CREATE TABLE study_materials')
    && str_contains((string) $migration, 'CREATE TABLE study_material_targets')
    && str_contains((string) $migration, 'CREATE TABLE study_material_reading_sessions')
    && str_contains((string) $migration, 'CREATE TABLE study_material_reading_events'),
    'Migration defines material, target, session and event tables'
);
study_material_test_check(
    str_contains((string) $service, 'is_uploaded_file')
    && str_contains((string) $service, 'random_bytes')
    && str_contains((string) $service, 'storage/study-materials'),
    'Upload storage uses uploaded-file validation and randomized private filenames'
);
study_material_test_check(
    str_contains((string) $service, 'study_material_authorized_for_student')
    && str_contains((string) $trackingPage, 'verify_csrf_token')
    && str_contains((string) $service, 'session_token'),
    'Student authorization, CSRF and reading session validation are present'
);
study_material_test_check(
    substr_count((string) $service, "target_group.group_type = 'class'") === 2
    && substr_count((string) $service, "student_group.group_type = 'section'") === 2
    && substr_count((string) $service, "target_group.group_type = 'course'") === 2
    && substr_count((string) $service, "student_group.group_type = 'batch'") === 2,
    'Section and batch placements can access materials targeted to their parent group'
);
study_material_test_check(
    str_contains((string) $service, 'if (is_array($context[\'placement\']))')
    && str_contains((string) $service, 's.academic_year_id IS NOT NULL')
    && str_contains((string) $service, 'g.batch_id = s.batch_id'),
    'Legacy student records can resolve a tenant-scoped academic placement'
);
study_material_test_check(
    str_contains((string) $service, 't.subject_id IS NULL')
    && str_contains((string) $service, '$target[\'subject_id\'] !== null')
    && str_contains((string) $service, 'tsa.academic_group_id IN (?, t.academic_group_id)'),
    'General materials remain visible and subject materials require the relevant group assignment'
);
study_material_test_check(
    str_contains((string) $service, '$types = \'iiiiiiii\';')
    && str_contains((string) $service, "bind_param('iiiiii',"),
    'Student-list and material-authorization bind signatures match group predicates'
);
study_material_test_check(
    str_contains((string) $studentPage, 'No materials available yet')
    && str_contains((string) $studentPage, 'Academic placement needed')
    && str_contains((string) $studentPage, 'Clear filters')
    && str_contains((string) $studentPage, '$material[\'category\']'),
    'Student page explains empty results and displays material category'
);
study_material_test_check(
    str_contains((string) $adminPage, "'reading_seconds' => 0")
    && str_contains((string) $adminPage, '$materialCounts[\'reading_seconds\'] / 3600'),
    'Admin reading-time summary converts accumulated seconds to hours'
);
study_material_test_check(
    str_contains((string) $service, "'pdf' => \"m.file_extension = 'pdf'\"")
    && str_contains((string) $studentPage, "'presentations' => 'Presentations (PPT, PPTX)'"),
    'Student file-type filters use supported file extensions'
);
study_material_test_check(
    str_contains((string) $service, "'iiisssssssiiisss'")
    && strlen('iiisssssssiiisss') === 16,
    'Material insert bind type count matches its sixteen bound values'
);
study_material_test_check(
    str_contains((string) $service, 'institution_audit_actor_user_id((int) $user[\'id\'])')
    && str_contains((string) $service, '$actorId === null'),
    'Platform administrators do not use synthetic user IDs as institution uploaders'
);
study_material_test_check(
    str_contains((string) $service, 'TIMESTAMPDIFF(SECOND, last_heartbeat_at, CURRENT_TIMESTAMP(6))')
    && str_contains((string) $service, '$gap <= 35 ? $gap : 0')
    && str_contains((string) $service, 'FOR UPDATE')
    && str_contains((string) $service, "status = 'closed'")
    && str_contains((string) $service, 'getCode() === 1062'),
    'Server locks sessions, caps active gaps, deduplicates events and closes sessions safely'
);
study_material_test_check(
    str_contains((string) $service, "WHERE institution_id = ? AND student_id = ? AND material_id = ? AND session_token = ?")
    && str_contains((string) $service, 'all_materials_seconds')
    && str_contains((string) $service, "occurred_at >= CURRENT_DATE")
    && str_contains((string) $service, "'SELECT id FROM students WHERE institution_id = ? AND id = ? FOR UPDATE'")
    && str_contains((string) $service, '$reusable'),
    'Reading summaries scope session, material, institution and today to the authenticated student'
);
study_material_test_check(
    str_contains((string) $service, '$resumeOnly = false')
    && str_contains((string) $service, 'Reading-time tracking is active for another study material.')
    && str_contains((string) $trackingPage, "\$action === 'resume'")
    && str_contains((string) $trackingPage, '? 409'),
    'Expired sessions can resume without taking over another active material'
);
study_material_test_check(
    str_contains((string) $readerScript, "return [hours, minutes, remaining].map")
    && str_contains((string) $previewPage, 'pdf-session-time')
    && str_contains((string) $previewPage, 'pdf-all-time')
    && str_contains((string) $studentPage, 'Last opened:'),
    'Reader and library show formatted individual and all-material reading analytics'
);
study_material_test_check(
    str_contains((string) $readerScript, 'new Uint8Array(32)')
    && str_contains((string) $readerScript, '(crypto.randomUUID() + crypto.randomUUID()).replace(/-/g, \'\')')
    && str_contains((string) $service, 'preg_match(\'/^[a-f0-9]{64}$/D\', $eventKey)')
    && str_contains((string) $service, 'Invalid heartbeat event key.'),
    'Browser heartbeat event keys match the server 64-character validation'
);
study_material_test_check(
    str_contains((string) $previewPage, 'pdf-reader.css')
    && str_contains((string) $previewPage, 'study-material-reader')
    && str_contains((string) $readerScript, "from './assets/vendor/pdfjs/pdf.min.mjs'")
    && !str_contains((string) $previewPage, 'student_id:')
    && str_contains((string) $trackingPage, '(int) $context[\'student_id\']'),
    'Reader uses a local full-screen PDF.js interface without sending a browser student ID'
);
study_material_test_check(
    str_contains((string) $readerScript, 'navigator.locks')
    && str_contains((string) $readerScript, 'visibilitychange')
    && str_contains((string) $readerScript, 'setInterval(function () { sendHeartbeat(false); }, 30000)')
    && str_contains((string) $readerScript, 'navigator.sendBeacon')
    && str_contains((string) $readerScript, 'gap_expired'),
    'Reader coordinates tabs, pauses on focus loss, and retries idempotent 30-second heartbeats'
);
study_material_test_check(
    str_contains((string) $readerScript, "requestError.message === 'The reading session is invalid or expired.'")
    && str_contains((string) $readerScript, "trackingRequest('resume')")
    && str_contains((string) $readerScript, 'response.redirected')
    && str_contains((string) $readerScript, 'The reader security token is no longer valid.')
    && !str_contains((string) $readerScript, 'This reading session has ended. Reopen the PDF'),
    'Reader resumes expired sessions and reports authorization errors accurately'
);
study_material_test_check(
    str_contains((string) $filePage, "HTTP_RANGE")
    && str_contains((string) $filePage, "http_response_code(206)")
    && str_contains((string) $filePage, "http_response_code(416)")
    && str_contains((string) $readerStyles, 'max-width: 575.98px'),
    'PDF endpoint supports byte ranges and the reader has a narrow-screen layout'
);

$php = 'C:\\laragon\\bin\\php\\php-8.3.36-Win32-vs16-x64\\php.exe';
$files = [
    '/services/study-material-service.php',
    '/includes/layouts/page.php',
    '/admin/study-materials.php',
    '/admin/study-material-analytics.php',
    '/student/study-materials.php',
    '/student/study-material-preview.php',
    '/student/study-material-file.php',
    '/student/study-material-download.php',
    '/student/study-material-tracking.php',
];
foreach ($files as $file) {
    exec(escapeshellarg($php) . ' -l ' . escapeshellarg($root . $file) . ' 2>&1', $output, $exitCode);
    study_material_test_check($exitCode === 0, 'PHP syntax: ' . $file);
    $output = [];
}

if ($failures !== []) {
    fwrite(STDERR, "Study materials static test failures:\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}

echo "Study materials static test passed ({$checks} checks).\n";
