<?php
declare(strict_types=1);

require_once __DIR__ . '/../services/holiday-calendar-service.php';

$checks = 0;
$failures = [];
$check = static function (bool $condition, string $label) use (&$checks, &$failures): void {
    $checks++;
    if (!$condition) {
        $failures[] = $label;
    }
};

$holiday = holiday_calendar_validate_holiday_input([
    'name' => 'Founders day',
    'start_date' => '2026-03-12',
    'end_date' => '',
    'category' => 'institutional',
    'description' => '',
    'status' => 'active',
    'is_recurring' => '0',
]);
$check(
    $holiday['start_date'] === '2026-03-12'
        && $holiday['end_date'] === null
        && $holiday['range_end'] === '2026-03-12',
    'Normalize a single-day holiday and its comparison range'
);
$multiDayHoliday = holiday_calendar_validate_holiday_input([
    'name' => 'Winter break',
    'start_date' => '2026-12-20',
    'end_date' => '2026-12-31',
    'category' => 'academic_break',
    'description' => 'End of year break',
    'status' => 'active',
    'is_recurring' => '0',
]);
$check($multiDayHoliday['range_end'] === '2026-12-31', 'Accept a valid multi-day academic break');

foreach ([
    ['name' => '', 'start_date' => '2026-03-12', 'category' => 'public'],
    ['name' => 'Bad date', 'start_date' => '2026-02-29', 'category' => 'public'],
    ['name' => 'Reversed', 'start_date' => '2026-03-13', 'end_date' => '2026-03-12', 'category' => 'public'],
    ['name' => 'Unknown category', 'start_date' => '2026-03-12', 'category' => 'sports'],
] as $invalidHoliday) {
    $rejected = false;
    try {
        holiday_calendar_validate_holiday_input($invalidHoliday);
    } catch (InvalidArgumentException) {
        $rejected = true;
    }
    $check($rejected, 'Reject invalid holiday input');
}

$event = holiday_calendar_validate_event_input([
    'title' => 'Sports day',
    'start_at' => '2026-03-12T09:00',
    'end_at' => '2026-03-12T15:00',
    'category' => 'sports',
    'status' => 'published',
    'visibility' => 'parents',
    'venue' => 'Main ground',
    'description' => '',
]);
$check(
    $event['start_at'] === '2026-03-12 09:00:00'
        && $event['end_at'] === '2026-03-12 15:00:00'
        && $event['visibility'] === 'parents',
    'Normalize event date/time and preserve parent visibility'
);
foreach ([
    ['title' => 'No end', 'start_at' => '2026-03-12T09:00', 'end_at' => '2026-03-12T09:00'],
    ['title' => 'Invalid datetime', 'start_at' => '2026-02-30T09:00', 'end_at' => '2026-03-01T10:00'],
    ['title' => 'Invalid category', 'start_at' => '2026-03-12T09:00', 'end_at' => '2026-03-12T10:00', 'category' => 'holiday'],
    ['title' => 'Invalid visibility', 'start_at' => '2026-03-12T09:00', 'end_at' => '2026-03-12T10:00', 'visibility' => 'world'],
] as $invalidEvent) {
    $rejected = false;
    try {
        holiday_calendar_validate_event_input(array_merge([
            'category' => 'academic',
            'status' => 'draft',
            'visibility' => 'institution',
            'description' => '',
            'venue' => '',
        ], $invalidEvent));
    } catch (InvalidArgumentException) {
        $rejected = true;
    }
    $check($rejected, 'Reject invalid institutional event input');
}

$monthFilters = holiday_calendar_validate_filters([
    'view' => 'month',
    'month' => '2026-02',
    'date' => '2026-02-14',
]);
$monthRange = holiday_calendar_view_range($monthFilters);
$check(
    $monthRange['start'] === '2026-01-26'
        && $monthRange['end'] === '2026-03-01',
    'Build a complete Monday-first month grid'
);
$weekRange = holiday_calendar_view_range([
    'view' => 'week',
    'date' => '2026-03-12',
]);
$check($weekRange['start'] === '2026-03-09' && $weekRange['end'] === '2026-03-15', 'Build a Monday-to-Sunday week');
$upcomingRange = holiday_calendar_view_range([
    'view' => 'upcoming',
    'date' => '2026-03-12',
]);
$check($upcomingRange['end'] === '2026-06-09', 'Bound upcoming calendar view to 90 days');

$check(
    holiday_calendar_date_ranges_overlap(
        '2026-03-10',
        '2026-03-15',
        false,
        '2026-03-15',
        '2026-03-20',
        false
    ),
    'Detect inclusive holiday date-range overlaps'
);
$check(
    !holiday_calendar_date_ranges_overlap(
        '2026-03-10',
        '2026-03-15',
        false,
        '2026-03-16',
        '2026-03-20',
        false
    ),
    'Allow adjacent non-overlapping holiday ranges'
);
$check(
    holiday_calendar_date_ranges_overlap(
        '2025-12-25',
        '2025-12-25',
        true,
        '2026-12-25',
        '2026-12-25',
        false
    ),
    'Detect overlap with an annually recurring holiday'
);
$check(
    holiday_calendar_events_conflict(
        ['title' => 'Assembly', 'venue' => 'Hall A', 'start_at' => '2026-03-12 09:00:00', 'end_at' => '2026-03-12 10:00:00'],
        ['title' => 'Other event', 'venue' => 'Hall A', 'start_at' => '2026-03-12 09:30:00', 'end_at' => '2026-03-12 10:30:00']
    ),
    'Reject simultaneous events sharing a venue'
);
$check(
    !holiday_calendar_events_conflict(
        ['title' => 'Assembly', 'venue' => 'Hall A', 'start_at' => '2026-03-12 09:00:00', 'end_at' => '2026-03-12 10:00:00'],
        ['title' => 'Other event', 'venue' => 'Hall B', 'start_at' => '2026-03-12 09:30:00', 'end_at' => '2026-03-12 10:30:00']
    ),
    'Allow simultaneous events at different venues'
);

$service = file_get_contents(__DIR__ . '/../services/holiday-calendar-service.php');
$adminCalendar = file_get_contents(__DIR__ . '/../admin/academics/calendar.php');
$parentCalendar = file_get_contents(__DIR__ . '/../parent/academics/calendar.php');
$migration = file_get_contents(__DIR__ . '/../database/migrations/20261126_add_institutional_calendar.sql');
$schema = file_get_contents(__DIR__ . '/../database/schema.sql');
$auth = file_get_contents(__DIR__ . '/../includes/auth.php');
$sidebar = file_get_contents(__DIR__ . '/../includes/layouts/sidebar.php');
$attendance = file_get_contents(__DIR__ . '/../services/attendance-reporting-service.php');
$readable = is_string($service) && is_string($adminCalendar) && is_string($parentCalendar)
    && is_string($migration) && is_string($schema) && is_string($auth)
    && is_string($sidebar) && is_string($attendance);
$check($readable, 'Read calendar service, pages, migration, schema, and integrations');
if ($readable) {
    $check(
        str_contains($service, "WHERE institution_id = ? AND id = ?")
            && str_contains($service, 'WHERE institution_id = ? $visibilityCondition')
            && str_contains($service, 'WHERE e.institution_id = ? AND e.exam_date BETWEEN ? AND ?'),
        'Scope holiday, event, and examination reads to the active institution'
    );
    $check(
        str_contains($service, 'INSERT INTO holidays')
            && str_contains($service, 'UPDATE holidays SET')
            && str_contains($service, 'INSERT INTO institutional_events')
            && str_contains($service, 'UPDATE institutional_events')
            && str_contains($service, 'DELETE FROM $table WHERE institution_id = ? AND id = ?'),
        'Provide tenant-filtered holiday and event create, update, and delete operations'
    );
    $check(
        str_contains($service, "visibility IN ('institution','parents')")
            && str_contains($service, "status = 'published'")
            && str_contains($parentCalendar, "'parent'"),
        'Limit parent calendar to published parent-visible institutional entries'
    );
    $check(
        str_contains($service, 'holiday_calendar_date_ranges_overlap')
            && str_contains($service, 'Another active event with this title or venue overlaps'),
        'Reject duplicate/overlapping holidays and conflicting events'
    );
    $check(
        str_contains($service, 'FROM examinations e')
            && !str_contains($service, 'INSERT INTO examinations')
            && !str_contains($service, 'UPDATE examinations')
            && str_contains($service, 'if ($includeExaminations)')
            && str_contains($adminCalendar, '$canViewExaminations'),
        'Display existing examinations only with permission and without duplicating records'
    );
    $check(
        str_contains($attendance, "holiday.status = 'active'")
            && str_contains($attendance, 'holiday.start_date AND COALESCE(holiday.end_date, holiday.start_date)'),
        'Keep active date-range holidays excluded from attendance reporting'
    );
    $check(
        str_contains($adminCalendar, 'require_placeholder_route_access()')
            && str_contains($adminCalendar, 'require_valid_csrf_token()')
            && str_contains($adminCalendar, 'admin_panel_institution_id()')
            && str_contains($adminCalendar, 'institution_audit_actor_user_id('),
        'Apply established authentication, CSRF, and institution context to admin operations'
    );
    $check(
        str_contains($auth, "in_array(\$action, ['calendar', 'holidays'], true)")
            && str_contains($sidebar, "'/admin/academics/calendar'")
            && str_contains($sidebar, "'/parent/academics/calendar'"),
        'Integrate calendar routes, permission checks, and admin/parent navigation'
    );
    $oldMethod = $_SERVER['REQUEST_METHOD'] ?? null;
    $oldPost = $_POST;
    $oldGet = $_GET;
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_GET = [];
    $viewPermission = admin_route_permissions('academics/calendar.php', 'academics', 'calendar');
    $_GET = ['form' => 'event'];
    $createPermission = admin_route_permissions('academics/calendar.php', 'academics', 'calendar');
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['action' => 'save_event', 'event_id' => '7'];
    $editPermission = admin_route_permissions('academics/calendar.php', 'academics', 'calendar');
    $_POST = ['action' => 'delete_holiday', 'entry_id' => '7'];
    $deletePermission = admin_route_permissions('academics/calendar.php', 'academics', 'calendar');
    $check(
        $viewPermission === ['academic_years.view', 'academics.manage']
            && $createPermission === ['academic_years.create', 'academics.manage']
            && $editPermission === ['academic_years.edit', 'academics.manage']
            && $deletePermission === ['academic_years.delete', 'academics.manage'],
        'Resolve calendar view, create, edit, and delete operations through existing permissions'
    );
    if ($oldMethod === null) {
        unset($_SERVER['REQUEST_METHOD']);
    } else {
        $_SERVER['REQUEST_METHOD'] = $oldMethod;
    }
    $_POST = $oldPost;
    $_GET = $oldGet;
    $oldSession = $_SESSION;
    $_SESSION = [
        'platform_admin' => [
            'id' => 17,
            'name' => 'Platform Operator',
            'email' => 'platform@example.invalid',
            'status' => 'active',
            'permissions' => ['institutions.admin'],
        ],
        'platform_admin_selected_institution_id' => 42,
    ];
    $platformActorUserId = institution_audit_actor_user_id(0);
    $platformContextAccepted = false;
    try {
        holiday_calendar_require_actor_context(42, $platformActorUserId);
        $platformContextAccepted = true;
    } catch (Throwable) {
    }
    $check(
        $platformContextAccepted
            && $platformActorUserId === null
            && authenticated_institution_id(['super_admin', 'admin', 'staff']) === 42,
        'Allow an authorized Platform Admin to act as the explicitly selected institution'
    );
    $platformCrossTenantRejected = false;
    try {
        holiday_calendar_require_actor_context(43, $platformActorUserId);
    } catch (DomainException) {
        $platformCrossTenantRejected = true;
    }
    $check($platformCrossTenantRejected, 'Reject Platform Admin calendar writes outside the selected institution');
    unset($_SESSION['platform_admin_selected_institution_id']);
    $platformNoSelectionRejected = false;
    try {
        holiday_calendar_require_actor_context(42, $platformActorUserId);
    } catch (DomainException $exception) {
        $platformNoSelectionRejected = str_contains($exception->getMessage(), 'Select an institution');
    }
    $check($platformNoSelectionRejected, 'Require institution selection before Platform Admin calendar writes');
    $_SESSION['platform_admin_selected_institution_id'] = 42;
    $_SESSION['platform_admin']['permissions'] = [];
    $platformUnauthorizedRejected = false;
    try {
        holiday_calendar_require_actor_context(42, $platformActorUserId);
    } catch (DomainException) {
        $platformUnauthorizedRejected = true;
    }
    $check($platformUnauthorizedRejected, 'Require calendar-management permission for Platform Admin writes');

    $_SESSION = [
        'user' => [
            'id' => 7,
            'institution_id' => 42,
            'user_type' => 'admin',
            'status' => 'active',
            'permissions' => [],
        ],
    ];
    $institutionAdminContextAccepted = false;
    try {
        holiday_calendar_require_actor_context(42, 7);
        $institutionAdminContextAccepted = true;
    } catch (Throwable) {
    }
    $check($institutionAdminContextAccepted, 'Preserve Institution Admin calendar access for its own institution');
    $institutionAdminCrossTenantRejected = false;
    try {
        holiday_calendar_require_actor_context(43, 7);
    } catch (InvalidArgumentException) {
        $institutionAdminCrossTenantRejected = true;
    }
    $check($institutionAdminCrossTenantRejected, 'Reject Institution Admin calendar writes to another institution');
    $_SESSION = $oldSession;

    $check(
        str_contains($schema, 'CREATE TABLE IF NOT EXISTS institutional_events')
            && str_contains($migration, 'CREATE TABLE institutional_events')
            && str_contains($migration, 'ADD COLUMN category'),
        'Keep fresh-install schema aligned with the additive production migration'
    );
}

if ($failures !== []) {
    fwrite(STDERR, 'FAIL: ' . implode('; ', $failures) . PHP_EOL);
    exit(1);
}
fwrite(STDOUT, "PASS: $checks holiday calendar checks." . PHP_EOL);
