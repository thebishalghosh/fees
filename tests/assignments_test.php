<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$checks = 0;
$failures = [];

function assignments_test_check(bool $condition, string $label): void
{
    global $checks, $failures;
    $checks++;
    if (!$condition) {
        $failures[] = $label;
    }
}

$service = file_get_contents($root . '/services/assignment-workflow-service.php');
$upMigration = file_get_contents($root . '/database/migrations/20261128_add_assignment_submission_workflow.sql');
$downMigration = file_get_contents($root . '/database/migrations/20261128_add_assignment_submission_workflow.down.sql');
$adminPage = file_get_contents($root . '/admin/assignments.php');
$studentPage = file_get_contents($root . '/student/assignments.php');
$adminFile = file_get_contents($root . '/admin/assignment-file.php');
$studentFile = file_get_contents($root . '/student/assignment-submission-file.php');
$referenceFile = file_get_contents($root . '/student/assignment-reference.php');
$sidebar = file_get_contents($root . '/includes/layouts/sidebar.php');
$commonFunctions = file_get_contents($root . '/includes/functions.php');
$assignmentCss = file_get_contents($root . '/public/assets/css/pages/assignment-management.css');

assignments_test_check(is_string($service) && is_string($upMigration), 'Load assignment service and migration');
assignments_test_check(is_string($downMigration), 'Load assignment rollback migration');
assignments_test_check(is_string($adminPage) && is_string($studentPage), 'Load assignment admin and student pages');
assignments_test_check(is_string($adminFile) && is_string($studentFile) && is_string($referenceFile), 'Load assignment download endpoints');

assignments_test_check(
    str_contains((string) $upMigration, 'CREATE TABLE assignment_work')
    && str_contains((string) $upMigration, 'CREATE TABLE assignment_targets')
    && str_contains((string) $upMigration, 'CREATE TABLE assignment_submissions')
    && str_contains((string) $upMigration, 'CREATE TABLE assignment_submission_files')
    && str_contains((string) $upMigration, 'CREATE TABLE assignment_evaluation_history'),
    'Migration defines assignment, target, submission and evaluation tables'
);
assignments_test_check(
    str_contains((string) $upMigration, "ENUM('draft','published','closed','archived')")
    && str_contains((string) $upMigration, "ENUM('online','offline','both')")
    && str_contains((string) $upMigration, "ENUM('disabled','before_deadline','anytime')"),
    'Migration includes requested status, submission mode and resubmission policies'
);
assignments_test_check(
    str_contains((string) $upMigration, 'REFERENCES academic_groups')
    && str_contains((string) $upMigration, 'REFERENCES students')
    && str_contains((string) $upMigration, 'ON DELETE RESTRICT'),
    'Migration preserves tenant, placement and record relationships'
);
assignments_test_check(
    str_contains((string) $service, 'is_uploaded_file')
    && str_contains((string) $service, 'random_bytes')
    && str_contains((string) $service, 'assignment-submissions'),
    'Submission storage uses uploaded-file validation and private randomized paths'
);
assignments_test_check(
    str_contains((string) $service, 'assignment_filter_no_file_uploads')
    && substr_count((string) $service, 'assignment_filter_no_file_uploads($') >= 2
    && str_contains((string) $service, 'At least one submission file is required.'),
    'Empty optional uploads are ignored while online submissions still require a file'
);
assignments_test_check(
    str_contains((string) $service, "'iiissssssdsssssii'")
    && str_contains((string) $service, "'issssssdssii'"),
    'Assignment create and edit bind parameters in column order'
);
assignments_test_check(
    str_contains((string) $service, "['pdf','doc','docx','jpg','jpeg','png']")
    || (
        str_contains((string) $service, "'pdf'")
        && str_contains((string) $service, "'docx'")
        && str_contains((string) $service, "'jpeg'")
        && str_contains((string) $service, "'png'")
    ),
    'Supported submission formats are declared'
);
assignments_test_check(
    str_contains((string) $service, 'Submission has not started yet.')
    && str_contains((string) $service, 'is_late')
    && str_contains((string) $service, 'resubmission_policy'),
    'Submission rules cover start time, late marking and resubmission policy'
);
assignments_test_check(
    str_contains((string) $service, 'assignment_student_detail')
    && str_contains((string) $service, "a.status = 'published'")
    && str_contains((string) $service, 'a.published_at <= CURRENT_TIMESTAMP')
    && str_contains((string) $service, 'a.starts_at <= CURRENT_TIMESTAMP')
    && str_contains((string) $service, 'target_group.id = student_group.id')
    && str_contains((string) $service, 'SELECT DISTINCT a.*')
    && str_contains((string) $service, 'WHERE a.institution_id = ? AND a.academic_year_id = ?'),
    'Student access is published, time-gated, tenant-scoped, placement-matched and deduplicated'
);
assignments_test_check(
    str_contains((string) $service, "(\$context['academic_management_ready'] ?? false)")
    && str_contains((string) $service, 'student_portal_current_placement($db, $institutionId, $studentId)'),
    'Assignment listing falls back to the authoritative active placement when academic setup is incomplete'
);
assignments_test_check(
    str_contains((string) $service, '(float) $marks > (float) $assignment[\'max_marks\']')
    && str_contains((string) $service, '(float) $marks < 0'),
    'Obtained marks are bounded by assignment maximum marks'
);
assignments_test_check(
    str_contains((string) $service, 'assignment_evaluation_history')
    && str_contains((string) $service, 'evaluated_at')
    && str_contains((string) $service, 'returned_at'),
    'Evaluation results and history are preserved'
);
assignments_test_check(
    str_contains((string) $service, 'assignment_published')
    && str_contains((string) $service, 'assignment_deadline_changed')
    && str_contains((string) $service, 'assignment_submission:')
    && str_contains((string) $service, '$submissionId')
    && str_contains((string) $service, '$event')
    && str_contains((string) $adminPage, 'assignment_notify_evaluation'),
    'Evaluation notifications use duplicate-safe keys and are dispatched by the admin handler'
);
assignments_test_check(
    str_contains((string) $studentPage, 'Overdue')
    && str_contains((string) $studentPage, 'Evaluated')
    && str_contains((string) $studentPage, 'Submission history')
    && str_contains((string) $studentPage, 'Submit assignment')
    && str_contains((string) $studentPage, 'enctype="multipart/form-data"')
    && str_contains((string) $studentPage, 'name="assignment_id"'),
    'Student dashboard includes requested status and confirmation views'
);
assignments_test_check(
    str_contains((string) $studentPage, 'assignment_request_exceeds_post_limit()')
    && str_contains((string) $studentPage, 'require_valid_csrf_token()')
    && str_contains((string) $studentPage, 'assignment_submit(')
    && str_contains((string) $studentPage, 'assignment_notify_students('),
    'Student POST handler enforces request size and CSRF before saving'
);
assignments_test_check(
    substr_count((string) $studentPage, 'id="assignment-submission-form"') === 1
    && substr_count((string) $studentPage, 'id="submission-files"') <= 1
    && !str_contains((string) $studentPage, 'data-confirm-submission'),
    'Assignment detail page renders only one submission form with a single-step submit'
);
assignments_test_check(
    str_contains((string) $studentPage, 'id="my-submission-title"')
    && str_contains((string) $studentPage, 'Latest attempt')
    && str_contains((string) $studentPage, '$latestSubmission[\'files\']')
    && str_contains((string) $studentPage, 'file_size_bytes')
    && str_contains((string) $studentPage, 'assignment-submission-file?id='),
    'Student sees saved attempt metadata and downloads only through the protected endpoint'
);
assignments_test_check(
    str_contains((string) $service, 'UPLOAD_ERR_INI_SIZE')
    && str_contains((string) $service, 'assignment_ini_size_bytes')
    && str_contains((string) $service, 'The file is too large.')
    && str_contains((string) $service, 'Only PDF, DOC, DOCX, JPG, JPEG and PNG files are permitted.'),
    'Upload handling reports size and type failures explicitly'
);
assignments_test_check(
    str_contains((string) $service, 'assignment_student_detail')
    && str_contains((string) $service, 'assignment_submission_files')
    && !str_contains((string) $service, 'An evaluated submission cannot be resubmitted.'),
    'Saved attempts remain retrievable and the configured resubmission policy controls retries'
);
assignments_test_check(
    str_contains((string) $studentFile, 'sub.student_id = ?')
    && str_contains((string) $studentFile, 'assignment_resolve_file'),
    'Submission downloads enforce student ownership and private file resolution'
);
assignments_test_check(
    str_contains((string) $adminPage, 'Reference attachments')
    && str_contains((string) $adminPage, 'Return for correction')
    && str_contains((string) $adminPage, 'Review')
    && str_contains((string) $adminPage, 'Archive'),
    'Admin interface includes reference, review, return and archive operations'
);
assignments_test_check(
    str_contains((string) $adminPage, 'name="action" value="evaluate"')
    && str_contains((string) $adminPage, 'name="evaluation_action"')
    && str_contains((string) $adminPage, '$evaluationValues[\'action\']'),
    'Evaluation form keeps its request action separate from its outcome'
);
assignments_test_check(
    str_contains((string) $service, "SET submission_status = ?, obtained_marks = ?, feedback = ?")
    && str_contains((string) $service, "returned_at = CASE WHEN ? = 'returned' THEN CURRENT_TIMESTAMP ELSE NULL END")
    && str_contains((string) $service, 'INSERT INTO assignment_evaluation_history')
    && str_contains((string) $service, "if (!in_array(\$action, ['evaluated','returned'], true))"),
    'Returning a submission persists returned status, feedback and a matching history event'
);
assignments_test_check(
    str_contains((string) $service, '$latestAssignmentId = (int) $assignmentId;')
    && str_contains((string) $service, '$latestStudentId = (int) $submission[\'student_id\'];')
    && str_contains((string) $service, '$latestAssignmentId,')
    && str_contains((string) $service, '$latestStudentId'),
    'Latest-attempt lookup binds variables by reference instead of cast expressions'
);
assignments_test_check(
    str_contains((string) $adminPage, 'assignment_evaluation_notification_failed')
    && str_contains((string) $adminPage, 'but the student notification could not be sent.')
    && str_contains((string) $adminPage, "'?review='")
    && str_contains((string) $adminPage, 'safe_redirect($reviewRedirect, 303)'),
    'Post-save notification failures are reported accurately and the teacher stays on the review'
);
assignments_test_check(
    str_contains((string) $adminPage, "'error_message' => \$exception->getMessage()")
    && str_contains((string) $adminPage, "'source' => \$exception->getFile()")
    && str_contains((string) $adminPage, "'line' => \$exception->getLine()")
    && str_contains((string) $commonFunctions, "'error_message'")
    && str_contains((string) $commonFunctions, '[redacted]')
    && str_contains((string) $adminPage, 'The assignment action could not be completed.'),
    'Unexpected evaluation errors are diagnosable in logs while user-facing errors stay generic'
);
assignments_test_check(
    str_contains((string) $service, '$marks = null;')
    && str_contains((string) $service, "if (\$action === 'evaluated')")
    && str_contains((string) $service, '$attemptNumber = $latestAttempt + 1;')
    && str_contains((string) $service, 'Only the latest submitted attempt can be evaluated.')
    && str_contains((string) $adminPage, '$attemptStatus === \'submitted\''),
    'Return does not score the attempt, and the next submitted attempt is independently reviewable'
);
assignments_test_check(
    str_contains((string) $service, 'AS is_latest_attempt')
    && str_contains((string) $service, 'MAX(latest.attempt_number)')
    && str_contains((string) $service, "if (\$policy === 'disabled')")
    && str_contains((string) $service, "if (\$policy === 'before_deadline'"),
    'Teacher review identifies the newest attempt and student resubmission obeys assignment policy'
);
assignments_test_check(
    str_contains((string) $service, 'assignment_author_can_create')
    && str_contains((string) $service, 'assignment_author_can_edit')
    && str_contains((string) $service, 'assignment_author_can_evaluate')
    && str_contains((string) $service, 'Only the latest submitted attempt can be evaluated.')
    && str_contains((string) $service, 'This assignment status transition is not allowed.'),
    'Creation, editing and evaluation enforce separate permissions and valid transitions'
);
assignments_test_check(
    str_contains((string) $service, 'offline submissions only')
    && str_contains((string) $service, 'assignment_submission_files')
    && str_contains((string) $studentPage, '$canSubmit')
    && str_contains((string) $studentPage, 'Resubmission is disabled for this assignment.'),
    'Submission mode and resubmission policy are enforced in service and student UI'
);
assignments_test_check(
    str_contains((string) $adminPage, 'name="submission_status"')
    && str_contains((string) $adminPage, 'name="target_group_id"')
    && str_contains((string) $adminPage, 'Student response')
    && str_contains((string) $adminPage, 'Evaluation history'),
    'Teacher review supports status and target-group filters plus response and history display'
);
assignments_test_check(
    str_contains((string) $adminPage, '$submissionGroups[$studentId]')
    && str_contains((string) $adminPage, 'assignment-student-card')
    && str_contains((string) $adminPage, 'Latest attempt')
    && str_contains((string) $adminPage, 'Previous attempts')
    && str_contains((string) $adminPage, '$currentAttempt[\'id\']')
    && str_contains((string) $assignmentCss, '.assignment-student-card')
    && str_contains((string) $assignmentCss, '@media (max-width: 575.98px)'),
    'Teacher review groups attempts by student with a prominent latest attempt and responsive history'
);
assignments_test_check(
    str_contains((string) $service, "'returned_count' =>")
    && str_contains((string) $adminPage, "'Returned','returned_count'"),
    'Assignment analytics and teacher dashboard include returned attempts'
);
assignments_test_check(
    str_contains((string) $service, 'assignment_evaluation_events')
    && str_contains((string) $studentPage, '$history[\'evaluation_history\']')
    && str_contains((string) $studentPage, "'returned'=>'"),
    'Students can review evaluation history and returned submissions'
);
assignments_test_check(
    str_contains((string) $service, "target_group.group_type = \\'class\\'")
    && str_contains((string) $service, "student_group.group_type = \\'section\\'")
    && str_contains((string) $service, "target_group.group_type = \\'course\\'")
    && str_contains((string) $service, 'p.effective_at <= CURRENT_TIMESTAMP'),
    'Notification and analytics targeting follows active placement inheritance'
);
assignments_test_check(
    str_contains((string) file_get_contents($root . '/admin/assignment-file.php'), 'assignment_author_can_view'),
    'Authorized view-only staff can download submission files'
);
assignments_test_check(
    str_contains((string) $sidebar, "/admin/assignments")
    && str_contains((string) $sidebar, "/student/assignments"),
    'Assignment navigation is registered for admin and student portals'
);
assignments_test_check(
    str_contains((string) file_get_contents($root . '/includes/auth.php'), "/student/assignments.php")
    && str_contains((string) file_get_contents($root . '/includes/auth.php'), "'study-material-analytics', 'assignments', 'assignment-file'")
    && str_contains((string) file_get_contents($root . '/includes/auth.php'), "['assignments.' . \$operation, 'assignments.manage']"),
    'Central route authorization normalizes root assignment files and recognizes student routes'
);
assignments_test_check(
    str_contains((string) file_get_contents($root . '/includes/auth.php'), "user_has_permission('assignments.view')")
    && str_contains((string) file_get_contents($root . '/includes/auth.php'), "user_has_permission('assignments.manage')")
    && str_contains((string) file_get_contents($root . '/services/assignment-workflow-service.php'), "assignment_author_can_view"),
    'Assignment route and page accept assignment view/manage permissions without weakening RBAC'
);

$php = 'C:\\laragon\\bin\\php\\php-8.3.36-Win32-vs16-x64\\php.exe';
$files = [
    '/services/assignment-workflow-service.php',
    '/admin/assignments.php',
    '/admin/assignment-file.php',
    '/student/assignments.php',
    '/student/assignment-reference.php',
    '/student/assignment-submission-file.php',
];
foreach ($files as $file) {
    exec(escapeshellarg($php) . ' -l ' . escapeshellarg($root . $file) . ' 2>&1', $output, $exitCode);
    assignments_test_check($exitCode === 0, 'PHP syntax: ' . $file);
    $output = [];
}

if ($failures !== []) {
    fwrite(STDERR, "Assignments static test failures:\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}
echo "Assignments static test passed ({$checks} checks).\n";
