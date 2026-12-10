<!--
  Template variables (provided by EmailService::renderTemplate via extract($vars)):
  - string $appName        Institute name, or MAIL_FROM_NAME when no institute applies
  - string $toName         Recipient's name
  - string $resetUrl       Full password reset URL with token
  - string $resetToken     Raw reset token
  - int    $expiryMinutes  Token expiry in minutes
  - string|null $supportEmail ERP support mailbox (EMAIL_ADMINISTRATOR), added by renderTemplate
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
<?php if (!empty($supportEmail)): ?>Problem with the ERP itself? Email <?= $supportEmail . "\n" ?>For admission, fee or exam questions, contact your institute office.

<?php endif; ?>
&copy; <?= date('Y') ?> <?= htmlspecialchars($appName ?? '', ENT_QUOTES, 'UTF-8') ?>