<!--
  Template variables (provided by EmailService::renderTemplate via extract($vars)):
  - string $appName        Institute name, or MAIL_FROM_NAME when no institute applies
  - string $toName         Recipient's name
  - string $acceptUrl      Full invitation acceptance URL with token
  - string $invitationToken Raw invitation token
  - int    $expiryHours    Token expiry in hours
  - string|null $supportEmail ERP support mailbox (EMAIL_ADMINISTRATOR), added by renderTemplate
  - string $appUrl         Application frontend URL
-->
<?= htmlspecialchars($appName ?? '', ENT_QUOTES, 'UTF-8') ?> - Principal Invitation

Hello <?= htmlspecialchars($toName ?? '', ENT_QUOTES, 'UTF-8') ?>,

You have been invited to become the Principal of an institute on <?= htmlspecialchars($appName ?? '', ENT_QUOTES, 'UTF-8') ?>.

Click the link below to accept the invitation and set up your account:
<?= htmlspecialchars($acceptUrl ?? '', ENT_QUOTES, 'UTF-8') ?>

This invitation expires in <?= (int)($expiryHours ?? 0) ?> hours.
You will be asked to set a secure password (minimum 12 characters) when you accept.

If you were not expecting this invitation, please contact the sender or ignore this email.

---
<?php if (!empty($supportEmail)): ?>Problem with the ERP itself? Email <?= $supportEmail . "\n" ?>For admission, fee or exam questions, contact your institute office.

<?php endif; ?>
&copy; <?= date('Y') ?> <?= htmlspecialchars($appName ?? '', ENT_QUOTES, 'UTF-8') ?>