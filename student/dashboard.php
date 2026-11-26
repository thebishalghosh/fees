<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/page-placeholder.php';
require_once __DIR__ . '/../services/student-portal-service.php';
require_once __DIR__ . '/../services/student-auth-service.php';

require_http_methods(['GET', 'HEAD']);
require_placeholder_route_access();
$db = db_connect();
$context = student_portal_current_context($db);
if ($context === null) {
    http_response_code(403);
    exit('Student access is unavailable.');
}

$placement = $context['placement'];
$academicAvailable = (bool) $context['academic_available'];
$attendanceSummary = null;
$timetable = ['group' => null, 'entries' => []];
$upcomingExaminations = [];
$feeAssignments = student_portal_get_fee_assignments($db, $context);
$announcements = student_portal_get_announcements($db, $context, 4);
$unreadNotifications = student_portal_unread_notification_count($db, $context);
$calendarItems = [];
$today = date('Y-m-d');

if ($academicAvailable && is_array($placement)) {
    $attendanceEnd = min($today, (string) $placement['academic_year_end']);
    if ((string) $placement['academic_year_start'] <= $attendanceEnd) {
        $attendanceSummary = attendance_reporting_student_summary(
            $db,
            (int) $context['institution_id'],
            (int) $placement['academic_year_id'],
            (int) $context['student_id'],
            (string) $placement['academic_year_start'],
            $attendanceEnd,
            (int) $placement['academic_group_id']
        );
    }
    if (timetable_management_schema_ready($db)) {
        $timetable = timetable_management_student_timetable(
            $db,
            (int) $context['institution_id'],
            (int) $context['student_id']
        );
    }
    $examEnd = (new DateTimeImmutable($today))->modify('+60 days')->format('Y-m-d');
    $upcomingExaminations = student_portal_get_upcoming_examinations(
        $db,
        $context,
        $today,
        $examEnd,
        5
    );
}
if (holiday_calendar_schema_ready($db)) {
    $calendarEnd = (new DateTimeImmutable($today))->modify('+60 days')->format('Y-m-d');
    $calendarItems = student_portal_get_calendar_entries($db, $context, $today, $calendarEnd);
}
$outstanding = array_sum(array_map(
    static fn(array $assignment): float => (float) $assignment['outstanding_amount'],
    $feeAssignments
));
$hasEmail = is_string($context['email']) && validate_email($context['email']);
$hasVerifiedEmail = false;
if ($hasEmail) {
    $emailProfile = student_auth_get_own_profile(
        $db,
        (int) $context['user_id'],
        (int) $context['institution_id']
    );
    $hasVerifiedEmail = is_array($emailProfile) && $emailProfile['email_verified_at'] !== null;
}

render_app_page_start(
    'Student Dashboard',
    'Your academic schedule, attendance, published results and account information.',
    'student',
    ['admin-dashboard.css', 'student-portal.css']
);
?>
<?php echo render_flash_messages(); ?>
<section class="dashboard-panel mb-4" aria-labelledby="student-welcome-title">
    <span class="eyebrow"><?php echo e($context['institution_name']); ?></span>
    <h2 id="student-welcome-title">Welcome, <?php echo e($context['full_name']); ?></h2>
    <p class="mb-0"><?php echo e($context['student_code']); ?><?php if (is_array($placement)): ?> · <?php echo e($placement['academic_year_name']); ?><?php endif; ?></p>
</section>
<section class="student-summary-grid" aria-label="Student account summary">
    <?php if ($academicAvailable): ?><article class="student-summary-card">
        <span class="student-summary-label">Attendance</span>
        <p class="student-summary-value"><?php echo $attendanceSummary !== null && $attendanceSummary['attendance_percentage'] !== null
            ? e(number_format($attendanceSummary['attendance_percentage'], 1) . '%')
            : '—'; ?></p>
        <a href="<?php echo e(route_url('/student/attendance')); ?>">View attendance</a>
    </article><?php endif; ?>
    <article class="student-summary-card">
        <span class="student-summary-label">Outstanding fees</span>
        <p class="student-summary-value"><?php echo e(number_format($outstanding, 2)); ?></p>
        <a href="<?php echo e(route_url('/student/fees')); ?>">View fee status</a>
    </article>
    <?php if ($academicAvailable): ?><article class="student-summary-card">
        <span class="student-summary-label">Upcoming examinations</span>
        <p class="student-summary-value"><?php echo count($upcomingExaminations); ?></p>
        <a href="<?php echo e(route_url('/student/examinations')); ?>">View examinations</a>
    </article><?php endif; ?>
    <article class="student-summary-card">
        <span class="student-summary-label">Unread notifications</span>
        <p class="student-summary-value"><?php echo e((string) $unreadNotifications); ?></p>
        <a href="<?php echo e(route_url('/student/notifications')); ?>">View notifications</a>
    </article>
</section>
<?php if ($academicAvailable): ?><div class="row g-4">
    <div class="col-xl-7">
        <section class="dashboard-panel h-100" aria-labelledby="student-schedule-title">
            <div class="dashboard-panel-heading">
                <div><h2 id="student-schedule-title" class="h5">Today’s timetable</h2><p>Published periods for your current academic placement.</p></div>
                <a class="btn btn-sm btn-outline-primary" href="<?php echo e(route_url('/student/timetable')); ?>">Full timetable</a>
            </div>
            <?php
            $todayName = strtolower(date('l'));
            $todayEntries = array_values(array_filter(
                $timetable['entries'],
                static fn(array $entry): bool => $entry['day_of_week'] === $todayName
            ));
            ?>
            <?php if ($timetable['group'] === null): ?>
                <p class="text-muted mb-0">No current timetable placement is available.</p>
            <?php elseif ($todayEntries === []): ?>
                <p class="text-muted mb-0">No published periods are scheduled for today.</p>
            <?php else: ?>
                <div class="table-responsive"><table class="table align-middle mb-0">
                    <thead><tr><th>Time</th><th>Subject</th><th>Teacher</th><th>Room</th></tr></thead>
                    <tbody><?php foreach ($todayEntries as $entry): ?><tr>
                        <td><?php echo e(substr($entry['start_time'], 0, 5) . '–' . substr($entry['end_time'], 0, 5)); ?></td>
                        <td><?php echo e($entry['subject_name']); ?></td>
                        <td><?php echo e($entry['teacher_name']); ?></td>
                        <td><?php echo e(trim((string) $entry['room_code'] . ' ' . (string) $entry['room_name']) ?: '—'); ?></td>
                    </tr><?php endforeach; ?></tbody>
                </table></div>
            <?php endif; ?>
        </section>
    </div>
    <div class="col-xl-5">
        <section class="dashboard-panel h-100" aria-labelledby="student-upcoming-title">
            <div class="dashboard-panel-heading">
                <div><h2 id="student-upcoming-title" class="h5">Upcoming examinations</h2><p>Scheduled for your current cohort.</p></div>
                <a class="btn btn-sm btn-outline-primary" href="<?php echo e(route_url('/student/calendar')); ?>">Calendar</a>
            </div>
            <?php if ($upcomingExaminations === []): ?><p class="text-muted mb-0">No upcoming examinations are published for your current cohort.</p>
            <?php else: ?><ul class="list-group list-group-flush"><?php foreach ($upcomingExaminations as $exam): ?>
                <li class="list-group-item px-0">
                    <div class="d-flex justify-content-between gap-3"><strong><?php echo e($exam['name']); ?></strong><time datetime="<?php echo e($exam['exam_date']); ?>"><?php echo e(date('j M Y', strtotime($exam['exam_date']))); ?></time></div>
                    <?php if ($exam['start_time'] !== null): ?><small class="text-muted"><?php echo e(substr((string) $exam['start_time'], 0, 5)); ?><?php if ($exam['end_time'] !== null): ?> – <?php echo e(substr((string) $exam['end_time'], 0, 5)); ?><?php endif; ?></small><?php endif; ?>
                </li>
            <?php endforeach; ?></ul><?php endif; ?>
        </section>
    </div>
</div>
<?php else: ?>
<section class="dashboard-panel mb-4"><h2 class="h5">Academic modules</h2><p class="mb-0">Academic self-service pages will appear after your institution completes academic setup.</p></section>
<?php endif; ?>
<div class="row g-4 mt-0">
    <div class="col-lg-6">
        <section class="dashboard-panel h-100" aria-labelledby="student-announcements-title">
            <div class="dashboard-panel-heading"><h2 id="student-announcements-title" class="h5">Latest announcements</h2><a href="<?php echo e(route_url('/student/announcements')); ?>">All announcements</a></div>
            <?php if ($announcements === []): ?><p class="text-muted mb-0">There are no current announcements.</p>
            <?php else: ?><div class="list-group list-group-flush"><?php foreach ($announcements as $announcement): ?>
                <article class="list-group-item px-0"><h3 class="h6 mb-1"><?php echo e($announcement['title']); ?></h3><p class="mb-1"><?php echo nl2br(e($announcement['message'])); ?></p><small class="text-muted"><?php echo e($announcement['publish_at'] ?: $announcement['created_at']); ?></small></article>
            <?php endforeach; ?></div><?php endif; ?>
        </section>
    </div>
    <?php if ($academicAvailable): ?><div class="col-lg-6">
        <section class="dashboard-panel h-100" aria-labelledby="student-calendar-title">
            <div class="dashboard-panel-heading"><h2 id="student-calendar-title" class="h5">Upcoming calendar</h2><a href="<?php echo e(route_url('/student/calendar')); ?>">Full calendar</a></div>
            <?php if ($calendarItems === []): ?><p class="text-muted mb-0">No upcoming holidays, events, or examinations in the next 60 days.</p>
            <?php else: ?><ul class="list-group list-group-flush"><?php foreach (array_slice($calendarItems, 0, 5) as $item): ?>
                <li class="list-group-item px-0 d-flex justify-content-between gap-3"><div><strong><?php echo e($item['title']); ?></strong><div><small class="text-muted"><?php echo e(ucfirst((string) $item['type'])); ?></small></div></div><time datetime="<?php echo e($item['start_date']); ?>"><?php echo e(date('j M', strtotime($item['start_date']))); ?></time></li>
            <?php endforeach; ?></ul><?php endif; ?>
        </section>
    </div><?php endif; ?>
</div>
<section class="dashboard-panel mt-4" aria-labelledby="student-security-title">
    <div class="dashboard-panel-heading"><div><h2 id="student-security-title" class="h5">Account security</h2><p><?php echo $hasVerifiedEmail ? 'Your recovery email is verified.' : ($hasEmail ? 'Verify your recovery email to use password recovery.' : 'No recovery email is registered. Contact your institution to update it.'); ?></p></div><a class="btn btn-sm btn-outline-primary" href="<?php echo e(route_url($hasEmail && !$hasVerifiedEmail ? '/student/verify-email' : '/student/profile')); ?>"><?php echo $hasEmail && !$hasVerifiedEmail ? 'Verify email' : 'My profile'; ?></a></div>
</section>
<?php render_app_page_end('student'); ?>
