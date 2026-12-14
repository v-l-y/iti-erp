<!--
  Template variables (provided by EmailService::renderTemplate via extract($vars)):
  - string $appName            Institute name, or MAIL_FROM_NAME when no institute applies
  - string $toName             Recipient name
  - string $username           Sign-in username
  - string $activationUrl      Single-use activation link (contains the invitation code in the URL fragment)
  - int $expiryHours           Hours until the activation link expires
  - string|null $supportEmail ERP support mailbox (EMAIL_ADMINISTRATOR), added by renderTemplate
  - string $appUrl             Application frontend URL
-->
<?= htmlspecialchars($appName ?? '', ENT_QUOTES, 'UTF-8') ?> - Activate your student account

Hello <?= htmlspecialchars($toName ?? '', ENT_QUOTES, 'UTF-8') ?>,

Your student portal account has been created on <?= htmlspecialchars($appName ?? '', ENT_QUOTES, 'UTF-8') ?>.

Username: <?= htmlspecialchars($username ?? '', ENT_QUOTES, 'UTF-8') ?>

Choose your password and activate the account here:
<?= htmlspecialchars($activationUrl ?? '', ENT_QUOTES, 'UTF-8') ?>

Important: This link is single-use and expires in <?= (int) ($expiryHours ?? 24) ?> hours. Nobody at your institute can see or set your password for you.

If you were not expecting this account, do not use this link and contact your institute office.

---
<?php if (!empty($supportEmail)): ?>Problem with the ERP itself? Email <?= $supportEmail . "\n" ?>For admission, fee or exam questions, contact your institute office.

<?php endif; ?>
&copy; <?= date('Y') ?> <?= htmlspecialchars($appName ?? '', ENT_QUOTES, 'UTF-8') ?>
