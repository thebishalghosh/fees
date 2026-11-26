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
$results = ['items' => [], 'total' => 0, 'page' => 1, 'page_count' => 1];
$upcoming = [];
if ($context['academic_available']) {
    $requestedPage = filter_input(INPUT_GET, 'page', FILTER_VALIDATE_INT);
    $requestedPage = $requestedPage === false || $requestedPage === null ? 1 : max(1, $requestedPage);
    $results = student_portal_get_published_results($db, $context, $requestedPage);
    $today = date('Y-m-d');
    $examEnd = (new DateTimeImmutable($today))->modify('+180 days')->format('Y-m-d');
    $upcoming = student_portal_get_upcoming_examinations(
        $db,
        $context,
        $today,
        $examEnd,
        100
    );
}

render_app_page_start(
    'Examinations & Results',
    'Upcoming examinations for your cohort and results released by your institution.',
    'student',
    ['admin-dashboard.css', 'student-portal.css']
);
?>
<section class="dashboard-panel mb-4">
    <?php if (!$context['academic_available']): ?>
        <p class="text-muted mb-0">Examinations and results are unavailable until your institution completes academic setup.</p>
    <?php else: ?>
    <h2 class="h5">Upcoming examinations</h2>
    <?php if ($upcoming === []): ?><p class="text-muted mb-0">No upcoming examinations are scheduled for your current cohort.</p>
    <?php else: ?><div class="table-responsive"><table class="table align-middle mb-0">
        <thead><tr><th>Examination</th><th>Date</th><th>Time</th><th>Course / batch</th></tr></thead>
        <tbody><?php foreach ($upcoming as $exam): ?><tr>
            <td><?php echo e($exam['name']); ?></td>
            <td><?php echo e(date('j M Y', strtotime($exam['exam_date']))); ?></td>
            <td><?php echo $exam['start_time'] === null ? '—' : e(substr((string) $exam['start_time'], 0, 5) . ($exam['end_time'] === null ? '' : '–' . substr((string) $exam['end_time'], 0, 5))); ?></td>
            <td><?php echo e(trim(implode(' / ', array_filter([$exam['course_name'] ?? null, $exam['batch_name'] ?? null], static fn(mixed $value): bool => is_string($value) && trim($value) !== '')))); ?></td>
        </tr><?php endforeach; ?></tbody>
    </table></div><?php endif; ?>
    <?php endif; ?>
</section>
<section class="dashboard-panel">
    <?php if ($context['academic_available']): ?>
    <h2 class="h5">Published results</h2>
    <?php if ($results['items'] === []): ?>
        <p class="text-muted mb-0">There are no results released for your student record. Unpublished results are not shown.</p>
    <?php else: ?>
        <div class="table-responsive"><table class="table align-middle mb-0">
            <thead><tr><th>Examination</th><th>Date</th><th>Course</th><th>Marks</th><th>Percentage</th><th>Published</th></tr></thead>
            <tbody><?php foreach ($results['items'] as $result): ?><tr>
                <td><?php echo e($result['examination_name']); ?></td>
                <td><?php echo e(date('j M Y', strtotime($result['exam_date']))); ?></td>
                <td><?php echo e($result['course_name'] ?: '—'); ?></td>
                <td><?php echo e(number_format((float) $result['marks_obtained'], 2)); ?><?php if ($result['max_marks'] !== null): ?> / <?php echo e(number_format((float) $result['max_marks'], 2)); ?><?php endif; ?></td>
                <td><?php echo $result['percentage'] === null ? '—' : e(number_format((float) $result['percentage'], 1) . '%'); ?></td>
                <td><?php echo e($result['results_published_at']); ?></td>
            </tr><?php endforeach; ?></tbody>
        </table></div>
        <?php if ($results['page_count'] > 1): ?><nav class="mt-3" aria-label="Published result pages"><ul class="pagination pagination-sm mb-0">
            <?php for ($page = 1; $page <= $results['page_count']; $page++): ?><li class="page-item<?php echo $page === $results['page'] ? ' active' : ''; ?>"><a class="page-link" href="<?php echo e(route_url('/student/examinations?page=' . $page)); ?>"><?php echo $page; ?></a></li><?php endfor; ?>
        </ul></nav><?php endif; ?>
    <?php endif; ?>
    <?php else: ?>
        <h2 class="h5">Published results</h2><p class="text-muted mb-0">Results are unavailable until your institution completes academic setup.</p>
    <?php endif; ?>
</section>
<?php render_app_page_end('student'); ?>
