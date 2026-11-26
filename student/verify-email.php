<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/page-placeholder.php';
require_once __DIR__ . '/../services/student-auth-service.php';

require_http_methods(['GET', 'POST']);
require_placeholder_route_access();
$user = current_user();
if ($user === null) {
    http_response_code(403);
    exit('Forbidden.');
}
$db = db_connect();
$profile = student_auth_get_own_profile($db, (int) $user['id'], (int) $user['institution_id']);
if ($profile === null) {
    http_response_code(404);
    exit('Student profile not found.');
}
$message = '';
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf_token();
    try {
        if (($_POST['action'] ?? null) === 'request') {
            $requestId = student_auth_begin_email_verification(
                $db,
                (int) $user['id'],
                (int) $user['institution_id']
            );
            if ($requestId === null) {
                $error = 'A verification code could not be sent. Check that your registered email is valid, then contact your institution if the problem continues.';
            } else {
                $_SESSION['student_email_verification_request_id'] = $requestId;
                $message = 'A verification code has been sent to your registered email address.';
            }
        } elseif (($_POST['action'] ?? null) === 'verify') {
            $requestId = $_SESSION['student_email_verification_request_id'] ?? null;
            $otp = $_POST['otp'] ?? '';
            if (!is_string($requestId) || !is_string($otp)) {
                throw new InvalidArgumentException('Request a verification code before submitting it.');
            }
            $result = student_auth_verify_email(
                $db,
                (int) $user['id'],
                (int) $user['institution_id'],
                $requestId,
                $otp
            );
            if ($result === 'verified') {
                unset($_SESSION['student_email_verification_request_id']);
                $message = 'Your registered email address has been verified.';
                $profile = student_auth_get_own_profile($db, (int) $user['id'], (int) $user['institution_id']) ?? $profile;
            } else {
                $error = 'The code is invalid, expired, or has reached its attempt limit.';
            }
        } else {
            throw new InvalidArgumentException('Choose a supported email verification action.');
        }
    } catch (InvalidArgumentException $exception) {
        $error = $exception->getMessage();
    } catch (Throwable $exception) {
        log_error('student_email_verification_failed', [
            'error_type' => get_class($exception),
            'error_code' => $exception->getCode(),
        ]);
        $error = 'Email verification is temporarily unavailable. Please try again later.';
    }
}
$hasEmail = is_string($profile['registered_email']) && validate_email($profile['registered_email']);
$hasPendingRequest = is_string($_SESSION['student_email_verification_request_id'] ?? null);

render_app_page_start(
    'Verify Recovery Email',
    'Verify the email address registered by your institution before using password recovery.',
    'student'
);
?>
<?php if ($message !== ''): ?><div class="alert alert-success" role="status"><?php echo e($message); ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="alert alert-danger" role="alert"><?php echo e($error); ?></div><?php endif; ?>
<section class="dashboard-panel" aria-labelledby="student-email-title">
    <h2 id="student-email-title" class="h5">Recovery email</h2>
    <?php if ($profile['email_verified_at'] !== null): ?>
        <p>Your registered email address is verified.</p>
    <?php elseif (!$hasEmail): ?>
        <p>No valid email address is registered. Contact your institution to update your student record.</p>
    <?php else: ?>
        <p>A code will be sent to your registered email address. The code expires and has limited attempts.</p>
        <form method="post" action="<?php echo e(route_url('/student/verify-email')); ?>" class="mb-3">
            <?php echo csrf_field(); ?><input type="hidden" name="action" value="request">
            <button class="btn btn-outline-primary" type="submit">Send verification code</button>
        </form>
        <?php if ($hasPendingRequest): ?>
            <form method="post" action="<?php echo e(route_url('/student/verify-email')); ?>">
                <?php echo csrf_field(); ?><input type="hidden" name="action" value="verify">
                <label class="form-label" for="verification-code">Verification code</label>
                <div class="input-group">
                    <input class="form-control" id="verification-code" name="otp" type="text"
                        inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required>
                    <button class="btn btn-cobalt" type="submit">Verify email</button>
                </div>
            </form>
        <?php endif; ?>
    <?php endif; ?>
</section>
<?php render_app_page_end('student'); ?>
