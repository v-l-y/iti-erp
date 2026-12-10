<!--
  Template variables (provided by EmailService::renderTemplate via extract($vars)):
  - string $appName            Institute name, or MAIL_FROM_NAME when no institute applies
  - string $toName             Recipient name
  - string $username           Sign-in username
  - string $temporaryPassword  Generated temporary password
  - string $loginUrl           Frontend login URL
  - string|null $supportEmail ERP support mailbox (EMAIL_ADMINISTRATOR), added by renderTemplate
  - string $appUrl             Application frontend URL
-->
<?= htmlspecialchars($appName ?? '', ENT_QUOTES, 'UTF-8') ?> - Student Portal Account

Hello <?= htmlspecialchars($toName ?? '', ENT_QUOTES, 'UTF-8') ?>,

Your student portal account has been created on <?= htmlspecialchars($appName ?? '', ENT_QUOTES, 'UTF-8') ?>.

Username: <?= htmlspecialchars($username ?? '', ENT_QUOTES, 'UTF-8') . "\n" ?>
Temporary Password: <?= htmlspecialchars($temporaryPassword ?? '', ENT_QUOTES, 'UTF-8') ?>

Sign in at: <?= htmlspecialchars($loginUrl ?? '', ENT_QUOTES, 'UTF-8') ?>

Important: Change the temporary password at first login before using the rest of the portal.
Keep this password secure and do not share it.

If you were not expecting this account, please contact your institute office.

---
<?php if (!empty($supportEmail)): ?>Problem with the ERP itself? Email <?= $supportEmail . "\n" ?>For admission, fee or exam questions, contact your institute office.

<?php endif; ?>
&copy; <?= date('Y') ?> <?= htmlspecialchars($appName ?? '', ENT_QUOTES, 'UTF-8') ?>
