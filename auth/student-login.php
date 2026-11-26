<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../services/student-auth-service.php';

require_http_methods(['GET', 'HEAD', 'POST']);

if (is_authenticated()) {
    safe_redirect(authenticated_dashboard_route(), 303);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    safe_redirect('/?student_login=1', 303);
}

require_valid_csrf_token();
$studentCode = $_POST['student_code'] ?? '';
$password = $_POST['password'] ?? '';
if (!is_string($studentCode) || !is_string($password)) {
    $error = 'Enter your Student ID and password.';
} else {
    try {
        $result = student_auth_password_login(db_connect(), $studentCode, $password);
        if ($result === 'authenticated') {
            safe_redirect('/student/dashboard', 303);
        }
        $error = match ($result) {
            'rate_limited' => 'Too many sign-in attempts. Please wait and try again.',
            'unavailable' => 'Student Portal sign-in is temporarily unavailable. Contact your institution.',
            default => 'Invalid Student ID or password.',
        };
    } catch (Throwable $exception) {
        log_error('student_authentication_failed', [
            'error_type' => get_class($exception),
            'error_code' => $exception->getCode(),
        ]);
        $error = 'Student Portal sign-in is temporarily unavailable. Please try again later.';
    }
}

$_SESSION['student_login_modal_state'] = ['error' => $error];
safe_redirect('/?student_login=1', 303);
