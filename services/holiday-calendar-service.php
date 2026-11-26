<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/audit-service.php';

function holiday_calendar_require_actor_context(int $institutionId, ?int $actorUserId): void
{
    if ($institutionId < 1) {
        throw new InvalidArgumentException('Select a valid institution for the calendar action.');
    }

    if (current_platform_admin() !== null) {
        $selectedInstitutionId = platform_admin_selected_institution_id();
        if (!platform_admin_session_has_permission('institutions.admin')) {
            throw new DomainException('You do not have permission to manage institution calendars.');
        }
        if ($selectedInstitutionId === null) {
            throw new DomainException('Select an institution before using its calendar.');
        }
        if ($selectedInstitutionId !== $institutionId || $actorUserId !== null) {
            throw new DomainException('The calendar action must match the selected institution.');
        }
        return;
    }

    $user = current_user();
    $authenticatedInstitutionId = authenticated_institution_id(['super_admin', 'admin', 'staff']);
    if ($actorUserId === null || $actorUserId < 1 || $user === null
        || (int) $user['id'] !== $actorUserId || $authenticatedInstitutionId !== $institutionId) {
        throw new InvalidArgumentException('A valid institution and user are required.');
    }
}

function holiday_calendar_audit_actor_type(): string
{
    if (current_platform_admin() !== null) {
        return 'platform_admin';
    }
    $actor = current_user();
    return is_array($actor) ? (string) $actor['user_type'] : 'admin';
}

function holiday_calendar_valid_date(string $value): bool
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value;
}

function holiday_calendar_validate_filters(array $input): array
{
    $view = $input['view'] ?? 'month';
    $date = $input['date'] ?? date('Y-m-d');
    $month = $input['month'] ?? date('Y-m');
    if (!is_string($view) || !in_array($view, ['month', 'week', 'upcoming'], true)
        || !is_string($date) || !holiday_calendar_valid_date($date)
        || !is_string($month)
        || DateTimeImmutable::createFromFormat('!Y-m', $month) === false
        || DateTimeImmutable::createFromFormat('!Y-m', $month)->format('Y-m') !== $month) {
        throw new InvalidArgumentException('Choose a valid calendar view and date.');
    }

    return ['view' => $view, 'date' => $date, 'month' => $month];
}

function holiday_calendar_view_range(array $filters): array
{
    if (!in_array($filters['view'] ?? null, ['month', 'week', 'upcoming'], true)) {
        throw new InvalidArgumentException('Choose a valid calendar view.');
    }
    if ($filters['view'] === 'month') {
        $month = $filters['month'] ?? null;
        if (!is_string($month)
            || DateTimeImmutable::createFromFormat('!Y-m', $month) === false
            || DateTimeImmutable::createFromFormat('!Y-m', $month)->format('Y-m') !== $month) {
            throw new InvalidArgumentException('Choose a valid calendar month.');
        }
        $first = new DateTimeImmutable($month . '-01');
        $last = $first->modify('last day of this month');
        $gridStart = $first->modify('-' . ((int) $first->format('N') - 1) . ' days');
        $gridEnd = $last->modify('+' . (7 - (int) $last->format('N')) . ' days');
        return [
            'start' => $gridStart->format('Y-m-d'),
            'end' => $gridEnd->format('Y-m-d'),
            'label' => $first->format('F Y'),
        ];
    }

    $date = $filters['date'] ?? null;
    if (!is_string($date) || !holiday_calendar_valid_date($date)) {
        throw new InvalidArgumentException('Choose a valid calendar date.');
    }
    $anchor = new DateTimeImmutable($date);
    if ($filters['view'] === 'week') {
        $start = $anchor->modify('-' . ((int) $anchor->format('N') - 1) . ' days');
        $end = $start->modify('+6 days');
        return [
            'start' => $start->format('Y-m-d'),
            'end' => $end->format('Y-m-d'),
            'label' => $start->format('j M') . ' – ' . $end->format('j M Y'),
        ];
    }

    $end = $anchor->modify('+89 days');
    return [
        'start' => $anchor->format('Y-m-d'),
        'end' => $end->format('Y-m-d'),
        'label' => $anchor->format('j M Y') . ' – ' . $end->format('j M Y'),
    ];
}

function holiday_calendar_validate_holiday_input(array $input): array
{
    $name = $input['name'] ?? null;
    $startDate = $input['start_date'] ?? null;
    $endDate = $input['end_date'] ?? '';
    $description = $input['description'] ?? '';
    $category = $input['category'] ?? null;
    $status = $input['status'] ?? 'active';
    $recurring = $input['is_recurring'] ?? '0';
    if (!is_string($name) || trim($name) === '' || mb_strlen(trim($name)) > 150
        || !is_string($startDate) || !holiday_calendar_valid_date($startDate)
        || !is_string($endDate) || ($endDate !== '' && !holiday_calendar_valid_date($endDate))
        || ($endDate !== '' && $endDate < $startDate)
        || !is_string($description) || mb_strlen($description) > 5000
        || !is_string($category)
        || !in_array($category, ['public', 'institutional', 'academic_break'], true)
        || !is_string($status) || !in_array($status, ['active', 'inactive'], true)
        || !in_array($recurring, ['0', '1', 0, 1], true)) {
        throw new InvalidArgumentException('Provide a valid holiday name, date range, category, and status.');
    }

    return [
        'name' => trim($name),
        'start_date' => $startDate,
        'end_date' => $endDate === '' || $endDate === $startDate ? null : $endDate,
        'range_end' => $endDate === '' ? $startDate : $endDate,
        'description' => trim($description) === '' ? null : trim($description),
        'category' => $category,
        'status' => $status,
        'is_recurring' => (int) $recurring,
    ];
}

function holiday_calendar_validate_event_input(array $input): array
{
    $title = $input['title'] ?? null;
    $startAt = $input['start_at'] ?? null;
    $endAt = $input['end_at'] ?? null;
    $description = $input['description'] ?? '';
    $venue = $input['venue'] ?? '';
    $category = $input['category'] ?? null;
    $status = $input['status'] ?? null;
    $visibility = $input['visibility'] ?? null;
    $start = is_string($startAt) ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $startAt) : false;
    $end = is_string($endAt) ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $endAt) : false;
    if (!is_string($title) || trim($title) === '' || mb_strlen(trim($title)) > 180
        || !is_string($startAt) || $start === false || $start->format('Y-m-d\TH:i') !== $startAt
        || !is_string($endAt) || $end === false || $end->format('Y-m-d\TH:i') !== $endAt
        || $endAt <= $startAt
        || !is_string($description) || mb_strlen($description) > 5000
        || !is_string($venue) || mb_strlen(trim($venue)) > 255
        || !is_string($category)
        || !in_array($category, ['academic', 'cultural', 'sports', 'meeting', 'other'], true)
        || !is_string($status) || !in_array($status, ['draft', 'published', 'cancelled'], true)
        || !is_string($visibility) || !in_array($visibility, ['institution', 'staff', 'parents'], true)) {
        throw new InvalidArgumentException('Provide a valid event title, date/time range, category, status, and visibility.');
    }

    return [
        'title' => trim($title),
        'start_at' => str_replace('T', ' ', $startAt) . ':00',
        'end_at' => str_replace('T', ' ', $endAt) . ':00',
        'description' => trim($description) === '' ? null : trim($description),
        'venue' => trim($venue) === '' ? null : trim($venue),
        'category' => $category,
        'status' => $status,
        'visibility' => $visibility,
    ];
}

function holiday_calendar_recurring_occurrences(
    string $startDate,
    ?string $endDate,
    int $firstYear,
    int $lastYear
): array {
    $endDate = $endDate ?? $startDate;
    $startMonthDay = substr($startDate, 5);
    $endMonthDay = substr($endDate, 5);
    $yearOffset = max(0, (int) substr($endDate, 0, 4) - (int) substr($startDate, 0, 4));
    $occurrences = [];
    for ($year = $firstYear; $year <= $lastYear; $year++) {
        [$startMonth, $startDay] = array_map('intval', explode('-', $startMonthDay));
        $endYear = $year + $yearOffset;
        [$endMonth, $endDay] = array_map('intval', explode('-', $endMonthDay));
        if (!checkdate($startMonth, $startDay, $year) || !checkdate($endMonth, $endDay, $endYear)) {
            continue;
        }
        $occurrences[] = [
            sprintf('%04d-%02d-%02d', $year, $startMonth, $startDay),
            sprintf('%04d-%02d-%02d', $endYear, $endMonth, $endDay),
        ];
    }
    return $occurrences;
}

function holiday_calendar_date_ranges_overlap(
    string $firstStart,
    string $firstEnd,
    bool $firstRecurring,
    string $secondStart,
    string $secondEnd,
    bool $secondRecurring
): bool {
    if (!$firstRecurring && !$secondRecurring) {
        return $firstStart <= $secondEnd && $secondStart <= $firstEnd;
    }

    if ($firstRecurring && $secondRecurring) {
        for ($year = 2000; $year < 2400; $year++) {
            $firstRanges = holiday_calendar_recurring_occurrences($firstStart, $firstEnd, $year, $year);
            $secondRanges = holiday_calendar_recurring_occurrences($secondStart, $secondEnd, $year - 1, $year + 1);
            foreach ($firstRanges as [$rangeStart, $rangeEnd]) {
                foreach ($secondRanges as [$otherStart, $otherEnd]) {
                    if ($rangeStart <= $otherEnd && $otherStart <= $rangeEnd) {
                        return true;
                    }
                }
            }
        }
        return false;
    } elseif ($firstRecurring) {
        $firstRanges = holiday_calendar_recurring_occurrences(
            $firstStart,
            $firstEnd,
            (int) substr($secondStart, 0, 4) - 1,
            (int) substr($secondEnd, 0, 4) + 1
        );
        $secondRanges = [[$secondStart, $secondEnd]];
    } else {
        $firstRanges = [[$firstStart, $firstEnd]];
        $secondRanges = holiday_calendar_recurring_occurrences(
            $secondStart,
            $secondEnd,
            (int) substr($firstStart, 0, 4) - 1,
            (int) substr($firstEnd, 0, 4) + 1
        );
    }

    foreach ($firstRanges as [$rangeStart, $rangeEnd]) {
        foreach ($secondRanges as [$otherStart, $otherEnd]) {
            if ($rangeStart <= $otherEnd && $otherStart <= $rangeEnd) {
                return true;
            }
        }
    }
    return false;
}

function holiday_calendar_events_conflict(array $existing, array $new): bool
{
    $timesOverlap = (string) $existing['start_at'] < (string) $new['end_at']
        && (string) $new['start_at'] < (string) $existing['end_at'];
    $sameTitle = mb_strtolower(trim((string) $existing['title']))
        === mb_strtolower(trim((string) $new['title']));
    $existingVenue = trim((string) ($existing['venue'] ?? ''));
    $newVenue = trim((string) ($new['venue'] ?? ''));
    $sameVenue = $existingVenue !== '' && $newVenue !== ''
        && mb_strtolower($existingVenue) === mb_strtolower($newVenue);

    return $timesOverlap && ($sameTitle || $sameVenue);
}

function holiday_calendar_schema_ready(mysqli $db): bool
{
    $statement = $db->prepare(
        "SELECT COUNT(*) FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = 'holidays' AND column_name = 'category'"
    );
    $statement->execute();
    $holidayCategoryReady = (int) $statement->get_result()->fetch_column() === 1;
    $statement->close();
    $statement = $db->prepare(
        "SELECT COUNT(*) FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = 'institutional_events'"
    );
    $statement->execute();
    $eventTableReady = (int) $statement->get_result()->fetch_column() === 1;
    $statement->close();
    return $holidayCategoryReady && $eventTableReady;
}

function holiday_calendar_get_holiday(mysqli $db, int $institutionId, int $holidayId): ?array
{
    $statement = $db->prepare(
        'SELECT id, name, start_date, end_date, description, category, is_recurring, status
         FROM holidays WHERE institution_id = ? AND id = ? LIMIT 1'
    );
    $statement->bind_param('ii', $institutionId, $holidayId);
    $statement->execute();
    $holiday = $statement->get_result()->fetch_assoc();
    $statement->close();
    return is_array($holiday) ? $holiday : null;
}

function holiday_calendar_get_event(mysqli $db, int $institutionId, int $eventId): ?array
{
    $statement = $db->prepare(
        'SELECT id, title, description, start_at, end_at, venue, category, status, visibility
         FROM institutional_events WHERE institution_id = ? AND id = ? LIMIT 1'
    );
    $statement->bind_param('ii', $institutionId, $eventId);
    $statement->execute();
    $event = $statement->get_result()->fetch_assoc();
    $statement->close();
    return is_array($event) ? $event : null;
}

function holiday_calendar_save_holiday(
    mysqli $db,
    int $institutionId,
    ?int $actorUserId,
    array $input,
    ?int $holidayId = null
): int {
    holiday_calendar_require_actor_context($institutionId, $actorUserId);
    $holiday = holiday_calendar_validate_holiday_input($input);
    $db->begin_transaction();
    try {
        $oldHoliday = null;
        if ($holidayId !== null) {
            $statement = $db->prepare(
                'SELECT id, name, start_date, end_date, description, category, is_recurring, status
                 FROM holidays WHERE institution_id = ? AND id = ? FOR UPDATE'
            );
            $statement->bind_param('ii', $institutionId, $holidayId);
            $statement->execute();
            $oldHoliday = $statement->get_result()->fetch_assoc();
            $statement->close();
            if (!is_array($oldHoliday)) {
                throw new OutOfBoundsException('The holiday was not found for this institution.');
            }
        }

        if ($holiday['status'] === 'active') {
            $statement = $db->prepare(
                "SELECT id, start_date, end_date, is_recurring
                 FROM holidays
                 WHERE institution_id = ? AND category = ? AND status = 'active' AND id <> ?
                 FOR UPDATE"
            );
            $excludedId = $holidayId ?? 0;
            $statement->bind_param('isi', $institutionId, $holiday['category'], $excludedId);
            $statement->execute();
            $existingHolidays = $statement->get_result()->fetch_all(MYSQLI_ASSOC);
            $statement->close();
            foreach ($existingHolidays as $existing) {
                if (holiday_calendar_date_ranges_overlap(
                    (string) $existing['start_date'],
                    (string) ($existing['end_date'] ?? $existing['start_date']),
                    (int) $existing['is_recurring'] === 1,
                    $holiday['start_date'],
                    $holiday['range_end'],
                    $holiday['is_recurring'] === 1
                )) {
                    throw new DomainException('An active holiday in this category already overlaps the selected dates.');
                }
            }
        }

        if ($holidayId === null) {
            $statement = $db->prepare(
                'INSERT INTO holidays
                    (institution_id, name, start_date, end_date, description, category, is_recurring, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $statement->bind_param(
                'isssssis',
                $institutionId,
                $holiday['name'],
                $holiday['start_date'],
                $holiday['end_date'],
                $holiday['description'],
                $holiday['category'],
                $holiday['is_recurring'],
                $holiday['status']
            );
            $statement->execute();
            $savedId = (int) $db->insert_id;
            $statement->close();
            $action = 'holiday.created';
        } else {
            $statement = $db->prepare(
                'UPDATE holidays SET name = ?, start_date = ?, end_date = ?, description = ?,
                    category = ?, is_recurring = ?, status = ?
                 WHERE institution_id = ? AND id = ?'
            );
            $statement->bind_param(
                'sssssissi',
                $holiday['name'],
                $holiday['start_date'],
                $holiday['end_date'],
                $holiday['description'],
                $holiday['category'],
                $holiday['is_recurring'],
                $holiday['status'],
                $institutionId,
                $holidayId
            );
            $statement->execute();
            $statement->close();
            $savedId = $holidayId;
            $action = 'holiday.updated';
        }
        write_audit_log(
            $db,
            $institutionId,
            $actorUserId,
            holiday_calendar_audit_actor_type(),
            $action,
            'holiday',
            (string) $savedId,
            is_array($oldHoliday) ? $oldHoliday : null,
            $holiday
        );
        $db->commit();
        return $savedId;
    } catch (Throwable $exception) {
        $db->rollback();
        throw $exception;
    }
}

function holiday_calendar_save_event(
    mysqli $db,
    int $institutionId,
    ?int $actorUserId,
    array $input,
    ?int $eventId = null
): int {
    holiday_calendar_require_actor_context($institutionId, $actorUserId);
    $event = holiday_calendar_validate_event_input($input);
    $db->begin_transaction();
    try {
        $oldEvent = null;
        if ($eventId !== null) {
            $statement = $db->prepare(
                'SELECT id, title, description, start_at, end_at, venue, category, status, visibility
                 FROM institutional_events WHERE institution_id = ? AND id = ? FOR UPDATE'
            );
            $statement->bind_param('ii', $institutionId, $eventId);
            $statement->execute();
            $oldEvent = $statement->get_result()->fetch_assoc();
            $statement->close();
            if (!is_array($oldEvent)) {
                throw new OutOfBoundsException('The event was not found for this institution.');
            }
        }

        if ($event['status'] !== 'cancelled') {
            $statement = $db->prepare(
                "SELECT id, title, venue, start_at, end_at
                 FROM institutional_events
                 WHERE institution_id = ? AND status <> 'cancelled' AND id <> ?
                 FOR UPDATE"
            );
            $excludedId = $eventId ?? 0;
            $statement->bind_param('ii', $institutionId, $excludedId);
            $statement->execute();
            $existingEvents = $statement->get_result()->fetch_all(MYSQLI_ASSOC);
            $statement->close();
            foreach ($existingEvents as $existing) {
                if (holiday_calendar_events_conflict($existing, $event)) {
                    throw new DomainException('Another active event with this title or venue overlaps the selected time.');
                }
            }
        }

        if ($eventId === null) {
            $createdBy = institution_audit_actor_user_id($actorUserId);
            $statement = $db->prepare(
                'INSERT INTO institutional_events
                    (institution_id, title, description, start_at, end_at, venue, category, status, visibility, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $statement->bind_param(
                'issssssssi',
                $institutionId,
                $event['title'],
                $event['description'],
                $event['start_at'],
                $event['end_at'],
                $event['venue'],
                $event['category'],
                $event['status'],
                $event['visibility'],
                $createdBy
            );
            $statement->execute();
            $savedId = (int) $db->insert_id;
            $statement->close();
            $action = 'institutional_event.created';
        } else {
            $statement = $db->prepare(
                'UPDATE institutional_events
                 SET title = ?, description = ?, start_at = ?, end_at = ?, venue = ?,
                     category = ?, status = ?, visibility = ?
                 WHERE institution_id = ? AND id = ?'
            );
            $statement->bind_param(
                'ssssssssii',
                $event['title'],
                $event['description'],
                $event['start_at'],
                $event['end_at'],
                $event['venue'],
                $event['category'],
                $event['status'],
                $event['visibility'],
                $institutionId,
                $eventId
            );
            $statement->execute();
            $statement->close();
            $savedId = $eventId;
            $action = 'institutional_event.updated';
        }
        write_audit_log(
            $db,
            $institutionId,
            $actorUserId,
            holiday_calendar_audit_actor_type(),
            $action,
            'institutional_event',
            (string) $savedId,
            is_array($oldEvent) ? $oldEvent : null,
            $event
        );
        $db->commit();
        return $savedId;
    } catch (Throwable $exception) {
        $db->rollback();
        throw $exception;
    }
}

function holiday_calendar_delete_entry(
    mysqli $db,
    int $institutionId,
    ?int $actorUserId,
    string $entryType,
    int $entryId
): void {
    if ($entryId < 1 || !in_array($entryType, ['holiday', 'event'], true)) {
        throw new InvalidArgumentException('Choose a valid calendar entry to delete.');
    }
    holiday_calendar_require_actor_context($institutionId, $actorUserId);
    $table = $entryType === 'holiday' ? 'holidays' : 'institutional_events';
    $db->begin_transaction();
    try {
        $statement = $db->prepare("SELECT * FROM $table WHERE institution_id = ? AND id = ? FOR UPDATE");
        $statement->bind_param('ii', $institutionId, $entryId);
        $statement->execute();
        $oldEntry = $statement->get_result()->fetch_assoc();
        $statement->close();
        if (!is_array($oldEntry)) {
            throw new OutOfBoundsException('The calendar entry was not found for this institution.');
        }
        $statement = $db->prepare("DELETE FROM $table WHERE institution_id = ? AND id = ?");
        $statement->bind_param('ii', $institutionId, $entryId);
        $statement->execute();
        $statement->close();
        write_audit_log(
            $db,
            $institutionId,
            $actorUserId,
            holiday_calendar_audit_actor_type(),
            $entryType . '.deleted',
            $entryType === 'holiday' ? 'holiday' : 'institutional_event',
            (string) $entryId,
            $oldEntry,
            null
        );
        $db->commit();
    } catch (Throwable $exception) {
        $db->rollback();
        throw $exception;
    }
}

function holiday_calendar_get_entries(
    mysqli $db,
    int $institutionId,
    string $dateFrom,
    string $dateTo,
    string $audience = 'admin',
    bool $includeExaminations = true
): array {
    if ($institutionId < 1 || !holiday_calendar_valid_date($dateFrom)
        || !holiday_calendar_valid_date($dateTo) || $dateFrom > $dateTo
        || !in_array($audience, ['admin', 'parent', 'student'], true)) {
        throw new InvalidArgumentException('Choose a valid institution, calendar date range, and audience.');
    }

    $items = [];
    $holidayStatusCondition = $audience === 'admin' ? '' : "AND status = 'active'";
    $statement = $db->prepare(
        "SELECT id, name, start_date, end_date, description, category, is_recurring, status
         FROM holidays
         WHERE institution_id = ? $holidayStatusCondition
           AND ((is_recurring = 0 AND start_date <= ?
                 AND COALESCE(end_date, start_date) >= ?) OR is_recurring = 1)
         ORDER BY start_date, id"
    );
    $statement->bind_param('iss', $institutionId, $dateTo, $dateFrom);
    $statement->execute();
    $holidays = $statement->get_result()->fetch_all(MYSQLI_ASSOC);
    $statement->close();
    $fromYear = (int) substr($dateFrom, 0, 4);
    $toYear = (int) substr($dateTo, 0, 4);
    foreach ($holidays as $holiday) {
        $dateRanges = (int) $holiday['is_recurring'] === 1
            ? holiday_calendar_recurring_occurrences(
                (string) $holiday['start_date'],
                $holiday['end_date'] === null ? null : (string) $holiday['end_date'],
                $fromYear - 1,
                $toYear + 1
            )
            : [[(string) $holiday['start_date'], (string) ($holiday['end_date'] ?? $holiday['start_date'])]];
        foreach ($dateRanges as [$start, $end]) {
            if ($start > $dateTo || $end < $dateFrom) {
                continue;
            }
            $items[] = [
                'id' => (int) $holiday['id'],
                'type' => 'holiday',
                'title' => (string) $holiday['name'],
                'description' => (string) ($holiday['description'] ?? ''),
                'start_date' => $start,
                'end_date' => $end,
                'start_time' => null,
                'end_time' => null,
                'venue' => '',
                'category' => (string) $holiday['category'],
                'status' => (string) $holiday['status'],
                'visibility' => 'institution',
            ];
        }
    }

    $visibilityCondition = match ($audience) {
        'parent' => "AND status = 'published' AND visibility IN ('institution','parents')",
        'student' => "AND status = 'published' AND visibility = 'institution'",
        default => '',
    };
    $statement = $db->prepare(
        "SELECT id, title, description, start_at, end_at, venue, category, status, visibility
         FROM institutional_events
         WHERE institution_id = ? $visibilityCondition
           AND start_at < DATE_ADD(?, INTERVAL 1 DAY) AND end_at >= ?
         ORDER BY start_at, title, id"
    );
    $statement->bind_param('iss', $institutionId, $dateTo, $dateFrom);
    $statement->execute();
    $events = $statement->get_result()->fetch_all(MYSQLI_ASSOC);
    $statement->close();
    foreach ($events as $event) {
        $items[] = [
            'id' => (int) $event['id'],
            'type' => 'event',
            'title' => (string) $event['title'],
            'description' => (string) ($event['description'] ?? ''),
            'start_date' => substr((string) $event['start_at'], 0, 10),
            'end_date' => substr((string) $event['end_at'], 0, 10),
            'start_time' => substr((string) $event['start_at'], 11, 5),
            'end_time' => substr((string) $event['end_at'], 11, 5),
            'venue' => (string) ($event['venue'] ?? ''),
            'category' => (string) $event['category'],
            'status' => (string) $event['status'],
            'visibility' => (string) $event['visibility'],
        ];
    }

    if ($includeExaminations) {
        $statement = $db->prepare(
            "SELECT e.id, e.name, e.exam_date, e.start_time, e.end_time, e.description,
                    b.name AS batch_name, c.name AS class_name, co.name AS course_name,
                    e.results_published_at
             FROM examinations e
             JOIN batches b ON b.institution_id = e.institution_id AND b.id = e.batch_id
             JOIN classes c ON c.institution_id = b.institution_id AND c.id = b.class_id
             JOIN courses co ON co.institution_id = b.institution_id AND co.id = b.course_id
             WHERE e.institution_id = ? AND e.exam_date BETWEEN ? AND ?
             ORDER BY e.exam_date, e.start_time, e.name, e.id"
        );
        $statement->bind_param('iss', $institutionId, $dateFrom, $dateTo);
        $statement->execute();
        $examinations = $statement->get_result()->fetch_all(MYSQLI_ASSOC);
        $statement->close();
        foreach ($examinations as $exam) {
            $items[] = [
                'id' => (int) $exam['id'],
                'type' => 'examination',
                'title' => (string) $exam['name'],
                'description' => (string) ($exam['description'] ?? ''),
                'start_date' => (string) $exam['exam_date'],
                'end_date' => (string) $exam['exam_date'],
                'start_time' => $exam['start_time'] === null ? null : substr((string) $exam['start_time'], 0, 5),
                'end_time' => $exam['end_time'] === null ? null : substr((string) $exam['end_time'], 0, 5),
                'venue' => trim((string) $exam['class_name'] . ' / ' . (string) $exam['course_name'] . ' / ' . (string) $exam['batch_name']),
                'category' => 'examination',
                'status' => $exam['results_published_at'] === null ? 'scheduled' : 'results_published',
                'visibility' => 'institution',
            ];
        }
    }

    usort($items, static function (array $first, array $second): int {
        $dateOrder = strcmp($first['start_date'], $second['start_date']);
        if ($dateOrder !== 0) {
            return $dateOrder;
        }
        $timeOrder = strcmp((string) ($first['start_time'] ?? ''), (string) ($second['start_time'] ?? ''));
        return $timeOrder !== 0 ? $timeOrder : strcmp($first['title'], $second['title']);
    });
    return $items;
}
