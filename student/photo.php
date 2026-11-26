<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/page-placeholder.php';
require_once __DIR__ . '/../services/student-portal-service.php';
require_once __DIR__ . '/../services/student-photo-service.php';

require_http_methods(['GET', 'HEAD', 'POST']);
require_placeholder_route_access();
$db = db_connect();
$context = student_portal_current_context($db);
if ($context === null) {
    http_response_code(403);
    exit('Student access is unavailable.');
}

if (in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
    student_photo_send_image($context['photo_path'], ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD');
    exit;
}

require_post();
require_valid_csrf_token();
try {
    student_photo_update(
        $db,
        (int) $context['institution_id'],
        (int) $context['student_id'],
        (int) $context['user_id'],
        'student',
        is_array($_FILES['photo'] ?? null) ? $_FILES['photo'] : []
    );
    set_flash('success', 'Your student photo has been updated.');
} catch (InvalidArgumentException $exception) {
    set_flash('danger', $exception->getMessage());
} catch (OutOfBoundsException) {
    http_response_code(404);
    exit('Student access is unavailable.');
}
safe_redirect(route_url('/student/profile'));
