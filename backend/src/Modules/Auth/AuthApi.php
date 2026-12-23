<?php
declare(strict_types=1);

require_once __DIR__ . '/../../Core/bootstrap.php';

final class AuthApi extends ApiModule
{
    /** Longest wait for the sign-ins ahead of this one from the same address or account. */
    private const LOGIN_QUEUE_SECONDS = 15;

    /** Hash of a random value nobody knows: an unknown account takes as long to check as a real one. */
    private const UNKNOWN_ACCOUNT_HASH = '$argon2id$v=19$m=65536,t=4,p=1$VFJLakdLbGxhT0swaGZPcg$4VXh976ffA5ZKUt3mcFZ2HjazIMs/96CMmbhgzgZn/s';

    public function session(): ?array
    {
        $token = $this->request->cookie($this->security->cookieName(), '');
        if (!is_string($token) || strlen($token) < 40) {
            return null;
        }

        $pdo = $this->db;
        $stmt = $pdo->prepare(
            'SELECT s.id AS session_id, s.user_id, s.auth_version AS session_auth_version,
                    s.expires_at, s.absolute_expires_at, u.email, u.username, u.status,
                    u.email_verified_at, u.auth_version, u.must_change_password
             FROM auth_sessions s
             JOIN users u ON u.id = s.user_id
             WHERE s.token_hash = UNHEX(?) AND s.revoked_at IS NULL
             LIMIT 1'
        );
        $stmt->execute([hash('sha256', $token)]);
        $row = $stmt->fetch();

        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        if (!$row || $row['status'] !== 'ACTIVE' || $row['email_verified_at'] === null
            || (int) $row['session_auth_version'] !== (int) $row['auth_version']
            || new DateTimeImmutable($row['expires_at'], new DateTimeZone('UTC')) <= $now
            || new DateTimeImmutable($row['absolute_expires_at'], new DateTimeZone('UTC')) <= $now) {
            if ($row) {
                $revoke = $pdo->prepare(
                    "UPDATE auth_sessions SET revoked_at = UTC_TIMESTAMP(6), revoke_reason = 'EXPIRED_OR_STALE'
                     WHERE id = ? AND revoked_at IS NULL"
                );
                $revoke->execute([$row['session_id']]);
            }
            $this->security->clearSessionCookie();
            return null;
        }

        $absoluteExpiry = new DateTimeImmutable($row['absolute_expires_at'], new DateTimeZone('UTC'));
        $idleExpiry = $now->modify('+30 minutes');
        $nextExpiry = $idleExpiry < $absoluteExpiry ? $idleExpiry : $absoluteExpiry;
        $touch = $pdo->prepare(
            'UPDATE auth_sessions SET last_seen_at = UTC_TIMESTAMP(6), expires_at = ?
             WHERE id = ? AND revoked_at IS NULL'
        );
        $touch->execute([$nextExpiry->format('Y-m-d H:i:s.u'), $row['session_id']]);
        $row['session_token'] = $token;
        return $row;
    }

    public function login(): never
    {
        $this->security->requireOrigin();
        $body = $this->validatedBody();
        $identifier = strtolower(trim((string) ($body['identifier'] ?? $body['email'] ?? '')));
        $password = $body['password'] ?? null;
        // One identifier for every role: email, username or a 10-digit Indian mobile number.
        $validIdentifier = (strlen($identifier) <= 191 && filter_var($identifier, FILTER_VALIDATE_EMAIL) !== false)
            || preg_match('/\A[a-z0-9][a-z0-9_]{2,49}\z/', $identifier) === 1
            || preg_match('/\A[6-9][0-9]{9}\z/', $identifier) === 1;
        if (!$validIdentifier
            || !is_string($password) || $password === '' || strlen($password) > 1024) {
            ApiResponse::error('INVALID_CREDENTIALS', 'Username/email or password is incorrect.', 401);
        }

        $hmacKey = ApiConfig::get('AUTH_HMAC_KEY');
        if ($hmacKey === null || strlen($hmacKey) < 32) {
            throw new RuntimeException('AUTH_HMAC_KEY must contain at least 32 characters.');
        }

        $pdo = $this->db;
        $identifierHash = hash_hmac('sha256', $identifier, $hmacKey, true);
        $ip = $this->security->ipBinary();
        // Resolve the account before checking any limit, so email, username and mobile all consume the
        // same account-wide bucket. The resolved user id also scopes the account limit independent of
        // which identifier was typed.
        $find = $pdo->prepare('SELECT id, email, username, password_hash, status, email_verified_at, auth_version, must_change_password, password_changed_at FROM users WHERE email = ? OR username = ? LIMIT 1');
        $find->execute([$identifier, $identifier]);
        $user = $find->fetch();
        if (!$user && preg_match('/\A[6-9][0-9]{9}\z/', $identifier) === 1) {
            $mobileUsers = $this->findUsersByMobile($identifier);
            if (count($mobileUsers) > 1) {
                ApiResponse::error('MOBILE_LINKED_TO_MULTIPLE_ACCOUNTS', 'This mobile number is linked to more than one account. Sign in with your email or username instead.', 409);
            }
            $user = $mobileUsers[0] ?? false;
        }
        $userId = $user ? (int) $user['id'] : null;
        $instituteId = $userId !== null ? $this->singleActiveInstituteId($userId) : null;
        $userAgent = substr((string) $this->request->header('User-Agent', ''), 0, 255);

        // Serialize check -> verify -> insert for the account bucket and the address bucket. Without
        // these locks, parallel requests can all read an under-threshold count before any of them
        // records its failure. Named locks belong to this request's MySQL connection and are
        // released when it closes, even if a response exits early.
        // A whole class can sign in from one address at once and every password check takes a moment, so wait
        // longer than for a normal request (the browser gives up after 20 seconds). A wait that still runs out
        // is a queue, not the attempt limit, and says so.
        $accountBucket = $userId !== null
            ? 'u' . $userId
            : 'h' . substr(hash('sha256', $identifierHash), 0, 40);
        $ipBucket = $ip === null ? 'none' : substr(hash('sha256', $ip), 0, 40);
        $locks = [];
        $lockDeadline = microtime(true) + self::LOGIN_QUEUE_SECONDS;
        foreach (['iti-login-acct:' . $accountBucket, 'iti-login-ip:' . $ipBucket] as $lockName) {
            $lock = $pdo->prepare('SELECT GET_LOCK(?, ?)');
            $lock->execute([$lockName, max(0, (int) ceil($lockDeadline - microtime(true)))]);
            if ((int) $lock->fetchColumn() !== 1) {
                $this->releaseNamedLocks($locks);
                ApiResponse::error('LOGIN_BUSY', 'Many people are signing in from this connection right now. Your password was not checked; try again in a few seconds.', 429);
            }
            $locks[] = $lockName;
        }

        // Failed sign-ins in the last 15 minutes. Refused (RATE_LIMITED) attempts are not counted, so a block ends
        // 15 minutes after the last real failure instead of being extended by every retry. Three limits:
        //  - this identifier from this address: 5 (normal protection for one person's mistakes);
        //  - this resolved account from any address/identifier: 20;
        //  - this address for any account: 30 (an ITI usually shares one public IP, so one clerk's mistakes
        //    must not lock every colleague out).
        // The first and the third refuse the sign-in before the password is checked. If a correct password still
        // worked there, a guesser could simply go on. The account limit cannot refuse it: anyone could then lock
        // another person's account from elsewhere.
        $failedWindow = "attempted_at >= UTC_TIMESTAMP(6) - INTERVAL 15 MINUTE
                         AND outcome IN ('BAD_CREDENTIALS', 'ACCOUNT_BLOCKED')";
        $samePlace = $pdo->prepare(
            "SELECT COUNT(*) FROM auth_login_attempts
             WHERE {$failedWindow} AND normalized_identifier_hash = ? AND ip_address <=> ?
               AND attempted_at > ?"
        );
        // Failures before the last password change are not counted, so a password reset by email also ends the block.
        $samePlace->execute([$identifierHash, $ip, ($user ? $user['password_changed_at'] : null) ?? '1970-01-01 00:00:00']);
        if ($userId !== null) {
            $account = $pdo->prepare("SELECT COUNT(*) FROM auth_login_attempts WHERE {$failedWindow} AND user_id = ?");
            $account->execute([$userId]);
        } else {
            $account = $pdo->prepare(
                "SELECT COUNT(*) FROM auth_login_attempts
                 WHERE {$failedWindow} AND user_id IS NULL AND normalized_identifier_hash = ?"
            );
            $account->execute([$identifierHash]);
        }
        $addressCount = 0;
        if ($ip !== null) {
            $address = $pdo->prepare("SELECT COUNT(*) FROM auth_login_attempts WHERE {$failedWindow} AND ip_address = ?");
            $address->execute([$ip]);
            $addressCount = (int) $address->fetchColumn();
        }

        $samePlaceCount = (int) $samePlace->fetchColumn();
        $accountCount = (int) $account->fetchColumn();
        // An account that has signed in from this address before is not held back by other people's mistakes there
        // (a class on one connection); its own limit of 5 still applies.
        if ($samePlaceCount >= 5
            || ($addressCount >= 30 && !($userId !== null && $this->hasSignedInFrom($userId, $ip)))) {
            $this->recordRateLimited($identifierHash, $userId, $instituteId, $ip, $userAgent);
            $this->releaseNamedLocks($locks);
            ApiResponse::error('LOGIN_RATE_LIMITED', 'Too many wrong attempts. Wait 15 minutes and try again, or use Forgot password.', 429);
        }

        $validPassword = $user && is_string($user['password_hash'])
            ? password_verify($password, $user['password_hash'])
            : password_verify($password, self::UNKNOWN_ACCOUNT_HASH);
        $credentialsValid = $user && $validPassword && $user['status'] === 'ACTIVE' && $user['email_verified_at'] !== null;

        // Account-wide limit: a correct password is still accepted, so failures from other addresses cannot
        // lock the real account holder out.
        if ($accountCount >= 20 && !$credentialsValid) {
            $this->recordRateLimited($identifierHash, $userId, $instituteId, $ip, $userAgent);
            $this->releaseNamedLocks($locks);
            ApiResponse::error('LOGIN_RATE_LIMITED', 'Too many login attempts. Try again later.', 429);
        }

        if (!$credentialsValid) {
            // Account-wide failures from many addresses get a progressive delay and an audit alert,
            // instead of a permanent block on the account.
            if ($accountCount >= 10) {
                usleep(min(1_500_000, 100_000 * ($accountCount - 9)));
                if ($accountCount % 10 === 0) {
                    $this->audit(null, $userId, null, 'LOGIN_FAILURE_THRESHOLD', 'FAILURE');
                }
            }
            $outcome = $user && $user['status'] !== 'ACTIVE' ? 'ACCOUNT_BLOCKED' : 'BAD_CREDENTIALS';
            $record = $pdo->prepare(
                'INSERT INTO auth_login_attempts (normalized_identifier_hash, user_id, institute_id, attempted_at, outcome, ip_address, user_agent_summary)
                 VALUES (?, ?, ?, UTC_TIMESTAMP(6), ?, ?, ?)'
            );
            $record->execute([$identifierHash, $userId, $instituteId, $outcome, $ip, $userAgent]);
            $this->audit(null, $userId, null, 'LOGIN', 'DENIED');
            $this->releaseNamedLocks($locks);
            ApiResponse::error('INVALID_CREDENTIALS', 'Username/email or password is incorrect.', 401);
        }

        if (password_needs_rehash($user['password_hash'], PASSWORD_ARGON2ID)) {
            $rehash = $pdo->prepare('UPDATE users SET password_hash = ?, password_changed_at = UTC_TIMESTAMP(6) WHERE id = ?');
            $rehash->execute([password_hash($password, PASSWORD_ARGON2ID), $user['id']]);
        }

        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $idleExpiry = $now->modify('+30 minutes');
        $absoluteExpiry = $now->modify('+12 hours');
        $pdo->beginTransaction();
        try {
            $insert = $pdo->prepare(
                'INSERT INTO auth_sessions (user_id, token_hash, auth_version, created_at, last_seen_at, expires_at, absolute_expires_at, user_agent_summary, ip_address)
                 VALUES (?, UNHEX(?), ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6), ?, ?, ?, ?)'
            );
            $insert->execute([
                $user['id'], hash('sha256', $token), $user['auth_version'],
                $idleExpiry->format('Y-m-d H:i:s.u'), $absoluteExpiry->format('Y-m-d H:i:s.u'),
                $userAgent, $ip,
            ]);
            $success = $pdo->prepare(
                "INSERT INTO auth_login_attempts (normalized_identifier_hash, user_id, institute_id, attempted_at, outcome, ip_address, user_agent_summary)
                 VALUES (?, ?, ?, UTC_TIMESTAMP(6), 'SUCCESS', ?, ?)"
            );
            $success->execute([$identifierHash, $user['id'], $instituteId, $ip, $userAgent]);
            $pdo->prepare('UPDATE users SET last_login_at = UTC_TIMESTAMP(6) WHERE id = ?')->execute([$user['id']]);
            $this->audit((int) $user['id'], (int) $user['id'], null, 'LOGIN', 'SUCCESS');
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
        $this->releaseNamedLocks($locks);

        $this->security->setSessionCookie($token, $absoluteExpiry->getTimestamp());
        $linkedStudent = $this->studentLink((int) $user['id']);
        $payload = [
            'id' => (int) $user['id'],
            'email' => $user['email'],
            'username' => $user['username'],
            'must_change_password' => (bool) $user['must_change_password'],
        ];
        // The student portal reads these; staff logins simply omit them.
        if ($linkedStudent) {
            $payload['student_id'] = (int) $linkedStudent['id'];
            $payload['institute_id'] = (int) $linkedStudent['institute_id'];
        }
        ApiResponse::json(['user' => $payload]);
    }

    private function hasSignedInFrom(int $userId, ?string $ip): bool
    {
        $query = $this->db->prepare(
            "SELECT 1 FROM auth_login_attempts
             WHERE user_id = ? AND ip_address <=> ? AND outcome = 'SUCCESS'
               AND attempted_at >= UTC_TIMESTAMP(6) - INTERVAL 90 DAY
             LIMIT 1"
        );
        $query->execute([$userId, $ip]);
        return (bool) $query->fetchColumn();
    }

    private function recordRateLimited(string $identifierHash, ?int $userId, ?int $instituteId, ?string $ip, string $userAgent): void
    {
        $this->db->prepare(
            "INSERT INTO auth_login_attempts (normalized_identifier_hash, user_id, institute_id, attempted_at, outcome, ip_address, user_agent_summary)
             VALUES (?, ?, ?, UTC_TIMESTAMP(6), 'RATE_LIMITED', ?, ?)"
        )->execute([$identifierHash, $userId, $instituteId, $ip, $userAgent]);
    }

    /** @param list<string> $locks */
    private function releaseNamedLocks(array $locks): void
    {
        if ($locks === []) {
            return;
        }
        $release = $this->db->prepare('SELECT RELEASE_LOCK(?)');
        foreach (array_reverse($locks) as $name) {
            try {
                $release->execute([$name]);
                $release->fetchColumn();
            } catch (Throwable) {
                break;
            }
        }
    }

    /** Institute for login-history attribution only when the account belongs to exactly one active institute. */
    private function singleActiveInstituteId(int $userId): ?int
    {
        $query = $this->db->prepare(
            "SELECT m.institute_id
             FROM user_institute_roles m
             JOIN institutes i ON i.id = m.institute_id AND i.status = 'ACTIVE'
             WHERE m.user_id = ? AND m.status = 'ACTIVE'
             ORDER BY m.institute_id
             LIMIT 2"
        );
        $query->execute([$userId]);
        $ids = $query->fetchAll(PDO::FETCH_COLUMN);
        return count($ids) === 1 ? (int) $ids[0] : null;
    }

    /**
     * Resolve accounts linked to a trainee mobile number. The database keeps mobile numbers
     * unique (uq_student_mobile), so one match is normal; as a second safeguard callers must refuse to choose
     * when more than one account matches.
     *
     * @return list<array<string, mixed>> distinct matching users, at most two
     */
    private function findUsersByMobile(string $mobile): array
    {
        $find = $this->db->prepare(
            'SELECT DISTINCT u.id, u.email, u.username, u.password_hash, u.status, u.email_verified_at, u.auth_version,
                    u.must_change_password, u.password_changed_at
             FROM students s
             JOIN users u ON u.id = s.user_id
             WHERE s.mobile_number = ?
             ORDER BY u.id
             LIMIT 2'
        );
        $find->execute([$mobile]);
        return $find->fetchAll();
    }

    /** @return array{id: int, institute_id: int}|null */
    private function studentLink(int $userId): ?array
    {
        // Resolve through an active STUDENT membership in an active institute, so a stale student row
        // or a deactivated institute never supplies the student context in the login payload.
        $link = $this->db->prepare(
            "SELECT s.id, s.institute_id
             FROM students s
             JOIN user_institute_roles m ON m.user_id = s.user_id AND m.institute_id = s.institute_id AND m.status = 'ACTIVE'
             JOIN roles r ON r.id = m.role_id AND r.code = 'STUDENT' AND r.status = 'ACTIVE'
             JOIN institutes i ON i.id = m.institute_id AND i.status = 'ACTIVE'
             WHERE s.user_id = ?
             ORDER BY i.official_name, i.id, m.id, s.id
             LIMIT 1"
        );
        $link->execute([$userId]);
        $row = $link->fetch();
        return $row ? ['id' => (int) $row['id'], 'institute_id' => (int) $row['institute_id']] : null;
    }

    public function me(array $session): never
    {
        $pdo = $this->db;
        $membershipsQuery = $pdo->prepare(
            "SELECT i.id, m.id AS membership_id, i.official_name, i.mis_code, r.code AS role
             FROM user_institute_roles m
             JOIN institutes i ON i.id = m.institute_id AND i.status = 'ACTIVE'
             JOIN roles r ON r.id = m.role_id AND r.status = 'ACTIVE'
             WHERE m.user_id = ? AND m.status = 'ACTIVE'
             ORDER BY i.official_name, i.id"
        );
        $membershipsQuery->execute([$session['user_id']]);
        $memberships = $membershipsQuery->fetchAll();
        $selectedId = $this->request->integerQuery('institute_id');
        if ($selectedId === null && count($memberships) === 1) {
            $selectedId = (int) $memberships[0]['id'];
        }

        $activeInstitute = null;
        $role = null;
        $permissions = [];
        if ($selectedId !== null) {
            foreach ($memberships as $membership) {
                if ((int) $membership['id'] === $selectedId) {
                    $activeInstitute = [
                        'id' => (int) $membership['id'],
                        'official_name' => $membership['official_name'],
                        'mis_code' => $membership['mis_code'],
                    ];
                    $role = $membership['role'];
                    break;
                }
            }
            if ($activeInstitute === null) {
                $this->audit((int) $session['user_id'], (int) $session['user_id'], $selectedId, 'INSTITUTE_ACCESS', 'DENIED');
                ApiResponse::error('INSTITUTE_ACCESS_DENIED', 'You do not have access to this institute.', 403);
            }
            $query = $pdo->prepare(
                'SELECT permission_code FROM user_institute_permissions
                 WHERE membership_id = ? AND revoked_at IS NULL ORDER BY permission_code'
            );
            $activeMembershipId = null;
            foreach ($memberships as $membership) {
                if ((int) $membership['id'] === $selectedId) {
                    $activeMembershipId = (int) $membership['membership_id'];
                    break;
                }
            }
            $query->execute([$activeMembershipId]);
            $permissions = PermissionPolicy::effective((string) $role, array_column($query->fetchAll(), 'permission_code'));
            if (in_array('institute.view', $permissions, true)) {
                $profile = $pdo->prepare('SELECT address_line, village_city, block_locality, district, pin_code, contact_number, email FROM institutes WHERE id = ?');
                $profile->execute([$selectedId]);
                $activeInstitute += $profile->fetch() ?: [];
            }
        }

        // Discovery only: tells the UI to offer the one-time first-institute setup. The setup endpoint
        // re-checks the same conditions and consumes the authorization atomically.
        $setup = $pdo->prepare(
            "SELECT 1 FROM users u
             WHERE u.id = ? AND u.status = 'ACTIVE' AND u.email_verified_at IS NOT NULL
               AND u.first_institute_setup_consumed_at IS NULL
               AND u.first_institute_setup_authorized_at > UTC_TIMESTAMP(6) - INTERVAL 24 HOUR
               AND u.first_institute_setup_authorized_at <= UTC_TIMESTAMP(6)
               AND NOT EXISTS (SELECT 1 FROM user_institute_roles m JOIN roles r ON r.id = m.role_id
                               WHERE m.user_id = u.id AND m.status = 'ACTIVE' AND r.code = 'PRINCIPAL')"
        );
        $setup->execute([$session['user_id']]);

        ApiResponse::json([
            'user' => [
                'id' => (int) $session['user_id'],
                'email' => $session['email'],
                'username' => $session['username'],
            ],
            'first_institute_setup_available' => (bool) $setup->fetchColumn(),
            'institutes' => array_map(static fn(array $item): array => [
                'id' => (int) $item['id'],
                'official_name' => $item['official_name'],
                'mis_code' => $item['mis_code'],
                'role' => $item['role'],
            ], $memberships),
            'active_institute' => $activeInstitute,
            'role' => $role,
            'permissions' => $permissions,
            // Actions only a Principal membership may hold. The UI uses this list to hide those
            // controls, so the rule lives in PermissionPolicy only and cannot drift from the backend.
            'principal_only' => PermissionPolicy::PRINCIPAL_ONLY,
        ]);
    }

    /** Re-confirms the password for the current session and returns a short-lived step-up token. */
    public function stepUp(array $session): never
    {
        $this->security->csrfGuard($session);
        $body = $this->validatedBody();
        $password = $body['password'] ?? null;
        if (!is_string($password) || $password === '' || strlen($password) > 1024) {
            ApiResponse::error('INVALID_CREDENTIALS', 'Password is incorrect.', 401);
        }
        $userId = (int) $session['user_id'];
        $pdo = $this->db;
        // One confirmation per user at a time, so parallel requests cannot all pass the count below before any
        // failure is recorded. The lock ends with the request's own database connection.
        $lock = $pdo->prepare('SELECT GET_LOCK(?, 10)');
        $lock->execute(['iti-step-up:' . $userId]);
        if ((int) $lock->fetchColumn() !== 1) {
            ApiResponse::error('STEP_UP_RATE_LIMITED', 'Too many confirmation attempts. Try again later.', 429);
        }
        $recentFailures = $pdo->prepare(
            "SELECT COUNT(*) FROM auth_audit_logs
             WHERE target_user_id = ? AND event_code = 'STEP_UP' AND outcome = 'DENIED'
               AND occurred_at >= UTC_TIMESTAMP(6) - INTERVAL 15 MINUTE"
        );
        $recentFailures->execute([$userId]);
        if ((int) $recentFailures->fetchColumn() >= 5) {
            ApiResponse::error('STEP_UP_RATE_LIMITED', 'Too many confirmation attempts. Try again later.', 429);
        }
        $userQuery = $pdo->prepare('SELECT password_hash, status, email_verified_at FROM users WHERE id = ?');
        $userQuery->execute([$userId]);
        $user = $userQuery->fetch();
        $valid = $user && is_string($user['password_hash'])
            && $user['status'] === 'ACTIVE' && $user['email_verified_at'] !== null
            && password_verify($password, $user['password_hash']);
        if (!$valid) {
            $this->audit($userId, $userId, null, 'STEP_UP', 'DENIED');
            ApiResponse::error('INVALID_CREDENTIALS', 'Password is incorrect.', 401);
        }
        $this->audit($userId, $userId, null, 'STEP_UP', 'SUCCESS');
        ApiResponse::json([
            'step_up_token' => $this->security->issueStepUpToken($session),
            'expires_in' => 600,
        ]);
    }

    public function logout(array $session): never
    {
        $this->security->requireOrigin();
        $provided = $this->request->header('X-CSRF-Token', '');
        $expected = $this->security->csrfToken($session['session_token']);
        if (!is_string($provided) || !hash_equals($expected, $provided)) {
            ApiResponse::error('CSRF_FAILED', 'Request verification failed.', 403);
        }

        $stmt = $this->db->prepare(
            "UPDATE auth_sessions SET revoked_at = UTC_TIMESTAMP(6), revoke_reason = 'LOGOUT'
             WHERE id = ? AND revoked_at IS NULL"
        );
        $stmt->execute([$session['session_id']]);
        $this->audit((int) $session['user_id'], (int) $session['user_id'], null, 'LOGOUT', 'SUCCESS');
        $this->security->clearSessionCookie();
        ApiResponse::json(['ok' => true]);
    }
}
