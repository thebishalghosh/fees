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
$subjects = student_portal_get_subjects($db, $context);

render_app_page_start(
    'My Subjects',
    'Subjects assigned to your current academic placement.',
    'student',
    ['admin-dashboard.css', 'student-portal.css']
);
?>
<section class="dashboard-panel">
    <?php if (!is_array($context['placement'])): ?>
        <p class="text-muted mb-0">No current academic placement is available.</p>
    <?php elseif ($subjects === []): ?>
        <p class="text-muted mb-0">No active subjects are assigned to your current placement.</p>
    <?php else: ?>
        <div class="table-responsive"><table class="table align-middle mb-0">
            <thead><tr><th>Subject</th><th>Code</th><th>Instructor</th></tr></thead>
            <tbody><?php foreach ($subjects as $subject): ?><tr>
                <td><?php echo e($subject['name']); ?></td>
                <td><?php echo e($subject['code'] ?: '—'); ?></td>
                <td><?php echo e($subject['instructor_name']); ?></td>
            </tr><?php endforeach; ?></tbody>
        </table></div>
    <?php endif; ?>
</section>
<?php render_app_page_end('student'); ?>
