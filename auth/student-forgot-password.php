<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../services/student-auth-service.php';

require_http_methods(['GET', 'HEAD', 'POST']);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    safe_redirect('/?student_forgot_password=1', 303);
}

$message = '';
$error = '';
$resetCompleted = false;
require_valid_csrf_token();
$action = $_POST['action'] ?? null;
try {
    if ($action === 'request') {
        unset($_SESSION['student_password_reset']);
        $_SESSION['student_password_reset_requested'] = true;
        $studentCode = $_POST['student_code'] ?? '';
        if (is_string($studentCode)) {
            try {
                $request = student_auth_begin_password_reset(db_connect(), $studentCode);
                if (is_array($request)) {
                    $_SESSION['student_password_reset'] = $request;
                }
            } catch (Throwable $exception) {
                log_error('student_password_recovery_request_failed', [
                    'error_type' => get_class($exception),
                    'error_code' => $exception->getCode(),
                ]);
            }
        }
        $message = 'If the Student ID is eligible and has a verified email address, a reset code has been sent.';
    } elseif ($action === 'reset') {
        $reset = $_SESSION['student_password_reset'] ?? null;
        $otp = $_POST['otp'] ?? '';
        $password = $_POST['password'] ?? '';
        $confirmation = $_POST['password_confirmation'] ?? '';
        if (!is_array($reset)
            || !is_int($reset['user_id'] ?? null)
            || !is_int($reset['institution_id'] ?? null)
            || !is_string($reset['request_id'] ?? null)
            || !is_string($otp)
            || !is_string($password)
            || !is_string($confirmation)
            || !hash_equals($password, $confirmation)) {
            $error = 'The code is invalid, expired, or has reached its attempt limit.';
        } else {
            $result = student_auth_reset_password(
                db_connect(),
                $reset['user_id'],
                $reset['institution_id'],
                $reset['request_id'],
                $otp,
                $password
            );
            if ($result === 'verified') {
                unset($_SESSION['student_password_reset'], $_SESSION['student_password_reset_requested']);
                $message = 'Your password has been updated. You can now sign in.';
                $resetCompleted = true;
            } else {
                $error = 'The code is invalid, expired, or has reached its attempt limit.';
            }
        }
    } else {
        throw new InvalidArgumentException('Choose a supported password recovery action.');
    }
} catch (InvalidArgumentException $exception) {
    $error = $exception->getMessage();
} catch (Throwable $exception) {
    log_error('student_password_recovery_failed', [
        'error_type' => get_class($exception),
        'error_code' => $exception->getCode(),
    ]);
    $error = 'Password recovery is temporarily unavailable. Please try again later.';
}

$showResetForm = ($_SESSION['student_password_reset_requested'] ?? false) === true;
$showResetForm = $showResetForm || ($_SESSION['student_password_reset'] ?? null) !== null;
$_SESSION['student_password_recovery_modal_state'] = [
    'message' => $message,
    'error' => $error,
    'show_reset_form' => $showResetForm,
    'screen' => $resetCompleted ? 'login' : 'recovery',
];
safe_redirect($resetCompleted ? '/?student_login=1' : '/?student_forgot_password=1', 303);
