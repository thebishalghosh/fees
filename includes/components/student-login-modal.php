<?php
declare(strict_types=1);
?>
<div class="modal fade login-modal" id="student-login-modal" tabindex="-1"
    aria-labelledby="student-login-modal-title" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header border-0 pb-0">
                <div>
                    <span class="eyebrow">Student Portal</span>
                    <h2 class="modal-title fs-4" id="student-login-modal-title"><?php echo $studentRecoveryViewActive ? 'Recover your password' : 'Student sign in'; ?></h2>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close Student Portal sign-in"></button>
            </div>
            <div class="modal-body pt-3">
                <div id="student-login-view"<?php echo $studentRecoveryViewActive ? ' hidden' : ''; ?>>
                    <p class="login-modal-help">
                        Sign in with the Student ID issued by your institution. For your first sign-in, use your date of birth in DD-MM-YYYY format; you will then set a new password.
                    </p>
                    <?php if ($studentLoginError !== ''): ?>
                        <div class="alert alert-danger" role="alert"><?php echo e($studentLoginError); ?></div>
                    <?php endif; ?>
                    <?php if ($studentRecoveryMessage !== '' && !$studentRecoveryViewActive): ?>
                        <div class="alert alert-success" role="status"><?php echo e($studentRecoveryMessage); ?></div>
                    <?php endif; ?>
                    <form method="post" action="<?php echo e(route_url('/login/student')); ?>">
                        <?php echo csrf_field(); ?>
                        <div class="mb-3">
                            <label class="form-label" for="student-modal-code">Student ID</label>
                            <input class="form-control" id="student-modal-code" name="student_code" type="text"
                                required maxlength="50" autocomplete="username">
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="student-modal-password">Password</label>
                            <div class="input-group">
                                <input class="form-control" id="student-modal-password" name="password" type="password"
                                    required maxlength="1024" autocomplete="current-password">
                                <button class="btn btn-outline-secondary" type="button" data-password-toggle
                                    aria-controls="student-modal-password" aria-pressed="false">Show</button>
                            </div>
                        </div>
                        <div class="d-flex justify-content-end mb-4">
                            <a href="<?php echo e(route_url('/student/forgot-password')); ?>" data-student-recovery-open>Forgot password?</a>
                        </div>
                        <button class="btn btn-cobalt w-100" type="submit">Sign in to Student Portal</button>
                    </form>
                </div>
                <div id="student-recovery-view"<?php echo !$studentRecoveryViewActive ? ' hidden' : ''; ?>>
                    <p class="login-modal-help">
                        Enter your Student ID. If the account has a verified email address, a recovery code will be sent there.
                    </p>
                    <?php if ($studentRecoveryMessage !== ''): ?>
                        <div class="alert alert-success" role="status"><?php echo e($studentRecoveryMessage); ?></div>
                    <?php endif; ?>
                    <?php if ($studentRecoveryError !== ''): ?>
                        <div class="alert alert-danger" role="alert"><?php echo e($studentRecoveryError); ?></div>
                    <?php endif; ?>
                    <form method="post" action="<?php echo e(route_url('/student/forgot-password')); ?>" class="mb-4">
                        <?php echo csrf_field(); ?>
                        <input type="hidden" name="action" value="request">
                        <div class="mb-3">
                            <label class="form-label" for="student-recovery-code">Student ID</label>
                            <input class="form-control" id="student-recovery-code" name="student_code" type="text"
                                required maxlength="50" autocomplete="username">
                        </div>
                        <button class="btn btn-outline-primary w-100" type="submit">Send recovery code</button>
                    </form>
                    <?php if ($studentRecoveryShowResetForm): ?>
                        <form method="post" action="<?php echo e(route_url('/student/forgot-password')); ?>">
                            <?php echo csrf_field(); ?>
                            <input type="hidden" name="action" value="reset">
                            <div class="mb-3">
                                <label class="form-label" for="student-recovery-otp">Verification code</label>
                                <input class="form-control" id="student-recovery-otp" name="otp" type="text"
                                    inputmode="numeric" pattern="[0-9]{6}" maxlength="6"
                                    autocomplete="one-time-code" required>
                            </div>
                            <div class="mb-3">
                                <label class="form-label" for="student-recovery-password">New password</label>
                                <input class="form-control" id="student-recovery-password" name="password" type="password"
                                    minlength="12" maxlength="72" autocomplete="new-password" required>
                            </div>
                            <div class="mb-4">
                                <label class="form-label" for="student-recovery-confirmation">Confirm new password</label>
                                <input class="form-control" id="student-recovery-confirmation" name="password_confirmation"
                                    type="password" minlength="12" maxlength="72" autocomplete="new-password" required>
                            </div>
                            <button class="btn btn-cobalt w-100" type="submit">Reset password</button>
                        </form>
                    <?php endif; ?>
                    <div class="d-flex justify-content-center mt-3">
                        <a href="<?php echo e(route_url('/?student_login=1')); ?>" data-student-login-open>Return to Student Portal sign in</a>
                    </div>
                </div>
            </div>
            <div class="modal-footer border-0 pt-0">
                <div class="login-modal-footer-content">
                    <small class="text-secondary">For account assistance, contact your institution.</small>
                </div>
            </div>
        </div>
    </div>
</div>
<script>
document.addEventListener('DOMContentLoaded', () => {
    const modalElement = document.getElementById('student-login-modal');
    const loginView = document.getElementById('student-login-view');
    const recoveryView = document.getElementById('student-recovery-view');
    const modalTitle = document.getElementById('student-login-modal-title');
    const shouldOpen = <?php echo (($_GET['student_login'] ?? null) === '1' || $studentLoginError !== '' || $studentRecoveryModalShouldOpen) ? 'true' : 'false'; ?>;
    const shouldShowRecovery = <?php echo $studentRecoveryViewActive ? 'true' : 'false'; ?>;
    const showRecoveryView = (show) => {
        if (!loginView || !recoveryView || !modalTitle) {
            return;
        }
        loginView.hidden = show;
        recoveryView.hidden = !show;
        modalTitle.textContent = show ? 'Recover your password' : 'Student sign in';
        if (show) {
            recoveryView.querySelector('input:not([type="hidden"])')?.focus();
        }
    };
    modalElement?.querySelector('[data-student-recovery-open]')?.addEventListener('click', (event) => {
        event.preventDefault();
        showRecoveryView(true);
    });
    modalElement?.querySelector('[data-student-login-open]')?.addEventListener('click', (event) => {
        event.preventDefault();
        showRecoveryView(false);
    });
    showRecoveryView(shouldShowRecovery);
    const toggleButton = modalElement?.querySelector('[data-password-toggle]');
    toggleButton?.addEventListener('click', () => {
        const password = document.getElementById(toggleButton.getAttribute('aria-controls'));
        if (!(password instanceof HTMLInputElement)) {
            return;
        }
        const visible = password.type === 'password';
        password.type = visible ? 'text' : 'password';
        toggleButton.textContent = visible ? 'Hide' : 'Show';
        toggleButton.setAttribute('aria-pressed', visible ? 'true' : 'false');
    });
    if (shouldOpen && modalElement && window.bootstrap) {
        window.bootstrap.Modal.getOrCreateInstance(modalElement).show();
    }
});
</script>
