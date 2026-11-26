<?php
declare(strict_types=1);

require_once __DIR__ . '/academic-management-service.php';
require_once __DIR__ . '/attendance-reporting-service.php';
require_once __DIR__ . '/examination-results-service.php';
require_once __DIR__ . '/holiday-calendar-service.php';
require_once __DIR__ . '/timetable-management-service.php';

function student_portal_current_context(mysqli $db): ?array
{
    $user = current_user();
    if ($user === null || ($user['user_type'] ?? null) !== 'student') {
        return null;
    }

    $userId = (int) ($user['id'] ?? 0);
    $institutionId = (int) ($user['institution_id'] ?? 0);
    if ($userId < 1 || $institutionId < 1) {
        return null;
    }

    $statement = $db->prepare(
        "SELECT u.id AS user_id, u.institution_id, s.id AS student_id,
                s.student_code, s.full_name, s.photo_path, s.date_of_birth, s.gender, s.mobile,
                s.email, s.admission_date, s.status AS student_status,
                s.academic_year_id, s.course_id, s.class_id, s.batch_id,
                i.name AS institution_name
         FROM users u
         JOIN students s ON s.institution_id = u.institution_id AND s.id = u.student_id
         JOIN institutions i ON i.id = u.institution_id AND i.status = 'active'
         WHERE u.id = ? AND u.institution_id = ? AND u.user_type = 'student'
           AND u.status = 'active' AND s.status IN ('admitted','active')
         LIMIT 1"
    );
    $statement->bind_param('ii', $userId, $institutionId);
    $statement->execute();
    $context = $statement->get_result()->fetch_assoc();
    $statement->close();
    if (!is_array($context)) {
        return null;
    }

    foreach (['user_id', 'institution_id', 'student_id'] as $key) {
        $context[$key] = (int) $context[$key];
    }
    foreach (['academic_year_id', 'course_id', 'class_id', 'batch_id'] as $key) {
        $context[$key] = $context[$key] === null ? null : (int) $context[$key];
    }
    $context['academic_management_ready'] = academic_management_schema_ready($db);
    $academicConfiguration = $context['academic_management_ready']
        ? academic_management_configuration($db, $context['institution_id'])
        : null;
    $context['academic_model'] = is_array($academicConfiguration)
        ? $academicConfiguration['academic_model']
        : null;
    $context['academic_configuration_status'] = is_array($academicConfiguration)
        ? $academicConfiguration['academic_configuration_status']
        : null;
    $context['academic_available'] = is_array($academicConfiguration)
        && is_string($academicConfiguration['academic_model'])
        && $academicConfiguration['academic_configuration_status'] === 'configured';
    $context['placement'] = $context['academic_available']
        ? student_portal_current_placement($db, $context['institution_id'], $context['student_id'])
        : null;
    $context['guardians'] = student_portal_get_guardians(
        $db,
        $context['institution_id'],
        $context['student_id']
    );

    return $context;
}

function student_portal_current_placement(mysqli $db, int $institutionId, int $studentId): ?array
{
    $statement = $db->prepare(
        "SELECT e.academic_year_id, ay.name AS academic_year_name,
                ay.start_date AS academic_year_start, ay.end_date AS academic_year_end,
                p.academic_group_id, g.group_type,
                c.name AS class_name, section.name AS section_name,
                co.name AS course_name, term.name AS term_name, batch.name AS batch_name,
                p.roll_number
         FROM student_enrolments e
         JOIN student_enrolment_placements p
           ON p.institution_id = e.institution_id AND p.student_id = e.student_id
          AND p.student_enrolment_id = e.id AND p.academic_year_id = e.academic_year_id
         JOIN academic_groups g
           ON g.institution_id = p.institution_id AND g.academic_year_id = p.academic_year_id
          AND g.id = p.academic_group_id
         JOIN academic_years ay
           ON ay.institution_id = e.institution_id AND ay.id = e.academic_year_id
         LEFT JOIN classes c ON c.institution_id = g.institution_id AND c.id = g.class_id
         LEFT JOIN sections section
           ON section.institution_id = g.institution_id
          AND section.academic_year_id = g.academic_year_id
          AND section.class_id = g.class_id AND section.id = g.section_id
         LEFT JOIN courses co ON co.institution_id = g.institution_id AND co.id = g.course_id
         LEFT JOIN academic_terms term
           ON term.institution_id = g.institution_id AND term.academic_year_id = g.academic_year_id
          AND term.course_id = g.course_id AND term.id = g.academic_term_id
         LEFT JOIN batches batch
           ON batch.institution_id = g.institution_id AND batch.course_id = g.course_id
          AND batch.id = g.batch_id
         WHERE e.institution_id = ? AND e.student_id = ?
           AND e.enrolment_status IN ('enrolled','active')
           AND p.effective_at <= CURRENT_TIMESTAMP
           AND p.id = (
               SELECT p2.id FROM student_enrolment_placements p2
               WHERE p2.institution_id = e.institution_id AND p2.student_id = e.student_id
                 AND p2.student_enrolment_id = e.id AND p2.effective_at <= CURRENT_TIMESTAMP
               ORDER BY p2.effective_at DESC, p2.id DESC LIMIT 1
           )
         ORDER BY p.effective_at DESC, p.id DESC LIMIT 1"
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

function student_portal_get_guardians(mysqli $db, int $institutionId, int $studentId): array
{
    $statement = $db->prepare(
        "SELECT p.full_name, p.mobile, COALESCE(p.email, u.email) AS email,
                p.address_line1, p.address_line2, p.city, p.state, p.postal_code, p.country,
                psr.relationship_type, psr.is_primary
         FROM parent_student_relationships psr
         JOIN parents p ON p.institution_id = psr.institution_id AND p.id = psr.parent_id
         LEFT JOIN users u ON u.institution_id = p.institution_id AND u.id = p.user_id
         WHERE psr.institution_id = ? AND psr.student_id = ?
           AND psr.status = 'active' AND p.status = 'active'
         ORDER BY psr.is_primary DESC, psr.id
         LIMIT 5"
    );
    $statement->bind_param('ii', $institutionId, $studentId);
    $statement->execute();
    $guardians = $statement->get_result()->fetch_all(MYSQLI_ASSOC);
    $statement->close();
    return $guardians;
}

function student_portal_get_subjects(mysqli $db, array $context): array
{
    $placement = $context['placement'] ?? null;
    if (!is_array($placement)) {
        return [];
    }
    $institutionId = (int) $context['institution_id'];
    $yearId = (int) $placement['academic_year_id'];
    $groupId = (int) $placement['academic_group_id'];
    $statement = $db->prepare(
        "SELECT DISTINCT subject.id, subject.name, subject.code, instructor.full_name AS instructor_name
         FROM teacher_group_assignments tga
         JOIN teacher_subject_assignments tsa
           ON tsa.institution_id = tga.institution_id
          AND tsa.academic_year_id = tga.academic_year_id
          AND tsa.academic_group_id = tga.academic_group_id
          AND tsa.teacher_group_assignment_id = tga.id
         JOIN subjects subject
           ON subject.institution_id = tsa.institution_id AND subject.id = tsa.subject_id
         JOIN instructors instructor
           ON instructor.institution_id = tga.institution_id AND instructor.id = tga.instructor_id
         WHERE tga.institution_id = ? AND tga.academic_year_id = ?
           AND tga.academic_group_id = ? AND tga.status = 'active'
           AND tsa.status = 'active' AND subject.status = 'active'
         ORDER BY subject.name, subject.id"
    );
    $statement->bind_param('iii', $institutionId, $yearId, $groupId);
    $statement->execute();
    $subjects = $statement->get_result()->fetch_all(MYSQLI_ASSOC);
    $statement->close();
    return $subjects;
}

function student_portal_get_published_results(
    mysqli $db,
    array $context,
    int $page = 1,
    int $pageSize = 15
): array {
    $pageSize = min(max($pageSize, 1), 50);
    $institutionId = (int) $context['institution_id'];
    $studentId = (int) $context['student_id'];
    $statement = $db->prepare(
        "SELECT COUNT(*)
         FROM examination_results er
         JOIN examinations e
           ON e.institution_id = er.institution_id AND e.id = er.examination_id
         JOIN students s ON s.institution_id = er.institution_id AND s.id = er.student_id
         WHERE er.institution_id = ? AND er.student_id = ?
           AND e.results_published_at IS NOT NULL
           AND e.batch_id = s.batch_id AND e.academic_year_id = s.academic_year_id"
    );
    $statement->bind_param('ii', $institutionId, $studentId);
    $statement->execute();
    $total = (int) $statement->get_result()->fetch_row()[0];
    $statement->close();

    $totalPages = max(1, (int) ceil($total / $pageSize));
    $page = min(max($page, 1), $totalPages);
    $offset = ($page - 1) * $pageSize;
    $statement = $db->prepare(
        "SELECT e.id AS examination_id, e.name AS examination_name, e.exam_date,
                e.max_marks, er.marks_obtained, e.results_published_at,
                ay.name AS academic_year_name, co.name AS course_name
         FROM examination_results er
         JOIN examinations e
           ON e.institution_id = er.institution_id AND e.id = er.examination_id
         JOIN students s ON s.institution_id = er.institution_id AND s.id = er.student_id
         LEFT JOIN academic_years ay
           ON ay.institution_id = e.institution_id AND ay.id = e.academic_year_id
         LEFT JOIN courses co ON co.institution_id = e.institution_id AND co.id = e.course_id
         WHERE er.institution_id = ? AND er.student_id = ?
           AND e.results_published_at IS NOT NULL
           AND e.batch_id = s.batch_id AND e.academic_year_id = s.academic_year_id
         ORDER BY e.exam_date DESC, e.name, e.id
         LIMIT ? OFFSET ?"
    );
    $statement->bind_param('iiii', $institutionId, $studentId, $pageSize, $offset);
    $statement->execute();
    $results = $statement->get_result()->fetch_all(MYSQLI_ASSOC);
    $statement->close();
    foreach ($results as &$result) {
        if ($result['max_marks'] !== null) {
            $result['percentage'] = examination_results_percentage(
                (string) $result['marks_obtained'],
                (string) $result['max_marks']
            );
        } else {
            $result['percentage'] = null;
        }
    }
    unset($result);
    return [
        'items' => $results,
        'total' => $total,
        'page' => $page,
        'page_size' => $pageSize,
        'page_count' => $totalPages,
    ];
}

function student_portal_get_upcoming_examinations(
    mysqli $db,
    array $context,
    string $dateFrom,
    string $dateTo,
    int $limit = 10
): array {
    $batchId = (int) ($context['batch_id'] ?? 0);
    $placement = $context['placement'] ?? null;
    if ($batchId < 1 || !is_array($placement)) {
        return [];
    }
    $institutionId = (int) $context['institution_id'];
    $yearId = (int) $placement['academic_year_id'];
    $limit = min(max($limit, 1), 50);
    $statement = $db->prepare(
        "SELECT e.id, e.name, e.exam_date, e.start_time, e.end_time, e.description,
                e.results_published_at, e.max_marks,
                ay.name AS academic_year_name, co.name AS course_name,
                c.name AS class_name, batch.name AS batch_name
         FROM examinations e
         JOIN batches batch ON batch.institution_id = e.institution_id AND batch.id = e.batch_id
         JOIN classes c ON c.institution_id = batch.institution_id AND c.id = batch.class_id
         LEFT JOIN courses co ON co.institution_id = e.institution_id AND co.id = e.course_id
         LEFT JOIN academic_years ay
           ON ay.institution_id = e.institution_id AND ay.id = e.academic_year_id
         WHERE e.institution_id = ? AND e.batch_id = ? AND e.academic_year_id = ?
           AND e.exam_date BETWEEN ? AND ?
         ORDER BY e.exam_date, e.start_time, e.name, e.id
         LIMIT ?"
    );
    $statement->bind_param('iiissi', $institutionId, $batchId, $yearId, $dateFrom, $dateTo, $limit);
    $statement->execute();
    $examinations = $statement->get_result()->fetch_all(MYSQLI_ASSOC);
    $statement->close();
    return $examinations;
}

function student_portal_get_calendar_entries(
    mysqli $db,
    array $context,
    string $dateFrom,
    string $dateTo
): array {
    $items = holiday_calendar_get_entries(
        $db,
        (int) $context['institution_id'],
        $dateFrom,
        $dateTo,
        'student',
        false
    );
    foreach (student_portal_get_upcoming_examinations($db, $context, $dateFrom, $dateTo, 100) as $exam) {
        $items[] = [
            'id' => (int) $exam['id'],
            'type' => 'examination',
            'title' => (string) $exam['name'],
            'description' => (string) ($exam['description'] ?? ''),
            'start_date' => (string) $exam['exam_date'],
            'end_date' => (string) $exam['exam_date'],
            'start_time' => $exam['start_time'] === null ? null : substr((string) $exam['start_time'], 0, 5),
            'end_time' => $exam['end_time'] === null ? null : substr((string) $exam['end_time'], 0, 5),
            'venue' => trim(implode(' / ', array_filter([
                $exam['class_name'] ?? null,
                $exam['course_name'] ?? null,
                $exam['batch_name'] ?? null,
            ], static fn(mixed $value): bool => is_string($value) && trim($value) !== ''))),
            'category' => 'examination',
            'status' => $exam['results_published_at'] === null ? 'scheduled' : 'results_published',
            'visibility' => 'student',
        ];
    }
    usort($items, static function (array $first, array $second): int {
        $dateOrder = strcmp($first['start_date'], $second['start_date']);
        if ($dateOrder !== 0) {
            return $dateOrder;
        }
        return strcmp((string) ($first['start_time'] ?? ''), (string) ($second['start_time'] ?? ''));
    });
    return $items;
}

function student_portal_get_announcements(mysqli $db, array $context, int $limit = 50): array
{
    $limit = min(max($limit, 1), 100);
    $institutionId = (int) $context['institution_id'];
    $batchId = (int) ($context['batch_id'] ?? 0);
    $statement = $db->prepare(
        "SELECT a.id, a.title, a.message, a.publish_at, a.expires_at, a.created_at
         FROM announcements a
         WHERE a.institution_id = ? AND a.status = 'published'
           AND (a.publish_at IS NULL OR a.publish_at <= CURRENT_TIMESTAMP)
           AND (a.expires_at IS NULL OR a.expires_at >= CURRENT_TIMESTAMP)
           AND (
               NOT EXISTS (
                   SELECT 1 FROM announcement_batches ab
                   WHERE ab.institution_id = a.institution_id AND ab.announcement_id = a.id
               )
               OR EXISTS (
                   SELECT 1 FROM announcement_batches ab
                   WHERE ab.institution_id = a.institution_id AND ab.announcement_id = a.id
                     AND ab.batch_id = ?
               )
           )
         ORDER BY COALESCE(a.publish_at, a.created_at) DESC, a.id DESC
         LIMIT ?"
    );
    $statement->bind_param('iii', $institutionId, $batchId, $limit);
    $statement->execute();
    $announcements = $statement->get_result()->fetch_all(MYSQLI_ASSOC);
    $statement->close();
    return $announcements;
}

function student_portal_get_fee_assignments(mysqli $db, array $context): array
{
    $institutionId = (int) $context['institution_id'];
    $studentId = (int) $context['student_id'];
    $statement = $db->prepare(
        "SELECT sfa.id, sfa.fee_structure_id, sfa.academic_year_id,
                sfa.total_fee, sfa.total_discount, sfa.total_adjustments,
                sfa.total_paid, sfa.outstanding_amount, sfa.status,
                fs.name AS fee_structure_name, ay.name AS academic_year_name
         FROM student_fee_assignments sfa
         JOIN students s ON s.institution_id = sfa.institution_id AND s.id = sfa.student_id
         JOIN fee_structures fs
           ON fs.institution_id = sfa.institution_id AND fs.id = sfa.fee_structure_id
         JOIN academic_years ay
           ON ay.institution_id = sfa.institution_id AND ay.id = sfa.academic_year_id
         WHERE sfa.institution_id = ? AND sfa.student_id = ?
           AND sfa.status IN ('active','completed','suspended')
           AND s.status IN ('admitted','active')
         ORDER BY ay.start_date DESC, sfa.id DESC"
    );
    $statement->bind_param('ii', $institutionId, $studentId);
    $statement->execute();
    $assignments = $statement->get_result()->fetch_all(MYSQLI_ASSOC);
    $statement->close();
    return $assignments;
}

function student_portal_get_installments(mysqli $db, array $context, int $limit = 30): array
{
    $limit = min(max($limit, 1), 100);
    $institutionId = (int) $context['institution_id'];
    $studentId = (int) $context['student_id'];
    $statement = $db->prepare(
        "SELECT ins.id, ins.installment_number, ins.due_date, ins.due_amount,
                ins.amount_paid, ins.penalty_amount, ins.discount_amount,
                ins.adjustment_amount, ins.status, fs.name AS fee_structure_name
         FROM installments ins
         JOIN student_fee_assignments sfa
           ON sfa.institution_id = ins.institution_id
          AND sfa.id = ins.student_fee_assignment_id
         JOIN fee_structures fs
           ON fs.institution_id = sfa.institution_id AND fs.id = sfa.fee_structure_id
         WHERE ins.institution_id = ? AND sfa.student_id = ?
           AND ins.status <> 'cancelled'
           AND sfa.status IN ('active','completed','suspended')
         ORDER BY ins.due_date DESC, ins.id DESC
         LIMIT ?"
    );
    $statement->bind_param('iii', $institutionId, $studentId, $limit);
    $statement->execute();
    $installments = $statement->get_result()->fetch_all(MYSQLI_ASSOC);
    $statement->close();
    return $installments;
}

function student_portal_get_payment_history(
    mysqli $db,
    array $context,
    int $page = 1,
    int $pageSize = 15
): array {
    $pageSize = min(max($pageSize, 1), 50);
    $institutionId = (int) $context['institution_id'];
    $studentId = (int) $context['student_id'];
    $statement = $db->prepare(
        'SELECT COUNT(*) FROM payments WHERE institution_id = ? AND student_id = ?'
    );
    $statement->bind_param('ii', $institutionId, $studentId);
    $statement->execute();
    $total = (int) $statement->get_result()->fetch_row()[0];
    $statement->close();

    $totalPages = max(1, (int) ceil($total / $pageSize));
    $page = min(max($page, 1), $totalPages);
    $offset = ($page - 1) * $pageSize;
    $statement = $db->prepare(
        "SELECT pay.id, pay.gateway, pay.gateway_reference, pay.amount, pay.currency,
                pay.status, pay.verified_at, pay.captured_at, pay.created_at,
                po.order_number, rec.id AS receipt_id, rec.receipt_number
         FROM payments pay
         JOIN payment_orders po
           ON po.institution_id = pay.institution_id AND po.id = pay.payment_order_id
          AND po.student_id = pay.student_id
         LEFT JOIN receipts rec
           ON rec.institution_id = pay.institution_id AND rec.payment_id = pay.id
          AND rec.student_id = pay.student_id AND rec.status IN ('issued','downloaded')
          AND pay.status IN ('success','partial_refund','refunded')
          AND pay.verified_at IS NOT NULL
         WHERE pay.institution_id = ? AND pay.student_id = ?
         ORDER BY pay.created_at DESC, pay.id DESC
         LIMIT ? OFFSET ?"
    );
    $statement->bind_param('iiii', $institutionId, $studentId, $pageSize, $offset);
    $statement->execute();
    $payments = $statement->get_result()->fetch_all(MYSQLI_ASSOC);
    $statement->close();
    return [
        'items' => $payments,
        'total' => $total,
        'page' => $page,
        'page_size' => $pageSize,
        'page_count' => $totalPages,
    ];
}

function student_portal_get_receipt(mysqli $db, array $context, int $receiptId): ?array
{
    if ($receiptId < 1) {
        return null;
    }
    $institutionId = (int) $context['institution_id'];
    $studentId = (int) $context['student_id'];
    $statement = $db->prepare(
        "SELECT rec.id, rec.receipt_number, rec.total_amount,
                rec.status AS receipt_status, rec.issued_at, rec.created_at,
                pay.id AS payment_id, pay.currency, pay.status AS payment_status,
                pay.gateway, pay.gateway_transaction_id, pay.gateway_reference,
                pay.verified_at, pay.captured_at, pay.created_at AS payment_created_at,
                s.full_name AS student_name, s.student_code,
                COALESCE(p.full_name, '') AS parent_name, ins.name AS institution_name,
                ins.logo_path AS institution_logo_path,
                ins.address_line1 AS institution_address_line1,
                ins.address_line2 AS institution_address_line2,
                ins.city AS institution_city, ins.state AS institution_state,
                ins.postal_code AS institution_postal_code, ins.country AS institution_country,
                ins.phone AS institution_phone, ins.email AS institution_email,
                co.name AS course_name, c.name AS class_name, batch.name AS batch_name,
                ay.name AS academic_year_name,
                installment.installment_number, installment.due_date AS installment_due_date,
                sfa.outstanding_amount AS remaining_balance
         FROM receipts rec
         JOIN payments pay
           ON pay.institution_id = rec.institution_id AND pay.id = rec.payment_id
          AND pay.student_id = rec.student_id AND pay.parent_id = rec.parent_id
         JOIN students s ON s.institution_id = rec.institution_id AND s.id = rec.student_id
         JOIN institutions ins ON ins.id = rec.institution_id AND ins.status = 'active'
         LEFT JOIN parents p ON p.institution_id = rec.institution_id AND p.id = rec.parent_id
         LEFT JOIN courses co ON co.institution_id = s.institution_id AND co.id = s.course_id
         LEFT JOIN classes c ON c.institution_id = s.institution_id AND c.id = s.class_id
         LEFT JOIN batches batch ON batch.institution_id = s.institution_id AND batch.id = s.batch_id
         LEFT JOIN academic_years ay ON ay.institution_id = s.institution_id AND ay.id = s.academic_year_id
         LEFT JOIN installments installment
           ON installment.institution_id = pay.institution_id AND installment.id = pay.installment_id
         LEFT JOIN student_fee_assignments sfa
           ON sfa.institution_id = installment.institution_id
          AND sfa.id = installment.student_fee_assignment_id
         WHERE rec.institution_id = ? AND rec.student_id = ? AND rec.id = ?
           AND rec.status IN ('issued','downloaded')
           AND pay.status IN ('success','partial_refund','refunded')
           AND pay.verified_at IS NOT NULL
         LIMIT 1"
    );
    $statement->bind_param('iii', $institutionId, $studentId, $receiptId);
    $statement->execute();
    $receipt = $statement->get_result()->fetch_assoc();
    $statement->close();
    return is_array($receipt) ? $receipt : null;
}

function student_portal_get_notifications(
    mysqli $db,
    array $context,
    int $page = 1,
    int $pageSize = 20
): array {
    $pageSize = min(max($pageSize, 1), 50);
    $institutionId = (int) $context['institution_id'];
    $userId = (int) $context['user_id'];
    $studentId = (int) $context['student_id'];
    $statement = $db->prepare(
        "SELECT COUNT(*) FROM notifications n
         WHERE n.institution_id = ? AND n.recipient_user_id = ?
           AND n.channel = 'portal' AND n.status <> 'failed'
           AND (n.student_id IS NULL OR n.student_id = ?)"
    );
    $statement->bind_param('iii', $institutionId, $userId, $studentId);
    $statement->execute();
    $total = (int) $statement->get_result()->fetch_row()[0];
    $statement->close();

    $totalPages = max(1, (int) ceil($total / $pageSize));
    $page = min(max($page, 1), $totalPages);
    $offset = ($page - 1) * $pageSize;
    $statement = $db->prepare(
        "SELECT n.id, n.notification_type, n.title, n.message, n.status,
                n.created_at, n.read_at
         FROM notifications n
         WHERE n.institution_id = ? AND n.recipient_user_id = ?
           AND n.channel = 'portal' AND n.status <> 'failed'
           AND (n.student_id IS NULL OR n.student_id = ?)
         ORDER BY n.created_at DESC, n.id DESC
         LIMIT ? OFFSET ?"
    );
    $statement->bind_param('iiiii', $institutionId, $userId, $studentId, $pageSize, $offset);
    $statement->execute();
    $notifications = $statement->get_result()->fetch_all(MYSQLI_ASSOC);
    $statement->close();
    return [
        'items' => $notifications,
        'total' => $total,
        'page' => $page,
        'page_size' => $pageSize,
        'page_count' => $totalPages,
    ];
}

function student_portal_unread_notification_count(mysqli $db, array $context): int
{
    $institutionId = (int) $context['institution_id'];
    $userId = (int) $context['user_id'];
    $studentId = (int) $context['student_id'];
    $statement = $db->prepare(
        "SELECT COUNT(*) FROM notifications n
         WHERE n.institution_id = ? AND n.recipient_user_id = ?
           AND n.channel = 'portal' AND n.status <> 'failed'
           AND n.status <> 'read' AND n.read_at IS NULL
           AND (n.student_id IS NULL OR n.student_id = ?)"
    );
    $statement->bind_param('iii', $institutionId, $userId, $studentId);
    $statement->execute();
    $count = (int) $statement->get_result()->fetch_row()[0];
    $statement->close();
    return $count;
}

function student_portal_mark_notification_read(
    mysqli $db,
    array $context,
    int $notificationId
): bool {
    if ($notificationId < 1) {
        return false;
    }
    $institutionId = (int) $context['institution_id'];
    $userId = (int) $context['user_id'];
    $studentId = (int) $context['student_id'];
    $statement = $db->prepare(
        "UPDATE notifications
         SET status = 'read', read_at = COALESCE(read_at, CURRENT_TIMESTAMP)
         WHERE institution_id = ? AND recipient_user_id = ? AND id = ?
           AND channel = 'portal' AND status <> 'failed'
           AND (student_id IS NULL OR student_id = ?)"
    );
    $statement->bind_param('iiii', $institutionId, $userId, $notificationId, $studentId);
    $statement->execute();
    $statement->close();

    $statement = $db->prepare(
        "SELECT 1 FROM notifications
         WHERE institution_id = ? AND recipient_user_id = ? AND id = ?
           AND channel = 'portal' AND status <> 'failed'
           AND (student_id IS NULL OR student_id = ?)
         LIMIT 1"
    );
    $statement->bind_param('iiii', $institutionId, $userId, $notificationId, $studentId);
    $statement->execute();
    $exists = $statement->get_result()->num_rows === 1;
    $statement->close();
    return $exists;
}
