<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/audit-service.php';
require_once __DIR__ . '/notification-service.php';
require_once __DIR__ . '/student-portal-service.php';

function study_material_schema_ready(mysqli $db): bool
{
    $tables = ['study_materials', 'study_material_targets',
        'study_material_reading_sessions', 'study_material_reading_events'];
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

function study_material_student_placement(mysqli $db, int $institutionId, int $studentId): ?array
{
    $context = student_portal_current_context($db);
    if (!is_array($context) || (int) $context['institution_id'] !== $institutionId
        || (int) $context['student_id'] !== $studentId) {
        return null;
    }
    if (is_array($context['placement'])) {
        return $context['placement'];
    }

    $statement = $db->prepare(
        "SELECT g.academic_year_id, g.id AS academic_group_id, g.group_type
         FROM students s
         JOIN academic_groups g
           ON g.institution_id = s.institution_id
          AND g.academic_year_id = s.academic_year_id
         WHERE s.institution_id = ? AND s.id = ?
           AND s.academic_year_id IS NOT NULL
           AND (
               (g.group_type = 'batch' AND g.course_id = s.course_id
                 AND g.batch_id = s.batch_id AND s.batch_id IS NOT NULL)
               OR (g.group_type = 'class' AND g.class_id = s.class_id
                 AND s.class_id IS NOT NULL)
               OR (g.group_type = 'course' AND g.course_id = s.course_id
                 AND s.course_id IS NOT NULL)
           )
         ORDER BY CASE g.group_type
             WHEN 'batch' THEN 0
             WHEN 'class' THEN 1
             ELSE 2
         END, g.id
         LIMIT 1"
    );
    $statement->bind_param('ii', $institutionId, $studentId);
    $statement->execute();
    $placement = $statement->get_result()->fetch_assoc();
    $statement->close();
    if (!is_array($placement)) {
        return null;
    }
    $placement['academic_year_id'] = (int) $placement['academic_year_id'];
    $placement['academic_group_id'] = (int) $placement['academic_group_id'];
    return $placement;
}

function study_material_author_can_manage(mysqli $db, int $institutionId): bool
{
    $user = current_user();
    if ($user === null || (int) $user['institution_id'] !== $institutionId) {
        return false;
    }
    if (in_array($user['user_type'], ['admin', 'super_admin'], true)) {
        return true;
    }
    return user_has_compatible_permission('study_materials.manage', 'staff.manage')
        || user_has_permission('study_materials.create')
        || user_has_permission('study_materials.edit');
}

function study_material_instructor_id(mysqli $db, int $institutionId, int $userId): ?int
{
    $statement = $db->prepare(
        'SELECT id FROM instructors
         WHERE institution_id = ? AND user_id = ? AND status = \'active\'
         LIMIT 1'
    );
    $statement->bind_param('ii', $institutionId, $userId);
    $statement->execute();
    $id = $statement->get_result()->fetch_column();
    $statement->close();
    return $id === false ? null : (int) $id;
}

function study_material_store_upload(array $upload, int $institutionId): array
{
    if (!isset($upload['error'], $upload['tmp_name'], $upload['name'], $upload['size'])
        || (int) $upload['error'] !== UPLOAD_ERR_OK
        || !is_uploaded_file((string) $upload['tmp_name'])) {
        throw new InvalidArgumentException('Choose a valid study material file.');
    }
    $size = (int) $upload['size'];
    if ($size < 1 || $size > 25 * 1024 * 1024) {
        throw new InvalidArgumentException('Choose a file no larger than 25 MB.');
    }
    $originalName = basename((string) $upload['name']);
    $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file((string) $upload['tmp_name']);
    $allowed = [
        'pdf' => ['application/pdf'],
        'doc' => ['application/msword'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                   'application/zip'],
        'ppt' => ['application/vnd.ms-powerpoint'],
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation',
                   'application/zip'],
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png' => ['image/png'],
        'txt' => ['text/plain'],
    ];
    if (!isset($allowed[$extension])
        || !is_string($mime)
        || !in_array($mime, $allowed[$extension], true)) {
        throw new InvalidArgumentException('The file type is not permitted.');
    }
    $directory = APP_ROOT . DIRECTORY_SEPARATOR . 'storage'
        . DIRECTORY_SEPARATOR . 'study-materials';
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('Private study material storage could not be created.');
    }
    $key = bin2hex(random_bytes(32));
    $destination = $directory . DIRECTORY_SEPARATOR . $key . '.' . $extension;
    if (!move_uploaded_file((string) $upload['tmp_name'], $destination)) {
        throw new RuntimeException('The study material could not be stored.');
    }
    chmod($destination, 0600);
    return [
        'original_filename' => mb_substr($originalName, 0, 255, 'UTF-8'),
        'storage_path' => 'storage/study-materials/' . $key . '.' . $extension,
        'mime_type' => $mime,
        'file_extension' => $extension,
        'file_size_bytes' => $size,
    ];
}

function study_material_resolve_file(array $material): ?array
{
    $relative = str_replace('\\', '/', (string) $material['storage_path']);
    if (preg_match('#^storage/study-materials/[a-f0-9]{64}\.[a-z0-9]{1,10}$#D', $relative) !== 1) {
        return null;
    }
    $root = realpath(APP_ROOT . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'study-materials');
    $path = APP_ROOT . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    $real = realpath($path);
    if ($root === false || $real === false || !str_starts_with($real, rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) {
        return null;
    }
    return ['path' => $real, 'mime' => (string) $material['mime_type']];
}

function study_material_create(mysqli $db, int $institutionId, array $values, array $upload, array $targets): int
{
    $user = current_user();
    if (!study_material_author_can_manage($db, $institutionId) || $user === null) {
        throw new RuntimeException('You cannot publish study materials.');
    }
    $stored = study_material_store_upload($upload, $institutionId);
    $title = trim((string) $values['title']);
    if ($title === '' || mb_strlen($title, 'UTF-8') > 220
        || mb_strlen((string) $values['description'], 'UTF-8') > 5000
        || $targets === []) {
        throw new InvalidArgumentException('Provide a title and at least one target audience.');
    }
    $description = trim((string) $values['description']);
    $category = trim((string) $values['category']);
    if ($category === '' || mb_strlen($category, 'UTF-8') > 80) {
        $category = 'document';
    }
    $status = (string) $values['status'];
    if (!in_array($status, ['draft','published','unpublished','archived'], true)) {
        $status = 'draft';
    }
    $academicYearId = filter_var($values['academic_year_id'] ?? null, FILTER_VALIDATE_INT);
    $academicYearId = $academicYearId !== false ? (int) $academicYearId : null;
    $subjectId = filter_var($values['subject_id'] ?? null, FILTER_VALIDATE_INT);
    $subjectId = $subjectId !== false ? (int) $subjectId : null;
    $publishedAt = $status === 'published' ? date('Y-m-d H:i:s') : null;
    $expiresAt = isset($values['expires_at']) && preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}/', (string) $values['expires_at']) === 1
        ? str_replace('T', ' ', substr((string) $values['expires_at'], 0, 16) . ':00')
        : null;
    $actorId = institution_audit_actor_user_id((int) $user['id']);
    $uploaderInstructorId = $actorId === null
        ? null
        : study_material_instructor_id($db, $institutionId, $actorId);

    $db->begin_transaction();
    try {
        $statement = $db->prepare(
            'INSERT INTO study_materials
             (institution_id, academic_year_id, subject_id, title, description, category,
              original_filename, storage_path, mime_type, file_extension, file_size_bytes,
              uploaded_by, uploader_instructor_id, status, published_at, expires_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $statement->bind_param(
            'iiisssssssiiisss',
            $institutionId, $academicYearId, $subjectId, $title, $description, $category,
            $stored['original_filename'], $stored['storage_path'], $stored['mime_type'],
            $stored['file_extension'], $stored['file_size_bytes'], $actorId,
            $uploaderInstructorId, $status, $publishedAt, $expiresAt
        );
        $statement->execute();
        $materialId = (int) $statement->insert_id;
        $statement->close();
        $targetStatement = $db->prepare(
            'INSERT INTO study_material_targets
             (institution_id, material_id, academic_year_id, academic_group_id, subject_id)
             VALUES (?, ?, ?, ?, ?)'
        );
        foreach ($targets as $target) {
            $yearId = (int) $target['academic_year_id'];
            $groupId = (int) $target['academic_group_id'];
            $targetSubjectId = $target['subject_id'] !== null
                ? (int) $target['subject_id']
                : $subjectId;
            $targetStatement->bind_param(
                'iiiii',
                $institutionId, $materialId, $yearId, $groupId, $targetSubjectId
            );
            $targetStatement->execute();
        }
        $targetStatement->close();
        write_audit_log(
            $db, $institutionId, $actorId, $user['user_type'],
            'create', 'study_material', (string) $materialId, null,
            ['title' => $title, 'status' => $status]
        );
        $db->commit();
        if ($status === 'published') {
            study_material_notify_students($db, $institutionId, $materialId, $title);
        }
        return $materialId;
    } catch (Throwable $exception) {
        $db->rollback();
        @unlink(APP_ROOT . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $stored['storage_path']));
        throw $exception;
    }
}

function study_material_notify_students(mysqli $db, int $institutionId, int $materialId, string $title): void
{
    $statement = $db->prepare(
        "SELECT DISTINCT u.id AS user_id, s.id AS student_id
         FROM study_material_targets t
         JOIN student_enrolments e
           ON e.institution_id = t.institution_id
          AND e.academic_year_id = t.academic_year_id
          AND e.enrolment_status IN ('enrolled','active')
         JOIN student_enrolment_placements p
           ON p.institution_id = e.institution_id
          AND p.student_id = e.student_id
          AND p.student_enrolment_id = e.id
          AND p.academic_year_id = e.academic_year_id
          AND p.academic_group_id = t.academic_group_id
          AND p.effective_at <= CURRENT_TIMESTAMP
         JOIN users u
           ON u.institution_id = e.institution_id
          AND u.student_id = e.student_id
          AND u.user_type = 'student' AND u.status = 'active'
         JOIN students s
           ON s.institution_id = e.institution_id AND s.id = e.student_id
         WHERE t.institution_id = ? AND t.material_id = ?"
    );
    $statement->bind_param('ii', $institutionId, $materialId);
    $statement->execute();
    $recipients = $statement->get_result()->fetch_all(MYSQLI_ASSOC);
    $statement->close();
    foreach ($recipients as $recipient) {
        notification_service_create_once(
            $db,
            $institutionId,
            (int) $recipient['user_id'],
            (int) $recipient['student_id'],
            'system',
            'New study material',
            $title,
            'study_material',
            $materialId,
            'study_material:' . $materialId . ':published:' . $recipient['student_id']
        );
    }
}

function study_material_student_list(mysqli $db, int $institutionId, int $studentId, array $filters = []): array
{
    $placement = study_material_student_placement($db, $institutionId, $studentId);
    if (!is_array($placement)) {
        return [];
    }
    $yearId = (int) $placement['academic_year_id'];
    $groupId = (int) $placement['academic_group_id'];
    $search = trim((string) ($filters['search'] ?? ''));
    $subjectId = filter_var($filters['subject_id'] ?? null, FILTER_VALIDATE_INT);
    $subjectId = $subjectId !== false && $subjectId > 0 ? (int) $subjectId : null;
    $type = trim((string) ($filters['type'] ?? ''));
    $typeConditions = [
        'pdf' => "m.file_extension = 'pdf'",
        'documents' => "m.file_extension IN ('doc','docx','txt')",
        'presentations' => "m.file_extension IN ('ppt','pptx')",
        'images' => "m.file_extension IN ('jpg','jpeg','png')",
    ];
    $where = "m.institution_id = ? AND m.status = 'published'
              AND (m.expires_at IS NULL OR m.expires_at >= CURRENT_TIMESTAMP)
              AND EXISTS (
                  SELECT 1 FROM study_material_targets t
                  WHERE t.institution_id = m.institution_id
                    AND t.material_id = m.id
                    AND t.academic_year_id = ?
                    AND (
                        t.academic_group_id = ?
                        OR EXISTS (
                            SELECT 1
                            FROM academic_groups student_group
                            JOIN academic_groups target_group
                              ON target_group.institution_id = student_group.institution_id
                             AND target_group.academic_year_id = student_group.academic_year_id
                             AND target_group.class_id = student_group.class_id
                            WHERE student_group.institution_id = t.institution_id
                              AND student_group.academic_year_id = t.academic_year_id
                              AND student_group.id = ?
                              AND student_group.group_type = 'section'
                              AND target_group.id = t.academic_group_id
                              AND target_group.group_type = 'class'
                        )
                        OR EXISTS (
                            SELECT 1
                            FROM academic_groups student_group
                            JOIN academic_groups target_group
                              ON target_group.institution_id = student_group.institution_id
                             AND target_group.academic_year_id = student_group.academic_year_id
                             AND target_group.course_id = student_group.course_id
                            WHERE student_group.institution_id = t.institution_id
                              AND student_group.academic_year_id = t.academic_year_id
                              AND student_group.id = ?
                              AND student_group.group_type = 'batch'
                              AND target_group.id = t.academic_group_id
                              AND target_group.group_type = 'course'
                        )
                    )
                    AND (
                        t.subject_id IS NULL
                        OR EXISTS (
                            SELECT 1
                            FROM teacher_subject_assignments tsa
                            WHERE tsa.institution_id = t.institution_id
                              AND tsa.academic_year_id = t.academic_year_id
                              AND tsa.subject_id = t.subject_id
                              AND tsa.status = 'active'
                              AND tsa.academic_group_id IN (?, t.academic_group_id)
                        )
                    )
              )";
    $params = [
        $institutionId, $studentId,
        $institutionId, $yearId, $groupId, $groupId, $groupId,
        $groupId
    ];
    $types = 'iiiiiiii';
    if ($search !== '') {
        $where .= ' AND m.title LIKE ?';
        $params[] = '%' . $search . '%';
        $types .= 's';
    }
    if ($subjectId !== null) {
        $where .= ' AND m.subject_id = ?';
        $params[] = $subjectId;
        $types .= 'i';
    }
    if (isset($typeConditions[$type])) {
        $where .= ' AND ' . $typeConditions[$type];
    }
    $sql = "SELECT m.*, s.name AS subject_name,
                   COALESCE(i.full_name, u.full_name) AS uploader_name,
                   COALESCE(agg.active_seconds, 0) AS active_seconds,
                   COALESCE(agg.max_page, 0) AS max_page,
                   COALESCE(agg.session_count, 0) AS session_count,
                   agg.last_accessed
            FROM study_materials m
            LEFT JOIN subjects s
              ON s.institution_id = m.institution_id AND s.id = m.subject_id
            LEFT JOIN users u
              ON u.institution_id = m.institution_id AND u.id = m.uploaded_by
            LEFT JOIN instructors i
              ON i.institution_id = m.institution_id AND i.id = m.uploader_instructor_id
            LEFT JOIN (
                SELECT institution_id, material_id, student_id,
                       SUM(active_seconds) AS active_seconds,
                       MAX(max_page) AS max_page,
                       COUNT(*) AS session_count,
                       MAX(COALESCE(ended_at, updated_at)) AS last_accessed
                FROM study_material_reading_sessions
                WHERE institution_id = ? AND student_id = ?
                GROUP BY institution_id, material_id, student_id
            ) agg ON agg.institution_id = m.institution_id
                  AND agg.material_id = m.id
            WHERE {$where}
            ORDER BY m.published_at DESC, m.id DESC";
    $statement = $db->prepare($sql);
    $statement->bind_param($types, ...$params);
    $statement->execute();
    $rows = $statement->get_result()->fetch_all(MYSQLI_ASSOC);
    $statement->close();
    return $rows;
}

function study_material_authorized_for_student(mysqli $db, int $institutionId, int $studentId, int $materialId): ?array
{
    $placement = study_material_student_placement($db, $institutionId, $studentId);
    if (!is_array($placement)) {
        return null;
    }
    $yearId = (int) $placement['academic_year_id'];
    $groupId = (int) $placement['academic_group_id'];
    $statement = $db->prepare(
        "SELECT m.*
         FROM study_materials m
         WHERE m.institution_id = ? AND m.id = ? AND m.status = 'published'
           AND (m.expires_at IS NULL OR m.expires_at >= CURRENT_TIMESTAMP)
           AND EXISTS (
               SELECT 1 FROM study_material_targets t
               WHERE t.institution_id = m.institution_id
                 AND t.material_id = m.id
                   AND t.academic_year_id = ?
                   AND (
                       t.academic_group_id = ?
                       OR EXISTS (
                           SELECT 1
                           FROM academic_groups student_group
                           JOIN academic_groups target_group
                             ON target_group.institution_id = student_group.institution_id
                            AND target_group.academic_year_id = student_group.academic_year_id
                            AND target_group.class_id = student_group.class_id
                           WHERE student_group.institution_id = t.institution_id
                             AND student_group.academic_year_id = t.academic_year_id
                             AND student_group.id = ?
                             AND student_group.group_type = 'section'
                             AND target_group.id = t.academic_group_id
                             AND target_group.group_type = 'class'
                       )
                       OR EXISTS (
                           SELECT 1
                           FROM academic_groups student_group
                           JOIN academic_groups target_group
                             ON target_group.institution_id = student_group.institution_id
                            AND target_group.academic_year_id = student_group.academic_year_id
                            AND target_group.course_id = student_group.course_id
                           WHERE student_group.institution_id = t.institution_id
                             AND student_group.academic_year_id = t.academic_year_id
                             AND student_group.id = ?
                             AND student_group.group_type = 'batch'
                             AND target_group.id = t.academic_group_id
                             AND target_group.group_type = 'course'
                       )
                   )
           )
         LIMIT 1"
    );
    $statement->bind_param('iiiiii', $institutionId, $materialId, $yearId, $groupId, $groupId, $groupId);
    $statement->execute();
    $material = $statement->get_result()->fetch_assoc();
    $statement->close();
    return is_array($material) ? $material : null;
}

function study_material_close_reading_session(mysqli $db, int $institutionId, int $studentId, array $session): void
{
    $elapsed = (int) ($session['gap_seconds'] ?? PHP_INT_MAX);
    $delta = $elapsed >= 0 && $elapsed <= 35 ? $elapsed : 0;
    $sessionId = (int) $session['id'];
    $materialId = (int) $session['material_id'];
    $update = $db->prepare(
        "UPDATE study_material_reading_sessions
         SET active_seconds = active_seconds + ?,
             last_heartbeat_at = CURRENT_TIMESTAMP(6),
             status = 'closed',
             ended_at = CURRENT_TIMESTAMP(6)
         WHERE institution_id = ? AND student_id = ? AND id = ? AND status = 'active'"
    );
    $update->bind_param('iiii', $delta, $institutionId, $studentId, $sessionId);
    $update->execute();
    $update->close();

    $eventKey = bin2hex(random_bytes(32));
    $event = $db->prepare(
        "INSERT INTO study_material_reading_events
         (institution_id, session_id, student_id, material_id, event_type, event_key, active_seconds_delta)
         VALUES (?, ?, ?, ?, 'session_stop', ?, ?)"
    );
    $event->bind_param(
        'iiiisi',
        $institutionId,
        $sessionId,
        $studentId,
        $materialId,
        $eventKey,
        $delta
    );
    $event->execute();
    $event->close();
}

function study_material_reading_summary(
    mysqli $db,
    int $institutionId,
    int $studentId,
    int $materialId,
    string $sessionToken
): array {
    if (!preg_match('/^[a-f0-9]{64}$/D', $sessionToken)) {
        throw new InvalidArgumentException('Invalid reading session token.');
    }
    $sessionQuery = $db->prepare(
        'SELECT id, active_seconds, status
         FROM study_material_reading_sessions
         WHERE institution_id = ? AND student_id = ? AND material_id = ? AND session_token = ?
         LIMIT 1'
    );
    $sessionQuery->bind_param('iiis', $institutionId, $studentId, $materialId, $sessionToken);
    $sessionQuery->execute();
    $session = $sessionQuery->get_result()->fetch_assoc();
    $sessionQuery->close();
    if (!is_array($session)) {
        throw new OutOfBoundsException('The reading session is unavailable.');
    }

    $materialQuery = $db->prepare(
        'SELECT COALESCE(SUM(active_seconds), 0) AS total_seconds,
                COUNT(*) AS session_count,
                MAX(COALESCE(ended_at, updated_at, started_at)) AS last_accessed
         FROM study_material_reading_sessions
         WHERE institution_id = ? AND student_id = ? AND material_id = ?'
    );
    $materialQuery->bind_param('iii', $institutionId, $studentId, $materialId);
    $materialQuery->execute();
    $materialSummary = $materialQuery->get_result()->fetch_assoc();
    $materialQuery->close();

    $todayQuery = $db->prepare(
        "SELECT COALESCE(SUM(active_seconds_delta), 0)
         FROM study_material_reading_events
         WHERE institution_id = ? AND student_id = ? AND material_id = ?
           AND occurred_at >= CURRENT_DATE
           AND event_type IN ('heartbeat', 'session_stop')"
    );
    $todayQuery->bind_param('iii', $institutionId, $studentId, $materialId);
    $todayQuery->execute();
    $todaySeconds = (int) $todayQuery->get_result()->fetch_row()[0];
    $todayQuery->close();

    $allMaterialsQuery = $db->prepare(
        'SELECT COALESCE(SUM(active_seconds), 0)
         FROM study_material_reading_sessions
         WHERE institution_id = ? AND student_id = ?'
    );
    $allMaterialsQuery->bind_param('ii', $institutionId, $studentId);
    $allMaterialsQuery->execute();
    $allMaterialsSeconds = (int) $allMaterialsQuery->get_result()->fetch_row()[0];
    $allMaterialsQuery->close();

    return [
        'session_id' => (int) $session['id'],
        'session_seconds' => (int) $session['active_seconds'],
        'session_status' => (string) $session['status'],
        'total_seconds' => (int) $materialSummary['total_seconds'],
        'today_seconds' => $todaySeconds,
        'all_materials_seconds' => $allMaterialsSeconds,
        'session_count' => (int) $materialSummary['session_count'],
        'last_accessed' => $materialSummary['last_accessed'],
    ];
}

function study_material_start_session(
    mysqli $db,
    int $institutionId,
    int $studentId,
    int $materialId,
    bool $resumeOnly = false
): array
{
    $material = study_material_authorized_for_student($db, $institutionId, $studentId, $materialId);
    if ($material === null) {
        throw new OutOfBoundsException('The study material is unavailable.');
    }
    $db->begin_transaction();
    try {
        $studentLock = $db->prepare(
            'SELECT id FROM students WHERE institution_id = ? AND id = ? FOR UPDATE'
        );
        $studentLock->bind_param('ii', $institutionId, $studentId);
        $studentLock->execute();
        $studentExists = $studentLock->get_result()->fetch_row();
        $studentLock->close();
        if (!is_array($studentExists)) {
            throw new OutOfBoundsException('The student record is unavailable.');
        }

        $activeQuery = $db->prepare(
            "SELECT id, material_id, session_token,
                    COALESCE(TIMESTAMPDIFF(SECOND, last_heartbeat_at, CURRENT_TIMESTAMP(6)), 2147483647) AS gap_seconds
             FROM study_material_reading_sessions
             WHERE institution_id = ? AND student_id = ? AND status = 'active'
             ORDER BY started_at DESC, id DESC
             FOR UPDATE"
        );
        $activeQuery->bind_param('ii', $institutionId, $studentId);
        $activeQuery->execute();
        $activeSessions = $activeQuery->get_result()->fetch_all(MYSQLI_ASSOC);
        $activeQuery->close();

        if ($resumeOnly) {
            foreach ($activeSessions as $activeSession) {
                if ((int) $activeSession['material_id'] !== $materialId
                    && (int) $activeSession['gap_seconds'] >= 0
                    && (int) $activeSession['gap_seconds'] <= 35) {
                    throw new DomainException('Reading-time tracking is active for another study material.');
                }
            }
        }

        $reusable = null;
        foreach ($activeSessions as $activeSession) {
            if ((int) $activeSession['material_id'] === $materialId
                && (int) $activeSession['gap_seconds'] >= 0
                && (int) $activeSession['gap_seconds'] <= 35) {
                $reusable = $activeSession;
                break;
            }
        }
        foreach ($activeSessions as $activeSession) {
            if ($reusable === null || (int) $activeSession['id'] !== (int) $reusable['id']) {
                study_material_close_reading_session($db, $institutionId, $studentId, $activeSession);
            }
        }

        if ($reusable !== null) {
            $sessionId = (int) $reusable['id'];
            $token = (string) $reusable['session_token'];
        } else {
            $token = bin2hex(random_bytes(32));
            $statement = $db->prepare(
                'INSERT INTO study_material_reading_sessions
                 (institution_id, student_id, material_id, session_token, started_at, last_heartbeat_at)
                 VALUES (?, ?, ?, ?, CURRENT_TIMESTAMP(6), CURRENT_TIMESTAMP(6))'
            );
            $statement->bind_param('iiis', $institutionId, $studentId, $materialId, $token);
            $statement->execute();
            $sessionId = (int) $statement->insert_id;
            $statement->close();
            $eventKey = bin2hex(random_bytes(32));
            $event = $db->prepare(
                "INSERT INTO study_material_reading_events
                 (institution_id, session_id, student_id, material_id, event_type, event_key)
                 VALUES (?, ?, ?, ?, 'session_start', ?)"
            );
            $event->bind_param('iiiis', $institutionId, $sessionId, $studentId, $materialId, $eventKey);
            $event->execute();
            $event->close();
        }
        $db->commit();
    } catch (Throwable $exception) {
        $db->rollback();
        throw $exception;
    }

    return ['session_token' => $token] + study_material_reading_summary(
        $db,
        $institutionId,
        $studentId,
        $materialId,
        $token
    );
}

function study_material_heartbeat(
    mysqli $db,
    int $institutionId,
    int $studentId,
    int $materialId,
    string $token,
    string $eventKey,
    ?int $page,
    ?int $pageCount
): array
{
    if (!preg_match('/^[a-f0-9]{64}$/D', $token)) {
        throw new InvalidArgumentException('Invalid reading session token.');
    }
    if (!preg_match('/^[a-f0-9]{64}$/D', $eventKey)) {
        throw new InvalidArgumentException('Invalid heartbeat event key.');
    }
    $material = study_material_authorized_for_student($db, $institutionId, $studentId, $materialId);
    if ($material === null) {
        throw new OutOfBoundsException('The study material is unavailable.');
    }
    $db->begin_transaction();
    try {
        $statement = $db->prepare(
            "SELECT id,
                    COALESCE(TIMESTAMPDIFF(SECOND, last_heartbeat_at, CURRENT_TIMESTAMP(6)), 2147483647) AS gap_seconds
             FROM study_material_reading_sessions
             WHERE institution_id = ? AND student_id = ? AND material_id = ?
               AND session_token = ? AND status = 'active'
             LIMIT 1 FOR UPDATE"
        );
        $statement->bind_param('iiis', $institutionId, $studentId, $materialId, $token);
        $statement->execute();
        $session = $statement->get_result()->fetch_assoc();
        $statement->close();
        if (!is_array($session)) {
            throw new OutOfBoundsException('The reading session is invalid or expired.');
        }
        $gap = (int) $session['gap_seconds'];
        $gapExpired = $gap > 35;
        $delta = $gap >= 0 && $gap <= 35 ? $gap : 0;
        $update = $db->prepare(
            'UPDATE study_material_reading_sessions
             SET last_heartbeat_at = CURRENT_TIMESTAMP(6),
                 active_seconds = active_seconds + ?,
                 max_page = CASE WHEN ? IS NULL THEN max_page
                                 WHEN max_page IS NULL THEN ? ELSE GREATEST(max_page, ?) END,
                 page_count = COALESCE(?, page_count),
                 updated_at = CURRENT_TIMESTAMP
             WHERE id = ?'
        );
        $update->bind_param(
            'iiiiii',
            $delta, $page, $page, $page, $pageCount, $session['id']
        );
        $update->execute();
        $update->close();
        $event = $db->prepare(
            "INSERT INTO study_material_reading_events
             (institution_id, session_id, student_id, material_id, event_type, event_key,
              page_number, active_seconds_delta)
             VALUES (?, ?, ?, ?, 'heartbeat', ?, ?, ?)"
        );
        $event->bind_param(
            'iiiisii',
            $institutionId, $session['id'], $studentId, $materialId,
            $eventKey, $page, $delta
        );
        $event->execute();
        $event->close();
        $db->commit();
        return ['accepted' => true, 'gap_expired' => $gapExpired];
    } catch (mysqli_sql_exception $exception) {
        $db->rollback();
        if ((int) $exception->getCode() === 1062) {
            return ['accepted' => false, 'gap_expired' => false];
        }
        throw $exception;
    } catch (Throwable $exception) {
        $db->rollback();
        throw $exception;
    }
}

function study_material_stop_session(mysqli $db, int $institutionId, int $studentId, int $materialId, string $token): void
{
    if (!preg_match('/^[a-f0-9]{64}$/D', $token)) {
        return;
    }
    $db->begin_transaction();
    try {
        $statement = $db->prepare(
            "SELECT id, material_id,
                    COALESCE(TIMESTAMPDIFF(SECOND, last_heartbeat_at, CURRENT_TIMESTAMP(6)), 2147483647) AS gap_seconds
             FROM study_material_reading_sessions
             WHERE institution_id = ? AND student_id = ? AND material_id = ?
               AND session_token = ? AND status = 'active'
             LIMIT 1 FOR UPDATE"
        );
        $statement->bind_param('iiis', $institutionId, $studentId, $materialId, $token);
        $statement->execute();
        $session = $statement->get_result()->fetch_assoc();
        $statement->close();
        if (is_array($session)) {
            study_material_close_reading_session($db, $institutionId, $studentId, $session);
        }
        $db->commit();
    } catch (Throwable $exception) {
        $db->rollback();
        throw $exception;
    }
}

function study_material_record_download(mysqli $db, int $institutionId, int $studentId, int $materialId): void
{
    $eventKey = hash('sha256', 'download:' . $institutionId . ':' . $studentId . ':' . $materialId . ':' . date('Y-m-d'));
    $statement = $db->prepare(
        "INSERT INTO study_material_reading_events
         (institution_id, session_id, student_id, material_id, event_type, event_key)
         VALUES (?, NULL, ?, ?, 'download', ?)
         ON DUPLICATE KEY UPDATE id = id"
    );
    $statement->bind_param('iiis', $institutionId, $studentId, $materialId, $eventKey);
    $statement->execute();
    $statement->close();
}
