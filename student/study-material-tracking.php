<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/page-placeholder.php';
require_once __DIR__ . '/../services/study-material-service.php';
require_once __DIR__ . '/../services/student-portal-service.php';

require_http_methods(['POST']);
require_placeholder_route_access();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$db = db_connect();
$context = student_portal_current_context($db);
if ($context === null) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Student access is unavailable.']);
    exit;
}
$payload = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($payload) || !verify_csrf_token(is_string($payload['csrf_token'] ?? null) ? $payload['csrf_token'] : null)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Invalid request token.']);
    exit;
}
$materialId = filter_var($payload['material_id'] ?? null, FILTER_VALIDATE_INT);
$action = (string) ($payload['action'] ?? '');
if ($materialId === false) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Invalid material.']);
    exit;
}
try {
    if ($action === 'start') {
        $result = study_material_start_session($db, (int) $context['institution_id'], (int) $context['student_id'], (int) $materialId);
        echo json_encode(['ok' => true] + $result);
    } elseif ($action === 'resume') {
        $result = study_material_start_session(
            $db,
            (int) $context['institution_id'],
            (int) $context['student_id'],
            (int) $materialId,
            true
        );
        echo json_encode(['ok' => true] + $result);
    } elseif ($action === 'heartbeat') {
        $token = (string) ($payload['session_token'] ?? '');
        $eventKey = (string) ($payload['event_key'] ?? '');
        $page = filter_var($payload['page'] ?? null, FILTER_VALIDATE_INT);
        $pageCount = filter_var($payload['page_count'] ?? null, FILTER_VALIDATE_INT);
        $heartbeat = study_material_heartbeat(
            $db,
            (int) $context['institution_id'],
            (int) $context['student_id'],
            (int) $materialId,
            $token,
            $eventKey,
            $page !== false && $page !== null && $page > 0 ? (int) $page : null,
            $pageCount !== false && $pageCount !== null && $pageCount > 0 ? (int) $pageCount : null
        );
        $summary = study_material_reading_summary(
            $db,
            (int) $context['institution_id'],
            (int) $context['student_id'],
            (int) $materialId,
            $token
        );
        echo json_encode(['ok' => true] + $heartbeat + $summary);
    } elseif ($action === 'stop') {
        study_material_stop_session(
            $db,
            (int) $context['institution_id'],
            (int) $context['student_id'],
            (int) $materialId,
            (string) ($payload['session_token'] ?? '')
        );
        echo json_encode(['ok' => true]);
    } else {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Invalid action.']);
    }
} catch (Throwable $exception) {
    $status = $exception instanceof DomainException
        ? 409
        : (in_array(get_class($exception), ['OutOfBoundsException','InvalidArgumentException'], true) ? 400 : 500);
    http_response_code($status);
    echo json_encode(['ok' => false, 'error' => $exception->getMessage()]);
}
