<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/page-placeholder.php';
require_once __DIR__ . '/../services/student-portal-service.php';

require_http_methods(['GET', 'HEAD']);
require_placeholder_route_access();
$db = db_connect();
$context = student_portal_current_context($db);
if ($context === null) {
    http_response_code(403);
    exit('Student access is unavailable.');
}
$placement = $context['placement'];
$summary = null;
$monthly = [];
$history = ['records' => [], 'total' => 0, 'page' => 1, 'total_pages' => 1];
$thresholds = attendance_reporting_default_thresholds();
if (is_array($placement)) {
    $dateFrom = (string) $placement['academic_year_start'];
    $dateTo = min(date('Y-m-d'), (string) $placement['academic_year_end']);
    if ($dateFrom <= $dateTo) {
        $yearId = (int) $placement['academic_year_id'];
        $studentId = (int) $context['student_id'];
        $institutionId = (int) $context['institution_id'];
        $groupId = (int) $placement['academic_group_id'];
        $thresholds = attendance_reporting_get_thresholds($db, $institutionId);
        $summary = attendance_reporting_student_summary($db, $institutionId, $yearId, $studentId, $dateFrom, $dateTo, $groupId);
        $monthly = attendance_reporting_student_monthly($db, $institutionId, $yearId, $studentId, $dateFrom, $dateTo, $groupId);
        $requestedPage = filter_input(INPUT_GET, 'page', FILTER_VALIDATE_INT);
        $requestedPage = $requestedPage === false || $requestedPage === null ? 1 : max(1, $requestedPage);
        $history = attendance_reporting_student_records(
            $db,
            $institutionId,
            $yearId,
            $studentId,
            $dateFrom,
            $dateTo,
            $requestedPage,
            20,
            $groupId
        );
    }
}

render_app_page_start(
    'My Attendance',
    'Attendance records for your current academic year. Institution holidays are excluded from working-day totals.',
    'student',
    ['admin-dashboard.css', 'student-portal.css']
);
?>
<section class="dashboard-panel mb-4">
    <?php if (!is_array($placement)): ?>
        <p class="text-muted mb-0">No current academic placement is available for attendance reporting.</p>
    <?php elseif ($summary === null): ?>
        <p class="text-muted mb-0">Attendance reporting will be available when your academic year begins.</p>
    <?php else: ?>
        <div class="row g-3">
            <div class="col-md-3"><span class="text-muted">Attendance</span><div class="h3 mb-0"><?php echo $summary['attendance_percentage'] === null ? '—' : e(number_format($summary['attendance_percentage'], 1) . '%'); ?></div></div>
            <div class="col-md-3"><span class="text-muted">Working days</span><div class="h3 mb-0"><?php echo e((string) $summary['total_working_days']); ?></div></div>
            <div class="col-md-2"><span class="text-muted">Present</span><div class="h3 mb-0"><?php echo e((string) $summary['present_count']); ?></div></div>
            <div class="col-md-2"><span class="text-muted">Absent</span><div class="h3 mb-0"><?php echo e((string) $summary['absent_count']); ?></div></div>
            <div class="col-md-2"><span class="text-muted">Late</span><div class="h3 mb-0"><?php echo e((string) $summary['late_count']); ?></div></div>
        </div>
        <?php if ($summary['attendance_percentage'] !== null): $attendanceState = attendance_reporting_threshold_status($summary['attendance_percentage'], $thresholds); ?>
            <p class="mt-3 mb-0">Current status: <span class="badge <?php echo $attendanceState === 'good' ? 'text-bg-success' : ($attendanceState === 'warning' ? 'text-bg-warning' : 'text-bg-danger'); ?>"><?php echo e(ucfirst($attendanceState)); ?></span></p>
        <?php endif; ?>
    <?php endif; ?>
</section>
<?php if ($monthly !== []): ?>
<section class="dashboard-panel mb-4">
    <h2 class="h5">Monthly summary</h2>
    <div class="table-responsive"><table class="table align-middle mb-0">
        <thead><tr><th>Month</th><th>Working days</th><th>Present</th><th>Absent</th><th>Late</th><th>Attendance</th></tr></thead>
        <tbody><?php foreach ($monthly as $month): ?><tr>
            <td><?php echo e(date('F Y', strtotime($month['month'] . '-01'))); ?></td>
            <td><?php echo e((string) $month['total_working_days']); ?></td>
            <td><?php echo e((string) $month['present_count']); ?></td>
            <td><?php echo e((string) $month['absent_count']); ?></td>
            <td><?php echo e((string) $month['late_count']); ?></td>
            <td><?php echo $month['attendance_percentage'] === null ? '—' : e(number_format((float) $month['attendance_percentage'], 1) . '%'); ?></td>
        </tr><?php endforeach; ?></tbody>
    </table></div>
</section>
<?php endif; ?>
<section class="dashboard-panel">
    <h2 class="h5">Attendance history</h2>
    <?php if ($history['records'] === []): ?>
        <p class="text-muted mb-0">No finalized daily attendance records are available for this period.</p>
    <?php else: ?>
        <div class="table-responsive"><table class="table align-middle mb-0">
            <thead><tr><th>Date</th><th>Status</th><th>Placement</th></tr></thead>
            <tbody><?php foreach ($history['records'] as $record): ?><tr>
                <td><?php echo e(date('j M Y', strtotime($record['attendance_date']))); ?></td>
                <td><?php echo e(ucfirst((string) $record['status'])); ?></td>
                <td><?php echo e($record['placement_name'] ?: '—'); ?></td>
            </tr><?php endforeach; ?></tbody>
        </table></div>
        <?php if ($history['total_pages'] > 1): ?><nav class="mt-3" aria-label="Attendance history pages">
            <ul class="pagination pagination-sm mb-0">
                <?php for ($page = 1; $page <= $history['total_pages']; $page++): ?>
                    <li class="page-item<?php echo $page === $history['page'] ? ' active' : ''; ?>"><a class="page-link" href="<?php echo e(route_url('/student/attendance?page=' . $page)); ?>"><?php echo $page; ?></a></li>
                <?php endfor; ?>
            </ul>
        </nav><?php endif; ?>
    <?php endif; ?>
</section>
<?php render_app_page_end('student'); ?>
