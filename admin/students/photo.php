<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/page-placeholder.php';
require_once __DIR__ . '/../../services/student-management-service.php';
require_once __DIR__ . '/../../services/student-photo-service.php';

require_http_methods(['GET', 'HEAD', 'POST']);
require_placeholder_route_access();
$institutionId = student_management_institution_id();
$studentId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!is_int($studentId) || $studentId < 1) {
    http_response_code(404);
    exit('Student photo not found.');
}
$db = db_connect();

if (in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
    $photoPath = student_photo_admin_path($db, $institutionId, $studentId);
    student_photo_send_image($photoPath, ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD');
    exit;
}

require_post();
require_valid_csrf_token();
$user = current_user();
if ($user === null) {
    http_response_code(403);
    exit('Forbidden.');
}
try {
    student_photo_update(
        $db,
        $institutionId,
        $studentId,
        (int) $user['id'],
        (string) $user['user_type'],
        is_array($_FILES['photo'] ?? null) ? $_FILES['photo'] : []
    );
    set_flash('success', 'The student photo has been updated.');
} catch (InvalidArgumentException $exception) {
    set_flash('danger', $exception->getMessage());
} catch (OutOfBoundsException) {
    http_response_code(404);
    exit('Student photo not found.');
}
safe_redirect(route_url('/admin/students/edit') . '?id=' . $studentId);
