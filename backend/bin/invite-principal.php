<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/Core/bootstrap.php';
require_once __DIR__ . '/../src/Core/EmailService.php';

final class InvitePrincipalCommand
{
    public function run(array $arguments): void
    {

        if (PHP_SAPI !== 'cli') {
            fwrite(STDERR, "This command can only run from the trusted server shell.\n");
            exit(1);
        }

        $email = strtolower(trim($arguments[1] ?? ''));
        $username = strtolower(trim($arguments[2] ?? ''));
        $sendEmail = in_array('--send-email', $arguments, true);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 191
            || preg_match('/\A[a-z0-9][a-z0-9_]{2,49}\z/', $username) !== 1) {
            fwrite(STDERR, "Usage: php backend/bin/invite-principal.php <email> <username> [--send-email]\n");
            exit(2);
        }

        $pdo = Database::connection();
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $pdo->beginTransaction();
        try {
            $existing = $pdo->prepare('SELECT id, status FROM users WHERE email = ? FOR UPDATE');
            $existing->execute([$email]);
            $user = $existing->fetch();
            if ($user && $user['status'] !== 'INVITED') {
                throw new RuntimeException('This email is already registered and is not an unactivated invite.');
            }

            $pdo->prepare(
                "INSERT INTO roles (code, name, status) VALUES ('PRINCIPAL', 'Principal', 'ACTIVE')
                 ON DUPLICATE KEY UPDATE code = VALUES(code)"
            )->execute();
            $pdo->prepare(
                "INSERT INTO roles (code, name, status) VALUES ('ADMINISTRATOR', 'Administrator', 'ACTIVE')
                 ON DUPLICATE KEY UPDATE code = VALUES(code)"
            )->execute();

            if ($user) {
                $userId = (int) $user['id'];
                $pdo->prepare(
                    "UPDATE users SET username = ?, first_institute_setup_authorized_at = UTC_TIMESTAMP(6),
                            first_institute_setup_consumed_at = NULL
                         WHERE id = ? AND status = 'INVITED'"
                )->execute([$username, $userId]);
            } else {
                $insert = $pdo->prepare(
                    "INSERT INTO users (email, username, status, first_institute_setup_authorized_at)
                     VALUES (?, ?, 'INVITED', UTC_TIMESTAMP(6))"
                );
                $insert->execute([$email, $username]);
                $userId = (int) $pdo->lastInsertId();
            }

            $pdo->prepare(
                "UPDATE password_reset_tokens SET invalidated_at = UTC_TIMESTAMP(6)
                 WHERE user_id = ? AND token_purpose = 'INVITATION'
                   AND consumed_at IS NULL AND invalidated_at IS NULL"
            )->execute([$userId]);

            $issue = $pdo->prepare(
                "INSERT INTO password_reset_tokens (user_id, token_purpose, token_hash, created_at, expires_at)
                 VALUES (?, 'INVITATION', UNHEX(?), UTC_TIMESTAMP(6), UTC_TIMESTAMP(6) + INTERVAL 24 HOUR)"
            );
            $issue->execute([$userId, hash('sha256', $token)]);
            (new AuditLogger($pdo))->record(null, $userId, null, 'INVITATION_CREATED', 'SUCCESS');
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            fwrite(STDERR, $error->getMessage() . "\n");
            exit(1);
        }

        fwrite(STDOUT, "Invitation created for {$email} (username: {$username}). Deliver this token through the trusted invitation channel; it is shown only once:\n{$token}\n");

        if ($sendEmail) {
            $emailService = EmailService::getInstance();
            if ($emailService->isConfigured()) {
                $sent = $emailService->sendPrincipalInvitation($email, $username, $token, 24);
                fwrite(STDOUT, $sent ? "Invitation email sent to {$email}\n" : "Email service configured but sending failed\n");
            } else {
                fwrite(STDERR, "Email service not configured (SMTP_HOST/SMTP_USERNAME not set); token printed above\n");
            }
        }
    }
}

(new InvitePrincipalCommand())->run($argv);