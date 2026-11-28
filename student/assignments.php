<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/page-placeholder.php';
require_once __DIR__ . '/../services/assignment-workflow-service.php';

require_http_methods(['GET','POST','HEAD']);
require_placeholder_route_access();
$db = db_connect();
$context = student_portal_current_context($db);
if (!is_array($context) || (int) $context['institution_id'] < 1) {
    http_response_code(403);
    exit('Student access is unavailable.');
}
$institutionId = (int) $context['institution_id'];
$studentId = (int) $context['student_id'];
if (!assignment_schema_ready($db)) {
    http_response_code(503);
    exit('Assignments are not available until the migration is applied.');
}

$errors = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (assignment_request_exceeds_post_limit()) {
        $errors[] = 'The upload exceeds the server request limit. Choose a smaller file and try again.';
    } else {
        require_valid_csrf_token();
        try {
            $assignmentId = filter_var($_POST['assignment_id'] ?? null, FILTER_VALIDATE_INT);
            if ($assignmentId === false) {
                throw new InvalidArgumentException('Choose a valid assignment.');
            }
            $uploads = [];
            if (isset($_FILES['submission_files']['name'])) {
                foreach (array_keys($_FILES['submission_files']['name']) as $index) {
                    $uploads[] = [
                        'name' => $_FILES['submission_files']['name'][$index],
                        'type' => $_FILES['submission_files']['type'][$index],
                        'tmp_name' => $_FILES['submission_files']['tmp_name'][$index],
                        'error' => $_FILES['submission_files']['error'][$index],
                        'size' => $_FILES['submission_files']['size'][$index],
                    ];
                }
            }
            $submissionId = assignment_submit(
                $db, $institutionId, $studentId, (int) $assignmentId, $_POST, $uploads
            );
            try {
                assignment_notify_students(
                    $db,
                    $institutionId,
                    (int) $assignmentId,
                    'assignment_submitted',
                    $submissionId,
                    $studentId
                );
            } catch (Throwable $notificationError) {
                log_error('assignment_submission_notification_failed', [
                    'error_type' => get_class($notificationError),
                    'error_code' => $notificationError->getCode(),
                    'submission_id' => $submissionId,
                ]);
                set_flash(
                    'warning',
                    'Your submission was saved (confirmation #' . $submissionId
                    . '), but its notification could not be sent.'
                );
                safe_redirect('/student/assignments?id=' . (int) $assignmentId, 303);
            }
            set_flash('success', 'Submission received. Confirmation: #' . $submissionId);
            safe_redirect('/student/assignments?id=' . (int) $assignmentId, 303);
        } catch (mysqli_sql_exception $exception) {
            log_error('assignment_student_database_error', [
                'error_code' => $exception->getCode(),
            ]);
            $errors[] = 'The submission could not be saved to the database. Please try again or contact support.';
        } catch (InvalidArgumentException | DomainException | OutOfBoundsException | RuntimeException $exception) {
            $errors[] = $exception->getMessage();
        } catch (Throwable $exception) {
            log_error('assignment_student_submit_failed', [
                'error_type' => get_class($exception),
                'error_code' => $exception->getCode(),
            ]);
            $errors[] = 'The submission could not be completed. Please try again or contact support.';
        }
    }
}

$filters = [
    'search' => is_string($_GET['search'] ?? null) ? mb_substr(trim($_GET['search']), 0, 150) : '',
    'subject_id' => filter_var($_GET['subject_id'] ?? null, FILTER_VALIDATE_INT),
    'status' => (string) ($_GET['status'] ?? 'all'),
];
if ($filters['subject_id'] === false) {
    $filters['subject_id'] = null;
}
$assignments = assignment_student_list($db, $institutionId, $studentId, $filters);
$allAssignments = assignment_student_list($db, $institutionId, $studentId);
$counts = [
    'total' => count($allAssignments),
    'pending' => 0,
    'submitted' => 0,
    'returned' => 0,
    'evaluated' => 0,
    'overdue' => 0,
];
foreach ($allAssignments as $assignment) {
    if ($assignment['submission_id'] === null) {
        $counts['pending']++;
        if (strtotime((string) $assignment['deadline_at']) < time()) {
            $counts['overdue']++;
        }
    } elseif ($assignment['submission_status'] === 'evaluated') {
        $counts['evaluated']++;
    } elseif ($assignment['submission_status'] === 'submitted') {
        $counts['submitted']++;
    } elseif ($assignment['submission_status'] === 'returned') {
        $counts['returned']++;
    }
}
$subjects = student_portal_get_subjects($db, $context);
$detailId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
$detail = $detailId !== false && $detailId > 0
    ? assignment_student_detail($db, $institutionId, $studentId, (int) $detailId)
    : null;
$canSubmit = false;
$submissionBlockReason = '';
if ($detail !== null) {
    if ($detail['submission_id'] === null) {
        $canSubmit = true;
    } elseif ($detail['resubmission_policy'] === 'disabled') {
        $submissionBlockReason = 'Resubmission is disabled for this assignment.';
    } elseif ($detail['resubmission_policy'] === 'before_deadline'
        && strtotime((string) $detail['deadline_at']) < time()) {
        $submissionBlockReason = 'The resubmission deadline has passed.';
    } else {
        $canSubmit = true;
    }
}

render_app_page_start(
    'Assignments & Homework',
    'Complete assignments, submit work and review teacher feedback.',
    'student',
    ['admin-dashboard.css', 'student-portal.css', 'student-assignment-detail.css']
);
?>
<?php echo render_flash_messages(); ?>
<?php foreach ($errors as $error): ?><div class="alert alert-danger" role="alert"><?php echo e($error); ?></div><?php endforeach; ?>
<?php if ($detail !== null): ?>
    <?php
    $latestSubmission = $detail['history'] === []
        ? null
        : $detail['history'][count($detail['history']) - 1];
    $detailIsLate = (int) ($detail['is_late'] ?? 0) === 1;
    $detailStatus = (string) ($detail['submission_status'] ?? '');
    $detailStatusLabel = $detailStatus !== ''
        ? ucfirst($detailStatus)
        : (strtotime((string) $detail['deadline_at']) < time() ? 'Overdue' : 'Pending');
    $detailStatusClass = $detailStatus !== ''
        ? $detailStatus
        : ($detailStatusLabel === 'Overdue' ? 'overdue' : 'pending');
    ?>
    <section class="student-assignment-detail" aria-labelledby="student-assignment-title">
        <header class="student-assignment-detail__hero">
            <div class="student-assignment-detail__heading">
                <a class="student-assignment-detail__back" href="<?php echo e(route_url('/student/assignments')); ?>">
                    <i class="bi bi-arrow-left" aria-hidden="true"></i>
                    <span>All assignments</span>
                </a>
                <div class="student-assignment-detail__eyebrow">
                    <?php echo e($detail['subject_name']); ?>
                    <span aria-hidden="true">·</span>
                    <?php echo e(ucfirst((string) $detail['assignment_type'])); ?>
                </div>
                <h2 id="student-assignment-title"><?php echo e($detail['title']); ?></h2>
                <div class="student-assignment-detail__status-row">
                    <span class="student-assignment-detail__status is-<?php echo e($detailStatusClass); ?>">
                        <span aria-hidden="true"></span><?php echo e($detailStatusLabel); ?>
                    </span>
                    <?php if ($detailIsLate): ?><span class="student-assignment-detail__late"><i class="bi bi-clock-history" aria-hidden="true"></i> Submitted late</span><?php endif; ?>
                </div>
            </div>
            <div class="student-assignment-detail__hero-icon" aria-hidden="true"><i class="bi bi-journal-check"></i></div>
        </header>

        <div class="student-assignment-detail__layout">
            <div class="student-assignment-detail__main">
                <section class="student-assignment-detail__panel" aria-labelledby="assignment-instructions-title">
                    <div class="student-assignment-detail__panel-heading">
                        <span class="student-assignment-detail__panel-icon"><i class="bi bi-card-text" aria-hidden="true"></i></span>
                        <div>
                            <h3 id="assignment-instructions-title">Instructions</h3>
                            <p>Read the requirements carefully before submitting your work.</p>
                        </div>
                    </div>
                    <?php if ($detail['instructions'] !== null && $detail['instructions'] !== ''): ?>
                        <div class="student-assignment-detail__instructions"><?php echo nl2br(e($detail['instructions'])); ?></div>
                    <?php else: ?>
                        <p class="student-assignment-detail__muted mb-0">No additional instructions provided.</p>
                    <?php endif; ?>
                </section>

                <?php if ($detail['attachments'] !== []): ?>
                <section class="student-assignment-detail__panel" aria-labelledby="assignment-materials-title">
                    <div class="student-assignment-detail__panel-heading">
                        <span class="student-assignment-detail__panel-icon"><i class="bi bi-paperclip" aria-hidden="true"></i></span>
                        <div>
                            <h3 id="assignment-materials-title">Reference materials</h3>
                            <p>Files attached by your teacher.</p>
                        </div>
                    </div>
                    <ul class="student-assignment-detail__materials">
                        <?php foreach ($detail['attachments'] as $attachment): ?>
                        <li>
                            <i class="bi bi-file-earmark-arrow-down" aria-hidden="true"></i>
                            <a href="<?php echo e(route_url('/student/assignment-reference?id=' . (int) $attachment['id'])); ?>"><?php echo e($attachment['original_filename']); ?></a>
                            <i class="bi bi-box-arrow-up-right" aria-hidden="true"></i>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                </section>
                <?php endif; ?>

                <?php if ($canSubmit): ?>
                <section class="student-assignment-detail__panel student-assignment-detail__submit" aria-labelledby="assignment-submission-form-title">
                    <div class="student-assignment-detail__panel-heading">
                        <div>
                            <h3 id="assignment-submission-form-title"><?php echo $detail['submission_id'] === null ? 'Submit your work' : 'Resubmit your work'; ?></h3>
                            <p><?php echo $detail['submission_mode'] === 'offline' ? 'Record your offline hand-in and add an optional note.' : 'Accepted files: PDF, DOC, DOCX, JPG or PNG.'; ?></p>
                        </div>
                    </div>
                    <form id="assignment-submission-form" method="post" action="<?php echo e(route_url('/student/assignments') . '?id=' . (int) $detail['id']); ?>" enctype="multipart/form-data">
                        <?php echo csrf_field(); ?>
                        <input type="hidden" name="assignment_id" value="<?php echo (int) $detail['id']; ?>">
                        <?php if (in_array($detail['submission_mode'], ['online','both'], true)): ?>
                        <label class="student-assignment-detail__field" for="submission-files">
                            <span>Submission files</span>
                            <input class="form-control" id="submission-files" type="file" name="submission_files[]" multiple accept=".pdf,.doc,.docx,.jpg,.jpeg,.png" <?php echo $detail['submission_mode'] === 'online' ? 'required' : ''; ?>>
                        </label>
                        <?php endif; ?>
                        <label class="student-assignment-detail__field" for="submission-comments">
                            <span>Submission description <small>Optional</small></span>
                            <textarea class="form-control" id="submission-comments" name="comments" maxlength="5000" rows="4" placeholder="Add a note or text response for your teacher…"></textarea>
                        </label>
                        <p class="student-assignment-detail__submit-note"><i class="bi bi-info-circle" aria-hidden="true"></i> Review the assignment and confirm before submitting.</p>
                        <button class="btn btn-cobalt" type="submit"><?php echo $detail['submission_id'] === null ? 'Submit assignment' : 'Submit new attempt'; ?></button>
                    </form>
                </section>
                <script>
                    document.getElementById('assignment-submission-form')?.addEventListener('submit', function (event) {
                        if (!confirm('Submit this assignment now? Make sure all work is complete.')) {
                            event.preventDefault();
                        }
                    });
                </script>
                <?php elseif ($submissionBlockReason !== ''): ?>
                <section class="student-assignment-detail__panel">
                    <p class="student-assignment-detail__muted mb-0"><?php echo e($submissionBlockReason); ?></p>
                </section>
                <?php endif; ?>

                <?php if ($latestSubmission !== null): ?>
                <section class="student-assignment-detail__panel" aria-labelledby="my-submission-title">
                    <div class="student-assignment-detail__panel-heading">
                        <div>
                            <h3 id="my-submission-title">My Submission</h3>
                            <p>Your latest saved attempt and its review status.</p>
                        </div>
                    </div>
                    <div class="student-assignment-detail__history-title mb-2">
                        <strong>Attempt <?php echo (int) $latestSubmission['attempt_number']; ?></strong>
                        <span class="badge text-bg-primary">Latest attempt</span>
                        <span class="student-assignment-detail__history-status is-<?php echo e((string) $latestSubmission['submission_status']); ?>"><?php echo e($latestSubmission['submission_status'] === 'returned' ? 'Returned for correction' : ucfirst((string) $latestSubmission['submission_status'])); ?></span>
                        <?php if ((int) $latestSubmission['is_late'] === 1): ?><span class="student-assignment-detail__history-late">Late</span><?php endif; ?>
                    </div>
                    <p class="text-muted small mb-2">Submitted <?php echo e(date('j M Y, g:i a', strtotime((string) $latestSubmission['submitted_at']))); ?></p>
                    <?php if (trim((string) ($latestSubmission['comments'] ?? '')) !== ''): ?>
                    <div class="mb-3"><strong>Submission description</strong><div><?php echo nl2br(e((string) $latestSubmission['comments'])); ?></div></div>
                    <?php endif; ?>
                    <div class="mb-3">
                        <strong>Submitted files</strong>
                        <?php if ($latestSubmission['files'] === []): ?>
                            <p class="text-muted mb-0">No files were attached to this attempt.</p>
                        <?php else: ?>
                            <div class="list-group list-group-flush">
                                <?php foreach ($latestSubmission['files'] as $file): ?>
                                <div class="list-group-item px-0">
                                    <a href="<?php echo e(route_url('/student/assignment-submission-file?id=' . (int) $file['id'])); ?>"><?php echo e($file['original_filename']); ?></a>
                                    <small class="d-block text-muted"><?php echo e(strtoupper((string) $file['file_extension'])); ?> · <?php echo e((string) $file['mime_type']); ?> · <?php echo e(number_format((int) $file['file_size_bytes'])); ?> bytes</small>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                    <?php if (in_array($latestSubmission['submission_status'], ['evaluated', 'returned'], true)): ?>
                    <div class="student-assignment-detail__feedback is-<?php echo e((string) $latestSubmission['submission_status']); ?>">
                        <strong><?php echo $latestSubmission['submission_status'] === 'evaluated' ? 'Teacher feedback' : 'Return for correction'; ?></strong>
                        <?php if ($latestSubmission['submission_status'] === 'evaluated' && $latestSubmission['obtained_marks'] !== null): ?>
                        <div class="student-assignment-detail__score">
                            <strong><?php echo e((string) $latestSubmission['obtained_marks']); ?></strong>
                            <span>/ <?php echo e(number_format((float) $detail['max_marks'], 2)); ?> marks</span>
                        </div>
                        <?php endif; ?>
                        <p class="student-assignment-detail__feedback-text"><?php echo e($latestSubmission['feedback'] ?: 'No written feedback provided.'); ?></p>
                        <?php if ($latestSubmission['evaluated_at'] !== null): ?><small><?php echo $latestSubmission['submission_status'] === 'evaluated' ? 'Evaluated' : 'Returned'; ?> <?php echo e(date('j M Y, g:i a', strtotime((string) $latestSubmission['evaluated_at']))); ?></small><?php endif; ?>
                    </div>
                    <?php else: ?>
                    <p class="text-muted mb-0">Awaiting teacher review.</p>
                    <?php endif; ?>
                </section>
                <?php endif; ?>

                <?php if ($detail['history'] !== []): ?>
                <section class="student-assignment-detail__panel" aria-labelledby="assignment-history-title">
                    <div class="student-assignment-detail__panel-heading">
                        <span class="student-assignment-detail__panel-icon"><i class="bi bi-clock-history" aria-hidden="true"></i></span>
                        <div>
                            <h3 id="assignment-history-title">Submission history</h3>
                            <p>Your previous attempts and uploaded files.</p>
                        </div>
                    </div>
                    <ol class="student-assignment-detail__history">
                        <?php foreach ($detail['history'] as $history): ?>
                        <li>
                            <span class="student-assignment-detail__history-marker" aria-hidden="true"></span>
                            <div class="student-assignment-detail__history-content">
                                <div class="student-assignment-detail__history-title">
                                    <strong>Attempt <?php echo (int) $history['attempt_number']; ?></strong>
                                    <?php if ((int) $history['id'] === (int) $latestSubmission['id']): ?><span class="badge text-bg-primary">Latest</span><?php endif; ?>
                                    <span class="student-assignment-detail__history-status is-<?php echo e((string) $history['submission_status']); ?>"><?php echo e($history['submission_status'] === 'returned' ? 'Returned for correction' : ucfirst((string) $history['submission_status'])); ?></span>
                                    <?php if ((int) $history['is_late'] === 1): ?><span class="student-assignment-detail__history-late">Late</span><?php endif; ?>
                                </div>
                                <time><?php echo e(date('j M Y, g:i a', strtotime((string) $history['submitted_at']))); ?></time>
                                <?php if (!empty($history['comments'])): ?><p><?php echo e($history['comments']); ?></p><?php endif; ?>
                                <?php if ($history['files'] !== []): ?>
                                <ul class="student-assignment-detail__history-files">
                                    <?php foreach ($history['files'] as $historyFile): ?>
                                    <li>
                                        <i class="bi bi-paperclip" aria-hidden="true"></i>
                                        <span>
                                            <a href="<?php echo e(route_url('/student/assignment-submission-file?id=' . (int) $historyFile['id'])); ?>"><?php echo e($historyFile['original_filename']); ?></a>
                                            <small class="d-block text-muted"><?php echo e(strtoupper((string) $historyFile['file_extension'])); ?> · <?php echo e((string) $historyFile['mime_type']); ?> · <?php echo e(number_format((int) $historyFile['file_size_bytes'])); ?> bytes</small>
                                        </span>
                                    </li>
                                    <?php endforeach; ?>
                                </ul>
                                <?php endif; ?>
                                <?php foreach ($history['evaluation_history'] as $evaluation): ?>
                                <div class="student-assignment-detail__history-evaluation">
                                    <strong><?php echo e(ucfirst((string) $evaluation['action'])); ?></strong>
                                    <time><?php echo e(date('j M Y, g:i a', strtotime((string) $evaluation['created_at']))); ?></time>
                                    <?php if ($evaluation['obtained_marks'] !== null): ?><span><?php echo e((string) $evaluation['obtained_marks']); ?> / <?php echo e(number_format((float) $detail['max_marks'], 2)); ?> marks</span><?php endif; ?>
                                    <?php if (trim((string) ($evaluation['feedback'] ?? '')) !== ''): ?><p><?php echo e((string) $evaluation['feedback']); ?></p><?php endif; ?>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        </li>
                        <?php endforeach; ?>
                    </ol>
                </section>
                <?php endif; ?>
            </div>

            <aside class="student-assignment-detail__sidebar" aria-label="Assignment schedule and submission">
                <section class="student-assignment-detail__panel student-assignment-detail__schedule">
                    <div class="student-assignment-detail__panel-heading">
                        <span class="student-assignment-detail__panel-icon"><i class="bi bi-calendar2-week" aria-hidden="true"></i></span>
                        <div><h3>At a glance</h3><p>Schedule and grading details.</p></div>
                    </div>
                    <dl>
                        <div><dt>Assigned</dt><dd><?php echo e(date('j M Y, g:i a', strtotime((string) $detail['assigned_at']))); ?></dd></div>
                        <div><dt>Available from</dt><dd><?php echo e(date('j M Y, g:i a', strtotime((string) $detail['starts_at']))); ?></dd></div>
                        <div><dt>Submission deadline</dt><dd><?php echo e(date('j M Y, g:i a', strtotime((string) $detail['deadline_at']))); ?></dd></div>
                        <div><dt>Maximum marks</dt><dd><?php echo e(number_format((float) $detail['max_marks'], 2)); ?></dd></div>
                        <div><dt>Submission mode</dt><dd><?php echo e(match ($detail['submission_mode']) { 'online' => 'Online', 'offline' => 'Offline', 'both' => 'Online and offline', default => ucfirst((string) $detail['submission_mode']) }); ?></dd></div>
                    </dl>
                </section>

            </aside>
        </div>
    </section>
<?php endif; ?>
<?php if ($detail === null): ?>
<section class="row g-3 mb-4" aria-label="Assignment summary">
    <?php foreach ([['Total','total','files'],['Pending','pending','hourglass-split'],['Submitted','submitted','upload'],['Returned','returned','arrow-return-left'],['Evaluated','evaluated','check2-circle'],['Overdue','overdue','exclamation-circle']] as [$label,$key,$icon]): ?>
    <article class="col-6 col-lg"><div class="dashboard-panel h-100"><i class="bi bi-<?php echo e($icon); ?> text-primary"></i><span class="d-block text-muted small mt-2"><?php echo e($label); ?></span><strong class="fs-4"><?php echo (int) $counts[$key]; ?></strong></div></article>
    <?php endforeach; ?>
</section>
<section class="dashboard-panel mb-4">
    <form method="get" class="row g-3">
        <div class="col-md-5"><input class="form-control" type="search" name="search" value="<?php echo e($filters['search']); ?>" placeholder="Search title or subject"></div>
        <div class="col-md-3"><select class="form-select" name="subject_id"><option value="">All subjects</option><?php foreach ($subjects as $subject): ?><option value="<?php echo (int) $subject['id']; ?>"<?php echo (string) ($filters['subject_id'] ?? '') === (string) $subject['id'] ? ' selected' : ''; ?>><?php echo e($subject['name']); ?></option><?php endforeach; ?></select></div>
        <div class="col-md-2"><select class="form-select" name="status"><option value="all">All</option><?php foreach (['pending'=>'Pending','submitted'=>'Submitted','returned'=>'Returned','evaluated'=>'Evaluated','overdue'=>'Overdue'] as $value => $label): ?><option value="<?php echo e($value); ?>"<?php echo $filters['status'] === $value ? ' selected' : ''; ?>><?php echo e($label); ?></option><?php endforeach; ?></select></div>
        <div class="col-md-2"><button class="btn btn-primary w-100" type="submit">Filter</button></div>
    </form>
</section>
<section class="dashboard-panel mb-4">
    <?php if ($assignments === []): ?><div class="text-center text-muted py-5"><i class="bi bi-journal-x d-block fs-2 mb-2"></i><strong>No assignments match these filters</strong><p class="mb-0">Published assignments for your placement will appear here.</p></div>
    <?php else: ?><div class="table-responsive"><table class="table align-middle"><thead><tr><th>Assignment</th><th>Type</th><th>Assigned</th><th>Deadline</th><th>Marks</th><th>Status</th><th></th></tr></thead><tbody><?php foreach ($assignments as $assignment): ?><?php $late = $assignment['submission_id'] === null && strtotime((string) $assignment['deadline_at']) < time(); ?><?php $status = $assignment['submission_status'] ?: ($late ? 'overdue' : 'pending'); ?><tr><td><strong><?php echo e($assignment['title']); ?></strong><small class="d-block text-muted"><?php echo e($assignment['subject_name']); ?></small></td><td><?php echo e(ucfirst((string) $assignment['assignment_type'])); ?></td><td><?php echo e(date('j M Y', strtotime((string) $assignment['assigned_at']))); ?></td><td><?php echo e(date('j M Y, g:i a', strtotime((string) $assignment['deadline_at']))); ?></td><td><?php echo e(number_format((float) $assignment['max_marks'], 2)); ?></td><td><span class="badge text-bg-<?php echo $status === 'evaluated' ? 'success' : ($status === 'submitted' ? 'primary' : ($status === 'overdue' ? 'danger' : 'warning')); ?>"><?php echo e(ucfirst((string) $status)); ?></span></td><td><a class="btn btn-sm btn-outline-primary" href="<?php echo e(route_url('/student/assignments') . '?id=' . (int) $assignment['id']); ?>">Open</a></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
</section>
<?php endif; ?>
<?php render_app_page_end('student'); ?>
