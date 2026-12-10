<!--
  Template variables (provided by EmailService::renderTemplate via extract($vars)):
  - string $appName            Institute name, or MAIL_FROM_NAME when no institute applies
  - string $toName             Recipient's name
  - string $username           Sign-in username
  - string $temporaryPassword  Generated temporary password
  - string $loginUrl           Frontend login URL
  - string|null $supportEmail ERP support mailbox (EMAIL_ADMINISTRATOR), added by renderTemplate
  - string $appUrl             Application frontend URL
-->
<?= htmlspecialchars($appName ?? '', ENT_QUOTES, 'UTF-8') ?> - Administrator Account

Hello <?= htmlspecialchars($toName ?? '', ENT_QUOTES, 'UTF-8') ?>,

An Administrator account has been created for you on <?= htmlspecialchars($appName ?? '', ENT_QUOTES, 'UTF-8') ?> by your institute Principal.

Temporary Password: <?= htmlspecialchars($temporaryPassword ?? '', ENT_QUOTES, 'UTF-8') ?>

Username: <?= htmlspecialchars($username ?? '', ENT_QUOTES, 'UTF-8') ?>

Sign in at: <?= htmlspecialchars($loginUrl ?? '', ENT_QUOTES, 'UTF-8') ?>

Important: You must change this temporary password on first sign-in before accessing any other ERP features.
Keep this password secure and do not share it.

If you were not expecting this account, please contact your institute Principal.

---
<?php if (!empty($supportEmail)): ?>Problem with the ERP itself? Email <?= $supportEmail . "\n" ?>For admission, fee or exam questions, contact your institute office.

<?php endif; ?>
&copy; <?= date('Y') ?> <?= htmlspecialchars($appName ?? '', ENT_QUOTES, 'UTF-8') ?>