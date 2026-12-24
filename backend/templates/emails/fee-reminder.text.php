<?php // Variables: $appName, $toName, $applicationNumber, $balance, $dueDate (DD/MM/YYYY or null), $supportEmail. Plain text, so nothing is HTML-escaped. ?>
<?= $appName . " - Fee reminder\n" ?>

Hello <?= $toName . ",\n" ?>

This is a reminder that your institute fee is still to be paid. Please pay it at the institute office.
आपकी फीस अभी बाकी है। कृपया इसे संस्थान के कार्यालय में जमा करें।

Fee to be paid / बाकी फीस: Rs. <?= $balance . "\n" ?>
<?php if (!empty($dueDate)): ?>Due date / अंतिम तारीख: <?= $dueDate . "\n" ?><?php endif; ?>
Application number: <?= $applicationNumber . "\n" ?>

If you have already paid, show your receipt at the institute office.
यदि आप फीस जमा कर चुके हैं, तो कार्यालय में रसीद दिखाएँ।

---
<?php if (!empty($supportEmail)): ?>Problem with the ERP itself? Email <?= $supportEmail . "\n" ?>For admission, fee or exam questions, contact your institute office.
<?php endif; ?>
