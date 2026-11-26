<?php
declare(strict_types=1);

require_once __DIR__ . '/../services/student-auth-service.php';

$checks = 0;
$failures = [];
$check = static function (bool $condition, string $label) use (&$checks, &$failures): void {
    $checks++;
    if (!$condition) {
        $failures[] = $label;
    }
};

$check(
    student_auth_initial_password_from_date('2008-08-15') === '15-08-2008',
    'Format valid dates of birth as temporary DD-MM-YYYY passwords'
);
$check(
    student_auth_initial_password_from_date('2008-02-29') === '29-02-2008',
    'Accept valid leap-day dates of birth'
);
$check(
    student_auth_initial_password_from_date('2007-02-29') === null
        && student_auth_initial_password_from_date('15-08-2008') === null
        && student_auth_initial_password_from_date(null) === null,
    'Reject malformed and impossible dates of birth'
);
$check(
    student_auth_password_is_valid('a-new-password-123')
        && !student_auth_password_is_valid('short')
        && !student_auth_password_is_valid(str_repeat('a', 73)),
    'Enforce new-password length and bcrypt byte limits'
);

$eligibleAccount = [
    'id' => 31,
    'institution_id' => 8,
    'student_id' => 12,
    'student_record_id' => 12,
    'user_type' => 'student',
    'status' => 'active',
    'student_status' => 'admitted',
    'institution_status' => 'active',
    'role_name' => 'student',
    'role_is_system' => 1,
    'role_institution_id' => null,
    'role_is_active' => 1,
];
$check(student_auth_login_account_is_eligible($eligibleAccount), 'Allow an active, correctly linked student account');
$crossLinkedAccount = $eligibleAccount;
$crossLinkedAccount['student_record_id'] = 99;
$check(!student_auth_login_account_is_eligible($crossLinkedAccount), 'Reject a student link to another student record');
$inactiveAccount = $eligibleAccount;
$inactiveAccount['status'] = 'suspended';
$check(!student_auth_login_account_is_eligible($inactiveAccount), 'Reject a disabled student account');
$inactiveInstitution = $eligibleAccount;
$inactiveInstitution['institution_status'] = 'inactive';
$check(!student_auth_login_account_is_eligible($inactiveInstitution), 'Reject accounts belonging to inactive institutions');
$wrongRole = $eligibleAccount;
$wrongRole['role_name'] = 'admin';
$check(!student_auth_login_account_is_eligible($wrongRole), 'Reject a student account assigned an administrative role');
$check(
    authenticated_role_is_valid('student', 'student', true, null, 8, true)
        && !authenticated_role_is_valid('student', 'admin', true, null, 8, true),
    'Accept only the system student role for student sessions'
);

$notice = student_auth_account_notice(['status' => 'created']);
$check(
    str_contains($notice, 'must change the temporary password')
        && !str_contains($notice, '15-08-2008'),
    'Report account provisioning without returning a temporary password'
);
$auth = file_get_contents(__DIR__ . '/../includes/auth.php');
$migration = file_get_contents(__DIR__ . '/../database/migrations/20261127_add_student_authentication.sql');
$schema = file_get_contents(__DIR__ . '/../database/schema.sql');
$preflight = file_get_contents(__DIR__ . '/../database/migrations/20261127_student_authentication_preflight.sql');
$verification = file_get_contents(__DIR__ . '/../database/migrations/20261127_student_authentication_verification.sql');
$header = file_get_contents(__DIR__ . '/../includes/layouts/header.php');
$studentLoginModal = file_get_contents(__DIR__ . '/../includes/components/student-login-modal.php');
$loginModal = file_get_contents(__DIR__ . '/../includes/components/login-modal.php');
$homePage = file_get_contents(__DIR__ . '/../index.php');
$admissions = file_get_contents(__DIR__ . '/../services/admission-conversion-service.php');
$service = file_get_contents(__DIR__ . '/../services/student-auth-service.php');
$adminAction = file_get_contents(__DIR__ . '/../admin/students/create-account.php');
$accountStatusAction = file_get_contents(__DIR__ . '/../admin/students/set-account-status.php');
$login = file_get_contents(__DIR__ . '/../auth/student-login.php');
$recovery = file_get_contents(__DIR__ . '/../auth/student-forgot-password.php');
$check(
    is_string($auth)
        && is_string($service)
        && is_string($adminAction)
        && is_string($accountStatusAction)
        && is_string($login)
        && is_string($recovery)
        && str_contains($auth, "'/student/dashboard.php' => 'student.dashboard.view'")
        && str_contains($auth, "'/student/change-password.php' => 'student.password.change'")
        && str_contains($auth, "safe_redirect('/student/change-password', 303)")
        && str_contains($auth, 'u.student_id')
        && str_contains($auth, "if (!str_starts_with(\$scriptPath, '/admin/'))")
        && str_contains($service, 'auth_rate_limit_scope(\'student-password-account\'')
        && str_contains($service, 'JOIN students s ON s.institution_id = u.institution_id AND s.id = u.student_id')
        && str_contains($service, 'LIMIT 2 FOR UPDATE')
        && str_contains($service, 'count($accounts) === 1')
        && str_contains($adminAction, 'require_valid_csrf_token()')
        && str_contains($adminAction, 'student_auth_create_account_for_existing(')
        && str_contains($accountStatusAction, 'require_valid_csrf_token()')
        && str_contains($service, "['active', 'inactive', 'disabled']")
        && str_contains($service, 'student.login_account_status_changed')
        && str_contains($migration, "'disabled'")
        && str_contains($login, 'Invalid Student ID or password.')
        && str_contains($recovery, 'student_password_reset_requested')
        && str_contains($recovery, 'If the Student ID is eligible and has a verified email address'),
    'Protect student routes and enforce the first-login password change'
);
$check(
    is_string($migration)
        && str_contains($migration, 'FOREIGN KEY (institution_id, student_id)')
        && str_contains($migration, 'ON DELETE RESTRICT')
        && str_contains($migration, 'ON UPDATE RESTRICT')
        && !str_contains($migration, 'ON UPDATE CASCADE')
        && !str_contains($migration, 'INSERT IGNORE')
        && !str_contains($migration, 'SET FOREIGN_KEY_CHECKS')
        && !str_contains($migration, 'DROP TABLE')
        && !str_contains($migration, 'DELETE FROM')
        && !str_contains($migration, 'TRUNCATE TABLE')
        && str_contains($migration, "SELECT 'student.dashboard.view' AS permission_key")
        && str_contains($migration, 'uq_users_username_institution')
        && str_contains($migration, 'uq_students_institution_code')
        && is_string($schema)
        && preg_match(
            '/FOREIGN KEY \\(institution_id, student_id\\)\\s+REFERENCES students\\(institution_id, id\\)\\s+ON DELETE RESTRICT ON UPDATE RESTRICT;/',
            $schema
        ) === 1
        && is_string($preflight)
        && str_contains($preflight, 'SHOW CREATE TABLE users')
        && str_contains($preflight, 'missing_or_cross_institution_links')
        && is_string($verification)
        && str_contains($verification, 'duplicate_institution_student_links')
        && str_contains($verification, 'r.update_rule IN (\'RESTRICT\', \'NO ACTION\')')
        && is_string($admissions)
        && str_contains($admissions, 'student_auth_create_account_in_transaction('),
    'Use tenant-safe non-cascading linkage and provide guarded migration verification'
);
$check(
    is_string($header)
        && str_contains($header, 'data-bs-target="#student-login-modal"')
        && str_contains($header, '>Student Login')
        && is_string($studentLoginModal)
        && str_contains($studentLoginModal, 'id="student-login-modal"')
        && str_contains($studentLoginModal, 'action="<?php echo e(route_url(\'/login/student\')); ?>"')
        && str_contains($studentLoginModal, 'name="student_code"')
        && str_contains($studentLoginModal, 'name="password"')
        && str_contains($studentLoginModal, 'data-password-toggle')
        && str_contains($studentLoginModal, '/student/forgot-password')
        && str_contains($studentLoginModal, 'id="student-recovery-view"')
        && str_contains($studentLoginModal, 'data-student-recovery-open')
        && str_contains($studentLoginModal, 'name="action" value="request"')
        && str_contains($studentLoginModal, 'name="action" value="reset"')
        && str_contains($studentLoginModal, 'name="password_confirmation"')
        && str_contains($studentLoginModal, 'DD-MM-YYYY')
        && str_contains($studentLoginModal, '$studentLoginError')
        && str_contains($studentLoginModal, '$studentRecoveryModalShouldOpen')
        && str_contains($studentLoginModal, '($_GET[\'student_login\'] ?? null) === \'1\'')
        && !str_contains($studentLoginModal, 'Open full Student Portal sign-in')
        && is_string($loginModal)
        && str_contains($loginModal, "route_url('/?student_login=1')")
        && str_contains($homePage, "student_login_modal_state")
        && str_contains($homePage, "student_password_recovery_modal_state")
        && str_contains($homePage, "studentRecoveryViewActive")
        && str_contains($homePage, "student-login-modal.php"),
    'Keep student sign-in and password recovery in the Student Portal modal'
);
$check(
    is_string($login)
        && str_contains($login, "safe_redirect('/?student_login=1', 303)")
        && str_contains($login, "require_valid_csrf_token()")
        && str_contains($login, "student_auth_password_login(")
        && !str_contains($login, 'render_auth_page_start')
        && str_contains($login, "\$_SESSION['student_login_modal_state'] = ['error' => \$error]"),
    'Redirect direct visits and failed sign-ins to the Student Login modal without storing passwords'
);
$check(
    is_string($recovery)
        && str_contains($recovery, "safe_redirect('/?student_forgot_password=1', 303)")
        && str_contains($recovery, "safe_redirect(\$resetCompleted ? '/?student_login=1' : '/?student_forgot_password=1', 303)")
        && str_contains($recovery, "\$_SESSION['student_password_recovery_modal_state']")
        && str_contains($recovery, "require_valid_csrf_token()")
        && !str_contains($recovery, 'render_auth_page_start'),
    'Redirect password recovery requests and results to the modal while retaining CSRF checks'
);

if ($failures !== []) {
    fwrite(STDERR, 'FAIL: ' . implode('; ', $failures) . PHP_EOL);
    exit(1);
}

fwrite(STDOUT, 'PASS: ' . $checks . ' student authentication checks (database-backed flows not run).' . PHP_EOL);
