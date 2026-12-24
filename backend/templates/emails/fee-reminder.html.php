<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Fee reminder</title>
</head>
<?php /*
  Template variables (provided by EmailService::renderTemplate via extract($vars)):
  - string $appName            Institute name, or MAIL_FROM_NAME when no institute applies
  - string $toName             Trainee name
  - string $applicationNumber  Application number of the admission the fee belongs to
  - string $balance            Outstanding amount in rupees, for example 12500.00
  - string|null $dueDate       Due date as DD/MM/YYYY, or null when none is set
  - string|null $supportEmail ERP support mailbox (EMAIL_ADMINISTRATOR), added by renderTemplate
  - string $appUrl             Application frontend URL
*/ ?>
<body style="margin:0;padding:0;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;background-color:#f5f5f5;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:600px;margin:40px auto;background:#ffffff;border-radius:8px;box-shadow:0 2px 4px rgba(0,0,0,0.1);">
        <tr>
            <td style="padding:40px 30px;">
                <h1 style="margin:0 0 24px;font-size:24px;color:#1a1a2e;text-align:center;"><?= htmlspecialchars($appName ?? '', ENT_QUOTES, 'UTF-8') ?></h1>
                <p style="margin:0 0 16px;font-size:16px;color:#333;">Hello <?= htmlspecialchars($toName ?? '', ENT_QUOTES, 'UTF-8') ?>,</p>
                <p style="margin:0 0 16px;font-size:16px;color:#333;">This is a reminder that your institute fee is still to be paid. Please pay it at the institute office.</p>
                <p style="margin:0 0 16px;font-size:16px;color:#333;">आपकी फीस अभी बाकी है। कृपया इसे संस्थान के कार्यालय में जमा करें।</p>
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0">
                    <tr>
                        <td style="background:#f8f9fa;border:1px solid #e2e8f0;border-radius:6px;padding:16px;text-align:center;">
                            <p style="margin:0 0 6px;font-size:13px;color:#666;">Fee to be paid / बाकी फीस</p>
                            <p style="margin:0;font-size:22px;color:#1a1a2e;font-weight:600;">Rs. <?= htmlspecialchars($balance ?? '', ENT_QUOTES, 'UTF-8') ?></p>
                            <?php if (!empty($dueDate)): ?><p style="margin:10px 0 0;font-size:14px;color:#333;">Due date / अंतिम तारीख: <?= htmlspecialchars($dueDate, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
                            <p style="margin:10px 0 0;font-size:13px;color:#666;">Application number: <?= htmlspecialchars($applicationNumber ?? '', ENT_QUOTES, 'UTF-8') ?></p>
                        </td>
                    </tr>
                </table>
                <p style="margin:24px 0 0;font-size:14px;color:#666;">If you have already paid, show your receipt at the institute office. / यदि आप फीस जमा कर चुके हैं, तो कार्यालय में रसीद दिखाएँ।</p>
                <hr style="border:none;border-top:1px solid #eee;margin:24px 0;">
                <?php if (!empty($supportEmail)): ?><p style="margin:0 0 12px;font-size:12px;color:#888;text-align:center;">Problem with the ERP itself? Email <a href="mailto:<?= htmlspecialchars($supportEmail, ENT_QUOTES, 'UTF-8') ?>" style="color:#2563eb;"><?= htmlspecialchars($supportEmail, ENT_QUOTES, 'UTF-8') ?></a>. For admission, fee or exam questions, contact your institute office.</p><?php endif; ?>
                <p style="margin:0;font-size:12px;color:#aaa;text-align:center;">&copy; <?= date('Y') ?> <?= htmlspecialchars($appName ?? '', ENT_QUOTES, 'UTF-8') ?></p>
            </td>
        </tr>
    </table>
</body>
</html>
