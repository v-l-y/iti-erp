<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/Core/bootstrap.php';
require_once __DIR__ . '/../src/Core/EmailService.php';

final class IssuePasswordResetCommand
{
    public function run(array $arguments): void
    {
        if (PHP_SAPI !== 'cli') {
            fwrite(STDERR, "This command can only run from the trusted server shell.\n");
            exit(1);
        }

        $identifier = trim($arguments[1] ?? '');
        $sendEmail = in_array('--send-email', $arguments, true);
        if ($identifier === '' || strlen($identifier) > 191) {
            fwrite(STDERR, "Usage: php backend/bin/issue-password-reset.php <email-or-username> [--send-email]\n");
            exit(2);
        }
        $pdo = Database::connection();
        $isEmail = filter_var($identifier, FILTER_VALIDATE_EMAIL) !== false;
        $lookup = $isEmail ? strtolower($identifier) : $identifier;
        $column = $isEmail ? 'email' : 'username';
        $q = $pdo->prepare("SELECT id, username, email, status FROM users WHERE {$column} = ? LIMIT 1");
        $q->execute([$lookup]);
        $user = $q->fetch();
        if (!$user || $user['status'] !== 'ACTIVE') {
            fwrite(STDERR, "Active account not found.\n");
            exit(1);
        }
        fwrite(STDOUT, "Verified active account: {$user['username']} ({$user['email']})\n");
        fwrite(STDOUT, "Issue a token only after confirming this reset request with the account owner.\n");
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $pdo->beginTransaction();
        try{
            $pdo->prepare("UPDATE password_reset_tokens SET invalidated_at = UTC_TIMESTAMP(6) WHERE user_id = ? AND token_purpose = 'PASSWORD_RESET' AND consumed_at IS NULL AND invalidated_at IS NULL")->execute([$user['id']]);
            $insert = $pdo->prepare("INSERT INTO password_reset_tokens (user_id, token_purpose, token_hash, created_at, expires_at) VALUES (?, 'PASSWORD_RESET', UNHEX(?), UTC_TIMESTAMP(6), UTC_TIMESTAMP(6) + INTERVAL 30 MINUTE)");
            $insert->execute([$user['id'], hash('sha256', $token)]);
            (new AuditLogger($pdo))->record(null, (int) $user['id'], null, 'PASSWORD_RESET_ISSUED', 'SUCCESS');
            $pdo->commit();
        }catch(Throwable $error){
            if($pdo->inTransaction())$pdo->rollBack();
            fwrite(STDERR,$error->getMessage()."\n");exit(1);
        }
        fwrite(STDOUT, "One-time password reset token (expires in 30 minutes; share through a trusted channel only):\n{$token}\n");

        if ($sendEmail) {
            $emailService = EmailService::getInstance();
            if ($emailService->isConfigured()) {
                $sent = $emailService->sendPasswordReset($user['email'], $user['username'], $token, 30, EmailService::instituteNameForUser($pdo, (int) $user['id']));
                fwrite(STDOUT, $sent ? "Reset email sent to {$user['email']}\n" : "Email service configured but sending failed\n");
            } else {
                fwrite(STDERR, "Email service not configured (SMTP_HOST/SMTP_USERNAME not set); token printed above\n");
            }
        }
    }
}

(new IssuePasswordResetCommand())->run($argv);
