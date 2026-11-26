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
$announcements = student_portal_get_announcements($db, $context);

render_app_page_start(
    'Announcements',
    'Current institution-wide and cohort-specific announcements.',
    'student',
    ['admin-dashboard.css', 'student-portal.css']
);
?>
<section class="dashboard-panel">
    <?php if ($announcements === []): ?>
        <p class="text-muted mb-0">There are no current announcements.</p>
    <?php else: ?>
        <div class="list-group list-group-flush">
            <?php foreach ($announcements as $announcement): ?>
                <article class="list-group-item px-0 py-3">
                    <div class="d-flex flex-wrap justify-content-between gap-2">
                        <h2 class="h5 mb-1"><?php echo e($announcement['title']); ?></h2>
                        <time class="small text-muted" datetime="<?php echo e($announcement['publish_at'] ?: $announcement['created_at']); ?>"><?php echo e(date('j M Y', strtotime($announcement['publish_at'] ?: $announcement['created_at']))); ?></time>
                    </div>
                    <p class="mb-0"><?php echo nl2br(e($announcement['message'])); ?></p>
                </article>
            <?php endforeach; ?>
        </div>
        <?php if (count($announcements) === 50): ?><p class="small text-muted mt-3 mb-0">Showing the latest 50 announcements.</p><?php endif; ?>
    <?php endif; ?>
</section>
<?php render_app_page_end('student'); ?>
