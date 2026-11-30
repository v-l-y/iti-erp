<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/Core/bootstrap.php';

/**
 * Replace an institute Principal through the same invitation/password setup flow
 * used by invite-principal.php. Run only from a trusted server terminal.
 *
 * Flow:
 *  1. Verify the institute using its ITI MIS code.
 *  2. Verify the current active Principal using their email or username.
 *  3. Ask for the replacement Principal email and username.
 *  4. Create an invitation and display its token once.
 *  5. The replacement accepts the invitation and sets their password as usual.
 *  6. On successful invitation activation, the old Principal membership is revoked
 *     and the new Principal membership is granted atomically.
 */
final class ChangePrincipalCommand
{
    public function run(): void
    {
        if (PHP_SAPI !== 'cli') {
            fwrite(STDERR, "This command can only run from the trusted server shell.\n");
            exit(1);
        }

        if (!function_exists('readline')) {
            fwrite(STDERR, "Interactive input is unavailable. Run this script in a terminal with PHP CLI.\n");
            exit(1);
        }

        echo "Principal change — invitation will be issued only after institute and current Principal are verified.\n";
        $misCode = strtoupper(trim((string) readline('ITI MIS Code: ')));
        $currentIdentifier = strtolower(trim((string) readline('Existing Principal email or username: ')));

        if ($misCode === '' || strlen($misCode) > 30) {
            $this->fail('A valid ITI MIS Code is required.');
        }
        $validCurrentIdentifier = (strlen($currentIdentifier) <= 191 && filter_var($currentIdentifier, FILTER_VALIDATE_EMAIL))
            || preg_match('/\A[a-z0-9][a-z0-9_]{2,49}\z/', $currentIdentifier) === 1;
        if (!$validCurrentIdentifier) {
            $this->fail('Enter the existing Principal email or username in a valid format.');
        }
        $pdo = Database::connection();
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $pdo->beginTransaction();
        try {
            $instituteQuery = $pdo->prepare(
                "SELECT id, official_name, mis_code FROM institutes WHERE mis_code = ? AND status = 'ACTIVE' FOR UPDATE"
            );
            $instituteQuery->execute([$misCode]);
            $institute = $instituteQuery->fetch();
            if (!$institute) {
                throw new RuntimeException('No active institute was found for this ITI MIS Code.');
            }

            $roleQuery = $pdo->prepare("SELECT id FROM roles WHERE code = 'PRINCIPAL' AND status = 'ACTIVE'");
            $roleQuery->execute();
            $principalRoleId = $roleQuery->fetchColumn();
            if (!$principalRoleId) {
                throw new RuntimeException('The active PRINCIPAL role is not provisioned.');
            }

            $currentQuery = $pdo->prepare(
                "SELECT u.id, u.username, u.email, m.id AS membership_id
                 FROM user_institute_roles m
                 JOIN users u ON u.id = m.user_id
                 WHERE m.institute_id = ? AND m.role_id = ? AND m.status = 'ACTIVE'
                   AND u.status = 'ACTIVE' AND u.email_verified_at IS NOT NULL
                   AND (u.email = ? OR u.username = ?)
                 FOR UPDATE"
            );
            $currentQuery->execute([$institute['id'], $principalRoleId, $currentIdentifier, $currentIdentifier]);
            $currentPrincipal = $currentQuery->fetch();
            if (!$currentPrincipal) {
                throw new RuntimeException('The email/username did not match an active Principal of this institute.');
            }

            $activePrincipalsQuery = $pdo->prepare(
                "SELECT COUNT(*) FROM user_institute_roles
                 WHERE institute_id = ? AND role_id = ? AND status = 'ACTIVE'"
            );
            $activePrincipalsQuery->execute([$institute['id'], $principalRoleId]);
            if ((int) $activePrincipalsQuery->fetchColumn() !== 1) {
                throw new RuntimeException('This institute does not have exactly one active Principal; resolve its Principal memberships first.');
            }

            echo "Verified institute: {$institute['official_name']} ({$institute['mis_code']})\n";
            echo "Verified existing Principal: {$currentPrincipal['username']} ({$currentPrincipal['email']})\n";
            $newEmail = strtolower(trim((string) readline('New Principal email: ')));
            $newUsername = strtolower(trim((string) readline('New Principal username: ')));
            if (!filter_var($newEmail, FILTER_VALIDATE_EMAIL) || strlen($newEmail) > 191) {
                throw new RuntimeException('Enter a valid new Principal email (up to 191 characters).');
            }
            if (preg_match('/\A[a-z0-9][a-z0-9_]{2,49}\z/', $newUsername) !== 1) {
                throw new RuntimeException('Username must be 3–50 characters and contain lowercase letters, numbers, or underscores.');
            }
            if ($newEmail === $currentIdentifier || $newUsername === $currentIdentifier
                || $newEmail === strtolower($currentPrincipal['email'])
                || $newUsername === strtolower($currentPrincipal['username'])) {
                throw new RuntimeException('The replacement Principal must have a different email and username from the current Principal.');
            }

            $emailQuery = $pdo->prepare('SELECT id, status FROM users WHERE email = ? FOR UPDATE');
            $emailQuery->execute([$newEmail]);
            $emailOwner = $emailQuery->fetch();
            if ($emailOwner && ($emailOwner['status'] !== 'INVITED' || (int) $emailOwner['id'] === (int) $currentPrincipal['id'])) {
                throw new RuntimeException('New email is already registered and cannot be used for this invitation.');
            }

            $usernameQuery = $pdo->prepare('SELECT id, status FROM users WHERE username = ? FOR UPDATE');
            $usernameQuery->execute([$newUsername]);
            $usernameOwner = $usernameQuery->fetch();
            if ($usernameOwner && (!$emailOwner || (int) $usernameOwner['id'] !== (int) $emailOwner['id'] || $usernameOwner['status'] !== 'INVITED')) {
                throw new RuntimeException('New username is already registered and cannot be used for this invitation.');
            }

            if ($emailOwner) {
                $newUserId = (int) $emailOwner['id'];
                $pdo->prepare(
                    'UPDATE users SET username = ?, first_institute_setup_authorized_at = NULL,
                            first_institute_setup_consumed_at = NULL WHERE id = ? AND status = \'INVITED\''
                )->execute([$newUsername, $newUserId]);
            } else {
                $insertUser = $pdo->prepare(
                    "INSERT INTO users (username, email, status) VALUES (?, ?, 'INVITED')"
                );
                $insertUser->execute([$newUsername, $newEmail]);
                $newUserId = (int) $pdo->lastInsertId();
            }

            $pdo->prepare(
                "UPDATE password_reset_tokens SET invalidated_at = UTC_TIMESTAMP(6)
                 WHERE user_id = ? AND token_purpose = 'INVITATION'
                   AND consumed_at IS NULL AND invalidated_at IS NULL"
            )->execute([$newUserId]);
            $issue = $pdo->prepare(
                "INSERT INTO password_reset_tokens (user_id, token_purpose, token_hash, created_at, expires_at)
                 VALUES (?, 'INVITATION', UNHEX(?), UTC_TIMESTAMP(6), UTC_TIMESTAMP(6) + INTERVAL 24 HOUR)"
            );
            $issue->execute([$newUserId, hash('sha256', $token)]);
            $tokenId = (int) $pdo->lastInsertId();
            $pending = $pdo->prepare(
                "INSERT INTO pending_principal_changes (token_id, institute_id, current_membership_id, new_user_id)
                 VALUES (?, ?, ?, ?)"
            );
            $pending->execute([$tokenId, $institute['id'], $currentPrincipal['membership_id'], $newUserId]);

            $copyPermissions = $pdo->prepare(
                "INSERT INTO pending_principal_permissions (token_id, permission_code, granted_by)
                 SELECT ?, permission_code, granted_by
                 FROM user_institute_permissions
                 WHERE membership_id = ? AND revoked_at IS NULL"
            );
            $copyPermissions->execute([$tokenId, $currentPrincipal['membership_id']]);
            $ensurePrincipalAccess = $pdo->prepare(
                'INSERT IGNORE INTO pending_principal_permissions (token_id, permission_code, granted_by)
                 VALUES (?, ?, ?)'
            );
            foreach (['institute.view', 'users.manage'] as $requiredPermission) {
                $ensurePrincipalAccess->execute([$tokenId, $requiredPermission, $currentPrincipal['id']]);
            }

            (new AuditLogger($pdo))->record(null, (int) $currentPrincipal['id'], (int) $institute['id'], 'PRINCIPAL_CHANGE_INVITATION_CREATED', 'SUCCESS');
            (new AuditLogger($pdo))->record(null, $newUserId, (int) $institute['id'], 'INVITATION_CREATED', 'SUCCESS');
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $this->fail($error->getMessage());
        }

        echo "\nInvitation created for {$newEmail} (username: {$newUsername}) at {$institute['official_name']}.\n";
        echo "The current Principal remains active until the new Principal accepts this invitation and sets a password.\n";
        echo "Deliver this token through a trusted channel; it is shown only once and expires in 24 hours:\n{$token}\n";
    }

    private function fail(string $message): never
    {
        fwrite(STDERR, $message . PHP_EOL);
        exit(1);
    }
}

(new ChangePrincipalCommand())->run();
