<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/page-placeholder.php';
require_once __DIR__ . '/../services/assignment-workflow-service.php';

require_http_methods(['GET','POST','HEAD']);
require_placeholder_route_access();
$db = db_connect();
$institutionId = authenticated_institution_id(['super_admin','admin','staff']);
if ($institutionId === null) {
    http_response_code(403);
    exit('Institution access is unavailable.');
}
if (!assignment_schema_ready($db)) {
    http_response_code(503);
    exit('Assignments are not available until the migration is applied.');
}
if (!assignment_author_can_view($db, $institutionId)) {
    http_response_code(403);
    exit('Forbidden.');
}
$canCreateAssignments = assignment_author_can_create($db, $institutionId);
$canEditAssignments = assignment_author_can_edit($db, $institutionId);
$canEvaluateAssignments = assignment_author_can_evaluate($db, $institutionId);

if (($_GET['export'] ?? '') === 'csv') {
    $exportId = filter_var($_GET['assignment_id'] ?? null, FILTER_VALIDATE_INT);
    if ($exportId === false) {
        http_response_code(400);
        exit('Choose a valid assignment.');
    }
    $assignment = assignment_get($db, $institutionId, (int) $exportId);
    if (!is_array($assignment)) {
        http_response_code(404);
        exit('Assignment not found.');
    }
    $analytics = assignment_analytics($db, $institutionId, (int) $exportId);
    $rows = assignment_submissions($db, $institutionId, (int) $exportId);
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="assignment-' . (int) $exportId . '-report.csv"');
    $output = fopen('php://output', 'wb');
    fputcsv($output, ['Assignment', 'Assigned', 'Submitted', 'Pending', 'Late', 'Evaluated', 'Average marks']);
    fputcsv($output, [
        $assignment['title'], $analytics['total_assigned'], $analytics['submitted_count'],
        $analytics['pending_count'], $analytics['late_count'], $analytics['evaluated_count'],
        $analytics['average_marks'] !== null ? number_format($analytics['average_marks'], 2) : '',
    ]);
    fputcsv($output, []);
    fputcsv($output, ['Student name', 'Student ID', 'Attempt', 'Submitted at', 'Late', 'Status', 'Obtained marks', 'Feedback']);
    foreach ($rows as $row) {
        fputcsv($output, [
            $row['full_name'], $row['student_code'], $row['attempt_number'], $row['submitted_at'],
            (int) $row['is_late'] === 1 ? 'Yes' : 'No', $row['submission_status'],
            $row['obtained_marks'], $row['feedback'],
        ]);
    }
    fclose($output);
    exit;
}

$errors = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf_token();
    try {
        $action = (string) ($_POST['action'] ?? '');
        if ($action === 'create') {
            $targets = array_values(array_filter(array_map(
                static fn($value): int => filter_var($value, FILTER_VALIDATE_INT) ?: 0,
                is_array($_POST['targets'] ?? null) ? $_POST['targets'] : []
            ), static fn(int $value): bool => $value > 0));
            $attachmentUploads = isset($_FILES['attachments']['name'])
                ? array_map(
                    static fn(int $index): array => [
                        'name' => $_FILES['attachments']['name'][$index],
                        'type' => $_FILES['attachments']['type'][$index],
                        'tmp_name' => $_FILES['attachments']['tmp_name'][$index],
                        'error' => $_FILES['attachments']['error'][$index],
                        'size' => $_FILES['attachments']['size'][$index],
                    ],
                    array_keys($_FILES['attachments']['name'])
                )
                : [];
            assignment_create($db, $institutionId, $_POST, $attachmentUploads, $targets);
            set_flash('success', 'Assignment saved.');
            safe_redirect('/admin/assignments', 303);
        } elseif ($action === 'edit') {
            $assignmentId = filter_var($_POST['assignment_id'] ?? null, FILTER_VALIDATE_INT);
            if ($assignmentId === false) {
                throw new InvalidArgumentException('Choose a valid assignment.');
            }
            $targets = array_values(array_filter(array_map(
                static fn($value): int => filter_var($value, FILTER_VALIDATE_INT) ?: 0,
                is_array($_POST['targets'] ?? null) ? $_POST['targets'] : []
            ), static fn(int $value): bool => $value > 0));
            assignment_edit($db, $institutionId, (int) $assignmentId, $_POST, $targets);
            set_flash('success', 'Assignment updated.');
            safe_redirect('/admin/assignments', 303);
        } elseif (in_array($action, ['publish','draft','close','archive'], true)) {
            $assignmentId = filter_var($_POST['assignment_id'] ?? null, FILTER_VALIDATE_INT);
            if ($assignmentId === false) {
                throw new InvalidArgumentException('Choose a valid assignment.');
            }
            $status = match ($action) {
                'publish' => 'published',
                'draft' => 'draft',
                'close' => 'closed',
                'archive' => 'archived',
            };
            assignment_set_status($db, $institutionId, (int) $assignmentId, $status);
            set_flash('success', 'Assignment status updated.');
            safe_redirect('/admin/assignments', 303);
        } elseif ($action === 'evaluate') {
            $submissionId = filter_var($_POST['submission_id'] ?? null, FILTER_VALIDATE_INT);
            if ($submissionId === false) {
                throw new InvalidArgumentException('Choose a valid submission.');
            }
            $evaluationValues = $_POST;
            $evaluationValues['action'] = (string) ($_POST['evaluation_action'] ?? '');
            assignment_evaluate($db, $institutionId, (int) $submissionId, $evaluationValues);
            $evaluationAction = (string) $evaluationValues['action'];
            $notificationFailed = false;
            try {
                assignment_notify_evaluation(
                    $db,
                    $institutionId,
                    (int) $submissionId,
                    $evaluationAction
                );
            } catch (Throwable $exception) {
                log_error('assignment_evaluation_notification_failed', [
                    'error_type' => get_class($exception),
                    'error_code' => $exception->getCode(),
                ]);
                $notificationFailed = true;
            }
            if ($notificationFailed) {
                set_flash(
                    'warning',
                    $evaluationAction === 'returned'
                        ? 'Submission returned for correction, but the student notification could not be sent.'
                        : 'Evaluation saved, but the student notification could not be sent.'
                );
            } else {
                set_flash(
                    'success',
                    $evaluationAction === 'returned'
                        ? 'Submission returned for correction.'
                        : 'Submission evaluation saved.'
                );
            }
            $reviewRedirect = '/admin/assignments';
            $reviewRedirectId = filter_var($_GET['review'] ?? null, FILTER_VALIDATE_INT);
            if ($reviewRedirectId !== false && $reviewRedirectId > 0) {
                $reviewRedirect .= '?review=' . (int) $reviewRedirectId;
            }
            safe_redirect($reviewRedirect, 303);
        } else {
            throw new InvalidArgumentException('Select a supported assignment action.');
        }
    } catch (InvalidArgumentException | DomainException | OutOfBoundsException | RuntimeException $exception) {
        $errors[] = $exception->getMessage();
    } catch (Throwable $exception) {
        log_error('assignment_admin_action_failed', [
            'error_type' => get_class($exception),
            'error_message' => $exception->getMessage(),
            'operation' => is_string($action ?? null) ? $action : 'unknown',
            'source' => $exception->getFile(),
            'line' => $exception->getLine(),
            'error_code' => $exception->getCode(),
        ]);
        $errors[] = 'The assignment action could not be completed.';
    }
}

$groups = [];
$statement = $db->prepare(
    "SELECT g.id, g.academic_year_id, g.group_type, g.class_id, g.section_id,
            g.course_id, g.academic_term_id, g.batch_id, ay.name AS academic_year_name,
            c.name AS class_name, sec.name AS section_name, co.name AS course_name,
            term.name AS term_name, b.name AS batch_name
     FROM academic_groups g
     JOIN academic_years ay
       ON ay.institution_id = g.institution_id AND ay.id = g.academic_year_id
     LEFT JOIN classes c ON c.institution_id = g.institution_id AND c.id = g.class_id
     LEFT JOIN sections sec ON sec.institution_id = g.institution_id
       AND sec.academic_year_id = g.academic_year_id AND sec.class_id = g.class_id AND sec.id = g.section_id
     LEFT JOIN courses co ON co.institution_id = g.institution_id AND co.id = g.course_id
     LEFT JOIN batches b ON b.institution_id = g.institution_id AND b.id = g.batch_id
     LEFT JOIN academic_terms term ON term.institution_id = g.institution_id
       AND term.academic_year_id = g.academic_year_id
       AND term.course_id = g.course_id AND term.id = g.academic_term_id
     WHERE g.institution_id = ?
     ORDER BY ay.start_date DESC, g.group_type, g.id"
);
$statement->bind_param('i', $institutionId);
$statement->execute();
$groups = $statement->get_result()->fetch_all(MYSQLI_ASSOC);
$statement->close();

$subjects = [];
$statement = $db->prepare(
    'SELECT id, name FROM subjects
     WHERE institution_id = ? AND status = \'active\' ORDER BY name'
);
$statement->bind_param('i', $institutionId);
$statement->execute();
$subjects = $statement->get_result()->fetch_all(MYSQLI_ASSOC);
$statement->close();
$years = [];
foreach ($groups as $group) {
    $years[(int) $group['academic_year_id']] = (string) $group['academic_year_name'];
}
$filters = [
    'search' => is_string($_GET['search'] ?? null) ? mb_substr(trim($_GET['search']), 0, 150) : '',
    'status' => (string) ($_GET['status'] ?? ''),
];
$assignments = assignment_admin_list($db, $institutionId, $filters);
$editId = filter_var($_GET['edit'] ?? null, FILTER_VALIDATE_INT);
$editAssignment = $editId !== false && $editId > 0
    ? assignment_get($db, $institutionId, (int) $editId)
    : null;
$reviewId = filter_var($_GET['review'] ?? null, FILTER_VALIDATE_INT);
$reviewAssignment = $reviewId !== false && $reviewId > 0
    ? assignment_get($db, $institutionId, (int) $reviewId)
    : null;
$reviewFilters = [
    'status' => (string) ($_GET['submission_status'] ?? ''),
    'target_group_id' => filter_var($_GET['target_group_id'] ?? null, FILTER_VALIDATE_INT),
];
if (!in_array($reviewFilters['status'], ['submitted', 'evaluated', 'returned'], true)) {
    $reviewFilters['status'] = '';
}
if ($reviewFilters['target_group_id'] === false || $reviewFilters['target_group_id'] < 1) {
    $reviewFilters['target_group_id'] = null;
}
if ($reviewAssignment !== null && $reviewFilters['target_group_id'] !== null) {
    $targetIds = array_map(
        static fn(array $target): int => (int) $target['academic_group_id'],
        $reviewAssignment['targets']
    );
    if (!in_array((int) $reviewFilters['target_group_id'], $targetIds, true)) {
        $reviewFilters['target_group_id'] = null;
    }
}
$submissions = $reviewAssignment !== null
    ? assignment_submissions($db, $institutionId, (int) $reviewAssignment['id'], $reviewFilters)
    : [];
$submissionGroups = [];
foreach ($submissions as $submission) {
    $studentId = (int) $submission['student_id'];
    if (!isset($submissionGroups[$studentId])) {
        $submissionGroups[$studentId] = [
            'full_name' => (string) $submission['full_name'],
            'student_code' => (string) $submission['student_code'],
            'attempts' => [],
        ];
    }
    $submissionGroups[$studentId]['attempts'][] = $submission;
}
foreach ($submissionGroups as &$submissionGroup) {
    usort(
        $submissionGroup['attempts'],
        static fn(array $left, array $right): int =>
            (int) $right['attempt_number'] <=> (int) $left['attempt_number']
    );
}
unset($submissionGroup);

render_app_page_start(
    'Assignments & Homework',
    'Create, publish, review and evaluate institution assignments.',
    'admin',
    ['admin-dashboard.css', 'assignment-management.css']
);
?>
<div class="assignment-page">
<?php echo render_flash_messages(); ?>
<?php foreach ($errors as $error): ?><div class="alert alert-danger" role="alert"><?php echo e($error); ?></div><?php endforeach; ?>
<?php if (($editAssignment !== null && $canEditAssignments) || ($editAssignment === null && $canCreateAssignments)): ?>
<section class="dashboard-panel assignment-panel assignment-create-panel">
    <div class="assignment-section-heading">
        <span class="assignment-section-icon" aria-hidden="true"><i class="bi bi-journal-plus"></i></span>
        <div>
            <span class="assignment-kicker">Assignment setup</span>
            <h2><?php echo $editAssignment !== null ? 'Edit assignment' : 'Create an assignment'; ?></h2>
            <p>Set the schedule, submission rules and student groups. Drafts remain private until published.</p>
        </div>
    </div>
    <?php if ($groups === [] || $subjects === []): ?>
        <div class="assignment-empty-note"><i class="bi bi-info-circle" aria-hidden="true"></i><span>Configure academic groups and active subjects before creating assignments.</span></div>
    <?php else: ?>
    <form method="post" enctype="multipart/form-data" class="row g-3 assignment-form">
        <?php echo csrf_field(); ?>
        <input type="hidden" name="action" value="<?php echo $editAssignment !== null ? 'edit' : 'create'; ?>">
        <?php if ($editAssignment !== null): ?><input type="hidden" name="assignment_id" value="<?php echo (int) $editAssignment['id']; ?>"><?php endif; ?>
        <div class="col-md-6"><label class="form-label" for="assignment-title">Assignment title</label><input class="form-control" id="assignment-title" name="title" maxlength="220" required value="<?php echo e($editAssignment['title'] ?? ''); ?>" placeholder="e.g. Chapter 4 practice problems"></div>
        <div class="col-md-3"><label class="form-label" for="assignment-year">Academic year</label><select class="form-select" id="assignment-year" name="academic_year_id" <?php echo $editAssignment !== null ? 'disabled' : 'required'; ?>><?php foreach ($years as $yearId => $yearName): ?><option value="<?php echo (int) $yearId; ?>"<?php echo (string) ($editAssignment['academic_year_id'] ?? '') === (string) $yearId ? ' selected' : ''; ?>><?php echo e($yearName); ?></option><?php endforeach; ?></select></div>
        <div class="col-md-3"><label class="form-label" for="assignment-subject">Subject</label><select class="form-select" id="assignment-subject" name="subject_id" required><option value="">Choose subject</option><?php foreach ($subjects as $subject): ?><option value="<?php echo (int) $subject['id']; ?>"<?php echo (string) ($editAssignment['subject_id'] ?? '') === (string) $subject['id'] ? ' selected' : ''; ?>><?php echo e($subject['name']); ?></option><?php endforeach; ?></select></div>
        <div class="col-12"><label class="form-label" for="assignment-instructions">Instructions <span class="assignment-optional">Optional</span></label><textarea class="form-control" id="assignment-instructions" name="instructions" maxlength="10000" rows="4" placeholder="Explain what students need to complete…"><?php echo e($editAssignment['instructions'] ?? ''); ?></textarea></div>
        <div class="col-md-3"><label class="form-label" for="assignment-type">Assignment type</label><select class="form-select" id="assignment-type" name="assignment_type"><?php foreach (['homework'=>'Homework','classwork'=>'Classwork','project'=>'Project','practical'=>'Practical','quiz'=>'Quiz','other'=>'Other'] as $value => $label): ?><option value="<?php echo e($value); ?>"<?php echo (string) ($editAssignment['assignment_type'] ?? 'homework') === $value ? ' selected' : ''; ?>><?php echo e($label); ?></option><?php endforeach; ?></select></div>
        <div class="col-md-3"><label class="form-label" for="assignment-mode">Submission type</label><select class="form-select" id="assignment-mode" name="submission_mode"><?php foreach (['online'=>'Online submission','offline'=>'Offline submission','both'=>'Online and offline'] as $value => $label): ?><option value="<?php echo e($value); ?>"<?php echo (string) ($editAssignment['submission_mode'] ?? 'online') === $value ? ' selected' : ''; ?>><?php echo e($label); ?></option><?php endforeach; ?></select></div>
        <div class="col-md-3"><label class="form-label" for="assignment-resubmission">Resubmission policy</label><select class="form-select" id="assignment-resubmission" name="resubmission_policy"><?php foreach (['disabled'=>'Not allowed','before_deadline'=>'Before deadline','anytime'=>'Anytime'] as $value => $label): ?><option value="<?php echo e($value); ?>"<?php echo (string) ($editAssignment['resubmission_policy'] ?? 'before_deadline') === $value ? ' selected' : ''; ?>><?php echo e($label); ?></option><?php endforeach; ?></select></div>
        <div class="col-md-3"><label class="form-label" for="assignment-marks">Maximum marks</label><input class="form-control" id="assignment-marks" type="number" name="max_marks" min="0.01" max="999999.99" step="0.01" required value="<?php echo e((string) ($editAssignment['max_marks'] ?? '')); ?>" placeholder="100"></div>
        <div class="col-md-4"><label class="form-label" for="assignment-assigned">Assigned date and time</label><input class="form-control" id="assignment-assigned" type="datetime-local" name="assigned_at" required value="<?php echo e(substr((string) ($editAssignment['assigned_at'] ?? ''), 0, 16)); ?>"></div>
        <div class="col-md-4"><label class="form-label" for="assignment-start">Start date and time</label><input class="form-control" id="assignment-start" type="datetime-local" name="starts_at" required value="<?php echo e(substr((string) ($editAssignment['starts_at'] ?? ''), 0, 16)); ?>"></div>
        <div class="col-md-4"><label class="form-label" for="assignment-deadline">Submission deadline</label><input class="form-control" id="assignment-deadline" type="datetime-local" name="deadline_at" required value="<?php echo e(substr((string) ($editAssignment['deadline_at'] ?? ''), 0, 16)); ?>"></div>
        <?php if ($editAssignment === null): ?><div class="col-12"><label class="form-label" for="assignment-attachments">Reference attachments <span class="assignment-optional">Optional</span></label><input class="form-control" id="assignment-attachments" type="file" name="attachments[]" multiple accept=".pdf,.doc,.docx,.jpg,.jpeg,.png"><small class="assignment-help">PDF, Word documents or images.</small></div><?php endif; ?>
        <div class="col-12">
            <fieldset class="assignment-targets">
                <legend>Target class, batch or academic group</legend>
                <p>Select every group that should receive this assignment.</p>
                <div class="assignment-target-grid">
                    <?php foreach ($groups as $group): ?>
                        <?php $name = match ($group['group_type']) {
                            'section' => (string) $group['class_name'] . ' · ' . (string) $group['section_name'],
                            'term' => (string) $group['course_name'] . ' · ' . (string) $group['term_name'],
                            'batch' => (string) $group['course_name'] . ' · ' . (string) $group['batch_name'],
                            'class' => (string) $group['class_name'],
                            'course' => (string) $group['course_name'],
                            default => ucfirst((string) $group['group_type']),
                        }; ?>
                        <?php $selected = false; if ($editAssignment !== null) { foreach ($editAssignment['targets'] as $target) { $selected = $selected || (int) $target['academic_group_id'] === (int) $group['id']; } } ?>
                        <label class="assignment-target">
                            <input type="checkbox" name="targets[]" value="<?php echo (int) $group['id']; ?>"<?php echo $selected ? ' checked' : ''; ?>>
                            <span class="assignment-target-check" aria-hidden="true"><i class="bi bi-check2"></i></span>
                            <span class="assignment-target-copy"><strong><?php echo e($name); ?></strong><small><?php echo e($group['academic_year_name']); ?></small></span>
                            <i class="bi bi-people assignment-target-icon" aria-hidden="true"></i>
                        </label>
                    <?php endforeach; ?>
                </div>
            </fieldset>
        </div>
        <div class="col-12 assignment-form-footer">
            <span><i class="bi bi-shield-check" aria-hidden="true"></i> Only selected groups can see published assignments.</span>
            <div class="d-flex gap-2"><button class="btn btn-cobalt" type="submit"><i class="bi bi-check2-circle me-1" aria-hidden="true"></i><?php echo $editAssignment !== null ? 'Update assignment' : 'Save assignment'; ?></button><?php if ($editAssignment !== null): ?><a class="btn btn-outline-secondary" href="<?php echo e(route_url('/admin/assignments')); ?>">Cancel</a><?php endif; ?></div>
        </div>
    </form>
    <?php endif; ?>
</section>
<?php endif; ?>

<section class="dashboard-panel assignment-panel assignment-library-panel">
    <div class="assignment-library-heading">
        <div><span class="assignment-kicker">Your assignment library</span><h2>Manage assignments</h2><p>Search assignments, change their status or review submitted work.</p></div>
        <span class="assignment-count"><?php echo count($assignments); ?> <?php echo count($assignments) === 1 ? 'assignment' : 'assignments'; ?></span>
    </div>
    <form method="get" class="assignment-filter-form">
        <label class="assignment-search"><span class="visually-hidden">Search assignments</span><i class="bi bi-search" aria-hidden="true"></i><input class="form-control" name="search" value="<?php echo e($filters['search']); ?>" placeholder="Search by assignment or subject"></label>
        <label class="assignment-status-filter"><span class="visually-hidden">Filter by status</span><select class="form-select" name="status"><option value="">All statuses</option><?php foreach (['draft'=>'Draft','published'=>'Published','closed'=>'Closed','archived'=>'Archived'] as $value => $label): ?><option value="<?php echo e($value); ?>"<?php echo $filters['status'] === $value ? ' selected' : ''; ?>><?php echo e($label); ?></option><?php endforeach; ?></select></label>
        <button class="btn btn-outline-primary" type="submit"><i class="bi bi-funnel me-1" aria-hidden="true"></i>Filter</button>
    </form>
    <?php if ($assignments === []): ?><div class="assignment-empty-state"><span><i class="bi bi-journal-x" aria-hidden="true"></i></span><strong>No assignments found</strong><p>Create an assignment or adjust your filters to see matching results.</p></div>
    <?php else: ?><div class="table-responsive assignment-table-wrap"><table class="table align-middle assignment-table"><thead><tr><th>Assignment</th><th>Subject</th><th>Submission deadline</th><th>Status</th><th>Progress</th><th>Actions</th></tr></thead><tbody><?php foreach ($assignments as $assignment): ?><tr><td><strong><?php echo e($assignment['title']); ?></strong><small class="d-block text-muted"><?php echo e(ucfirst((string) $assignment['assignment_type'])); ?> · <?php echo e(number_format((float) $assignment['max_marks'], 2)); ?> marks</small></td><td><?php echo e($assignment['subject_name']); ?></td><td><?php echo e(date('j M Y, g:i a', strtotime((string) $assignment['deadline_at']))); ?></td><td><span class="assignment-status-badge is-<?php echo e((string) $assignment['status']); ?>"><span aria-hidden="true"></span><?php echo e(ucfirst((string) $assignment['status'])); ?></span></td><td><strong><?php echo (int) $assignment['submitted_students']; ?></strong> submitted<small class="d-block text-muted"><?php echo (int) $assignment['evaluated_attempts']; ?> evaluated</small></td><td><div class="assignment-row-actions"><?php if ($canEditAssignments): ?><a class="btn btn-sm btn-outline-secondary" href="<?php echo e(route_url('/admin/assignments') . '?edit=' . (int) $assignment['id']); ?>">Edit</a><?php endif; ?><a class="btn btn-sm btn-outline-primary" href="<?php echo e(route_url('/admin/assignments') . '?review=' . (int) $assignment['id']); ?>">Review</a><?php if ($canEditAssignments): ?><?php foreach (['draft'=>'Unpublish','publish'=>'Publish','close'=>'Close','archive'=>'Archive'] as $action => $label): ?><?php if (($action === 'draft' && $assignment['status'] === 'published') || ($action === 'publish' && in_array($assignment['status'], ['draft','closed'], true)) || ($action === 'close' && $assignment['status'] === 'published') || ($action === 'archive' && $assignment['status'] !== 'archived')): ?><form method="post"><?php echo csrf_field(); ?><input type="hidden" name="action" value="<?php echo e($action); ?>"><input type="hidden" name="assignment_id" value="<?php echo (int) $assignment['id']; ?>"><button class="btn btn-sm btn-outline-dark" type="submit"><?php echo e($label); ?></button></form><?php endif; ?><?php endforeach; ?><?php endif; ?></div></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
</section>

<?php if ($reviewAssignment !== null): ?>
<section class="dashboard-panel assignment-panel assignment-review-panel">
    <?php $analytics = assignment_analytics($db, $institutionId, (int) $reviewAssignment['id']); ?>
    <div class="assignment-review-heading">
        <div><span class="assignment-kicker">Submission review</span><h2><?php echo e($reviewAssignment['title']); ?></h2><p>Review work, track progress and record marks and feedback.</p></div>
        <a class="btn btn-outline-primary" href="<?php echo e(route_url('/admin/assignments') . '?export=csv&assignment_id=' . (int) $reviewAssignment['id']); ?>"><i class="bi bi-download me-1" aria-hidden="true"></i>Export CSV</a>
    </div>
    <div class="assignment-metric-grid">
        <?php foreach ([['Assigned','total_assigned','people'],['Submitted','submitted_count','upload'],['Pending','pending_count','hourglass-split'],['Late','late_count','clock-history'],['Returned','returned_count','arrow-return-left'],['Evaluated','evaluated_count','check2-circle']] as [$label,$key,$icon]): ?>
        <article class="assignment-metric"><span class="assignment-metric-icon"><i class="bi bi-<?php echo e($icon); ?>" aria-hidden="true"></i></span><div><span><?php echo e($label); ?></span><strong><?php echo (int) $analytics[$key]; ?></strong></div></article>
        <?php endforeach; ?>
        <article class="assignment-metric assignment-average-metric"><span class="assignment-metric-icon"><i class="bi bi-graph-up" aria-hidden="true"></i></span><div><span>Average marks</span><strong><?php echo $analytics['average_marks'] === null ? '—' : e(number_format($analytics['average_marks'], 2)); ?></strong></div></article>
    </div>
    <form method="get" class="assignment-filter-form">
        <input type="hidden" name="review" value="<?php echo (int) $reviewAssignment['id']; ?>">
        <label class="assignment-status-filter">
            <span class="visually-hidden">Filter by submission status</span>
            <select class="form-select" name="submission_status">
                <option value="">All submission statuses</option>
                <?php foreach (['submitted' => 'Submitted', 'returned' => 'Returned', 'evaluated' => 'Evaluated'] as $value => $label): ?>
                    <option value="<?php echo e($value); ?>"<?php echo $reviewFilters['status'] === $value ? ' selected' : ''; ?>><?php echo e($label); ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <?php if ($reviewAssignment['targets'] !== []): ?>
        <label class="assignment-status-filter">
            <span class="visually-hidden">Filter by class, section or group</span>
            <select class="form-select" name="target_group_id">
                <option value="">All target groups</option>
                <?php foreach ($reviewAssignment['targets'] as $target): ?>
                    <option value="<?php echo (int) $target['academic_group_id']; ?>"<?php echo (int) $reviewFilters['target_group_id'] === (int) $target['academic_group_id'] ? ' selected' : ''; ?>><?php echo e($target['target_name']); ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <?php endif; ?>
        <button class="btn btn-outline-primary" type="submit"><i class="bi bi-funnel me-1" aria-hidden="true"></i>Filter submissions</button>
    </form>
    <?php if ($submissions === []): ?>
        <div class="assignment-empty-state"><span><i class="bi bi-inbox" aria-hidden="true"></i></span><strong>No submissions yet</strong><p>Student submissions will appear here as they are received.</p></div>
    <?php else: ?>
        <div class="assignment-student-list">
            <?php foreach ($submissionGroups as $studentId => $studentGroup): ?>
                <?php
                $studentAttempts = $studentGroup['attempts'];
                $currentAttemptIndex = 0;
                foreach ($studentAttempts as $attemptIndex => $attempt) {
                    if ((int) $attempt['is_latest_attempt'] === 1) {
                        $currentAttemptIndex = $attemptIndex;
                        break;
                    }
                }
                $currentAttempt = $studentAttempts[$currentAttemptIndex];
                $previousAttempts = array_values(array_filter(
                    $studentAttempts,
                    static fn(array $attempt, int $attemptIndex): bool => $attemptIndex !== $currentAttemptIndex,
                    ARRAY_FILTER_USE_BOTH
                ));
                $isLatestAttempt = (int) $currentAttempt['is_latest_attempt'] === 1;
                $attemptStatus = (string) $currentAttempt['submission_status'];
                $attemptStatusLabel = $attemptStatus === 'returned'
                    ? 'Returned for correction'
                    : ucfirst($attemptStatus);
                ?>
                <article class="assignment-student-card">
                    <header class="assignment-student-card__header">
                        <div class="assignment-student-card__identity">
                            <span class="assignment-student-card__avatar" aria-hidden="true"><i class="bi bi-person"></i></span>
                            <div>
                                <h3><a href="<?php echo e(route_url('/admin/students/view') . '?id=' . $studentId); ?>"><?php echo e($studentGroup['full_name']); ?></a></h3>
                                <p><?php echo e($studentGroup['student_code']); ?></p>
                            </div>
                        </div>
                        <span class="assignment-student-card__attempt-count">
                            <?php echo count($studentAttempts); ?> <?php echo count($studentAttempts) === 1 ? 'attempt' : 'attempts'; ?> shown
                        </span>
                    </header>

                    <section class="assignment-current-attempt">
                        <div class="assignment-current-attempt__heading">
                            <div>
                                <span class="assignment-kicker"><?php echo $isLatestAttempt ? 'Latest attempt' : 'Matching attempt'; ?></span>
                                <h4>Attempt <?php echo (int) $currentAttempt['attempt_number']; ?></h4>
                                <time datetime="<?php echo e(date(DATE_ATOM, strtotime((string) $currentAttempt['submitted_at']))); ?>">
                                    Submitted <?php echo e(date('j M Y, g:i a', strtotime((string) $currentAttempt['submitted_at']))); ?>
                                </time>
                            </div>
                            <div class="assignment-current-attempt__badges">
                                <?php if ($isLatestAttempt): ?><span class="assignment-latest-badge"><i class="bi bi-star-fill" aria-hidden="true"></i> Latest</span><?php endif; ?>
                                <span class="assignment-status-badge is-<?php echo e($attemptStatus); ?>"><span aria-hidden="true"></span><?php echo e($attemptStatusLabel); ?></span>
                                <?php if ((int) $currentAttempt['is_late'] === 1): ?><span class="assignment-late-badge">Late</span><?php endif; ?>
                            </div>
                        </div>

                        <div class="assignment-current-attempt__content">
                            <section class="assignment-attempt-panel">
                                <h5>Student response</h5>
                                <?php if (trim((string) ($currentAttempt['comments'] ?? '')) !== ''): ?>
                                    <p><?php echo nl2br(e((string) $currentAttempt['comments'])); ?></p>
                                <?php else: ?>
                                    <p class="assignment-muted">No response text provided.</p>
                                <?php endif; ?>
                                <h5 class="assignment-attempt-panel__subheading">Submitted files</h5>
                                <?php if ($currentAttempt['files'] === []): ?>
                                    <p class="assignment-muted">No files attached to this attempt.</p>
                                <?php else: ?>
                                    <ul class="assignment-submission-files">
                                        <?php foreach ($currentAttempt['files'] as $file): ?>
                                            <li><i class="bi bi-paperclip" aria-hidden="true"></i><a href="<?php echo e(route_url('/admin/assignment-file?id=' . (int) $file['id'])); ?>"><?php echo e($file['original_filename']); ?></a></li>
                                        <?php endforeach; ?>
                                    </ul>
                                <?php endif; ?>
                            </section>

                            <section class="assignment-attempt-panel">
                                <h5>Evaluation history</h5>
                                <?php if ($currentAttempt['evaluation_history'] === []): ?>
                                    <p class="assignment-muted">No evaluation recorded yet.</p>
                                <?php else: ?>
                                    <div class="assignment-evaluation-events">
                                        <?php foreach ($currentAttempt['evaluation_history'] as $event): ?>
                                            <article class="assignment-evaluation-event">
                                                <div class="assignment-evaluation-event__heading">
                                                    <strong><?php echo e($event['action'] === 'returned' ? 'Returned for correction' : ucfirst((string) $event['action'])); ?></strong>
                                                    <time><?php echo e(date('j M Y, g:i a', strtotime((string) $event['created_at']))); ?></time>
                                                </div>
                                                <?php if ($event['actor_name'] !== null): ?><span class="assignment-evaluation-event__actor">By <?php echo e($event['actor_name']); ?></span><?php endif; ?>
                                                <?php if ($event['obtained_marks'] !== null): ?><p class="assignment-evaluation-event__marks"><?php echo e((string) $event['obtained_marks']); ?> <span>/ <?php echo e(number_format((float) $reviewAssignment['max_marks'], 2)); ?> marks</span></p><?php endif; ?>
                                                <?php if (trim((string) ($event['feedback'] ?? '')) !== ''): ?><p class="assignment-evaluation-event__feedback"><?php echo nl2br(e((string) $event['feedback'])); ?></p><?php endif; ?>
                                            </article>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endif; ?>
                            </section>
                        </div>

                        <?php if ($canEvaluateAssignments && $isLatestAttempt && $attemptStatus === 'submitted'): ?>
                            <form method="post" class="assignment-evaluation-form assignment-evaluation-form--card">
                                <?php echo csrf_field(); ?>
                                <input type="hidden" name="action" value="evaluate">
                                <input type="hidden" name="submission_id" value="<?php echo (int) $currentAttempt['id']; ?>">
                                <label for="evaluation-action-<?php echo (int) $currentAttempt['id']; ?>">
                                    <span>Outcome</span>
                                    <select class="form-select form-select-sm" id="evaluation-action-<?php echo (int) $currentAttempt['id']; ?>" name="evaluation_action">
                                        <option value="evaluated">Mark evaluated</option>
                                        <option value="returned">Return for correction</option>
                                    </select>
                                </label>
                                <label for="evaluation-marks-<?php echo (int) $currentAttempt['id']; ?>">
                                    <span>Marks</span>
                                    <input class="form-control form-control-sm" id="evaluation-marks-<?php echo (int) $currentAttempt['id']; ?>" type="number" name="obtained_marks" min="0" max="<?php echo e((string) $reviewAssignment['max_marks']); ?>" step="0.01" value="<?php echo e((string) ($currentAttempt['obtained_marks'] ?? '')); ?>" placeholder="Out of <?php echo e(number_format((float) $reviewAssignment['max_marks'], 2)); ?>">
                                </label>
                                <label class="assignment-evaluation-form__feedback" for="evaluation-feedback-<?php echo (int) $currentAttempt['id']; ?>">
                                    <span>Feedback or correction instructions</span>
                                    <textarea class="form-control form-control-sm" id="evaluation-feedback-<?php echo (int) $currentAttempt['id']; ?>" name="feedback" maxlength="10000" rows="3" placeholder="Share clear next steps with the student."><?php echo e((string) ($currentAttempt['feedback'] ?? '')); ?></textarea>
                                </label>
                                <div class="assignment-evaluation-form__actions">
                                    <button class="btn btn-primary" type="submit"><i class="bi bi-check2-circle me-1" aria-hidden="true"></i>Save evaluation</button>
                                </div>
                            </form>
                        <?php elseif ($attemptStatus === 'returned'): ?>
                            <p class="assignment-attempt-note"><i class="bi bi-arrow-return-left" aria-hidden="true"></i>
                                <?php if (!$isLatestAttempt): ?>
                                    A newer attempt exists; it may be outside the current filter.
                                <?php elseif ($reviewAssignment['status'] !== 'published'): ?>
                                    This assignment is <?php echo e((string) $reviewAssignment['status']); ?> and cannot accept another attempt.
                                <?php elseif ($reviewAssignment['resubmission_policy'] === 'disabled'): ?>
                                    Resubmission is disabled for this assignment.
                                <?php elseif ($reviewAssignment['resubmission_policy'] === 'before_deadline' && strtotime((string) $reviewAssignment['deadline_at']) < time()): ?>
                                    The resubmission deadline has passed.
                                <?php else: ?>
                                    Awaiting the student's corrected submission.
                                <?php endif; ?>
                            </p>
                        <?php elseif ($attemptStatus === 'evaluated'): ?>
                            <p class="assignment-attempt-note"><i class="bi bi-check-circle" aria-hidden="true"></i>Evaluation complete for this attempt.</p>
                        <?php endif; ?>
                    </section>

                    <?php if ($previousAttempts !== []): ?>
                        <details class="assignment-previous-attempts">
                            <summary>
                                <span><i class="bi bi-clock-history me-1" aria-hidden="true"></i>Previous attempts</span>
                                <span class="assignment-previous-attempts__count"><?php echo count($previousAttempts); ?></span>
                            </summary>
                            <div class="assignment-previous-attempts__list">
                                <?php foreach ($previousAttempts as $previousAttempt): ?>
                                    <article class="assignment-previous-attempt">
                                        <header>
                                            <div>
                                                <strong>Attempt <?php echo (int) $previousAttempt['attempt_number']; ?></strong>
                                                <time><?php echo e(date('j M Y, g:i a', strtotime((string) $previousAttempt['submitted_at']))); ?></time>
                                            </div>
                                            <span class="assignment-status-badge is-<?php echo e((string) $previousAttempt['submission_status']); ?>"><span aria-hidden="true"></span><?php echo e($previousAttempt['submission_status'] === 'returned' ? 'Returned for correction' : ucfirst((string) $previousAttempt['submission_status'])); ?></span>
                                        </header>
                                        <?php if (trim((string) ($previousAttempt['comments'] ?? '')) !== ''): ?><p class="assignment-previous-attempt__response"><?php echo nl2br(e((string) $previousAttempt['comments'])); ?></p><?php endif; ?>
                                        <?php if ($previousAttempt['files'] !== []): ?>
                                            <ul class="assignment-submission-files">
                                                <?php foreach ($previousAttempt['files'] as $file): ?>
                                                    <li><i class="bi bi-paperclip" aria-hidden="true"></i><a href="<?php echo e(route_url('/admin/assignment-file?id=' . (int) $file['id'])); ?>"><?php echo e($file['original_filename']); ?></a></li>
                                                <?php endforeach; ?>
                                            </ul>
                                        <?php endif; ?>
                                        <?php if ($previousAttempt['evaluation_history'] !== []): ?>
                                            <div class="assignment-evaluation-events">
                                                <?php foreach ($previousAttempt['evaluation_history'] as $event): ?>
                                                    <article class="assignment-evaluation-event">
                                                        <div class="assignment-evaluation-event__heading">
                                                            <strong><?php echo e($event['action'] === 'returned' ? 'Returned for correction' : ucfirst((string) $event['action'])); ?></strong>
                                                            <time><?php echo e(date('j M Y, g:i a', strtotime((string) $event['created_at']))); ?></time>
                                                        </div>
                                                        <?php if ($event['actor_name'] !== null): ?><span class="assignment-evaluation-event__actor">By <?php echo e($event['actor_name']); ?></span><?php endif; ?>
                                                        <?php if ($event['obtained_marks'] !== null): ?><p class="assignment-evaluation-event__marks"><?php echo e((string) $event['obtained_marks']); ?> <span>/ <?php echo e(number_format((float) $reviewAssignment['max_marks'], 2)); ?> marks</span></p><?php endif; ?>
                                                        <?php if (trim((string) ($event['feedback'] ?? '')) !== ''): ?><p class="assignment-evaluation-event__feedback"><?php echo nl2br(e((string) $event['feedback'])); ?></p><?php endif; ?>
                                                    </article>
                                                <?php endforeach; ?>
                                            </div>
                                        <?php endif; ?>
                                    </article>
                                <?php endforeach; ?>
                            </div>
                        </details>
                    <?php endif; ?>
                </article>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>
<?php endif; ?>
</div>
<?php render_app_page_end('admin'); ?>
