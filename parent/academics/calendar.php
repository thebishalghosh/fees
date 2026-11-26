<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/page-placeholder.php';
require_once __DIR__ . '/../../services/parent-portal-service.php';
require_once __DIR__ . '/../../services/holiday-calendar-service.php';

require_http_methods(['GET', 'HEAD']);
require_placeholder_route_access();
$db = db_connect();
$context = parent_portal_require_current_parent($db);
$institutionId = (int) $context['user']['institution_id'];
$errors = [];
try {
    $filters = holiday_calendar_validate_filters([
        'view' => is_string($_GET['view'] ?? null) ? $_GET['view'] : 'month',
        'date' => is_string($_GET['date'] ?? null) ? $_GET['date'] : date('Y-m-d'),
        'month' => is_string($_GET['month'] ?? null) ? $_GET['month'] : date('Y-m'),
    ]);
} catch (InvalidArgumentException $exception) {
    $errors[] = $exception->getMessage();
    $filters = holiday_calendar_validate_filters([]);
}
$range = holiday_calendar_view_range($filters);
$items = [];
$schemaReady = holiday_calendar_schema_ready($db);
if ($schemaReady) {
    try {
        $items = holiday_calendar_get_entries(
            $db,
            $institutionId,
            $range['start'],
            $range['end'],
            'parent'
        );
    } catch (Throwable $exception) {
        log_error('parent_academic_calendar_load_failed', [
            'error_type' => get_class($exception),
            'error_code' => $exception->getCode(),
        ]);
        $errors[] = 'Calendar entries could not be loaded.';
    }
}
$calendarLink = static function (string $view, string $month, string $date): string {
    return route_url('/parent/academics/calendar') . '?' . http_build_query([
        'view' => $view,
        'month' => $month,
        'date' => $date,
    ]);
};
render_app_page_start(
    'Academic Calendar',
    'Institution holidays, published events, and scheduled examinations.',
    'parent',
    ['admin-dashboard.css', 'academic-calendar.css']
);
?>
<?php foreach ($errors as $error): ?><div class="alert alert-danger" role="alert"><?php echo e($error); ?></div><?php endforeach; ?>
<?php if (!$schemaReady): ?>
    <section class="dashboard-panel calendar-panel"><h2>Calendar temporarily unavailable</h2><p>The institution calendar has not been configured yet.</p></section>
<?php else: ?>
    <?php
    $itemsByDate = [];
    foreach ($items as $item) {
        $start = max($item['start_date'], $range['start']);
        $end = min($item['end_date'], $range['end']);
        $day = new DateTimeImmutable($start);
        $lastDay = new DateTimeImmutable($end);
        while ($day <= $lastDay) {
            $itemsByDate[$day->format('Y-m-d')][] = $item;
            $day = $day->modify('+1 day');
        }
    }
    ?>
    <section class="dashboard-panel calendar-panel">
        <div class="calendar-heading"><div><span class="calendar-kicker">Institution schedule</span><h2><?php echo e($range['label']); ?></h2><p>Dates and times use the institution application timezone: <?php echo e((string) app_config()['timezone']); ?>.</p></div></div>
        <div class="calendar-toolbar">
            <nav class="calendar-view-tabs" aria-label="Calendar views">
                <?php foreach (['month' => 'Month', 'week' => 'Week', 'upcoming' => 'Upcoming'] as $viewName => $viewLabel): ?><a class="<?php echo $filters['view'] === $viewName ? 'is-active' : ''; ?>" href="<?php echo e($calendarLink($viewName, $filters['month'], $filters['date'])); ?>"><?php echo e($viewLabel); ?></a><?php endforeach; ?>
            </nav>
            <?php
            $anchorDate = $filters['view'] === 'month' ? $filters['month'] . '-01' : $filters['date'];
            $step = $filters['view'] === 'month' ? 'month' : ($filters['view'] === 'week' ? 'week' : 'month');
            $previous = (new DateTimeImmutable($anchorDate))->modify('-1 ' . $step);
            $next = (new DateTimeImmutable($anchorDate))->modify('+1 ' . $step);
            ?>
            <div class="calendar-period-nav">
                <a class="btn btn-sm btn-outline-secondary" href="<?php echo e($calendarLink($filters['view'], $previous->format('Y-m'), $previous->format('Y-m-d'))); ?>" aria-label="Previous period">&larr;</a>
                <a class="btn btn-sm btn-outline-secondary" href="<?php echo e($calendarLink($filters['view'], date('Y-m'), date('Y-m-d'))); ?>">Today</a>
                <a class="btn btn-sm btn-outline-secondary" href="<?php echo e($calendarLink($filters['view'], $next->format('Y-m'), $next->format('Y-m-d'))); ?>" aria-label="Next period">&rarr;</a>
            </div>
        </div>
        <?php if ($filters['view'] === 'upcoming'): ?>
            <?php if ($items === []): ?><div class="calendar-empty">No upcoming holidays, events, or examinations.</div><?php else: ?>
                <div class="calendar-upcoming-list">
                    <?php foreach ($items as $item): ?><article class="calendar-upcoming-item is-<?php echo e($item['type']); ?>">
                        <time datetime="<?php echo e($item['start_date']); ?>"><?php echo e(date('D, j M Y', strtotime($item['start_date']))); ?><?php if ($item['end_date'] !== $item['start_date']): ?> – <?php echo e(date('j M Y', strtotime($item['end_date']))); ?><?php endif; ?></time>
                        <div><span class="calendar-type-label"><?php echo e(ucfirst(str_replace('_', ' ', $item['category']))); ?><?php if ($item['type'] === 'examination'): ?> · Examination<?php endif; ?></span><h3><?php echo e($item['title']); ?></h3>
                            <?php if ($item['start_time'] !== null): ?><p><?php echo e($item['start_time'] . ' – ' . $item['end_time']); ?><?php if ($item['venue'] !== ''): ?> · <?php echo e($item['venue']); ?><?php endif; ?></p><?php elseif ($item['venue'] !== ''): ?><p><?php echo e($item['venue']); ?></p><?php endif; ?>
                            <?php if ($item['description'] !== ''): ?><p><?php echo e($item['description']); ?></p><?php endif; ?>
                        </div>
                    </article><?php endforeach; ?>
                </div>
            <?php endif; ?>
        <?php else: ?>
            <div class="academic-calendar-grid" role="grid" aria-label="<?php echo e($filters['view'] === 'month' ? 'Monthly' : 'Weekly'); ?> academic calendar">
                <?php foreach (['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'] as $weekday): ?><div class="calendar-weekday" role="columnheader"><?php echo e($weekday); ?></div><?php endforeach; ?>
                <?php $day = new DateTimeImmutable($range['start']); $lastDay = new DateTimeImmutable($range['end']); ?>
                <?php while ($day <= $lastDay): $dateKey = $day->format('Y-m-d'); $outsideMonth = $filters['view'] === 'month' && $day->format('Y-m') !== $filters['month']; ?>
                    <section class="calendar-day<?php echo $outsideMonth ? ' is-outside-month' : ''; ?><?php echo $dateKey === date('Y-m-d') ? ' is-today' : ''; ?>" role="gridcell" aria-label="<?php echo e($day->format('l, j F Y')); ?>">
                        <time class="calendar-day-number" datetime="<?php echo e($dateKey); ?>"><?php echo e($day->format('j')); ?></time>
                        <?php foreach ($itemsByDate[$dateKey] ?? [] as $item): ?><details class="calendar-entry is-<?php echo e($item['type']); ?> is-<?php echo e($item['status']); ?>">
                            <summary><?php if ($item['start_time'] !== null): ?><span><?php echo e($item['start_time']); ?></span><?php endif; ?><?php echo e($item['title']); ?></summary>
                            <div class="calendar-entry-details">
                                <span><?php echo e(ucfirst(str_replace('_', ' ', $item['category']))); ?></span>
                                <?php if ($item['end_date'] !== $item['start_date']): ?><p><?php echo e(date('j M', strtotime($item['start_date'])) . ' – ' . date('j M Y', strtotime($item['end_date']))); ?></p><?php endif; ?>
                                <?php if ($item['end_time'] !== null): ?><p><?php echo e(($item['start_time'] ?? '') . ' – ' . $item['end_time']); ?></p><?php endif; ?>
                                <?php if ($item['venue'] !== ''): ?><p><?php echo e($item['venue']); ?></p><?php endif; ?>
                                <?php if ($item['description'] !== ''): ?><p><?php echo e($item['description']); ?></p><?php endif; ?>
                            </div>
                        </details><?php endforeach; ?>
                    </section>
                    <?php $day = $day->modify('+1 day'); ?>
                <?php endwhile; ?>
            </div>
        <?php endif; ?>
        <div class="calendar-legend"><span class="legend-holiday">Holiday</span><span class="legend-event">Institutional event</span><span class="legend-examination">Examination</span></div>
    </section>
<?php endif; ?>
<?php render_app_page_end('parent'); ?>
