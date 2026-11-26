<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/page-placeholder.php';
require_once __DIR__ . '/../services/parent-portal-service.php';
require_once __DIR__ . '/../services/student-photo-service.php';

require_http_methods(['GET', 'HEAD', 'POST']);
require_placeholder_route_access();
$user = current_user();
$studentId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if ($user === null || $user['user_type'] !== 'parent'
    || !is_int($studentId) || $studentId < 1) {
    http_response_code(404);
    exit('Student photo not found.');
}
$db = db_connect();
$parent = parent_portal_get_parent_context(
    $db,
    (int) $user['id'],
    (int) $user['institution_id']
);
if ($parent === null) {
    http_response_code(403);
    exit('Parent access is unavailable.');
}

if (in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
    $photoPath = student_photo_parent_path(
        $db,
        (int) $user['id'],
        (int) $user['institution_id'],
        $studentId
    );
    student_photo_send_image($photoPath, ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD');
    exit;
}

require_post();
require_valid_csrf_token();
try {
    student_photo_update(
        $db,
        (int) $user['institution_id'],
        $studentId,
        (int) $user['id'],
        'parent',
        is_array($_FILES['photo'] ?? null) ? $_FILES['photo'] : []
    );
    set_flash('success', 'The student photo has been updated.');
} catch (InvalidArgumentException $exception) {
    set_flash('danger', $exception->getMessage());
} catch (OutOfBoundsException) {
    http_response_code(404);
    exit('Student photo not found.');
}
safe_redirect(route_url('/parent/children'));
