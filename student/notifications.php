<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/page-placeholder.php';
require_once __DIR__ . '/../services/student-portal-service.php';

require_http_methods(['GET', 'POST']);
require_placeholder_route_access();
$db = db_connect();
$context = student_portal_current_context($db);
if ($context === null) {
    http_response_code(403);
    exit('Student access is unavailable.');
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf_token();
    $notificationId = filter_input(INPUT_POST, 'notification_id', FILTER_VALIDATE_INT);
    if (!is_int($notificationId) || $notificationId < 1
        || !student_portal_mark_notification_read($db, $context, $notificationId)) {
        set_flash('warning', 'That notification is no longer available.');
    } else {
        set_flash('success', 'Notification marked as read.');
    }
    $requestedPage = filter_input(INPUT_POST, 'page', FILTER_VALIDATE_INT);
    $redirectPage = $requestedPage === false || $requestedPage === null ? 1 : max(1, $requestedPage);
    safe_redirect('/student/notifications?page=' . $redirectPage, 303);
}
$requestedPage = filter_input(INPUT_GET, 'page', FILTER_VALIDATE_INT);
$requestedPage = $requestedPage === false || $requestedPage === null ? 1 : max(1, $requestedPage);
$notifications = student_portal_get_notifications($db, $context, $requestedPage);

render_app_page_start(
    'Notifications',
    'Private portal notifications sent to your student account.',
    'student',
    ['admin-dashboard.css', 'student-portal.css']
);
?>
<?php echo render_flash_messages(); ?>
<section class="dashboard-panel">
    <?php if ($notifications['items'] === []): ?>
        <p class="text-muted mb-0">There are no portal notifications.</p>
    <?php else: ?>
        <div class="list-group list-group-flush">
            <?php foreach ($notifications['items'] as $notification): ?>
                <article class="list-group-item px-0 py-3">
                    <div class="d-flex flex-wrap justify-content-between gap-2">
                        <h2 class="h6 mb-1"><?php echo e($notification['title']); ?></h2>
                        <time class="small text-muted" datetime="<?php echo e($notification['created_at']); ?>"><?php echo e(date('j M Y, g:i a', strtotime($notification['created_at']))); ?></time>
                    </div>
                    <p class="mb-2"><?php echo nl2br(e($notification['message'])); ?></p>
                    <div class="d-flex justify-content-between align-items-center gap-2">
                        <span class="badge <?php echo $notification['status'] === 'read' || $notification['read_at'] !== null ? 'text-bg-secondary' : 'text-bg-primary'; ?>"><?php echo $notification['status'] === 'read' || $notification['read_at'] !== null ? 'Read' : 'Unread'; ?></span>
                        <?php if ($notification['status'] !== 'read' && $notification['read_at'] === null): ?>
                            <form method="post" action="<?php echo e(route_url('/student/notifications')); ?>" class="m-0">
                                <?php echo csrf_field(); ?>
                                <input type="hidden" name="notification_id" value="<?php echo (int) $notification['id']; ?>">
                                <input type="hidden" name="page" value="<?php echo (int) $notifications['page']; ?>">
                                <button class="btn btn-sm btn-outline-primary" type="submit">Mark as read</button>
                            </form>
                        <?php endif; ?>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
        <?php if ($notifications['page_count'] > 1): ?><nav class="mt-3" aria-label="Notification pages"><ul class="pagination pagination-sm mb-0">
            <?php for ($page = 1; $page <= $notifications['page_count']; $page++): ?><li class="page-item<?php echo $page === $notifications['page'] ? ' active' : ''; ?>"><a class="page-link" href="<?php echo e(route_url('/student/notifications?page=' . $page)); ?>"><?php echo $page; ?></a></li><?php endfor; ?>
        </ul></nav><?php endif; ?>
    <?php endif; ?>
</section>
<?php render_app_page_end('student'); ?>
