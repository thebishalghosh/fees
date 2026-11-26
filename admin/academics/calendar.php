<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/page-placeholder.php';
require_once __DIR__ . '/../../services/admin-panel-service.php';
require_once __DIR__ . '/../../services/holiday-calendar-service.php';

require_http_methods(['GET', 'POST']);
require_placeholder_route_access();
$db = db_connect();
$institutionId = admin_panel_institution_id();
$user = current_user();
$calendarActorUserId = institution_audit_actor_user_id(
    is_array($user) ? (int) ($user['id'] ?? 0) : null
);
$errors = [];
$canCreate = user_has_compatible_permission('academic_years.create', 'academics.manage');
$canEdit = user_has_compatible_permission('academic_years.edit', 'academics.manage');
$canDelete = user_has_compatible_permission('academic_years.delete', 'academics.manage');
$canViewExaminations = user_has_compatible_permission('examinations.view', 'academics.manage');
$schemaReady = holiday_calendar_schema_ready($db);

try {
    $filters = holiday_calendar_validate_filters([
        'view' => is_string($_REQUEST['view'] ?? null) ? $_REQUEST['view'] : 'month',
        'date' => is_string($_REQUEST['date'] ?? null) ? $_REQUEST['date'] : date('Y-m-d'),
        'month' => is_string($_REQUEST['month'] ?? null) ? $_REQUEST['month'] : date('Y-m'),
    ]);
} catch (InvalidArgumentException $exception) {
    $errors[] = $exception->getMessage();
    $filters = holiday_calendar_validate_filters([]);
}
$range = holiday_calendar_view_range($filters);
$formType = is_string($_GET['form'] ?? null) && in_array($_GET['form'], ['holiday', 'event'], true)
    ? $_GET['form']
    : null;
$editHoliday = null;
$editEvent = null;
if ($schemaReady && isset($_GET['edit_holiday'])) {
    $editId = filter_var($_GET['edit_holiday'], FILTER_VALIDATE_INT);
    if ($editId === false || $editId < 1) {
        http_response_code(404);
        exit('Holiday not found.');
    }
    $editHoliday = holiday_calendar_get_holiday($db, $institutionId, (int) $editId);
    if (!is_array($editHoliday)) {
        http_response_code(404);
        exit('Holiday not found.');
    }
    $formType = 'holiday';
}
if ($schemaReady && isset($_GET['edit_event'])) {
    $editId = filter_var($_GET['edit_event'], FILTER_VALIDATE_INT);
    if ($editId === false || $editId < 1) {
        http_response_code(404);
        exit('Event not found.');
    }
    $editEvent = holiday_calendar_get_event($db, $institutionId, (int) $editId);
    if (!is_array($editEvent)) {
        http_response_code(404);
        exit('Event not found.');
    }
    $formType = 'event';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$schemaReady) {
    require_valid_csrf_token();
    $errors[] = 'Apply the institutional calendar database migration before making changes.';
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $schemaReady) {
    require_valid_csrf_token();
    try {
        $action = $_POST['action'] ?? null;
        if ($action === 'save_holiday') {
            $holidayId = filter_var($_POST['holiday_id'] ?? 0, FILTER_VALIDATE_INT);
            if ($holidayId === false || $holidayId < 0) {
                throw new InvalidArgumentException('The holiday identifier is invalid.');
            }
            holiday_calendar_save_holiday(
                $db,
                $institutionId,
                $calendarActorUserId,
                $_POST,
                $holidayId > 0 ? (int) $holidayId : null
            );
            set_flash('success', $holidayId > 0 ? 'Holiday updated.' : 'Holiday created.');
        } elseif ($action === 'save_event') {
            $eventId = filter_var($_POST['event_id'] ?? 0, FILTER_VALIDATE_INT);
            if ($eventId === false || $eventId < 0) {
                throw new InvalidArgumentException('The event identifier is invalid.');
            }
            holiday_calendar_save_event(
                $db,
                $institutionId,
                $calendarActorUserId,
                $_POST,
                $eventId > 0 ? (int) $eventId : null
            );
            set_flash('success', $eventId > 0 ? 'Institutional event updated.' : 'Institutional event created.');
        } elseif ($action === 'delete_holiday' || $action === 'delete_event') {
            $entryId = filter_var($_POST['entry_id'] ?? null, FILTER_VALIDATE_INT);
            if ($entryId === false || $entryId < 1) {
                throw new InvalidArgumentException('The calendar entry identifier is invalid.');
            }
            $entryType = $action === 'delete_holiday' ? 'holiday' : 'event';
            holiday_calendar_delete_entry(
                $db,
                $institutionId,
                $calendarActorUserId,
                $entryType,
                (int) $entryId
            );
            set_flash('success', $entryType === 'holiday' ? 'Holiday deleted.' : 'Institutional event deleted.');
        } else {
            throw new InvalidArgumentException('Choose a supported calendar action.');
        }
        safe_redirect('/admin/academics/calendar?' . http_build_query([
            'view' => $filters['view'],
            'month' => $filters['month'],
            'date' => $filters['date'],
        ]), 303);
    } catch (InvalidArgumentException | DomainException | OutOfBoundsException $exception) {
        $errors[] = $exception->getMessage();
        $formType = match ($_POST['action'] ?? null) {
            'save_holiday' => 'holiday',
            'save_event' => 'event',
            default => null,
        };
    } catch (Throwable $exception) {
        log_error('academic_calendar_action_failed', [
            'error_type' => get_class($exception),
            'error_code' => $exception->getCode(),
        ]);
        $errors[] = 'The calendar change could not be completed.';
    }
}

$calendarItems = [];
if ($schemaReady) {
    try {
        $calendarItems = holiday_calendar_get_entries(
            $db,
            $institutionId,
            $range['start'],
            $range['end'],
            'admin',
            $canViewExaminations
        );
    } catch (Throwable $exception) {
        log_error('academic_calendar_load_failed', [
            'error_type' => get_class($exception),
            'error_code' => $exception->getCode(),
        ]);
        $errors[] = 'Calendar entries could not be loaded.';
    }
}

$itemsByDate = [];
foreach ($calendarItems as $item) {
    $entryStart = max($item['start_date'], $range['start']);
    $entryEnd = min($item['end_date'], $range['end']);
    $cursor = new DateTimeImmutable($entryStart);
    $lastDate = new DateTimeImmutable($entryEnd);
    while ($cursor <= $lastDate) {
        $itemsByDate[$cursor->format('Y-m-d')][] = $item;
        $cursor = $cursor->modify('+1 day');
    }
}
$calendarLink = static function (string $view, string $month, string $date): string {
    return route_url('/admin/academics/calendar') . '?' . http_build_query([
        'view' => $view,
        'month' => $month,
        'date' => $date,
    ]);
};
$formValues = $_SERVER['REQUEST_METHOD'] === 'POST'
    ? $_POST
    : (is_array($editHoliday) ? $editHoliday : (is_array($editEvent) ? $editEvent : []));
$fieldValue = static function (string $key, string $default = '') use ($formValues): string {
    $value = $formValues[$key] ?? $default;
    return is_string($value) || is_numeric($value) ? (string) $value : $default;
};

render_app_page_start(
    'Academic Calendar',
    'Manage institutional holidays and events alongside scheduled examinations.',
    'admin',
    ['admin-dashboard.css', 'academic-calendar.css']
);
?>
<?php echo render_flash_messages(); ?>
<?php foreach ($errors as $error): ?><div class="alert alert-danger" role="alert"><?php echo e($error); ?></div><?php endforeach; ?>
<?php if (!$schemaReady): ?>
    <section class="dashboard-panel calendar-panel">
        <h2>Calendar database update required</h2>
        <p>Apply the additive migration <code>20261126_add_institutional_calendar.sql</code> before using calendar management.</p>
    </section>
<?php else: ?>
    <nav aria-label="Breadcrumb"><ol class="breadcrumb"><li class="breadcrumb-item"><a href="<?php echo e(route_url('/admin/dashboard')); ?>">Dashboard</a></li><li class="breadcrumb-item"><a href="<?php echo e(route_url('/admin/academics/years')); ?>">Academics</a></li><li class="breadcrumb-item active" aria-current="page">Academic calendar</li></ol></nav>

    <?php if ($formType !== null): ?>
        <?php
        $isHolidayForm = $formType === 'holiday';
        $editing = $isHolidayForm
            ? (is_array($editHoliday) || (int) $fieldValue('holiday_id', '0') > 0)
            : (is_array($editEvent) || (int) $fieldValue('event_id', '0') > 0);
        $formTitle = $editing
            ? ($isHolidayForm ? 'Edit holiday' : 'Edit institutional event')
            : ($isHolidayForm ? 'Add holiday' : 'Add institutional event');
        ?>
        <section class="dashboard-panel calendar-panel" id="calendar-form">
            <div class="calendar-section-heading"><div><span class="calendar-kicker">Calendar management</span><h2><?php echo e($formTitle); ?></h2></div></div>
            <form method="post" action="<?php echo e(route_url('/admin/academics/calendar') . '?' . http_build_query(['view' => $filters['view'], 'month' => $filters['month'], 'date' => $filters['date']])); ?>" class="calendar-entry-form">
                <?php echo csrf_field(); ?>
                <?php if ($isHolidayForm): ?>
                    <input type="hidden" name="action" value="save_holiday">
                    <input type="hidden" name="holiday_id" value="<?php echo e($fieldValue('holiday_id', $fieldValue('id', '0'))); ?>">
                    <label class="calendar-field"><span>Holiday name</span><input class="form-control" name="name" maxlength="150" required value="<?php echo e($fieldValue('name')); ?>"></label>
                    <label class="calendar-field"><span>Category</span><select class="form-select" name="category" required><?php foreach (['public' => 'Public holiday', 'institutional' => 'Institutional holiday', 'academic_break' => 'Academic break'] as $value => $label): ?><option value="<?php echo e($value); ?>"<?php echo $fieldValue('category', 'institutional') === $value ? ' selected' : ''; ?>><?php echo e($label); ?></option><?php endforeach; ?></select></label>
                    <label class="calendar-field"><span>Start date</span><input class="form-control" type="date" name="start_date" required value="<?php echo e($fieldValue('start_date', date('Y-m-d'))); ?>"></label>
                    <label class="calendar-field"><span>End date <small>Leave blank for one day</small></span><input class="form-control" type="date" name="end_date" value="<?php echo e($fieldValue('end_date')); ?>"></label>
                    <label class="calendar-field calendar-field-wide"><span>Description</span><textarea class="form-control" name="description" rows="3" maxlength="5000"><?php echo e($fieldValue('description')); ?></textarea></label>
                    <label class="calendar-field"><span>Status</span><select class="form-select" name="status"><option value="active"<?php echo $fieldValue('status', 'active') === 'active' ? ' selected' : ''; ?>>Active</option><option value="inactive"<?php echo $fieldValue('status') === 'inactive' ? ' selected' : ''; ?>>Inactive</option></select></label>
                    <label class="calendar-checkbox"><input type="checkbox" name="is_recurring" value="1"<?php echo $fieldValue('is_recurring') === '1' ? ' checked' : ''; ?>> Repeats annually</label>
                <?php else: ?>
                    <input type="hidden" name="action" value="save_event">
                    <input type="hidden" name="event_id" value="<?php echo e($fieldValue('event_id', $fieldValue('id', '0'))); ?>">
                    <label class="calendar-field"><span>Event title</span><input class="form-control" name="title" maxlength="180" required value="<?php echo e($fieldValue('title')); ?>"></label>
                    <label class="calendar-field"><span>Category</span><select class="form-select" name="category" required><?php foreach (['academic' => 'Academic', 'cultural' => 'Cultural', 'sports' => 'Sports', 'meeting' => 'Meeting', 'other' => 'Other'] as $value => $label): ?><option value="<?php echo e($value); ?>"<?php echo $fieldValue('category', 'academic') === $value ? ' selected' : ''; ?>><?php echo e($label); ?></option><?php endforeach; ?></select></label>
                    <label class="calendar-field"><span>Starts</span><input class="form-control" type="datetime-local" name="start_at" required value="<?php echo e(str_replace(' ', 'T', substr($fieldValue('start_at'), 0, 16))); ?>"></label>
                    <label class="calendar-field"><span>Ends</span><input class="form-control" type="datetime-local" name="end_at" required value="<?php echo e(str_replace(' ', 'T', substr($fieldValue('end_at'), 0, 16))); ?>"></label>
                    <label class="calendar-field"><span>Venue</span><input class="form-control" name="venue" maxlength="255" value="<?php echo e($fieldValue('venue')); ?>"></label>
                    <label class="calendar-field"><span>Status</span><select class="form-select" name="status"><?php foreach (['draft' => 'Draft', 'published' => 'Published', 'cancelled' => 'Cancelled'] as $value => $label): ?><option value="<?php echo e($value); ?>"<?php echo $fieldValue('status', 'draft') === $value ? ' selected' : ''; ?>><?php echo e($label); ?></option><?php endforeach; ?></select></label>
                    <label class="calendar-field"><span>Visibility</span><select class="form-select" name="visibility"><?php foreach (['institution' => 'Institution community', 'staff' => 'Staff only', 'parents' => 'Parents and staff'] as $value => $label): ?><option value="<?php echo e($value); ?>"<?php echo $fieldValue('visibility', 'institution') === $value ? ' selected' : ''; ?>><?php echo e($label); ?></option><?php endforeach; ?></select></label>
                    <label class="calendar-field calendar-field-wide"><span>Description</span><textarea class="form-control" name="description" rows="3" maxlength="5000"><?php echo e($fieldValue('description')); ?></textarea></label>
                <?php endif; ?>
                <div class="calendar-form-actions">
                    <button class="btn btn-cobalt" type="submit"><?php echo e($editing ? 'Save changes' : 'Create'); ?></button>
                    <a class="btn btn-outline-secondary" href="<?php echo e($calendarLink($filters['view'], $filters['month'], $filters['date'])); ?>">Cancel</a>
                </div>
            </form>
        </section>
    <?php endif; ?>

    <section class="dashboard-panel calendar-panel">
        <div class="calendar-heading">
            <div><span class="calendar-kicker">Institution schedule</span><h2><?php echo e($range['label']); ?></h2><p>All dates and times use the institution application timezone: <?php echo e((string) app_config()['timezone']); ?>.</p></div>
            <div class="calendar-actions">
                <?php if ($canCreate): ?><a class="btn btn-outline-primary" href="<?php echo e(route_url('/admin/academics/calendar') . '?' . http_build_query(['view' => $filters['view'], 'month' => $filters['month'], 'date' => $filters['date'], 'form' => 'holiday'])); ?>">Add holiday</a><a class="btn btn-cobalt" href="<?php echo e(route_url('/admin/academics/calendar') . '?' . http_build_query(['view' => $filters['view'], 'month' => $filters['month'], 'date' => $filters['date'], 'form' => 'event'])); ?>">Add event</a><?php endif; ?>
                <?php if ($canViewExaminations): ?><a class="btn btn-outline-secondary" href="<?php echo e(route_url('/admin/academics/examinations')); ?>">Manage examinations</a><?php endif; ?>
            </div>
        </div>
        <div class="calendar-toolbar">
            <nav class="calendar-view-tabs" aria-label="Calendar views">
                <?php foreach (['month' => 'Month', 'week' => 'Week', 'upcoming' => 'Upcoming'] as $viewName => $viewLabel): ?><a class="<?php echo $filters['view'] === $viewName ? 'is-active' : ''; ?>" href="<?php echo e($calendarLink($viewName, $filters['month'], $filters['date'])); ?>"><?php echo e($viewLabel); ?></a><?php endforeach; ?>
            </nav>
            <?php
            $anchorDate = $filters['view'] === 'month' ? $filters['month'] . '-01' : $filters['date'];
            $step = $filters['view'] === 'month' ? 'month' : ($filters['view'] === 'week' ? 'week' : 'month');
            $previous = (new DateTimeImmutable($anchorDate))->modify('-1 ' . $step);
            $next = (new DateTimeImmutable($anchorDate))->modify('+1 ' . $step);
            $previousMonth = $previous->format('Y-m');
            $nextMonth = $next->format('Y-m');
            $previousDate = $previous->format('Y-m-d');
            $nextDate = $next->format('Y-m-d');
            ?>
            <div class="calendar-period-nav">
                <a class="btn btn-sm btn-outline-secondary" href="<?php echo e($calendarLink($filters['view'], $previousMonth, $previousDate)); ?>" aria-label="Previous period">&larr;</a>
                <a class="btn btn-sm btn-outline-secondary" href="<?php echo e($calendarLink($filters['view'], date('Y-m'), date('Y-m-d'))); ?>">Today</a>
                <a class="btn btn-sm btn-outline-secondary" href="<?php echo e($calendarLink($filters['view'], $nextMonth, $nextDate)); ?>" aria-label="Next period">&rarr;</a>
            </div>
        </div>

        <?php if ($filters['view'] === 'upcoming'): ?>
            <?php if ($calendarItems === []): ?><div class="calendar-empty">No holidays, events, or examinations in this period.</div><?php else: ?>
                <div class="calendar-upcoming-list">
                    <?php foreach ($calendarItems as $item): ?>
                        <?php $itemUrl = $item['type'] === 'holiday'
                            ? route_url('/admin/academics/calendar') . '?' . http_build_query(['view' => $filters['view'], 'month' => $filters['month'], 'date' => $filters['date'], 'edit_holiday' => $item['id']])
                            : route_url('/admin/academics/calendar') . '?' . http_build_query(['view' => $filters['view'], 'month' => $filters['month'], 'date' => $filters['date'], 'edit_event' => $item['id']]); ?>
                        <article class="calendar-upcoming-item is-<?php echo e($item['type']); ?>">
                            <time datetime="<?php echo e($item['start_date']); ?>"><?php echo e(date('D, j M Y', strtotime($item['start_date']))); ?><?php if ($item['end_date'] !== $item['start_date']): ?> – <?php echo e(date('j M Y', strtotime($item['end_date']))); ?><?php endif; ?></time>
                            <div><span class="calendar-type-label"><?php echo e(ucfirst(str_replace('_', ' ', $item['category']))); ?><?php if ($item['type'] === 'examination'): ?> · Examination<?php endif; ?></span><h3><?php echo e($item['title']); ?></h3>
                                <?php if ($item['start_time'] !== null): ?><p><?php echo e($item['start_time'] . ' – ' . $item['end_time']); ?><?php if ($item['venue'] !== ''): ?> · <?php echo e($item['venue']); ?><?php endif; ?></p><?php elseif ($item['venue'] !== ''): ?><p><?php echo e($item['venue']); ?></p><?php endif; ?>
                                <?php if ($item['description'] !== ''): ?><p><?php echo e($item['description']); ?></p><?php endif; ?>
                                <span class="calendar-status is-<?php echo e($item['status']); ?>"><?php echo e(ucwords(str_replace('_', ' ', $item['status']))); ?></span>
                            </div>
                            <?php if ($canEdit && in_array($item['type'], ['holiday', 'event'], true)): ?><a class="btn btn-sm btn-outline-secondary" href="<?php echo e($itemUrl); ?>">Edit</a><?php endif; ?>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        <?php else: ?>
            <div class="academic-calendar-grid" role="grid" aria-label="<?php echo e($filters['view'] === 'month' ? 'Monthly' : 'Weekly'); ?> academic calendar">
                <?php foreach (['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'] as $weekday): ?><div class="calendar-weekday" role="columnheader"><?php echo e($weekday); ?></div><?php endforeach; ?>
                <?php
                $day = new DateTimeImmutable($range['start']);
                $lastDay = new DateTimeImmutable($range['end']);
                while ($day <= $lastDay):
                    $dateKey = $day->format('Y-m-d');
                    $outsideMonth = $filters['view'] === 'month' && $day->format('Y-m') !== $filters['month'];
                    ?>
                    <section class="calendar-day<?php echo $outsideMonth ? ' is-outside-month' : ''; ?><?php echo $dateKey === date('Y-m-d') ? ' is-today' : ''; ?>" role="gridcell" aria-label="<?php echo e($day->format('l, j F Y')); ?>">
                        <time class="calendar-day-number" datetime="<?php echo e($dateKey); ?>"><?php echo e($day->format('j')); ?></time>
                        <?php foreach ($itemsByDate[$dateKey] ?? [] as $item): ?>
                            <?php $itemUrl = $item['type'] === 'holiday'
                                ? route_url('/admin/academics/calendar') . '?' . http_build_query(['view' => $filters['view'], 'month' => $filters['month'], 'date' => $filters['date'], 'edit_holiday' => $item['id']])
                                : route_url('/admin/academics/calendar') . '?' . http_build_query(['view' => $filters['view'], 'month' => $filters['month'], 'date' => $filters['date'], 'edit_event' => $item['id']]); ?>
                            <details class="calendar-entry is-<?php echo e($item['type']); ?> is-<?php echo e($item['status']); ?>">
                                <summary><?php if ($item['start_time'] !== null): ?><span><?php echo e($item['start_time']); ?></span><?php endif; ?><?php echo e($item['title']); ?></summary>
                                <div class="calendar-entry-details">
                                    <span><?php echo e(ucfirst(str_replace('_', ' ', $item['category']))); ?><?php if ($item['status'] !== 'active' && $item['status'] !== 'published' && $item['status'] !== 'scheduled'): ?> · <?php echo e(ucwords(str_replace('_', ' ', $item['status']))); ?><?php endif; ?></span>
                                    <?php if ($item['end_date'] !== $item['start_date']): ?><p><?php echo e(date('j M', strtotime($item['start_date'])) . ' – ' . date('j M Y', strtotime($item['end_date']))); ?></p><?php endif; ?>
                                    <?php if ($item['end_time'] !== null): ?><p><?php echo e(($item['start_time'] ?? '') . ' – ' . $item['end_time']); ?></p><?php endif; ?>
                                    <?php if ($item['venue'] !== ''): ?><p><?php echo e($item['venue']); ?></p><?php endif; ?>
                                    <?php if ($item['description'] !== ''): ?><p><?php echo e($item['description']); ?></p><?php endif; ?>
                                    <?php if ($item['type'] === 'event'): ?><p>Visibility: <?php echo e(ucfirst($item['visibility'])); ?></p><?php endif; ?>
                                    <?php if ($canEdit && in_array($item['type'], ['holiday', 'event'], true)): ?><a href="<?php echo e($itemUrl); ?>">Edit</a><?php endif; ?>
                                    <?php if ($canDelete && in_array($item['type'], ['holiday', 'event'], true)): ?>
                                        <form method="post" action="<?php echo e(route_url('/admin/academics/calendar') . '?' . http_build_query(['view' => $filters['view'], 'month' => $filters['month'], 'date' => $filters['date']])); ?>">
                                            <?php echo csrf_field(); ?><input type="hidden" name="action" value="<?php echo e($item['type'] === 'holiday' ? 'delete_holiday' : 'delete_event'); ?>"><input type="hidden" name="entry_id" value="<?php echo e((string) $item['id']); ?>">
                                            <button class="btn btn-sm btn-link text-danger p-0" type="submit">Delete</button>
                                        </form>
                                    <?php endif; ?>
                                    <?php if ($item['type'] === 'examination'): ?><a href="<?php echo e(route_url('/admin/academics/examinations')); ?>">Examination details</a><?php endif; ?>
                                </div>
                            </details>
                        <?php endforeach; ?>
                    </section>
                    <?php $day = $day->modify('+1 day'); ?>
                <?php endwhile; ?>
            </div>
        <?php endif; ?>

        <div class="calendar-legend" aria-label="Calendar legend">
            <span class="legend-holiday">Holiday</span><span class="legend-event">Institutional event</span><span class="legend-examination">Examination</span>
        </div>
    </section>
<?php endif; ?>
<?php render_app_page_end('admin'); ?>
