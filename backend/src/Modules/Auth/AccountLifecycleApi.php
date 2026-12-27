<?php
declare(strict_types=1);

require_once __DIR__ . '/../../Core/bootstrap.php';
require_once __DIR__ . '/../../Core/EmailService.php';

final class AccountLifecycleApi extends ApiModule
{

    public function changeTemporaryPassword(array $session): never
    {
        $this->security->csrfGuard($session);
        $body = $this->validatedBody();
        $newPassword = $body['new_password'] ?? null;
        if (!PasswordPolicy::isValid($newPassword)) {
            ApiResponse::error('PASSWORD_POLICY_FAILED', 'Password must contain at least 12 characters.', 422);
        }

        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            $userQuery = $pdo->prepare(
                "SELECT id, password_hash, must_change_password FROM users WHERE id = ? AND status = 'ACTIVE' FOR UPDATE"
            );
            $userQuery->execute([$session['user_id']]);
            $user = $userQuery->fetch();
            if (!$user || !(bool) $user['must_change_password']) {
                $pdo->rollBack();
                ApiResponse::error('PASSWORD_CHANGE_NOT_REQUIRED', 'This account has no temporary password to replace.', 409);
            }
            if (is_string($user['password_hash']) && password_verify($newPassword, $user['password_hash'])) {
                $pdo->rollBack();
                ApiResponse::error('PASSWORD_REUSE', 'Choose a password different from the temporary password.', 422);
            }

            $update = $pdo->prepare(
                'UPDATE users SET password_hash = ?, must_change_password = 0,
                        password_changed_at = UTC_TIMESTAMP(6), auth_version = auth_version + 1
                 WHERE id = ? AND must_change_password = 1'
            );
            $update->execute([password_hash($newPassword, PASSWORD_ARGON2ID), $user['id']]);
            // Replacing the temporary password must also kill recovery links issued before the change.
            $pdo->prepare(
                "UPDATE password_reset_tokens SET invalidated_at = UTC_TIMESTAMP(6)
                 WHERE user_id = ? AND token_purpose = 'PASSWORD_RESET' AND consumed_at IS NULL AND invalidated_at IS NULL"
            )->execute([$user['id']]);
            $pdo->prepare(
                "UPDATE email_outbox SET status = 'CANCELLED', token = NULL, last_error = 'Temporary password was changed'
                 WHERE user_id = ? AND kind = 'PASSWORD_RESET' AND status = 'PENDING'"
            )->execute([$user['id']]);
            $pdo->prepare(
                "UPDATE auth_sessions SET revoked_at = UTC_TIMESTAMP(6), revoke_reason = 'TEMP_PASSWORD_CHANGED'
                 WHERE user_id = ? AND revoked_at IS NULL"
            )->execute([$user['id']]);
            $this->audit((int) $user['id'], (int) $user['id'], null, 'TEMPORARY_PASSWORD_CHANGED', 'SUCCESS');
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }

        $this->security->clearSessionCookie();
        ApiResponse::json(['ok' => true]);
    }

    public function activateInvitation(): never
    {
        $this->security->requireOrigin();
        $body = $this->validatedBody();
        $token = $body['token'] ?? '';
        $password = $body['password'] ?? '';
        if (!is_string($token) || strlen($token) < 40 || strlen($token) > 128) {
            ApiResponse::error('INVALID_INVITATION', 'Invitation is invalid or expired.', 400);
        }
        if (!PasswordPolicy::isValid($password)) {
            ApiResponse::error('PASSWORD_POLICY_FAILED', 'Password must contain at least 12 characters.', 422);
        }

        // Per-IP named lock: parallel activation attempts from one address run one at a time.
        $locks = $this->acquireIpLock('iti-activate-ip:');
        if ($locks === null) {
            ApiResponse::error('TOO_MANY_REQUESTS', 'Too many attempts. Try again shortly.', 429);
        }
        try {
        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            $query = $pdo->prepare(
                "SELECT t.id AS token_id, t.user_id, u.status,
                        pc.institute_id AS change_institute_id,
                        pc.current_membership_id AS old_membership_id,
                        pc.new_user_id AS change_new_user_id
                 FROM password_reset_tokens t
                 JOIN users u ON u.id = t.user_id
                 LEFT JOIN pending_principal_changes pc ON pc.token_id = t.id
                 WHERE t.token_hash = UNHEX(?) AND t.token_purpose = 'INVITATION'
                   AND t.consumed_at IS NULL AND t.invalidated_at IS NULL
                   AND t.expires_at > UTC_TIMESTAMP(6)
                 FOR UPDATE"
            );
            $query->execute([hash('sha256', $token)]);
            $invite = $query->fetch();
            if (!$invite || $invite['status'] !== 'INVITED') {
                $pdo->rollBack();
                $this->releaseNamedLocks($locks);
                ApiResponse::error('INVALID_INVITATION', 'Invitation is invalid or expired.', 400);
            }

            $update = $pdo->prepare(
                "UPDATE users SET password_hash = ?, status = 'ACTIVE',
                        email_verified_at = UTC_TIMESTAMP(6), password_changed_at = UTC_TIMESTAMP(6)
                 WHERE id = ? AND status = 'INVITED'"
            );
            $update->execute([password_hash($password, PASSWORD_ARGON2ID), $invite['user_id']]);
            $consume = $pdo->prepare(
                'UPDATE password_reset_tokens SET consumed_at = UTC_TIMESTAMP(6) WHERE id = ? AND consumed_at IS NULL'
            );
            $consume->execute([$invite['token_id']]);
            if ($invite['change_institute_id'] !== null) {
                if ((int) $invite['change_new_user_id'] !== (int) $invite['user_id']) {
                    throw new RuntimeException('Principal change invitation does not match its target account.');
                }

                $roles = $pdo->prepare("SELECT id FROM roles WHERE code = 'PRINCIPAL' AND status = 'ACTIVE'");
                $roles->execute();
                $principalRoleId = $roles->fetchColumn();
                if (!$principalRoleId) {
                    throw new RuntimeException('The active PRINCIPAL role is not provisioned.');
                }

                $oldMembership = null;
                if ($invite['old_membership_id'] !== null) {
                    $lockOld = $pdo->prepare(
                        "SELECT id, user_id, institute_id FROM user_institute_roles
                         WHERE id = ? AND status = 'ACTIVE' AND institute_id = ? AND role_id = ? FOR UPDATE"
                    );
                    $lockOld->execute([$invite['old_membership_id'], $invite['change_institute_id'], $principalRoleId]);
                    $oldMembership = $lockOld->fetch();
                    if (!$oldMembership) {
                        throw new RuntimeException('Current Principal membership changed before invitation acceptance; no Principal was replaced.');
                    }
                }

                $alreadyMember = $pdo->prepare(
                    "SELECT id FROM user_institute_roles WHERE user_id = ? AND institute_id = ? AND status = 'ACTIVE' FOR UPDATE"
                );
                $alreadyMember->execute([$invite['user_id'], $invite['change_institute_id']]);
                $existingMembership = $alreadyMember->fetchColumn();
                if ($existingMembership) {
                    throw new RuntimeException('Replacement account already has an active membership in this institute.');
                }

                if ($oldMembership) {
                    $revoke = $pdo->prepare(
                        "UPDATE user_institute_roles SET status = 'REVOKED', revoked_at = UTC_TIMESTAMP(6),
                                revoked_by = NULL, revoked_reason = 'Principal changed after invitation acceptance'
                         WHERE id = ? AND status = 'ACTIVE'"
                    );
                    $revoke->execute([$oldMembership['id']]);
                }
                $grant = $pdo->prepare(
                    "INSERT INTO user_institute_roles (user_id, institute_id, role_id, status, granted_by, granted_at)
                     VALUES (?, ?, ?, 'ACTIVE', NULL, UTC_TIMESTAMP(6))"
                );
                $grant->execute([$invite['user_id'], $invite['change_institute_id'], $principalRoleId]);
                $newMembershipId = (int) $pdo->lastInsertId();

                $permissionRows = $pdo->prepare(
                    'SELECT permission_code, granted_by FROM pending_principal_permissions WHERE token_id = ?'
                );
                $permissionRows->execute([$invite['token_id']]);
                $grantPermission = $pdo->prepare(
                    'INSERT INTO user_institute_permissions (membership_id, permission_code, granted_by, granted_at)
                     VALUES (?, ?, ?, UTC_TIMESTAMP(6))'
                );
                foreach ($permissionRows->fetchAll() as $permissionRow) {
                    $grantPermission->execute([$newMembershipId, $permissionRow['permission_code'], $permissionRow['granted_by']]);
                }

                if ($oldMembership) {
                    $this->audit(null, (int) $oldMembership['user_id'], (int) $invite['change_institute_id'], 'PRINCIPAL_REPLACED', 'SUCCESS');
                }
                $this->audit(null, (int) $invite['user_id'], (int) $invite['change_institute_id'], 'PRINCIPAL_ASSIGNED', 'SUCCESS');

                $pdo->prepare('DELETE FROM pending_principal_permissions WHERE token_id = ?')->execute([$invite['token_id']]);
                $pdo->prepare('DELETE FROM pending_principal_changes WHERE token_id = ?')->execute([$invite['token_id']]);
            }
            $this->audit(null, (int) $invite['user_id'], null, 'INVITATION_ACTIVATED', 'SUCCESS');
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
        } catch (Throwable $error) {
            $this->releaseNamedLocks($locks);
            throw $error;
        }
        $this->releaseNamedLocks($locks);

        ApiResponse::json(['ok' => true]);
    }

    public function forgotPassword(): never
    {
        $this->security->requireOrigin();
        $body = $this->validatedBody();
        $identifier = strtolower(trim((string) ($body['identifier'] ?? '')));
        if ($identifier === '' || strlen($identifier) > 191) {
            ApiResponse::error('VALIDATION_FAILED', 'Enter your email, username or mobile number.', 422);
        }

        $hmacKey = ApiConfig::get('AUTH_HMAC_KEY');
        if ($hmacKey === null || strlen($hmacKey) < 32) {
            throw new RuntimeException('AUTH_HMAC_KEY must contain at least 32 characters.');
        }
        $identifierHash = hash_hmac('sha256', 'password-reset:' . $identifier, $hmacKey, true);
        $ip = $this->security->ipBinary();

        // Per-identifier and per-IP throttling. Named locks serialize check -> insert so parallel
        // requests cannot all pass the count check before any attempt is recorded. Throttled
        // requests get the same generic success response as unknown accounts.
        $lockNames = [
            'iti-pwreset-id:' . substr(hash('sha256', $identifierHash), 0, 40),
            'iti-pwreset-ip:' . ($ip === null ? 'none' : substr(hash('sha256', $ip), 0, 40)),
        ];
        $locks = [];
        $allowed = true;
        foreach ($lockNames as $lockName) {
            $lock = $this->db->prepare('SELECT GET_LOCK(?, 5)');
            $lock->execute([$lockName]);
            if ((int) $lock->fetchColumn() !== 1) {
                $allowed = false;
                break;
            }
            $locks[] = $lockName;
        }
        if ($allowed) {
            // Each lookup uses its own composite index and stops after the threshold instead of
            // aggregating every attempt in the 15-minute window.
            $identifierAttempts = $this->db->prepare(
                'SELECT 1 FROM auth_password_reset_attempts
                 WHERE normalized_identifier_hash = ? AND attempted_at >= UTC_TIMESTAMP(6) - INTERVAL 15 MINUTE
                 LIMIT 3'
            );
            $identifierAttempts->execute([$identifierHash]);
            $throttled = count($identifierAttempts->fetchAll(PDO::FETCH_COLUMN)) >= 3;
            if (!$throttled && $ip !== null) {
                $ipAttempts = $this->db->prepare(
                    'SELECT 1 FROM auth_password_reset_attempts
                     WHERE ip_address = ? AND attempted_at >= UTC_TIMESTAMP(6) - INTERVAL 15 MINUTE
                     LIMIT 20'
                );
                $ipAttempts->execute([$ip]);
                $throttled = count($ipAttempts->fetchAll(PDO::FETCH_COLUMN)) >= 20;
            }
            if ($throttled) {
                $allowed = false;
            } else {
                $this->db->prepare(
                    'INSERT INTO auth_password_reset_attempts (normalized_identifier_hash, ip_address, attempted_at)
                     VALUES (?, ?, UTC_TIMESTAMP(6))'
                )->execute([$identifierHash, $ip]);
            }
            $this->releaseNamedLocks($locks);
        }
        if (!$allowed) {
            $this->releaseNamedLocks($locks);
            ApiResponse::json(['ok' => true, 'message' => 'If an account exists, a reset link has been sent.']);
        }

        $isEmail = filter_var($identifier, FILTER_VALIDATE_EMAIL) !== false;
        $isMobile = preg_match('/\A[6-9][0-9]{9}\z/', $identifier) === 1;

        $pdo = $this->db;
        if ($isEmail) {
            $userQuery = $pdo->prepare('SELECT id, username, email, status FROM users WHERE email = ? LIMIT 1');
            $userQuery->execute([$identifier]);
        } else {
            $userQuery = $pdo->prepare('SELECT id, username, email, status FROM users WHERE username = ? LIMIT 1');
            $userQuery->execute([$identifier]);
        }
        $user = $userQuery->fetch();
        // A trainee may only know the mobile number given at admission. Resolve it through the linked user,
        // but only when exactly one account uses that number (uq_student_mobile normally guarantees this).
        if (!$user && $isMobile) {
            $byMobile = $pdo->prepare(
                'SELECT DISTINCT u.id, u.username, u.email, u.status
                 FROM students s JOIN users u ON u.id = s.user_id
                 WHERE s.mobile_number = ? ORDER BY u.id LIMIT 2'
            );
            $byMobile->execute([$identifier]);
            $mobileUsers = $byMobile->fetchAll();
            $user = count($mobileUsers) === 1 ? $mobileUsers[0] : false;
        }

        // Always return success to prevent account enumeration
        // But only actually send email if user exists and is ACTIVE
        if ($user && $user['status'] === 'ACTIVE') {
            $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
            try {
                $pdo->beginTransaction();
                $pdo->prepare("UPDATE password_reset_tokens SET invalidated_at = UTC_TIMESTAMP(6) WHERE user_id = ? AND token_purpose = 'PASSWORD_RESET' AND consumed_at IS NULL AND invalidated_at IS NULL")->execute([$user['id']]);
                $insert = $pdo->prepare("INSERT INTO password_reset_tokens (user_id, token_purpose, token_hash, created_at, expires_at) VALUES (?, 'PASSWORD_RESET', UNHEX(?), UTC_TIMESTAMP(6), UTC_TIMESTAMP(6) + INTERVAL 30 MINUTE)");
                $insert->execute([$user['id'], hash('sha256', $token)]);
                // Queue the mail for a CLI worker. Older queued reset mails for this account are
                // cancelled and their plaintext tokens discarded. The worker clears the token
                // from this row as soon as the mail is sent, failed or cancelled.
                $pdo->prepare(
                    "UPDATE email_outbox SET status = 'CANCELLED', token = NULL,
                            last_error = 'Superseded by a newer reset request'
                     WHERE user_id = ? AND kind = 'PASSWORD_RESET' AND status = 'PENDING'"
                )->execute([$user['id']]);
                // The token is encrypted with OutboxTokens; the worker decrypts it to build the link
                // and clears the column as soon as the row is sent, failed or cancelled.
                $pdo->prepare(
                    "INSERT INTO email_outbox (kind, user_id, recipient_email, recipient_name, institute_name, token, expires_at)
                     VALUES ('PASSWORD_RESET', ?, ?, ?, ?, ?, UTC_TIMESTAMP(6) + INTERVAL 30 MINUTE)"
                )->execute([
                    $user['id'], $user['email'], $user['username'],
                    EmailService::instituteNameForUser($pdo, (int) $user['id']), OutboxTokens::encrypt($token),
                ]);
                $this->audit(null, (int) $user['id'], null, 'PASSWORD_RESET_ISSUED', 'SUCCESS');
                $pdo->commit();
            } catch (Throwable $error) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                // Log but don't expose to user
                error_log('Password reset token creation failed: ' . $error->getMessage());
            }
        }

        ApiResponse::json(['ok' => true, 'message' => 'If an account exists, a reset link has been sent.']);
    }

    public function resetPassword(): never
    {
        $this->security->requireOrigin();
        $body=$this->validatedBody();$token=$body['token']??null;$password=$body['password']??null;
        if(!is_string($token)||strlen($token)<40||strlen($token)>128)
            ApiResponse::error('INVALID_RESET_TOKEN','Reset token is invalid or expired.',400);
        if(!PasswordPolicy::isValid($password))
            ApiResponse::error('PASSWORD_POLICY_FAILED','Password must contain at least 12 characters.',422);

        // Per-IP named lock: parallel reset completions from one address run one at a time.
        $locks=$this->acquireIpLock('iti-reset-ip:');
        if($locks===null)
            ApiResponse::error('TOO_MANY_REQUESTS','Too many attempts. Try again shortly.',429);
        try{
        $pdo=$this->db;$pdo->beginTransaction();
        try{
            $q=$pdo->prepare(
                "SELECT t.id AS token_id,t.user_id,u.status
                 FROM password_reset_tokens t JOIN users u ON u.id=t.user_id
                 WHERE t.token_hash=UNHEX(?) AND t.token_purpose='PASSWORD_RESET'
                   AND t.consumed_at IS NULL AND t.invalidated_at IS NULL
                   AND t.expires_at>UTC_TIMESTAMP(6)
                 FOR UPDATE"
            );
            $q->execute([hash('sha256',$token)]);$row=$q->fetch();
            if(!$row||$row['status']!=='ACTIVE'){
                $pdo->rollBack();$this->releaseNamedLocks($locks);ApiResponse::error('INVALID_RESET_TOKEN','Reset token or password is invalid.',400);
            }
            $update=$pdo->prepare('UPDATE users SET password_hash=?,must_change_password=0,password_changed_at=UTC_TIMESTAMP(6),auth_version=auth_version+1 WHERE id=? AND status=\'ACTIVE\'');
            $update->execute([password_hash($password,PASSWORD_ARGON2ID),$row['user_id']]);
            $pdo->prepare("UPDATE password_reset_tokens SET consumed_at=UTC_TIMESTAMP(6) WHERE id=? AND consumed_at IS NULL")->execute([$row['token_id']]);
            $pdo->prepare("UPDATE password_reset_tokens SET invalidated_at=UTC_TIMESTAMP(6) WHERE user_id=? AND id<>? AND consumed_at IS NULL AND invalidated_at IS NULL")->execute([$row['user_id'],$row['token_id']]);
            $pdo->prepare("UPDATE auth_sessions SET revoked_at=UTC_TIMESTAMP(6),revoke_reason='PASSWORD_RESET' WHERE user_id=? AND revoked_at IS NULL")->execute([$row['user_id']]);
            $pdo->prepare("UPDATE email_outbox SET status='CANCELLED', token=NULL, last_error='Password was reset' WHERE user_id=? AND kind='PASSWORD_RESET' AND status='PENDING'")->execute([$row['user_id']]);
            $this->audit(null,(int)$row['user_id'],null,'PASSWORD_RESET','SUCCESS');
            $pdo->commit();
        }catch(Throwable $error){
            if($pdo->inTransaction())$pdo->rollBack();
            throw $error;
        }
        }catch(Throwable $error){
            $this->releaseNamedLocks($locks);
            throw $error;
        }
        $this->releaseNamedLocks($locks);
        $this->security->clearSessionCookie();
        ApiResponse::json(['ok'=>true]);
    }

    /** @return list<string>|null lock names, or null when another request from this IP holds the lock */
    private function acquireIpLock(string $prefix): ?array
    {
        $ip = $this->security->ipBinary();
        $name = $prefix . ($ip === null ? 'none' : substr(hash('sha256', $ip), 0, 40));
        $lock = $this->db->prepare('SELECT GET_LOCK(?, 5)');
        $lock->execute([$name]);
        return (int) $lock->fetchColumn() === 1 ? [$name] : null;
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
}
