<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/page-placeholder.php';
require_once __DIR__ . '/../../services/student-auth-service.php';

require_http_methods(['POST']);
require_placeholder_route_access();
require_valid_csrf_token();
$studentId = filter_input(INPUT_POST, 'student_id', FILTER_VALIDATE_INT);
if (!is_int($studentId) || $studentId < 1) {
    set_flash('danger', 'Choose a valid student record.');
    safe_redirect('/admin/students/index', 303);
}
$actor = current_user();
$institutionId = authenticated_institution_id(['super_admin', 'admin', 'staff']);
if ($actor === null || $institutionId === null) {
    http_response_code(403);
    exit('Institution access is unavailable for this account.');
}
$actorUserId = ($actor['identity_type'] ?? null) === 'platform_admin'
    ? null
    : (int) $actor['id'];
try {
    $result = student_auth_create_account_for_existing(
        db_connect(),
        $institutionId,
        $studentId,
        $actorUserId,
        (string) $actor['user_type']
    );
    $type = ($result['status'] ?? null) === 'failed' ? 'warning' : 'success';
    set_flash($type, student_auth_account_notice($result));
} catch (InvalidArgumentException | DomainException | OutOfBoundsException $exception) {
    set_flash('danger', $exception->getMessage());
} catch (Throwable $exception) {
    log_error('student_account_creation_failed', [
        'error_type' => get_class($exception),
        'error_code' => $exception->getCode(),
    ]);
    set_flash('danger', 'The Student Portal account could not be created.');
}

safe_redirect('/admin/students/view?id=' . $studentId, 303);
