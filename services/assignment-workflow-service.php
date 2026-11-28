<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/audit-service.php';
require_once __DIR__ . '/notification-service.php';
require_once __DIR__ . '/student-portal-service.php';

function assignment_schema_ready(mysqli $db): bool
{
    $tables = [
        'assignment_work', 'assignment_targets', 'assignment_attachments',
        'assignment_submissions', 'assignment_submission_files',
        'assignment_evaluation_history',
    ];
    foreach ($tables as $table) {
        $statement = $db->prepare(
            'SELECT COUNT(*) FROM information_schema.tables
             WHERE table_schema = DATABASE() AND table_name = ?'
        );
        $statement->bind_param('s', $table);
        $statement->execute();
        $count = (int) $statement->get_result()->fetch_row()[0];
        $statement->close();
        if ($count !== 1) {
            return false;
        }
    }
    return true;
}

function assignment_author_has_any_permission(int $institutionId, array $permissions): bool
{
    $user = current_user();
    if ($user === null || (int) $user['institution_id'] !== $institutionId) {
        return false;
    }
    if (in_array($user['user_type'], ['admin', 'super_admin'], true)) {
        return true;
    }
    foreach ($permissions as $permission) {
        if (user_has_permission($permission)) {
            return true;
        }
    }
    return user_has_compatible_permission('assignments.manage', 'academics.manage');
}

function assignment_author_can_manage(mysqli $db, int $institutionId): bool
{
    return assignment_author_has_any_permission($institutionId, ['assignments.manage']);
}

function assignment_author_can_create(mysqli $db, int $institutionId): bool
{
    return assignment_author_can_manage($db, $institutionId)
        || assignment_author_has_any_permission($institutionId, ['assignments.create']);
}

function assignment_author_can_edit(mysqli $db, int $institutionId): bool
{
    return assignment_author_can_manage($db, $institutionId)
        || assignment_author_has_any_permission($institutionId, ['assignments.edit']);
}

function assignment_author_can_evaluate(mysqli $db, int $institutionId): bool
{
    return assignment_author_can_manage($db, $institutionId)
        || assignment_author_has_any_permission($institutionId, ['assignments.evaluate']);
}

function assignment_author_can_view(mysqli $db, int $institutionId): bool
{
    return assignment_author_has_any_permission(
        $institutionId,
        [
            'assignments.view', 'assignments.manage', 'assignments.create',
            'assignments.edit', 'assignments.evaluate',
        ]
    );
}

function assignment_instructor_id(mysqli $db, int $institutionId, int $userId): ?int
{
    $statement = $db->prepare(
        'SELECT id FROM instructors
         WHERE institution_id = ? AND user_id = ? AND status = \'active\' LIMIT 1'
    );
    $statement->bind_param('ii', $institutionId, $userId);
    $statement->execute();
    $id = $statement->get_result()->fetch_column();
    $statement->close();
    return $id === false ? null : (int) $id;
}

function assignment_filter_no_file_uploads(array $uploads): array
{
    $files = [];
    foreach ($uploads as $upload) {
        if (is_array($upload) && (int) ($upload['error'] ?? -1) === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        $files[] = $upload;
    }
    return $files;
}

function assignment_ini_size_bytes(string $value): int
{
    if (preg_match('/^\s*(\d+(?:\.\d+)?)\s*([KMG]?)B?\s*$/i', $value, $matches) !== 1) {
        return 0;
    }
    $unit = strtoupper($matches[2]);
    $multiplier = match ($unit) {
        'K' => 1024,
        'M' => 1024 ** 2,
        'G' => 1024 ** 3,
        default => 1,
    };
    return (int) ((float) $matches[1] * $multiplier);
}

function assignment_request_exceeds_post_limit(): bool
{
    $contentLength = filter_var($_SERVER['CONTENT_LENGTH'] ?? null, FILTER_VALIDATE_INT);
    $postLimit = assignment_ini_size_bytes((string) ini_get('post_max_size'));
    return $contentLength !== false && $contentLength > 0
        && $postLimit > 0 && $contentLength > $postLimit;
}

function assignment_store_upload(array $upload, int $institutionId, bool $reference): array
{
    if (!isset($upload['error'])) {
        throw new InvalidArgumentException('Choose a valid assignment file.');
    }
    $uploadError = (int) $upload['error'];
    if ($uploadError !== UPLOAD_ERR_OK) {
        if (in_array($uploadError, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            throw new InvalidArgumentException('The uploaded file exceeds the permitted file size.');
        }
        if ($uploadError === UPLOAD_ERR_PARTIAL) {
            throw new InvalidArgumentException('The file upload was interrupted. Please try again.');
        }
        if ($uploadError === UPLOAD_ERR_NO_FILE) {
            throw new InvalidArgumentException('Choose a file to submit.');
        }
        if (in_array($uploadError, [UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE], true)) {
            throw new RuntimeException('The server could not receive the uploaded file. Contact support.');
        }
        if ($uploadError === UPLOAD_ERR_EXTENSION) {
            throw new RuntimeException('The server stopped the file upload. Contact support.');
        }
        throw new InvalidArgumentException('The uploaded file could not be received. Please try again.');
    }
    if (!isset($upload['tmp_name'], $upload['name'], $upload['size'])
        || !is_uploaded_file((string) $upload['tmp_name'])) {
        throw new InvalidArgumentException('The uploaded file could not be verified. Select it again.');
    }
    $size = (int) $upload['size'];
    $limit = (int) ($_ENV['ASSIGNMENT_UPLOAD_MAX_BYTES'] ?? getenv('ASSIGNMENT_UPLOAD_MAX_BYTES') ?: 25 * 1024 * 1024);
    $phpUploadLimit = assignment_ini_size_bytes((string) ini_get('upload_max_filesize'));
    if ($phpUploadLimit > 0) {
        $limit = min($limit, $phpUploadLimit);
    }
    if ($size < 1 || $size > max(1, $limit)) {
        throw new InvalidArgumentException(
            'The file is too large. Maximum permitted size is '
            . number_format(max(1, $limit) / (1024 * 1024), 1) . ' MB.'
        );
    }
    $originalName = basename((string) $upload['name']);
    $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file((string) $upload['tmp_name']);
    $allowed = [
        'pdf' => ['application/pdf'],
        'doc' => ['application/msword'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png' => ['image/png'],
    ];
    if (!isset($allowed[$extension]) || !is_string($mime) || !in_array($mime, $allowed[$extension], true)) {
        throw new InvalidArgumentException('Only PDF, DOC, DOCX, JPG, JPEG and PNG files are permitted.');
    }
    $directory = APP_ROOT . DIRECTORY_SEPARATOR . 'storage'
        . DIRECTORY_SEPARATOR . ($reference ? 'assignment-references' : 'assignment-submissions');
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('Private assignment storage could not be created.');
    }
    $key = bin2hex(random_bytes(32));
    $destination = $directory . DIRECTORY_SEPARATOR . $key . '.' . $extension;
    if (!move_uploaded_file((string) $upload['tmp_name'], $destination)) {
        throw new RuntimeException('The assignment file could not be stored.');
    }
    chmod($destination, 0600);
    return [
        'original_filename' => mb_substr($originalName, 0, 255, 'UTF-8'),
        'storage_path' => 'storage/' . ($reference ? 'assignment-references' : 'assignment-submissions')
            . '/' . $key . '.' . $extension,
        'mime_type' => $mime,
        'file_extension' => $extension,
        'file_size_bytes' => $size,
    ];
}

function assignment_resolve_file(array $row, bool $reference): ?array
{
    $folder = $reference ? 'assignment-references' : 'assignment-submissions';
    $relative = str_replace('\\', '/', (string) $row['storage_path']);
    if (preg_match('#^storage/' . preg_quote($folder, '#') . '/[a-f0-9]{64}\.[a-z0-9]{1,10}$#D', $relative) !== 1) {
        return null;
    }
    $root = realpath(APP_ROOT . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . $folder);
    $path = APP_ROOT . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    $real = realpath($path);
    if ($root === false || $real === false
        || !str_starts_with($real, rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) {
        return null;
    }
    return ['path' => $real, 'mime' => (string) $row['mime_type'], 'name' => (string) $row['original_filename']];
}

function assignment_create(
    mysqli $db,
    int $institutionId,
    array $values,
    array $attachments,
    array $targetIds
): int {
    if (!assignment_author_can_create($db, $institutionId)) {
        throw new RuntimeException('You cannot create assignments.');
    }
    $title = trim((string) ($values['title'] ?? ''));
    $instructions = trim((string) ($values['instructions'] ?? ''));
    $yearId = filter_var($values['academic_year_id'] ?? null, FILTER_VALIDATE_INT);
    $subjectId = filter_var($values['subject_id'] ?? null, FILTER_VALIDATE_INT);
    $type = (string) ($values['assignment_type'] ?? 'homework');
    $mode = (string) ($values['submission_mode'] ?? 'online');
    $policy = (string) ($values['resubmission_policy'] ?? 'before_deadline');
    $status = (string) ($values['status'] ?? 'draft');
    if ($title === '' || mb_strlen($title, 'UTF-8') > 220
        || mb_strlen($instructions, 'UTF-8') > 10000
        || $yearId === false || $subjectId === false || $targetIds === []) {
        throw new InvalidArgumentException('Provide the title, academic year, subject and at least one target group.');
    }
    if (!in_array($type, ['homework','classwork','project','practical','quiz','other'], true)
        || !in_array($mode, ['online','offline','both'], true)
        || !in_array($policy, ['disabled','before_deadline','anytime'], true)
        || !in_array($status, ['draft','published'], true)) {
        throw new InvalidArgumentException('The assignment options are invalid.');
    }
    if ($status === 'published' && !assignment_author_can_edit($db, $institutionId)) {
        throw new RuntimeException('You need assignment edit permission to publish an assignment.');
    }
    $assignedAt = trim((string) ($values['assigned_at'] ?? ''));
    $startsAt = trim((string) ($values['starts_at'] ?? ''));
    $deadlineAt = trim((string) ($values['deadline_at'] ?? ''));
    $assignedAt = str_replace('T', ' ', substr($assignedAt, 0, 16) . (strlen($assignedAt) <= 16 ? ':00' : ''));
    $startsAt = str_replace('T', ' ', substr($startsAt, 0, 16) . (strlen($startsAt) <= 16 ? ':00' : ''));
    $deadlineAt = str_replace('T', ' ', substr($deadlineAt, 0, 16) . (strlen($deadlineAt) <= 16 ? ':00' : ''));
    if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:00$/D', $assignedAt)
        || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:00$/D', $startsAt)
        || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:00$/D', $deadlineAt)
        || strtotime($deadlineAt) < strtotime($startsAt)) {
        throw new InvalidArgumentException('Provide valid dates and ensure the deadline is after the start time.');
    }
    $marks = filter_var($values['max_marks'] ?? null, FILTER_VALIDATE_FLOAT);
    if ($marks === false || (float) $marks <= 0 || (float) $marks > 999999.99) {
        throw new InvalidArgumentException('Maximum marks must be greater than zero.');
    }
    $storedAttachments = [];
    $attachments = assignment_filter_no_file_uploads($attachments);
    foreach ($attachments as $upload) {
        $storedAttachments[] = assignment_store_upload($upload, $institutionId, true);
    }
    $user = current_user();
    $actorId = institution_audit_actor_user_id((int) ($user['id'] ?? 0));
    $instructorId = $actorId === null ? null : assignment_instructor_id($db, $institutionId, $actorId);
    $publishedAt = $status === 'published' ? date('Y-m-d H:i:s') : null;
    $closedAt = $status === 'closed' ? date('Y-m-d H:i:s') : null;
    $db->begin_transaction();
    try {
        $statement = $db->prepare(
            'INSERT INTO assignment_work
             (institution_id, academic_year_id, subject_id, title, instructions, assignment_type,
              assigned_at, starts_at, deadline_at, max_marks, submission_mode,
              resubmission_policy, status, published_at, closed_at, created_by, creator_instructor_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $statement->bind_param(
            'iiissssssdsssssii',
            $institutionId, $yearId, $subjectId, $title, $instructions, $type,
            $assignedAt, $startsAt, $deadlineAt, $marks, $mode,
            $policy, $status, $publishedAt, $closedAt, $actorId, $instructorId
        );
        $statement->execute();
        $assignmentId = (int) $statement->insert_id;
        $statement->close();
        $targetStatement = $db->prepare(
            'INSERT INTO assignment_targets
             (institution_id, assignment_id, academic_year_id, academic_group_id)
             VALUES (?, ?, ?, ?)'
        );
        foreach ($targetIds as $groupId) {
            $groupId = (int) $groupId;
            if ($groupId < 1) {
                continue;
            }
            $targetStatement->bind_param('iiii', $institutionId, $assignmentId, $yearId, $groupId);
            $targetStatement->execute();
        }
        $targetStatement->close();
        $attachmentStatement = $db->prepare(
            'INSERT INTO assignment_attachments
             (institution_id, assignment_id, original_filename, storage_path, mime_type,
              file_extension, file_size_bytes, uploaded_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        foreach ($storedAttachments as $stored) {
            $attachmentStatement->bind_param(
                'iissssii',
                $institutionId, $assignmentId, $stored['original_filename'],
                $stored['storage_path'], $stored['mime_type'], $stored['file_extension'],
                $stored['file_size_bytes'], $actorId
            );
            $attachmentStatement->execute();
        }
        $attachmentStatement->close();
        write_audit_log(
            $db, $institutionId, $actorId, $user['user_type'],
            'create', 'assignment', (string) $assignmentId, null,
            ['title' => $title, 'status' => $status]
        );
        $db->commit();
    } catch (Throwable $exception) {
        $db->rollback();
        foreach ($storedAttachments as $stored) {
            @unlink(APP_ROOT . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $stored['storage_path']));
        }
        throw $exception;
    }
    if ($status === 'published') {
        assignment_notify_students($db, $institutionId, $assignmentId, 'assignment_published');
    }
    return $assignmentId;
}

function assignment_set_status(
    mysqli $db,
    int $institutionId,
    int $assignmentId,
    string $status
): void {
    if (!assignment_author_can_edit($db, $institutionId)) {
        throw new RuntimeException('You cannot change assignment status.');
    }
    if (!in_array($status, ['draft','published','closed','archived'], true)) {
        throw new InvalidArgumentException('The assignment status is invalid.');
    }
    $user = current_user();
    $actorId = institution_audit_actor_user_id((int) ($user['id'] ?? 0));
    $db->begin_transaction();
    try {
        $currentStatement = $db->prepare(
            'SELECT status FROM assignment_work
             WHERE institution_id = ? AND id = ? LIMIT 1 FOR UPDATE'
        );
        $currentStatement->bind_param('ii', $institutionId, $assignmentId);
        $currentStatement->execute();
        $currentStatus = $currentStatement->get_result()->fetch_column();
        $currentStatement->close();
        if ($currentStatus === false) {
            throw new OutOfBoundsException('The assignment is unavailable.');
        }
        $allowedTransitions = [
            'draft' => ['published', 'archived'],
            'published' => ['draft', 'closed', 'archived'],
            'closed' => ['published', 'archived'],
            'archived' => [],
        ];
        if (!in_array($status, $allowedTransitions[(string) $currentStatus] ?? [], true)) {
            throw new DomainException('This assignment status transition is not allowed.');
        }
        $statement = $db->prepare(
            "UPDATE assignment_work
             SET status = ?,
                 published_at = CASE WHEN ? = 'published' THEN CURRENT_TIMESTAMP ELSE published_at END,
                 closed_at = CASE
                     WHEN ? = 'closed' THEN CURRENT_TIMESTAMP
                     WHEN ? = 'published' THEN NULL
                     ELSE closed_at
                 END
             WHERE institution_id = ? AND id = ?"
        );
        $statement->bind_param(
            'ssssii',
            $status, $status, $status, $status, $institutionId, $assignmentId
        );
        $statement->execute();
        $statement->close();
        write_audit_log(
            $db, $institutionId, $actorId, $user['user_type'],
            'status.' . $status, 'assignment', (string) $assignmentId,
            ['status' => $currentStatus], ['status' => $status]
        );
        $db->commit();
    } catch (Throwable $exception) {
        $db->rollback();
        throw $exception;
    }
    if ($status === 'published') {
        assignment_notify_students($db, $institutionId, $assignmentId, 'assignment_published');
    }
}

function assignment_get(mysqli $db, int $institutionId, int $assignmentId): ?array
{
    $statement = $db->prepare(
        'SELECT a.*, s.name AS subject_name,
                u.full_name AS creator_name,
                (SELECT COUNT(*) FROM assignment_submissions sub
                 WHERE sub.institution_id = a.institution_id AND sub.assignment_id = a.id) AS submission_attempt_count
         FROM assignment_work a
         LEFT JOIN subjects s ON s.institution_id = a.institution_id AND s.id = a.subject_id
         LEFT JOIN users u ON u.institution_id = a.institution_id AND u.id = a.created_by
         WHERE a.institution_id = ? AND a.id = ? LIMIT 1'
    );
    $statement->bind_param('ii', $institutionId, $assignmentId);
    $statement->execute();
    $row = $statement->get_result()->fetch_assoc();
    $statement->close();
    if (!is_array($row)) {
        return null;
    }
    $targets = [];
    $targetStatement = $db->prepare(
        "SELECT t.academic_group_id, g.group_type,
                COALESCE(c.name, co.name, b.name, sec.name, term.name, g.group_type) AS target_name
         FROM assignment_targets t
         JOIN academic_groups g
           ON g.institution_id = t.institution_id
          AND g.academic_year_id = t.academic_year_id
          AND g.id = t.academic_group_id
         LEFT JOIN classes c ON c.institution_id = g.institution_id AND c.id = g.class_id
         LEFT JOIN sections sec ON sec.institution_id = g.institution_id
          AND sec.academic_year_id = g.academic_year_id AND sec.class_id = g.class_id AND sec.id = g.section_id
         LEFT JOIN courses co ON co.institution_id = g.institution_id AND co.id = g.course_id
         LEFT JOIN batches b ON b.institution_id = g.institution_id AND b.id = g.batch_id
         LEFT JOIN academic_terms term ON term.institution_id = g.institution_id
          AND term.academic_year_id = g.academic_year_id AND term.course_id = g.course_id
          AND term.id = g.academic_term_id
         WHERE t.institution_id = ? AND t.assignment_id = ?
         ORDER BY target_name"
    );
    $targetStatement->bind_param('ii', $institutionId, $assignmentId);
    $targetStatement->execute();
    $targets = $targetStatement->get_result()->fetch_all(MYSQLI_ASSOC);
    $targetStatement->close();
    $row['targets'] = $targets;
    $attachmentStatement = $db->prepare(
        'SELECT * FROM assignment_attachments
         WHERE institution_id = ? AND assignment_id = ? ORDER BY id'
    );
    $attachmentStatement->bind_param('ii', $institutionId, $assignmentId);
    $attachmentStatement->execute();
    $row['attachments'] = $attachmentStatement->get_result()->fetch_all(MYSQLI_ASSOC);
    $attachmentStatement->close();
    return $row;
}

function assignment_admin_list(mysqli $db, int $institutionId, array $filters = []): array
{
    $search = mb_substr(trim((string) ($filters['search'] ?? '')), 0, 150);
    $status = (string) ($filters['status'] ?? '');
    $sql = "SELECT a.*, s.name AS subject_name,
                   (SELECT COUNT(DISTINCT sub.student_id) FROM assignment_submissions sub
                    WHERE sub.institution_id = a.institution_id AND sub.assignment_id = a.id) AS submitted_students,
                   (SELECT COUNT(*) FROM assignment_submissions sub
                    WHERE sub.institution_id = a.institution_id AND sub.assignment_id = a.id
                      AND sub.submission_status = 'evaluated') AS evaluated_attempts
            FROM assignment_work a
            LEFT JOIN subjects s ON s.institution_id = a.institution_id AND s.id = a.subject_id
            WHERE a.institution_id = ?";
    $types = 'i';
    $params = [$institutionId];
    if (in_array($status, ['draft','published','closed','archived'], true)) {
        $sql .= ' AND a.status = ?';
        $types .= 's';
        $params[] = $status;
    }
    if ($search !== '') {
        $sql .= ' AND (a.title LIKE ? OR s.name LIKE ?)';
        $types .= 'ss';
        $params[] = '%' . $search . '%';
        $params[] = '%' . $search . '%';
    }
    $sql .= ' ORDER BY a.updated_at DESC, a.id DESC';
    $statement = $db->prepare($sql);
    $statement->bind_param($types, ...$params);
    $statement->execute();
    $rows = $statement->get_result()->fetch_all(MYSQLI_ASSOC);
    $statement->close();
    return $rows;
}

function assignment_edit(
    mysqli $db,
    int $institutionId,
    int $assignmentId,
    array $values,
    array $targetIds
): void {
    if (!assignment_author_can_edit($db, $institutionId)) {
        throw new RuntimeException('You cannot edit assignments.');
    }
    $existing = assignment_get($db, $institutionId, $assignmentId);
    if (!is_array($existing)) {
        throw new OutOfBoundsException('The assignment is unavailable.');
    }
    if ($existing['status'] === 'archived') {
        throw new DomainException('Archived assignments cannot be edited.');
    }
    $title = trim((string) ($values['title'] ?? ''));
    $instructions = trim((string) ($values['instructions'] ?? ''));
    $subjectId = filter_var($values['subject_id'] ?? null, FILTER_VALIDATE_INT);
    $type = (string) ($values['assignment_type'] ?? '');
    $mode = (string) ($values['submission_mode'] ?? '');
    $policy = (string) ($values['resubmission_policy'] ?? '');
    $assignedAt = str_replace('T', ' ', substr((string) ($values['assigned_at'] ?? ''), 0, 16));
    $startsAt = str_replace('T', ' ', substr((string) ($values['starts_at'] ?? ''), 0, 16));
    $deadlineAt = str_replace('T', ' ', substr((string) ($values['deadline_at'] ?? ''), 0, 16));
    $marks = filter_var($values['max_marks'] ?? null, FILTER_VALIDATE_FLOAT);
    if ($title === '' || mb_strlen($title, 'UTF-8') > 220
        || mb_strlen($instructions, 'UTF-8') > 10000
        || $subjectId === false
        || !in_array($type, ['homework','classwork','project','practical','quiz','other'], true)
        || !in_array($mode, ['online','offline','both'], true)
        || !in_array($policy, ['disabled','before_deadline','anytime'], true)
        || $marks === false || (float) $marks <= 0
        || $targetIds === []
        || strtotime($deadlineAt) < strtotime($startsAt)) {
        throw new InvalidArgumentException('The assignment details are invalid.');
    }
    $oldDeadline = (string) $existing['deadline_at'];
    $db->begin_transaction();
    try {
        $statement = $db->prepare(
            'UPDATE assignment_work
             SET subject_id = ?, title = ?, instructions = ?, assignment_type = ?,
                 assigned_at = ?, starts_at = ?, deadline_at = ?, max_marks = ?,
                 submission_mode = ?, resubmission_policy = ?
             WHERE institution_id = ? AND id = ?'
        );
        $statement->bind_param(
            'issssssdssii',
            $subjectId, $title, $instructions, $type,
            $assignedAt, $startsAt, $deadlineAt, $marks,
            $mode, $policy, $institutionId, $assignmentId
        );
        $statement->execute();
        $statement->close();
        $deleteTargets = $db->prepare(
            'DELETE FROM assignment_targets WHERE institution_id = ? AND assignment_id = ?'
        );
        $deleteTargets->bind_param('ii', $institutionId, $assignmentId);
        $deleteTargets->execute();
        $deleteTargets->close();
        $yearId = (int) $existing['academic_year_id'];
        $targetStatement = $db->prepare(
            'INSERT INTO assignment_targets
             (institution_id, assignment_id, academic_year_id, academic_group_id)
             VALUES (?, ?, ?, ?)'
        );
        foreach ($targetIds as $groupId) {
            $groupId = (int) $groupId;
            if ($groupId > 0) {
                $targetStatement->bind_param('iiii', $institutionId, $assignmentId, $yearId, $groupId);
                $targetStatement->execute();
            }
        }
        $targetStatement->close();
        $user = current_user();
        $actorId = institution_audit_actor_user_id((int) ($user['id'] ?? 0));
        write_audit_log(
            $db, $institutionId, $actorId, $user['user_type'],
            'update', 'assignment', (string) $assignmentId,
            ['title' => $existing['title'], 'deadline_at' => $oldDeadline],
            ['title' => $title, 'deadline_at' => $deadlineAt]
        );
        $db->commit();
    } catch (Throwable $exception) {
        $db->rollback();
        throw $exception;
    }
    if ($existing['status'] === 'published' && $oldDeadline !== $deadlineAt) {
        assignment_notify_students($db, $institutionId, $assignmentId, 'assignment_deadline_changed');
    }
}

function assignment_student_list(
    mysqli $db,
    int $institutionId,
    int $studentId,
    array $filters = []
): array {
    $context = student_portal_current_context($db);
    if (!is_array($context) || (int) $context['student_id'] !== $studentId
        || (int) $context['institution_id'] !== $institutionId) {
        return [];
    }
    $placement = $context['placement'];
    if (!is_array($placement) && ($context['academic_management_ready'] ?? false)) {
        $placement = student_portal_current_placement($db, $institutionId, $studentId);
    }
    if (!is_array($placement)) {
        return [];
    }
    $yearId = (int) $placement['academic_year_id'];
    $groupId = (int) $placement['academic_group_id'];
    $search = mb_substr(trim((string) ($filters['search'] ?? '')), 0, 150);
    $subjectId = filter_var($filters['subject_id'] ?? null, FILTER_VALIDATE_INT);
    $subjectId = $subjectId !== false && $subjectId > 0 ? (int) $subjectId : null;
    $filter = (string) ($filters['status'] ?? 'all');

    $sql = "SELECT DISTINCT a.*, s.name AS subject_name,
                   sub.id AS submission_id, sub.attempt_number,
                   sub.submission_status, sub.submitted_at, sub.is_late,
                   sub.obtained_marks, sub.feedback, sub.evaluated_at,
                   (SELECT COUNT(*) FROM assignment_submissions h
                    WHERE h.institution_id = a.institution_id
                      AND h.assignment_id = a.id AND h.student_id = ?) AS history_count
            FROM assignment_work a
            JOIN subjects s ON s.institution_id = a.institution_id AND s.id = a.subject_id
            JOIN assignment_targets t
              ON t.institution_id = a.institution_id
             AND t.assignment_id = a.id
             AND t.academic_year_id = a.academic_year_id
            JOIN academic_groups target_group
              ON target_group.institution_id = t.institution_id
             AND target_group.academic_year_id = t.academic_year_id
             AND target_group.id = t.academic_group_id
            JOIN academic_groups student_group
              ON student_group.institution_id = target_group.institution_id
             AND student_group.academic_year_id = target_group.academic_year_id
             AND student_group.id = ?
            LEFT JOIN assignment_submissions sub
              ON sub.institution_id = a.institution_id
             AND sub.assignment_id = a.id
             AND sub.student_id = ?
             AND sub.attempt_number = (
                 SELECT MAX(h2.attempt_number) FROM assignment_submissions h2
                 WHERE h2.institution_id = sub.institution_id
                   AND h2.assignment_id = sub.assignment_id
                   AND h2.student_id = sub.student_id
             )
            WHERE a.institution_id = ? AND a.academic_year_id = ?
              AND a.status = 'published'
              AND a.published_at <= CURRENT_TIMESTAMP
              AND a.starts_at <= CURRENT_TIMESTAMP
              AND (
                  target_group.id = student_group.id
                  OR (student_group.group_type = 'section' AND target_group.group_type = 'class'
                      AND target_group.class_id = student_group.class_id)
                  OR (student_group.group_type = 'batch' AND target_group.group_type = 'course'
                      AND target_group.course_id = student_group.course_id)
              )";
    $types = 'iiii';
    $params = [$studentId, $groupId, $studentId, $institutionId];
    $types .= 'i';
    $params[] = $yearId;
    if ($subjectId !== null) {
        $sql .= ' AND a.subject_id = ?';
        $types .= 'i';
        $params[] = $subjectId;
    }
    if ($search !== '') {
        $sql .= ' AND (a.title LIKE ? OR s.name LIKE ?)';
        $types .= 'ss';
        $params[] = '%' . $search . '%';
        $params[] = '%' . $search . '%';
    }
    if ($filter === 'submitted') {
        $sql .= " AND sub.id IS NOT NULL AND sub.submission_status = 'submitted'";
    } elseif ($filter === 'returned') {
        $sql .= " AND sub.submission_status = 'returned'";
    } elseif ($filter === 'evaluated') {
        $sql .= " AND sub.submission_status = 'evaluated'";
    } elseif ($filter === 'overdue') {
        $sql .= ' AND sub.id IS NULL AND a.deadline_at < CURRENT_TIMESTAMP';
    } elseif ($filter === 'pending') {
        $sql .= ' AND sub.id IS NULL';
    }
    $sql .= ' ORDER BY a.deadline_at ASC, a.id DESC';
    $statement = $db->prepare($sql);
    $statement->bind_param($types, ...$params);
    $statement->execute();
    $rows = $statement->get_result()->fetch_all(MYSQLI_ASSOC);
    $statement->close();
    return $rows;
}

function assignment_student_detail(
    mysqli $db,
    int $institutionId,
    int $studentId,
    int $assignmentId
): ?array {
    $rows = assignment_student_list($db, $institutionId, $studentId);
    foreach ($rows as $row) {
        if ((int) $row['id'] === $assignmentId) {
            $attachmentStatement = $db->prepare(
                'SELECT * FROM assignment_attachments
                 WHERE institution_id = ? AND assignment_id = ? ORDER BY id'
            );
            $attachmentStatement->bind_param('ii', $institutionId, $assignmentId);
            $attachmentStatement->execute();
            $row['attachments'] = $attachmentStatement->get_result()->fetch_all(MYSQLI_ASSOC);
            $attachmentStatement->close();
            $historyStatement = $db->prepare(
                'SELECT * FROM assignment_submissions
                 WHERE institution_id = ? AND assignment_id = ? AND student_id = ?
                 ORDER BY attempt_number ASC, submitted_at ASC'
            );
            $historyStatement->bind_param('iii', $institutionId, $assignmentId, $studentId);
            $historyStatement->execute();
            $row['history'] = $historyStatement->get_result()->fetch_all(MYSQLI_ASSOC);
            $historyStatement->close();
            foreach ($row['history'] as &$attempt) {
                $attempt['files'] = assignment_submission_files(
                    $db,
                    $institutionId,
                    (int) $attempt['id']
                );
                $attempt['evaluation_history'] = assignment_evaluation_events(
                    $db,
                    $institutionId,
                    (int) $attempt['id']
                );
            }
            unset($attempt);
            return $row;
        }
    }
    return null;
}

function assignment_submit(
    mysqli $db,
    int $institutionId,
    int $studentId,
    int $assignmentId,
    array $values,
    array $uploads
): int {
    $assignment = assignment_student_detail($db, $institutionId, $studentId, $assignmentId);
    if (!is_array($assignment)) {
        throw new OutOfBoundsException('This assignment is not available to you.');
    }
    $mode = (string) $assignment['submission_mode'];
    if (strtotime((string) $assignment['starts_at']) > time()) {
        throw new DomainException('Submission has not started yet.');
    }
    $uploads = assignment_filter_no_file_uploads($uploads);
    if ($mode === 'offline' && $uploads !== []) {
        throw new InvalidArgumentException('This assignment accepts offline submissions only.');
    }
    if ($mode === 'online' && $uploads === []) {
        throw new InvalidArgumentException('At least one submission file is required.');
    }
    $comments = trim((string) ($values['comments'] ?? ''));
    if (mb_strlen($comments, 'UTF-8') > 5000) {
        throw new InvalidArgumentException('Submission comments are too long.');
    }
    $stored = [];
    if ($uploads !== []) {
        foreach ($uploads as $upload) {
            $stored[] = assignment_store_upload($upload, $institutionId, false);
        }
    }
    $context = student_portal_current_context($db);
    $studentUserId = (int) ($context['user_id'] ?? 0);
    $db->begin_transaction();
    try {
        $assignmentStatement = $db->prepare(
            'SELECT status, starts_at, deadline_at, submission_mode, resubmission_policy
             FROM assignment_work
             WHERE institution_id = ? AND id = ? LIMIT 1 FOR UPDATE'
        );
        $assignmentStatement->bind_param('ii', $institutionId, $assignmentId);
        $assignmentStatement->execute();
        $lockedAssignment = $assignmentStatement->get_result()->fetch_assoc();
        $assignmentStatement->close();
        if (!is_array($lockedAssignment) || $lockedAssignment['status'] !== 'published') {
            throw new OutOfBoundsException('This assignment is no longer available.');
        }
        if (strtotime((string) $lockedAssignment['starts_at']) > time()) {
            throw new DomainException('Submission has not started yet.');
        }
        if ($lockedAssignment['submission_mode'] !== $mode
            || ($mode === 'offline' && $stored !== [])
            || ($mode === 'online' && $stored === [])) {
            throw new DomainException('The assignment submission settings changed. Reload the assignment and try again.');
        }
        $latestStatement = $db->prepare(
            'SELECT attempt_number
             FROM assignment_submissions
             WHERE institution_id = ? AND assignment_id = ? AND student_id = ?
             ORDER BY attempt_number DESC LIMIT 1 FOR UPDATE'
        );
        $latestStatement->bind_param('iii', $institutionId, $assignmentId, $studentId);
        $latestStatement->execute();
        $latestSubmission = $latestStatement->get_result()->fetch_assoc();
        $latestStatement->close();
        $latestAttempt = is_array($latestSubmission) ? (int) $latestSubmission['attempt_number'] : 0;
        $policy = (string) $lockedAssignment['resubmission_policy'];
        if ($latestAttempt > 0) {
            if ($policy === 'disabled') {
                throw new DomainException('Resubmission is disabled for this assignment.');
            }
            if ($policy === 'before_deadline'
                && strtotime((string) $lockedAssignment['deadline_at']) < time()) {
                throw new DomainException('The resubmission deadline has passed.');
            }
        }
        $submittedAt = date('Y-m-d H:i:s');
        $isLate = strtotime((string) $lockedAssignment['deadline_at']) < time() ? 1 : 0;
        $attemptNumber = $latestAttempt + 1;
        $statement = $db->prepare(
            'INSERT INTO assignment_submissions
             (institution_id, assignment_id, student_id, attempt_number, comments,
              submission_status, submitted_at, is_late)
             VALUES (?, ?, ?, ?, ?, \'submitted\', ?, ?)'
        );
        $statement->bind_param(
            'iiiissi',
            $institutionId, $assignmentId, $studentId, $attemptNumber, $comments,
            $submittedAt, $isLate
        );
        $statement->execute();
        $submissionId = (int) $statement->insert_id;
        $statement->close();
        $fileStatement = $db->prepare(
            'INSERT INTO assignment_submission_files
             (institution_id, submission_id, original_filename, storage_path, mime_type,
              file_extension, file_size_bytes)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        foreach ($stored as $storedFile) {
            $fileStatement->bind_param(
                'iissssi',
                $institutionId, $submissionId, $storedFile['original_filename'],
                $storedFile['storage_path'], $storedFile['mime_type'],
                $storedFile['file_extension'], $storedFile['file_size_bytes']
            );
            $fileStatement->execute();
        }
        $fileStatement->close();
        write_audit_log(
            $db, $institutionId, $studentUserId, 'student',
            'submit', 'assignment_submission', (string) $submissionId, null,
            ['assignment_id' => $assignmentId, 'attempt_number' => $attemptNumber, 'is_late' => $isLate]
        );
        $db->commit();
    } catch (Throwable $exception) {
        $db->rollback();
        foreach ($stored as $storedFile) {
            @unlink(APP_ROOT . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $storedFile['storage_path']));
        }
        throw $exception;
    }
    return $submissionId;
}

function assignment_notify_students(
    mysqli $db,
    int $institutionId,
    int $assignmentId,
    string $event,
    ?int $submissionId = null,
    ?int $studentId = null
): void {
    $assignment = assignment_get($db, $institutionId, $assignmentId);
    if (!is_array($assignment)) {
        return;
    }
    if ($event === 'assignment_submitted' && $submissionId !== null && $studentId !== null) {
        $recipientStatement = $db->prepare(
            'SELECT u.id, s.id AS student_id
             FROM students s
             JOIN users u ON u.institution_id = s.institution_id AND u.student_id = s.id
             WHERE s.institution_id = ? AND s.id = ? LIMIT 1'
        );
        $recipientStatement->bind_param('ii', $institutionId, $studentId);
        $recipientStatement->execute();
        $recipient = $recipientStatement->get_result()->fetch_assoc();
        $recipientStatement->close();
        if (is_array($recipient)) {
            notification_service_create_once(
                $db, $institutionId, (int) $recipient['id'], (int) $recipient['student_id'],
                'system', 'Assignment submitted',
                'Your submission for "' . $assignment['title'] . '" was received.',
                'assignment_submission', $submissionId,
                'assignment_submission:' . $submissionId . ':submitted'
            );
        }
        if ((int) ($assignment['created_by'] ?? 0) > 0) {
            notification_service_create_once(
                $db, $institutionId, (int) $assignment['created_by'], $studentId,
                'class_update', 'New assignment submission',
                'A student submitted "' . $assignment['title'] . '".',
                'assignment_submission', $submissionId,
                'assignment_submission:' . $submissionId . ':teacher'
            );
        }
        return;
    }

    $recipientStatement = $db->prepare(
        'SELECT DISTINCT u.id, s.id AS student_id
         FROM students s
         JOIN users u ON u.institution_id = s.institution_id AND u.student_id = s.id
         JOIN student_enrolments e
           ON e.institution_id = s.institution_id
          AND e.student_id = s.id
          AND e.academic_year_id = ?
          AND e.enrolment_status IN (\'enrolled\',\'active\')
         JOIN student_enrolment_placements p
           ON p.institution_id = e.institution_id
          AND p.student_enrolment_id = e.id
          AND p.academic_year_id = e.academic_year_id
          AND p.student_id = e.student_id
          AND p.effective_at <= CURRENT_TIMESTAMP
          AND p.id = (
              SELECT p2.id FROM student_enrolment_placements p2
              WHERE p2.institution_id = e.institution_id
                AND p2.student_enrolment_id = e.id
                AND p2.student_id = e.student_id
                AND p2.effective_at <= CURRENT_TIMESTAMP
              ORDER BY p2.effective_at DESC, p2.id DESC LIMIT 1
          )
         JOIN academic_groups student_group
           ON student_group.institution_id = p.institution_id
          AND student_group.academic_year_id = p.academic_year_id
          AND student_group.id = p.academic_group_id
         JOIN assignment_targets t
           ON t.institution_id = ?
          AND t.assignment_id = ?
          AND t.academic_year_id = p.academic_year_id
         JOIN academic_groups target_group
           ON target_group.institution_id = t.institution_id
          AND target_group.academic_year_id = t.academic_year_id
          AND target_group.id = t.academic_group_id
         WHERE s.institution_id = ? AND s.status IN (\'admitted\',\'active\')
           AND (
               target_group.id = student_group.id
               OR (student_group.group_type = \'section\' AND target_group.group_type = \'class\'
                   AND target_group.class_id = student_group.class_id)
               OR (student_group.group_type = \'batch\' AND target_group.group_type = \'course\'
                   AND target_group.course_id = student_group.course_id)
           )
           AND u.status = \'active\''
    );
    $recipientStatement->bind_param(
        'iiii',
        $assignment['academic_year_id'],
        $institutionId,
        $assignmentId,
        $institutionId
    );
    $recipientStatement->execute();
    $recipients = $recipientStatement->get_result()->fetch_all(MYSQLI_ASSOC);
    $recipientStatement->close();
    $title = match ($event) {
        'assignment_deadline_changed' => 'Assignment deadline changed',
        default => 'New assignment published',
    };
    $message = match ($event) {
        'assignment_deadline_changed' => 'The deadline for "' . $assignment['title'] . '" has changed.',
        default => '"' . $assignment['title'] . '" has been published.',
    };
    $dedupeKey = 'assignment:' . $assignmentId . ':' . $event;
    if ($event === 'assignment_deadline_changed') {
        $dedupeKey .= ':' . hash('sha256', (string) $assignment['deadline_at']);
    }
    foreach ($recipients as $recipient) {
        notification_service_create_once(
            $db, $institutionId, (int) $recipient['id'], (int) $recipient['student_id'],
            'class_update', $title, $message, 'assignment', $assignmentId,
            $dedupeKey
        );
    }
}

function assignment_notify_evaluation(
    mysqli $db,
    int $institutionId,
    int $submissionId,
    string $event
): void {
    $statement = $db->prepare(
        'SELECT sub.student_id, sub.assignment_id, a.title, u.id AS recipient_user_id
         FROM assignment_submissions sub
         JOIN assignment_work a
           ON a.institution_id = sub.institution_id AND a.id = sub.assignment_id
         JOIN users u
           ON u.institution_id = sub.institution_id AND u.student_id = sub.student_id
         WHERE sub.institution_id = ? AND sub.id = ? LIMIT 1'
    );
    $statement->bind_param('ii', $institutionId, $submissionId);
    $statement->execute();
    $row = $statement->get_result()->fetch_assoc();
    $statement->close();
    if (!is_array($row)) {
        return;
    }
    $title = $event === 'returned' ? 'Assignment returned for correction' : 'Assignment evaluated';
    $message = $event === 'returned'
        ? 'Your submission for "' . $row['title'] . '" was returned for correction.'
        : 'Your submission for "' . $row['title'] . '" has been evaluated.';
    notification_service_create_once(
        $db, $institutionId, (int) $row['recipient_user_id'], (int) $row['student_id'],
        'system', $title, $message, 'assignment_submission', $submissionId,
        'assignment_submission:' . $submissionId . ':' . $event
    );
}

function assignment_submission_files(mysqli $db, int $institutionId, int $submissionId): array
{
    $statement = $db->prepare(
        'SELECT * FROM assignment_submission_files
         WHERE institution_id = ? AND submission_id = ? ORDER BY id'
    );
    $statement->bind_param('ii', $institutionId, $submissionId);
    $statement->execute();
    $files = $statement->get_result()->fetch_all(MYSQLI_ASSOC);
    $statement->close();
    return $files;
}

function assignment_evaluation_events(mysqli $db, int $institutionId, int $submissionId): array
{
    $statement = $db->prepare(
        'SELECT h.*, u.full_name AS actor_name
         FROM assignment_evaluation_history h
         LEFT JOIN users u ON u.institution_id = h.institution_id AND u.id = h.actor_user_id
         WHERE h.institution_id = ? AND h.submission_id = ?
         ORDER BY h.created_at, h.id'
    );
    $statement->bind_param('ii', $institutionId, $submissionId);
    $statement->execute();
    $events = $statement->get_result()->fetch_all(MYSQLI_ASSOC);
    $statement->close();
    return $events;
}

function assignment_submissions(
    mysqli $db,
    int $institutionId,
    int $assignmentId,
    array $filters = []
): array {
    $status = (string) ($filters['status'] ?? '');
    $targetGroupId = filter_var($filters['target_group_id'] ?? null, FILTER_VALIDATE_INT);
    $targetGroupId = $targetGroupId !== false && $targetGroupId > 0 ? (int) $targetGroupId : null;
    $sql = 'SELECT sub.*, s.full_name, s.student_code,
                   u.full_name AS evaluator_name,
                   (sub.attempt_number = (
                       SELECT MAX(latest.attempt_number) FROM assignment_submissions latest
                       WHERE latest.institution_id = sub.institution_id
                         AND latest.assignment_id = sub.assignment_id
                         AND latest.student_id = sub.student_id
                   )) AS is_latest_attempt
         FROM assignment_submissions sub
         JOIN assignment_work a
           ON a.institution_id = sub.institution_id AND a.id = sub.assignment_id
         JOIN students s ON s.institution_id = sub.institution_id AND s.id = sub.student_id
         LEFT JOIN users u ON u.institution_id = sub.institution_id AND u.id = sub.evaluated_by
         WHERE sub.institution_id = ? AND sub.assignment_id = ?
        ';
    $types = 'ii';
    $params = [$institutionId, $assignmentId];
    if (in_array($status, ['submitted', 'evaluated', 'returned'], true)) {
        $sql .= ' AND sub.submission_status = ?';
        $types .= 's';
        $params[] = $status;
    }
    if ($targetGroupId !== null) {
        $sql .= ' AND EXISTS (
            SELECT 1
            FROM student_enrolments e
            JOIN student_enrolment_placements p
              ON p.institution_id = e.institution_id
             AND p.student_enrolment_id = e.id
             AND p.student_id = e.student_id
             AND p.academic_year_id = e.academic_year_id
             AND p.effective_at <= sub.submitted_at
             AND p.id = (
                 SELECT p2.id FROM student_enrolment_placements p2
                 WHERE p2.institution_id = e.institution_id
                   AND p2.student_enrolment_id = e.id
                   AND p2.student_id = e.student_id
                   AND p2.effective_at <= sub.submitted_at
                 ORDER BY p2.effective_at DESC, p2.id DESC LIMIT 1
             )
            JOIN academic_groups student_group
              ON student_group.institution_id = p.institution_id
             AND student_group.academic_year_id = p.academic_year_id
             AND student_group.id = p.academic_group_id
            JOIN assignment_targets t
              ON t.institution_id = a.institution_id
             AND t.assignment_id = a.id
             AND t.academic_year_id = a.academic_year_id
             AND t.academic_group_id = ?
            JOIN academic_groups target_group
              ON target_group.institution_id = t.institution_id
             AND target_group.academic_year_id = t.academic_year_id
             AND target_group.id = t.academic_group_id
            WHERE e.institution_id = sub.institution_id
              AND e.student_id = sub.student_id
              AND e.academic_year_id = a.academic_year_id
              AND (
                  target_group.id = student_group.id
                  OR (student_group.group_type = \'section\' AND target_group.group_type = \'class\'
                      AND target_group.class_id = student_group.class_id)
                  OR (student_group.group_type = \'batch\' AND target_group.group_type = \'course\'
                      AND target_group.course_id = student_group.course_id)
              )
        )';
        $types .= 'i';
        $params[] = $targetGroupId;
    }
    $sql .= ' ORDER BY sub.submitted_at DESC, sub.attempt_number DESC';
    $statement = $db->prepare($sql);
    $statement->bind_param($types, ...$params);
    $statement->execute();
    $rows = $statement->get_result()->fetch_all(MYSQLI_ASSOC);
    $statement->close();
    foreach ($rows as &$row) {
        $row['files'] = assignment_submission_files($db, $institutionId, (int) $row['id']);
        $row['evaluation_history'] = assignment_evaluation_events(
            $db,
            $institutionId,
            (int) $row['id']
        );
    }
    unset($row);
    return $rows;
}

function assignment_analytics(
    mysqli $db,
    int $institutionId,
    int $assignmentId
): array {
    $assignment = assignment_get($db, $institutionId, $assignmentId);
    if (!is_array($assignment)) {
        throw new OutOfBoundsException('The assignment is unavailable.');
    }
    $statement = $db->prepare(
        'SELECT
            COUNT(*) AS attempt_count,
            COUNT(DISTINCT student_id) AS submitted_count,
            SUM(CASE WHEN is_late = 1 THEN 1 ELSE 0 END) AS late_count,
            SUM(CASE WHEN submission_status = \'evaluated\' THEN 1 ELSE 0 END) AS evaluated_count,
            SUM(CASE WHEN submission_status = \'returned\' THEN 1 ELSE 0 END) AS returned_count,
            AVG(CASE WHEN submission_status = \'evaluated\' THEN obtained_marks ELSE NULL END) AS average_marks
         FROM assignment_submissions
         WHERE institution_id = ? AND assignment_id = ?'
    );
    $statement->bind_param('ii', $institutionId, $assignmentId);
    $statement->execute();
    $row = $statement->get_result()->fetch_assoc();
    $statement->close();
    $assignedStatement = $db->prepare(
        'SELECT COUNT(DISTINCT s.id)
         FROM students s
         JOIN student_enrolments e
           ON e.institution_id = s.institution_id AND e.student_id = s.id
          AND e.academic_year_id = ?
          AND e.enrolment_status IN (\'enrolled\',\'active\')
         JOIN student_enrolment_placements p
           ON p.institution_id = e.institution_id
          AND p.student_enrolment_id = e.id
          AND p.academic_year_id = e.academic_year_id
          AND p.student_id = e.student_id
          AND p.effective_at <= CURRENT_TIMESTAMP
          AND p.id = (
              SELECT p2.id FROM student_enrolment_placements p2
              WHERE p2.institution_id = e.institution_id
                AND p2.student_enrolment_id = e.id
                AND p2.student_id = e.student_id
                AND p2.effective_at <= CURRENT_TIMESTAMP
              ORDER BY p2.effective_at DESC, p2.id DESC LIMIT 1
          )
         JOIN academic_groups student_group
           ON student_group.institution_id = p.institution_id
          AND student_group.academic_year_id = p.academic_year_id
          AND student_group.id = p.academic_group_id
         JOIN assignment_targets t
           ON t.institution_id = s.institution_id
          AND t.assignment_id = ?
          AND t.academic_year_id = p.academic_year_id
         JOIN academic_groups target_group
           ON target_group.institution_id = t.institution_id
          AND target_group.academic_year_id = t.academic_year_id
          AND target_group.id = t.academic_group_id
         WHERE s.institution_id = ?
           AND s.status IN (\'admitted\',\'active\')
           AND (
               target_group.id = student_group.id
               OR (student_group.group_type = \'section\' AND target_group.group_type = \'class\'
                   AND target_group.class_id = student_group.class_id)
               OR (student_group.group_type = \'batch\' AND target_group.group_type = \'course\'
                   AND target_group.course_id = student_group.course_id)
           )'
    );
    $yearId = (int) $assignment['academic_year_id'];
    $assignedStatement->bind_param('iii', $yearId, $assignmentId, $institutionId);
    $assignedStatement->execute();
    $totalAssigned = (int) $assignedStatement->get_result()->fetch_row()[0];
    $assignedStatement->close();
    $submittedCount = (int) ($row['submitted_count'] ?? 0);
    return [
        'total_assigned' => $totalAssigned,
        'submitted_count' => $submittedCount,
        'pending_count' => max(0, $totalAssigned - $submittedCount),
        'late_count' => (int) ($row['late_count'] ?? 0),
        'returned_count' => (int) ($row['returned_count'] ?? 0),
        'evaluated_count' => (int) ($row['evaluated_count'] ?? 0),
        'average_marks' => $row['average_marks'] !== null ? (float) $row['average_marks'] : null,
    ];
}

function assignment_evaluate(
    mysqli $db,
    int $institutionId,
    int $submissionId,
    array $values
): void {
    if (!assignment_author_can_evaluate($db, $institutionId)) {
        throw new RuntimeException('You cannot evaluate submissions.');
    }
    $action = (string) ($values['action'] ?? 'evaluated');
    if (!in_array($action, ['evaluated','returned'], true)) {
        throw new InvalidArgumentException('The evaluation action is invalid.');
    }
    $user = current_user();
    $actorId = institution_audit_actor_user_id((int) ($user['id'] ?? 0));
    $db->begin_transaction();
    try {
        $lookup = $db->prepare(
            'SELECT assignment_id FROM assignment_submissions
             WHERE institution_id = ? AND id = ? LIMIT 1'
        );
        $lookup->bind_param('ii', $institutionId, $submissionId);
        $lookup->execute();
        $assignmentId = $lookup->get_result()->fetch_column();
        $lookup->close();
        if ($assignmentId === false) {
            throw new OutOfBoundsException('The submission is unavailable.');
        }
        $assignmentLock = $db->prepare(
            'SELECT max_marks FROM assignment_work
             WHERE institution_id = ? AND id = ? LIMIT 1 FOR UPDATE'
        );
        $assignmentLock->bind_param('ii', $institutionId, $assignmentId);
        $assignmentLock->execute();
        $assignment = $assignmentLock->get_result()->fetch_assoc();
        $assignmentLock->close();
        if (!is_array($assignment)) {
            throw new OutOfBoundsException('The assignment is unavailable.');
        }
        $statement = $db->prepare(
            'SELECT * FROM assignment_submissions
             WHERE institution_id = ? AND id = ? LIMIT 1 FOR UPDATE'
        );
        $statement->bind_param('ii', $institutionId, $submissionId);
        $statement->execute();
        $submission = $statement->get_result()->fetch_assoc();
        $statement->close();
        if (!is_array($submission)) {
            throw new OutOfBoundsException('The submission is unavailable.');
        }
        $latestStatement = $db->prepare(
            'SELECT MAX(attempt_number) FROM assignment_submissions
             WHERE institution_id = ? AND assignment_id = ? AND student_id = ?'
        );
        $latestAssignmentId = (int) $assignmentId;
        $latestStudentId = (int) $submission['student_id'];
        $latestStatement->bind_param(
            'iii',
            $institutionId,
            $latestAssignmentId,
            $latestStudentId
        );
        $latestStatement->execute();
        $latestAttempt = (int) $latestStatement->get_result()->fetch_column();
        $latestStatement->close();
        if ((int) $submission['attempt_number'] !== $latestAttempt
            || $submission['submission_status'] !== 'submitted') {
            throw new DomainException('Only the latest submitted attempt can be evaluated.');
        }
        $feedback = trim((string) ($values['feedback'] ?? ''));
        if (mb_strlen($feedback, 'UTF-8') > 10000) {
            throw new InvalidArgumentException('The feedback is too long.');
        }
        $marks = null;
        if ($action === 'evaluated') {
            $marks = filter_var($values['obtained_marks'] ?? null, FILTER_VALIDATE_FLOAT);
            if ($marks === false || (float) $marks < 0
                || (float) $marks > (float) $assignment['max_marks']) {
                throw new InvalidArgumentException('Obtained marks must be within the allowed range.');
            }
        }
        $update = $db->prepare(
            "UPDATE assignment_submissions
             SET submission_status = ?, obtained_marks = ?, feedback = ?,
                 evaluated_by = ?, evaluated_at = CURRENT_TIMESTAMP,
                 returned_at = CASE WHEN ? = 'returned' THEN CURRENT_TIMESTAMP ELSE NULL END
             WHERE institution_id = ? AND id = ?"
        );
        $update->bind_param(
            'sdsisii',
            $action, $marks, $feedback, $actorId, $action,
            $institutionId, $submissionId
        );
        $update->execute();
        $update->close();
        $history = $db->prepare(
            'INSERT INTO assignment_evaluation_history
             (institution_id, submission_id, action, obtained_marks, feedback, actor_user_id)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $history->bind_param(
            'iisisi',
            $institutionId, $submissionId, $action, $marks, $feedback, $actorId
        );
        $history->execute();
        $history->close();
        write_audit_log(
            $db, $institutionId, $actorId, $user['user_type'],
            $action, 'assignment_submission', (string) $submissionId, null,
            ['obtained_marks' => $marks, 'feedback' => $feedback]
        );
        $db->commit();
    } catch (Throwable $exception) {
        $db->rollback();
        throw $exception;
    }
}
