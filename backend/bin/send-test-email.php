<?php
declare(strict_types=1);

// Sends one test email with the SMTP settings in .env, to check them after a deploy or a password change.
//   php bin/send-test-email.php <recipient-email>
// Prints whether it was sent; never prints the SMTP password.
require_once __DIR__ . '/../src/Core/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    exit(1);
}
$to = $argv[1] ?? '';
if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, "Usage: php bin/send-test-email.php <recipient-email>\n");
    exit(2);
}
$mail = EmailService::getInstance();
if (!$mail->isConfigured()) {
    fwrite(STDERR, "SMTP is not configured (SMTP_HOST / SMTP_USERNAME missing in .env).\n");
    exit(1);
}
$time = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('d.m.Y H:i') . ' IST';
$sent = $mail->send(
    [['email' => $to, 'name' => '']],
    'ITI ERP test email',
    '<p>This is a test email from ITI ERP, sent ' . htmlspecialchars($time, ENT_QUOTES, 'UTF-8') . '. The SMTP settings work.</p>',
    "This is a test email from ITI ERP, sent {$time}. The SMTP settings work.\n"
);
echo $sent ? "Test email sent to {$to} ({$time}).\n" : "Sending failed; see the error above or the PHP error log.\n";
exit($sent ? 0 : 1);
