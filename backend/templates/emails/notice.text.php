<?php // Variables: $appName, $subject, $message, $supportEmail. Plain text, so nothing is HTML-escaped. ?>
<?= $appName . ' - ' . $subject . "\n" ?>

<?= $message . "\n" ?>

---
<?php if (!empty($supportEmail)): ?>Problem with the ERP itself? Email <?= $supportEmail . "\n" ?>For admission, fee or exam questions, contact your institute office.
<?php endif; ?>
