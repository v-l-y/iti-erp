<!--
  Template variables (provided by EmailService::renderTemplate via extract($vars)):
  - string $appName        Institute name, or MAIL_FROM_NAME when no institute applies
  - string $toName         Recipient's name
  - string $resetUrl       Full password reset URL with token
  - string $resetToken     Raw reset token
  - int    $expiryMinutes  Token expiry in minutes
  - string $appUrl         Application frontend URL
-->
<?= htmlspecialchars($appName ?? '', ENT_QUOTES, 'UTF-8') ?> - Password Reset

Hello <?= htmlspecialchars($toName ?? '', ENT_QUOTES, 'UTF-8') ?>,

You requested a password reset for your account.

Click the link below to set a new password:
<?= htmlspecialchars($resetUrl ?? '', ENT_QUOTES, 'UTF-8') ?>

This link expires in <?= (int)($expiryMinutes ?? 0) ?> minutes.

If you didn't request this, you can safely ignore this email.
For security, this token can only be used once.

---
&copy; <?= date('Y') ?> <?= htmlspecialchars($appName ?? '', ENT_QUOTES, 'UTF-8') ?>