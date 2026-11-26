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
if (($user['must_change_password'] ?? false) !== true) {
    safe_redirect('/student/dashboard', 303);
}
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf_token();
    $password = $_POST['password'] ?? '';
    $confirmation = $_POST['password_confirmation'] ?? '';
    if (!is_string($password) || !is_string($confirmation) || !hash_equals($password, $confirmation)) {
        $error = 'Enter matching new passwords.';
    } else {
        try {
            student_auth_change_password(
                db_connect(),
                (int) $user['id'],
                (int) $user['institution_id'],
                $password
            );
            set_flash('success', 'Your password has been updated.');
            safe_redirect('/student/dashboard', 303);
        } catch (InvalidArgumentException | DomainException $exception) {
            $error = $exception->getMessage();
        } catch (Throwable $exception) {
            log_error('student_password_change_failed', [
                'error_type' => get_class($exception),
                'error_code' => $exception->getCode(),
            ]);
            $error = 'Your password could not be updated. Please try again later.';
        }
    }
}

render_app_page_start(
    'Change Your Password',
    'A new password is required before you can access the Student Portal.',
    'student'
);
?>
<?php if ($error !== ''): ?><div class="alert alert-danger" role="alert"><?php echo e($error); ?></div><?php endif; ?>
<section class="dashboard-panel" aria-labelledby="student-password-title">
    <h2 id="student-password-title" class="h5">Choose a new password</h2>
    <p>Use at least 12 characters. Do not reuse your date of birth or temporary password.</p>
    <form method="post" action="<?php echo e(route_url('/student/change-password')); ?>">
        <?php echo csrf_field(); ?>
        <div class="mb-3">
            <label class="form-label" for="new-password">New password</label>
            <input class="form-control" id="new-password" name="password" type="password"
                minlength="12" maxlength="72" autocomplete="new-password" required>
        </div>
        <div class="mb-4">
            <label class="form-label" for="password-confirmation">Confirm new password</label>
            <input class="form-control" id="password-confirmation" name="password_confirmation"
                type="password" minlength="12" maxlength="72" autocomplete="new-password" required>
        </div>
        <button class="btn btn-cobalt" type="submit">Update password</button>
    </form>
</section>
<?php render_app_page_end('student'); ?>
