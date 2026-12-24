<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($subject, ENT_QUOTES, 'UTF-8') ?></title>
</head>
<?php /*
  Template variables (provided by EmailService::renderTemplate via extract($vars)):
  - string $appName            Institute name, or MAIL_FROM_NAME when no institute applies
  - string $subject          Title of the message, for example Notice
  - string $message          The message, blanks filled in
  - string|null $supportEmail ERP support mailbox (EMAIL_ADMINISTRATOR), added by renderTemplate
*/ ?>
<body style="margin:0;padding:0;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;background-color:#f5f5f5;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:600px;margin:40px auto;background:#ffffff;border-radius:8px;box-shadow:0 2px 4px rgba(0,0,0,0.1);">
        <tr>
            <td style="padding:40px 30px;">
                <h1 style="margin:0 0 24px;font-size:24px;color:#1a1a2e;text-align:center;"><?= htmlspecialchars($appName ?? '', ENT_QUOTES, 'UTF-8') ?></h1>
                <h2 style="margin:0 0 16px;font-size:18px;color:#1a1a2e;"><?= htmlspecialchars($subject, ENT_QUOTES, 'UTF-8') ?></h2>
                <p style="margin:0 0 16px;font-size:16px;color:#333;"><?= nl2br(htmlspecialchars($message, ENT_QUOTES, 'UTF-8')) ?></p>
                <hr style="border:none;border-top:1px solid #eee;margin:24px 0;">
                <?php if (!empty($supportEmail)): ?><p style="margin:0 0 12px;font-size:12px;color:#888;text-align:center;">Problem with the ERP itself? Email <a href="mailto:<?= htmlspecialchars($supportEmail, ENT_QUOTES, 'UTF-8') ?>" style="color:#2563eb;"><?= htmlspecialchars($supportEmail, ENT_QUOTES, 'UTF-8') ?></a>. For admission, fee or exam questions, contact your institute office.</p><?php endif; ?>
                <p style="margin:0;font-size:12px;color:#aaa;text-align:center;">&copy; <?= date('Y') ?> <?= htmlspecialchars($appName ?? '', ENT_QUOTES, 'UTF-8') ?></p>
            </td>
        </tr>
    </table>
</body>
</html>
