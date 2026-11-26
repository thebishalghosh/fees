<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/otp-service.php';
require_once __DIR__ . '/audit-service.php';

function student_auth_schema_ready(mysqli $db): bool
{
    $statement = $db->prepare(
        "SELECT COUNT(*) FROM information_schema.columns
         WHERE table_schema = DATABASE()
           AND ((table_name = 'users' AND column_name IN ('student_id', 'must_change_password'))
             OR (table_name = 'students' AND column_name = 'email'))"
    );
    $statement->execute();
    $columnsReady = (int) $statement->get_result()->fetch_column() === 3;
    $statement->close();
    if (!$columnsReady) {
        return false;
    }

    $statement = $db->prepare(
        "SELECT COUNT(*) FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = 'users'
           AND column_name = 'user_type' AND column_type LIKE '%student%'"
    );
    $statement->execute();
    $roleTypeReady = (int) $statement->get_result()->fetch_column() === 1;
    $statement->close();
    if (!$roleTypeReady) {
        return false;
    }

    $statement = $db->prepare(
        "SELECT 1 FROM roles
         WHERE is_system = 1 AND institution_id IS NULL
           AND BINARY name = BINARY 'student' AND is_active = 1
         LIMIT 1"
    );
    $statement->execute();
    $roleReady = $statement->get_result()->fetch_column() !== false;
    $statement->close();

    return $roleReady;
}

function student_auth_initial_password_from_date(?string $dateOfBirth): ?string
{
    if (!is_string($dateOfBirth)
        || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $dateOfBirth) !== 1) {
        return null;
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $dateOfBirth);
    if ($date === false || $date->format('Y-m-d') !== $dateOfBirth) {
        return null;
    }

    return $date->format('d-m-Y');
}

function student_auth_password_is_valid(string $password): bool
{
    return mb_check_encoding($password, 'UTF-8')
        && mb_strlen($password, 'UTF-8') >= 12
        && strlen($password) <= 72
        && preg_match('/[\x00-\x1F\x7F]/', $password) !== 1;
}

function student_auth_login_account_is_eligible(array $account): bool
{
    return isset(
        $account['id'],
        $account['institution_id'],
        $account['student_id'],
        $account['student_record_id']
    )
        && (int) $account['id'] > 0
        && (int) $account['institution_id'] > 0
        && (int) $account['student_id'] === (int) $account['student_record_id']
        && ($account['user_type'] ?? null) === 'student'
        && ($account['status'] ?? null) === 'active'
        && in_array($account['student_status'] ?? null, ['admitted', 'active'], true)
        && ($account['institution_status'] ?? null) === 'active'
        && ($account['role_name'] ?? null) === 'student'
        && (int) ($account['role_is_system'] ?? 0) === 1
        && ($account['role_institution_id'] ?? null) === null
        && (int) ($account['role_is_active'] ?? 0) === 1;
}

function student_auth_dummy_password_hash(): string
{
    static $hash = null;
    if ($hash === null) {
        $hash = password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT);
        if (!is_string($hash)) {
            throw new RuntimeException('Student authentication is temporarily unavailable.');
        }
    }

    return $hash;
}

function student_auth_password_login(mysqli $db, string $studentCode, string $password): string
{
    $studentCode = trim($studentCode);
    if ($studentCode === '' || strlen($studentCode) > 50
        || preg_match('/[\x00-\x1F\x7F]/', $studentCode) === 1
        || strlen($password) > 1024) {
        return 'invalid';
    }
    if (!student_auth_schema_ready($db) || !otp_hash_key_is_configured()) {
        return 'unavailable';
    }

    $ipScope = auth_rate_limit_scope('student-password-ip', auth_client_ip());
    $accountScope = auth_rate_limit_scope('student-password-account', strtolower($studentCode));
    if (!consume_auth_rate_limit($ipScope, 10, 900)
        || !consume_auth_rate_limit($accountScope, 5, 900)) {
        return 'rate_limited';
    }

    $db->begin_transaction();
    try {
        $statement = $db->prepare(
            'SELECT u.id, u.institution_id, u.role_id, u.student_id, u.username,
                    u.password_hash, u.status, u.must_change_password, u.user_type,
                    s.id AS student_record_id, s.student_code, s.status AS student_status,
                    i.status AS institution_status, r.name AS role_name,
                    r.is_system AS role_is_system, r.institution_id AS role_institution_id,
                    r.is_active AS role_is_active
             FROM users u
             JOIN students s ON s.institution_id = u.institution_id AND s.id = u.student_id
             JOIN institutions i ON i.id = u.institution_id
             JOIN roles r ON r.id = u.role_id
             WHERE u.username = ? AND u.user_type = \'student\'
             LIMIT 2 FOR UPDATE'
        );
        $statement->bind_param('s', $studentCode);
        $statement->execute();
        $accounts = $statement->get_result()->fetch_all(MYSQLI_ASSOC);
        $statement->close();
        $account = count($accounts) === 1 && is_array($accounts[0]) ? $accounts[0] : null;
        $passwordHash = is_array($account) && is_string($account['password_hash'] ?? null)
            ? $account['password_hash']
            : student_auth_dummy_password_hash();
        $passwordMatches = password_verify($password, $passwordHash);
        if ($account === null
            || !$passwordMatches
            || !student_auth_login_account_is_eligible($account)
            || !is_string($account['password_hash'] ?? null)
            || $account['password_hash'] === '') {
            $db->rollback();
            return 'invalid';
        }

        $userId = (int) $account['id'];
        $institutionId = (int) $account['institution_id'];
        $roleId = (int) $account['role_id'];
        $statement = $db->prepare(
            'SELECT p.permission_key
             FROM role_permissions rp
             JOIN permissions p ON p.id = rp.permission_id
             WHERE rp.role_id = ?
             ORDER BY p.permission_key'
        );
        $statement->bind_param('i', $roleId);
        $statement->execute();
        $permissions = array_map(
            static fn(array $row): string => (string) $row['permission_key'],
            $statement->get_result()->fetch_all(MYSQLI_ASSOC)
        );
        $statement->close();

        prepare_identity_session($db, 'institution_user');
        $sessionIdentifier = bin2hex(random_bytes(16));
        $sessionTokenHash = hash('sha256', session_id());
        $userAgent = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 512);
        $ipAddress = auth_client_ip();
        if ($ipAddress === 'unknown') {
            $ipAddress = '';
        }
        $absoluteTimeout = (int) app_config()['auth']['session_absolute_timeout_seconds'];
        $statement = $db->prepare(
            'INSERT INTO user_sessions
                (user_id, institution_id, session_identifier, session_token_hash,
                 user_agent, ip_address, expires_at, last_activity_at)
             VALUES (?, ?, ?, ?, ?, ?, DATE_ADD(CURRENT_TIMESTAMP, INTERVAL ? SECOND), CURRENT_TIMESTAMP)'
        );
        $statement->bind_param(
            'iissssi',
            $userId,
            $institutionId,
            $sessionIdentifier,
            $sessionTokenHash,
            $userAgent,
            $ipAddress,
            $absoluteTimeout
        );
        $statement->execute();
        $statement->close();

        $statement = $db->prepare(
            'UPDATE users SET last_login_at = CURRENT_TIMESTAMP
             WHERE id = ? AND institution_id = ? AND user_type = \'student\' AND status = \'active\''
        );
        $statement->bind_param('ii', $userId, $institutionId);
        $statement->execute();
        $statement->close();
        $db->commit();

        $_SESSION['auth_session'] = [
            'identifier' => $sessionIdentifier,
            'token_hash' => $sessionTokenHash,
        ];
        $_SESSION['auth_issued_at'] = time();
        $_SESSION['user'] = [
            'id' => $userId,
            'institution_id' => $institutionId,
            'role_id' => $roleId,
            'student_id' => (int) $account['student_id'],
            'user_type' => 'student',
            'role_is_system' => true,
            'status' => 'active',
            'must_change_password' => (int) $account['must_change_password'] === 1,
            'permissions' => $permissions,
        ];
        unset($_SESSION['pending_auth'], $_SESSION['otp_modal_message']);

        return 'authenticated';
    } catch (Throwable $exception) {
        $db->rollback();
        throw $exception;
    }
}

function student_auth_create_account_in_transaction(
    mysqli $db,
    int $institutionId,
    int $studentId,
    ?int $actorUserId,
    string $actorType
): array {
    if ($institutionId < 1 || $studentId < 1) {
        throw new InvalidArgumentException('Choose a valid student record.');
    }
    if (!student_auth_schema_ready($db)) {
        return ['status' => 'skipped', 'reason' => 'migration_required'];
    }

    $statement = $db->prepare(
        'SELECT id, student_code, full_name, date_of_birth, status
         FROM students WHERE institution_id = ? AND id = ? LIMIT 1 FOR UPDATE'
    );
    $statement->bind_param('ii', $institutionId, $studentId);
    $statement->execute();
    $student = $statement->get_result()->fetch_assoc();
    $statement->close();
    if (!is_array($student)) {
        throw new OutOfBoundsException('The student record was not found in this institution.');
    }

    $statement = $db->prepare(
        'SELECT id FROM users
         WHERE institution_id = ? AND student_id = ? AND user_type = \'student\'
         LIMIT 1 FOR UPDATE'
    );
    $statement->bind_param('ii', $institutionId, $studentId);
    $statement->execute();
    $existingAccount = $statement->get_result()->fetch_assoc();
    $statement->close();
    if (is_array($existingAccount)) {
        return ['status' => 'skipped', 'reason' => 'already_exists'];
    }
    if (!in_array($student['status'], ['admitted', 'active'], true)) {
        return ['status' => 'skipped', 'reason' => 'student_not_eligible'];
    }

    $initialPassword = student_auth_initial_password_from_date(
        is_string($student['date_of_birth']) ? $student['date_of_birth'] : null
    );
    if ($initialPassword === null) {
        return ['status' => 'skipped', 'reason' => 'missing_or_invalid_date_of_birth'];
    }

    $studentCode = (string) $student['student_code'];
    $statement = $db->prepare(
        'SELECT id FROM users WHERE institution_id = ? AND username = ? LIMIT 1 FOR UPDATE'
    );
    $statement->bind_param('is', $institutionId, $studentCode);
    $statement->execute();
    $usernameCollision = $statement->get_result()->fetch_assoc();
    $statement->close();
    if (is_array($usernameCollision)) {
        return ['status' => 'failed', 'reason' => 'username_collision'];
    }

    $statement = $db->prepare(
        "SELECT id FROM roles WHERE is_system = 1 AND institution_id IS NULL
           AND BINARY name = BINARY 'student' AND is_active = 1 LIMIT 1"
    );
    $statement->execute();
    $roleId = $statement->get_result()->fetch_column();
    $statement->close();
    if ($roleId === false) {
        throw new RuntimeException('The student system role is unavailable; apply the student authentication migration.');
    }

    $passwordHash = password_hash($initialPassword, PASSWORD_DEFAULT);
    if (!is_string($passwordHash)) {
        throw new RuntimeException('The student password could not be secured.');
    }
    $userStatus = 'active';
    $studentName = (string) $student['full_name'];
    $roleId = (int) $roleId;
    try {
        $statement = $db->prepare(
            'INSERT INTO users
                (institution_id, role_id, student_id, user_type, full_name, username,
                 password_hash, must_change_password, status)
             VALUES (?, ?, ?, \'student\', ?, ?, ?, 1, ?)'
        );
        $statement->bind_param(
            'iiissss',
            $institutionId,
            $roleId,
            $studentId,
            $studentName,
            $studentCode,
            $passwordHash,
            $userStatus
        );
        $statement->execute();
        $userId = (int) $statement->insert_id;
        $statement->close();
    } catch (mysqli_sql_exception $exception) {
        if ((int) $exception->getCode() !== 1062) {
            throw $exception;
        }
        $statement = $db->prepare(
            'SELECT id FROM users
             WHERE institution_id = ? AND student_id = ? AND user_type = \'student\'
             LIMIT 1'
        );
        $statement->bind_param('ii', $institutionId, $studentId);
        $statement->execute();
        $concurrentAccount = $statement->get_result()->fetch_assoc();
        $statement->close();
        if (is_array($concurrentAccount)) {
            return ['status' => 'skipped', 'reason' => 'already_exists'];
        }
        return ['status' => 'failed', 'reason' => 'username_collision'];
    }

    write_audit_log(
        $db,
        $institutionId,
        institution_audit_actor_user_id($actorUserId),
        $actorType,
        'student.login_account_created',
        'student',
        (string) $studentId,
        null,
        ['student_code' => $studentCode, 'user_id' => $userId]
    );

    return ['status' => 'created', 'reason' => null];
}

function student_auth_create_account_for_existing(
    mysqli $db,
    int $institutionId,
    int $studentId,
    ?int $actorUserId,
    string $actorType
): array {
    if ($institutionId < 1 || $studentId < 1
        || !in_array($actorType, ['super_admin', 'admin', 'staff'], true)) {
        throw new InvalidArgumentException('A valid authorized administrator is required.');
    }
    if (current_platform_admin() !== null) {
        if ($actorUserId !== null
            || !platform_admin_session_has_permission('institutions.admin')
            || platform_admin_selected_institution_id() !== $institutionId) {
            throw new DomainException('Select an authorized institution before creating student logins.');
        }
    } else {
        $actor = current_user();
        if ($actorUserId === null || $actorUserId < 1 || $actor === null
            || (int) $actor['id'] !== $actorUserId
            || !in_array($actor['user_type'], ['super_admin', 'admin', 'staff'], true)
            || $actor['user_type'] !== $actorType
            || authenticated_institution_id(['super_admin', 'admin', 'staff']) !== $institutionId
            || !user_has_compatible_permission('students.edit', 'students.manage')) {
            throw new DomainException('A valid authorized administrator is required for this institution.');
        }
    }
    $db->begin_transaction();
    try {
        $result = student_auth_create_account_in_transaction(
            $db,
            $institutionId,
            $studentId,
            $actorUserId,
            $actorType
        );
        $db->commit();
        return $result;
    } catch (Throwable $exception) {
        $db->rollback();
        throw $exception;
    }
}

function student_auth_set_account_status(
    mysqli $db,
    int $institutionId,
    int $studentId,
    ?int $actorUserId,
    string $actorType,
    string $status
): string {
    if ($institutionId < 1 || $studentId < 1
        || !in_array($status, ['active', 'inactive', 'disabled'], true)
        || !in_array($actorType, ['super_admin', 'admin', 'staff'], true)) {
        throw new InvalidArgumentException('Choose a valid student account status.');
    }
    if (current_platform_admin() !== null) {
        if ($actorUserId !== null
            || !platform_admin_session_has_permission('institutions.admin')
            || platform_admin_selected_institution_id() !== $institutionId) {
            throw new DomainException('Select an authorized institution before changing student account status.');
        }
    } else {
        $actor = current_user();
        if ($actorUserId === null || $actorUserId < 1 || $actor === null
            || (int) $actor['id'] !== $actorUserId
            || !in_array($actor['user_type'], ['super_admin', 'admin', 'staff'], true)
            || $actor['user_type'] !== $actorType
            || authenticated_institution_id(['super_admin', 'admin', 'staff']) !== $institutionId
            || !user_has_compatible_permission('students.edit', 'students.manage')) {
            throw new DomainException('A valid authorized administrator is required for this institution.');
        }
    }

    $db->begin_transaction();
    try {
        $statement = $db->prepare(
            'SELECT id, status FROM users
             WHERE institution_id = ? AND student_id = ? AND user_type = \'student\'
             LIMIT 1 FOR UPDATE'
        );
        $statement->bind_param('ii', $institutionId, $studentId);
        $statement->execute();
        $account = $statement->get_result()->fetch_assoc();
        $statement->close();
        if (!is_array($account)) {
            throw new OutOfBoundsException('A Student Portal account was not found for this student.');
        }
        $userId = (int) $account['id'];
        $previousStatus = (string) $account['status'];
        if ($previousStatus === $status) {
            $db->commit();
            return $status;
        }
        $statement = $db->prepare(
            'UPDATE users SET status = ?
             WHERE id = ? AND institution_id = ? AND student_id = ? AND user_type = \'student\''
        );
        $statement->bind_param('siii', $status, $userId, $institutionId, $studentId);
        $statement->execute();
        if ($statement->affected_rows !== 1) {
            $statement->close();
            throw new DomainException('The Student Portal account status could not be updated.');
        }
        $statement->close();
        if ($status !== 'active') {
            $statement = $db->prepare(
                'UPDATE user_sessions SET revoked_at = CURRENT_TIMESTAMP
                 WHERE user_id = ? AND institution_id = ? AND revoked_at IS NULL'
            );
            $statement->bind_param('ii', $userId, $institutionId);
            $statement->execute();
            $statement->close();
        }
        write_audit_log(
            $db,
            $institutionId,
            institution_audit_actor_user_id($actorUserId),
            $actorType,
            'student.login_account_status_changed',
            'student',
            (string) $studentId,
            ['status' => $previousStatus],
            ['status' => $status, 'user_id' => $userId]
        );
        $db->commit();

        return $status;
    } catch (Throwable $exception) {
        $db->rollback();
        throw $exception;
    }
}

function student_auth_account_notice(array $result): string
{
    if (($result['status'] ?? null) === 'created') {
        return 'Student Portal login created. The student must change the temporary password at first sign-in.';
    }

    return match ($result['reason'] ?? null) {
        'already_exists' => 'An existing Student Portal login was retained.',
        'missing_or_invalid_date_of_birth' => 'A Student Portal login was not created because a valid date of birth is required.',
        'student_not_eligible' => 'A Student Portal login is available only for admitted or active students.',
        'username_collision' => 'A Student Portal login was not created because the Student ID is already used by another account in this institution.',
        default => 'A Student Portal login was not created. Apply the student authentication migration and try again.',
    };
}

function student_auth_account_summary(mysqli $db, int $institutionId, int $studentId): ?array
{
    $statement = $db->prepare(
        'SELECT u.id, u.status, u.must_change_password, u.email_verified_at
         FROM users u
         WHERE u.institution_id = ? AND u.student_id = ? AND u.user_type = \'student\'
         LIMIT 1'
    );
    $statement->bind_param('ii', $institutionId, $studentId);
    $statement->execute();
    $account = $statement->get_result()->fetch_assoc();
    $statement->close();

    return is_array($account) ? $account : null;
}

function student_auth_get_own_profile(mysqli $db, int $userId, int $institutionId): ?array
{
    if ($userId < 1 || $institutionId < 1) {
        return null;
    }
    $statement = $db->prepare(
        'SELECT s.student_code, s.full_name, s.date_of_birth, s.admission_date,
                s.status AS student_status, s.email AS registered_email,
                u.email_verified_at
         FROM users u
         JOIN students s ON s.institution_id = u.institution_id AND s.id = u.student_id
         JOIN institutions i ON i.id = u.institution_id
         WHERE u.id = ? AND u.institution_id = ? AND u.user_type = \'student\'
           AND u.status = \'active\' AND s.status IN (\'admitted\', \'active\')
           AND i.status = \'active\'
         LIMIT 1'
    );
    $statement->bind_param('ii', $userId, $institutionId);
    $statement->execute();
    $profile = $statement->get_result()->fetch_assoc();
    $statement->close();

    return is_array($profile) ? $profile : null;
}

function student_auth_change_password(
    mysqli $db,
    int $userId,
    int $institutionId,
    string $password
): void {
    if ($userId < 1 || $institutionId < 1 || !student_auth_password_is_valid($password)) {
        throw new InvalidArgumentException('Use a new password of at least 12 characters and no more than 72 bytes.');
    }
    $session = $_SESSION['auth_session'] ?? null;
    if (!is_array($session)
        || !is_string($session['identifier'] ?? null)
        || preg_match('/^[a-f0-9]{32}$/D', $session['identifier']) !== 1) {
        throw new RuntimeException('The student session is no longer valid.');
    }

    $db->begin_transaction();
    try {
        $statement = $db->prepare(
            'SELECT password_hash FROM users
             WHERE id = ? AND institution_id = ? AND user_type = \'student\'
               AND status = \'active\' AND must_change_password = 1
             LIMIT 1 FOR UPDATE'
        );
        $statement->bind_param('ii', $userId, $institutionId);
        $statement->execute();
        $account = $statement->get_result()->fetch_assoc();
        $statement->close();
        if (!is_array($account)) {
            throw new DomainException('The account no longer requires an initial password change.');
        }
        if (is_string($account['password_hash']) && password_verify($password, $account['password_hash'])) {
            throw new InvalidArgumentException('Choose a password different from your temporary password.');
        }
        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        if (!is_string($passwordHash)) {
            throw new RuntimeException('The student password could not be secured.');
        }
        $statement = $db->prepare(
            'UPDATE users SET password_hash = ?, must_change_password = 0
             WHERE id = ? AND institution_id = ? AND user_type = \'student\'
               AND status = \'active\' AND must_change_password = 1'
        );
        $statement->bind_param('sii', $passwordHash, $userId, $institutionId);
        $statement->execute();
        if ($statement->affected_rows !== 1) {
            $statement->close();
            throw new DomainException('The student password could not be updated.');
        }
        $statement->close();

        $currentSessionIdentifier = $session['identifier'];
        $statement = $db->prepare(
            'UPDATE user_sessions SET revoked_at = CURRENT_TIMESTAMP
             WHERE user_id = ? AND institution_id = ? AND session_identifier <> ?
               AND revoked_at IS NULL'
        );
        $statement->bind_param('iis', $userId, $institutionId, $currentSessionIdentifier);
        $statement->execute();
        $statement->close();
        write_audit_log(
            $db,
            $institutionId,
            $userId,
            'student',
            'student.password_changed',
            'student',
            (string) $userId,
            null,
            ['initial_password_changed' => true]
        );
        $db->commit();
        $_SESSION['user']['must_change_password'] = false;
    } catch (Throwable $exception) {
        $db->rollback();
        throw $exception;
    }
}

function student_auth_otp_message(string $purpose, string $otp, int $lifetimeSeconds): array
{
    if (!in_array($purpose, ['email_verification', 'password_reset'], true)
        || preg_match('/^[0-9]{6}$/D', $otp) !== 1
        || $lifetimeSeconds < 1) {
        throw new InvalidArgumentException('The student verification message is invalid.');
    }
    $minutes = max(1, (int) ceil($lifetimeSeconds / 60));
    $purposeLabel = $purpose === 'password_reset' ? 'reset your password' : 'verify your email address';
    $safePurpose = htmlspecialchars($purposeLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safeOtp = htmlspecialchars($otp, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"></head>'
        . '<body><p>Use this code to ' . $safePurpose . ' for the FeesPortal Student Portal:</p>'
        . '<p style="font-size:28px;font-weight:bold;letter-spacing:6px">' . $safeOtp . '</p>'
        . '<p>This code expires in ' . $minutes . ' ' . ($minutes === 1 ? 'minute.' : 'minutes.')
        . ' Never share this code.</p></body></html>';
    $text = 'Use this code to ' . $purposeLabel . ' for the FeesPortal Student Portal: '
        . $otp . '. It expires in ' . $minutes . ' minute(s). Never share this code.';

    return ['html' => $html, 'text' => $text];
}

function student_auth_issue_otp(
    mysqli $db,
    int $institutionId,
    int $userId,
    string $email,
    string $purpose
): ?string {
    if (!in_array($purpose, ['email_verification', 'password_reset'], true)
        || !validate_email($email) || $institutionId < 1 || $userId < 1
        || !otp_hash_key_is_configured() || !otp_delivery_available()) {
        return null;
    }
    if (!request_ip_rate_limit_allows()
        || !consume_auth_rate_limit(
            auth_rate_limit_scope('student-otp-account-' . $purpose, $institutionId . ':' . $userId),
            5,
            900
        )) {
        return null;
    }

    $settings = otp_settings();
    $requestId = create_auth_request_id();
    $otp = create_login_otp();
    $otpHash = hash_login_otp($otp);
    $lifetime = (int) $settings['otp_lifetime_seconds'];
    $maxAttempts = (int) $settings['otp_max_attempts'];
    $db->begin_transaction();
    try {
        $statement = $db->prepare(
            'SELECT TIMESTAMPDIFF(SECOND, sent_at, CURRENT_TIMESTAMP) AS seconds_since_sent
             FROM user_otp_verifications
             WHERE institution_id = ? AND user_id = ? AND purpose = ?
             ORDER BY created_at DESC, id DESC LIMIT 1 FOR UPDATE'
        );
        $statement->bind_param('iis', $institutionId, $userId, $purpose);
        $statement->execute();
        $previous = $statement->get_result()->fetch_assoc();
        $statement->close();
        if (is_array($previous)
            && login_otp_resend_cooldown_active(
                (int) $previous['seconds_since_sent'],
                (int) $settings['otp_resend_cooldown_seconds']
            )) {
            $db->commit();
            return null;
        }

        $statement = $db->prepare(
            'SELECT COUNT(*) FROM user_otp_verifications
             WHERE institution_id = ? AND user_id = ? AND purpose = ?
               AND created_at >= DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 15 MINUTE)'
        );
        $statement->bind_param('iis', $institutionId, $userId, $purpose);
        $statement->execute();
        $requestCount = (int) $statement->get_result()->fetch_column();
        $statement->close();
        if ($requestCount >= 5) {
            $db->commit();
            return null;
        }

        $statement = $db->prepare(
            'UPDATE user_otp_verifications SET status = \'invalidated\'
             WHERE institution_id = ? AND user_id = ? AND purpose = ? AND status = \'pending\''
        );
        $statement->bind_param('iis', $institutionId, $userId, $purpose);
        $statement->execute();
        $statement->close();
        $statement = $db->prepare(
            'INSERT INTO user_otp_verifications
                (institution_id, user_id, purpose, request_id, otp_hash, expires_at,
                 attempts_count, max_attempts, status)
             VALUES (?, ?, ?, ?, ?, DATE_ADD(CURRENT_TIMESTAMP, INTERVAL ? SECOND), 0, ?, \'failed\')'
        );
        $statement->bind_param(
            'iisssii',
            $institutionId,
            $userId,
            $purpose,
            $requestId,
            $otpHash,
            $lifetime,
            $maxAttempts
        );
        $statement->execute();
        $statement->close();
        $db->commit();
    } catch (Throwable $exception) {
        $db->rollback();
        throw $exception;
    }

    $message = student_auth_otp_message($purpose, $otp, $lifetime);
    deliver_otp_with_failure_cleanup(
        static fn(): bool => send_otp_email(
            $email,
            $purpose === 'password_reset'
                ? 'Student Portal password reset code'
                : 'Student Portal email verification code',
            $message['html'],
            null,
            null,
            $message['text']
        ),
        static function () use ($db, $institutionId, $userId, $purpose, $requestId): void {
            $statement = $db->prepare(
                'UPDATE user_otp_verifications SET status = \'invalidated\'
                 WHERE institution_id = ? AND user_id = ? AND purpose = ?
                   AND request_id = ? AND status = \'failed\''
            );
            $statement->bind_param('iiss', $institutionId, $userId, $purpose, $requestId);
            $statement->execute();
            $statement->close();
        }
    );

    $statement = $db->prepare(
        'UPDATE user_otp_verifications SET status = \'pending\', sent_at = CURRENT_TIMESTAMP
         WHERE institution_id = ? AND user_id = ? AND purpose = ?
           AND request_id = ? AND status = \'failed\''
    );
    $statement->bind_param('iiss', $institutionId, $userId, $purpose, $requestId);
    $statement->execute();
    $activated = $statement->affected_rows === 1;
    $statement->close();
    if (!$activated) {
        throw new RuntimeException('The student verification challenge could not be activated.');
    }

    return $requestId;
}

function student_auth_begin_email_verification(mysqli $db, int $userId, int $institutionId): ?string
{
    $statement = $db->prepare(
        'SELECT u.email_verified_at, u.status AS user_status,
                s.email AS student_email, s.status AS student_status, i.status AS institution_status
         FROM users u
         JOIN students s ON s.institution_id = u.institution_id AND s.id = u.student_id
         JOIN institutions i ON i.id = u.institution_id
         WHERE u.id = ? AND u.institution_id = ? AND u.user_type = \'student\'
         LIMIT 1'
    );
    $statement->bind_param('ii', $userId, $institutionId);
    $statement->execute();
    $account = $statement->get_result()->fetch_assoc();
    $statement->close();
    if (!is_array($account)
        || $account['email_verified_at'] !== null
        || !is_string($account['student_email'])
        || !validate_email($account['student_email'])
        || $account['user_status'] !== 'active'
        || !in_array($account['student_status'], ['admitted', 'active'], true)
        || $account['institution_status'] !== 'active') {
        return null;
    }

    return student_auth_issue_otp(
        $db,
        $institutionId,
        $userId,
        $account['student_email'],
        'email_verification'
    );
}

function student_auth_begin_password_reset(mysqli $db, string $studentCode): ?array
{
    $studentCode = trim($studentCode);
    if ($studentCode === '' || strlen($studentCode) > 50
        || preg_match('/[\x00-\x1F\x7F]/', $studentCode) === 1
        || !student_auth_schema_ready($db)
        || !otp_hash_key_is_configured()
        || !otp_delivery_available()) {
        return null;
    }
    if (!request_ip_rate_limit_allows()
        || !consume_auth_rate_limit(
            auth_rate_limit_scope('student-reset-identifier', strtolower($studentCode)),
            5,
            900
        )) {
        return null;
    }

    $statement = $db->prepare(
        'SELECT u.id, u.institution_id, u.email
         FROM users u
         JOIN students s ON s.institution_id = u.institution_id AND s.id = u.student_id
         JOIN institutions i ON i.id = u.institution_id
         JOIN roles r ON r.id = u.role_id
         WHERE u.username = ? AND u.user_type = \'student\'
           AND u.status = \'active\' AND u.email IS NOT NULL AND u.email_verified_at IS NOT NULL
           AND s.status IN (\'admitted\', \'active\') AND i.status = \'active\'
           AND r.is_active = 1 AND r.is_system = 1 AND r.institution_id IS NULL
           AND BINARY r.name = BINARY \'student\'
         LIMIT 2'
    );
    $statement->bind_param('s', $studentCode);
    $statement->execute();
    $accounts = $statement->get_result()->fetch_all(MYSQLI_ASSOC);
    $statement->close();
    if (count($accounts) !== 1) {
        return null;
    }

    $account = $accounts[0];
    $userId = (int) $account['id'];
    $institutionId = (int) $account['institution_id'];
    $requestId = student_auth_issue_otp(
        $db,
        $institutionId,
        $userId,
        (string) $account['email'],
        'password_reset'
    );
    if ($requestId === null) {
        return null;
    }

    return [
        'user_id' => $userId,
        'institution_id' => $institutionId,
        'request_id' => $requestId,
    ];
}

function student_auth_consume_otp(
    mysqli $db,
    int $userId,
    int $institutionId,
    string $requestId,
    string $otp,
    string $purpose,
    callable $onVerified
): string {
    if (!in_array($purpose, ['email_verification', 'password_reset'], true)
        || preg_match('/^[a-f0-9-]{36}$/D', $requestId) !== 1
        || !verification_rate_limit_allows()) {
        return 'invalid';
    }

    $db->begin_transaction();
    try {
        $statement = $db->prepare(
            'SELECT o.id AS challenge_id, o.otp_hash, o.attempts_count, o.max_attempts,
                    o.status AS otp_status, (o.expires_at > CURRENT_TIMESTAMP) AS is_unexpired,
                    u.id, u.institution_id, u.student_id, u.user_type, u.status,
                    u.email, u.email_verified_at, u.password_hash, u.must_change_password,
                    s.id AS student_record_id, s.email AS student_email,
                    s.status AS student_status, i.status AS institution_status,
                    r.name AS role_name, r.is_system AS role_is_system,
                    r.institution_id AS role_institution_id, r.is_active AS role_is_active
             FROM user_otp_verifications o
             JOIN users u ON u.institution_id = o.institution_id AND u.id = o.user_id
             JOIN students s ON s.institution_id = u.institution_id AND s.id = u.student_id
             JOIN institutions i ON i.id = u.institution_id
             JOIN roles r ON r.id = u.role_id
             WHERE o.institution_id = ? AND o.user_id = ? AND o.purpose = ?
               AND o.request_id = ? AND u.user_type = \'student\'
             LIMIT 1 FOR UPDATE'
        );
        $statement->bind_param('iiss', $institutionId, $userId, $purpose, $requestId);
        $statement->execute();
        $challenge = $statement->get_result()->fetch_assoc();
        $statement->close();
        if (!is_array($challenge) || !student_auth_login_account_is_eligible($challenge)) {
            $db->rollback();
            return 'invalid';
        }
        if ($purpose === 'password_reset'
            && (!is_string($challenge['email']) || $challenge['email'] === ''
                || $challenge['email_verified_at'] === null)) {
            $db->rollback();
            return 'invalid';
        }
        if ($purpose === 'email_verification'
            && ($challenge['email_verified_at'] !== null
                || !is_string($challenge['student_email'])
                || !validate_email($challenge['student_email']))) {
            $db->rollback();
            return 'invalid';
        }

        $attempts = (int) $challenge['attempts_count'];
        $maxAttempts = (int) $challenge['max_attempts'];
        $unexpired = (int) $challenge['is_unexpired'] === 1;
        if (!login_otp_is_usable((string) $challenge['otp_status'], $attempts, $maxAttempts, $unexpired)) {
            $newStatus = $unexpired ? 'failed' : 'expired';
            $challengeId = (int) $challenge['challenge_id'];
            $statement = $db->prepare(
                'UPDATE user_otp_verifications SET status = ? WHERE id = ? AND status = \'pending\''
            );
            $statement->bind_param('si', $newStatus, $challengeId);
            $statement->execute();
            $statement->close();
            $db->commit();
            return $newStatus;
        }
        if (!login_otp_hash_matches($otp, (string) $challenge['otp_hash'])) {
            $attemptResult = next_login_otp_attempt($attempts, $maxAttempts);
            $challengeId = (int) $challenge['challenge_id'];
            $statement = $db->prepare(
                'UPDATE user_otp_verifications SET attempts_count = ?, status = ?
                 WHERE id = ? AND status = \'pending\''
            );
            $statement->bind_param('isi', $attemptResult['attempts'], $attemptResult['status'], $challengeId);
            $statement->execute();
            $statement->close();
            $db->commit();
            return 'invalid';
        }

        $onVerified($db, $challenge);
        $challengeId = (int) $challenge['challenge_id'];
        $statement = $db->prepare(
            'UPDATE user_otp_verifications
             SET status = \'verified\', verified_at = CURRENT_TIMESTAMP
             WHERE id = ? AND status = \'pending\''
        );
        $statement->bind_param('i', $challengeId);
        $statement->execute();
        if ($statement->affected_rows !== 1) {
            $statement->close();
            throw new RuntimeException('The student verification code could not be consumed.');
        }
        $statement->close();
        $db->commit();
        return 'verified';
    } catch (Throwable $exception) {
        $db->rollback();
        throw $exception;
    }
}

function student_auth_verify_email(
    mysqli $db,
    int $userId,
    int $institutionId,
    string $requestId,
    string $otp
): string {
    return student_auth_consume_otp(
        $db,
        $userId,
        $institutionId,
        $requestId,
        $otp,
        'email_verification',
        static function (mysqli $db, array $account): void {
            $email = (string) $account['student_email'];
            $userId = (int) $account['id'];
            $institutionId = (int) $account['institution_id'];
            $statement = $db->prepare(
                'UPDATE users SET email = ?, email_verified_at = CURRENT_TIMESTAMP
                 WHERE id = ? AND institution_id = ? AND user_type = \'student\'
                   AND email_verified_at IS NULL'
            );
            $statement->bind_param('sii', $email, $userId, $institutionId);
            $statement->execute();
            $updated = $statement->affected_rows === 1;
            $statement->close();
            if (!$updated) {
                throw new DomainException('The registered email address could not be verified.');
            }
            write_audit_log(
                $db,
                $institutionId,
                $userId,
                'student',
                'student.email_verified',
                'student',
                (string) $userId,
                null,
                ['email_verified' => true]
            );
        }
    );
}

function student_auth_reset_password(
    mysqli $db,
    int $userId,
    int $institutionId,
    string $requestId,
    string $otp,
    string $password
): string {
    if (!student_auth_password_is_valid($password)) {
        throw new InvalidArgumentException('Use a new password of at least 12 characters and no more than 72 bytes.');
    }
    $passwordHash = password_hash($password, PASSWORD_DEFAULT);
    if (!is_string($passwordHash)) {
        throw new RuntimeException('The student password could not be secured.');
    }

    return student_auth_consume_otp(
        $db,
        $userId,
        $institutionId,
        $requestId,
        $otp,
        'password_reset',
        static function (mysqli $db, array $account) use ($password, $passwordHash): void {
            if (is_string($account['password_hash'])
                && password_verify($password, $account['password_hash'])) {
                throw new InvalidArgumentException('Choose a password different from your current password.');
            }
            $userId = (int) $account['id'];
            $institutionId = (int) $account['institution_id'];
            $statement = $db->prepare(
                'UPDATE users SET password_hash = ?, must_change_password = 0
                 WHERE id = ? AND institution_id = ? AND user_type = \'student\'
                   AND status = \'active\''
            );
            $statement->bind_param('sii', $passwordHash, $userId, $institutionId);
            $statement->execute();
            if ($statement->affected_rows !== 1) {
                $statement->close();
                throw new DomainException('The student password could not be updated.');
            }
            $statement->close();
            $statement = $db->prepare(
                'UPDATE user_sessions SET revoked_at = CURRENT_TIMESTAMP
                 WHERE user_id = ? AND institution_id = ? AND revoked_at IS NULL'
            );
            $statement->bind_param('ii', $userId, $institutionId);
            $statement->execute();
            $statement->close();
            write_audit_log(
                $db,
                $institutionId,
                $userId,
                'student',
                'student.password_reset',
                'student',
                (string) $userId,
                null,
                ['password_reset' => true]
            );
        }
    );
}
