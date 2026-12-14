<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Activate Student Portal Account</title>
</head>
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
<body style="margin:0;padding:0;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;background-color:#f5f5f5;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:600px;margin:40px auto;background:#ffffff;border-radius:8px;box-shadow:0 2px 4px rgba(0,0,0,0.1);">
        <tr>
            <td style="padding:40px 30px;">
                <h1 style="margin:0 0 24px;font-size:24px;color:#1a1a2e;text-align:center;"><?= htmlspecialchars($appName ?? '', ENT_QUOTES, 'UTF-8') ?></h1>
                <p style="margin:0 0 16px;font-size:16px;color:#333;">Hello <?= htmlspecialchars($toName ?? '', ENT_QUOTES, 'UTF-8') ?>,</p>
                <p style="margin:0 0 16px;font-size:16px;color:#333;">Your student portal account has been created on <?= htmlspecialchars($appName ?? '', ENT_QUOTES, 'UTF-8') ?>. Use the activation button below to choose your own password and sign in.</p>
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0">
                    <tr>
                        <td style="background:#f8f9fa;border:1px solid #e2e8f0;border-radius:6px;padding:16px;text-align:center;">
                            <p style="margin:0 0 6px;font-size:13px;color:#666;">Username</p>
                            <p style="margin:0;font-family:monospace;font-size:18px;color:#1a1a2e;font-weight:600;"><?= htmlspecialchars($username ?? '', ENT_QUOTES, 'UTF-8') ?></p>
                        </td>
                    </tr>
                </table>
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0">
                    <tr>
                        <td style="text-align:center;padding:24px 0 0;">
                            <a href="<?= htmlspecialchars($activationUrl ?? '', ENT_QUOTES, 'UTF-8') ?>" style="display:inline-block;padding:14px 28px;background:#2563eb;color:#ffffff;text-decoration:none;border-radius:6px;font-size:16px;font-weight:600;">Activate account</a>
                        </td>
                    </tr>
                </table>
                <p style="margin:24px 0 0;font-size:14px;color:#666;word-break:break-all;">Or open: <a href="<?= htmlspecialchars($activationUrl ?? '', ENT_QUOTES, 'UTF-8') ?>" style="color:#2563eb;"><?= htmlspecialchars($activationUrl ?? '', ENT_QUOTES, 'UTF-8') ?></a></p>
                <hr style="border:none;border-top:1px solid #eee;margin:24px 0;">
                <p style="margin:0 0 8px;font-size:13px;color:#888;"><strong>Important:</strong> This link is single-use and expires in <?= (int) ($expiryHours ?? 24) ?> hours. Nobody at your institute can see or set your password for you.</p>
                <p style="margin:0 0 8px;font-size:13px;color:#888;">If you were not expecting this account, do not use this link and contact your institute office.</p>
                <hr style="border:none;border-top:1px solid #eee;margin:24px 0;">
                <?php if (!empty($supportEmail)): ?><p style="margin:0 0 12px;font-size:12px;color:#888;text-align:center;">Problem with the ERP itself? Email <a href="mailto:<?= htmlspecialchars($supportEmail, ENT_QUOTES, 'UTF-8') ?>" style="color:#2563eb;"><?= htmlspecialchars($supportEmail, ENT_QUOTES, 'UTF-8') ?></a>. For admission, fee or exam questions, contact your institute office.</p><?php endif; ?>
                <p style="margin:0;font-size:12px;color:#aaa;text-align:center;">&copy; <?= date('Y') ?> <?= htmlspecialchars($appName ?? '', ENT_QUOTES, 'UTF-8') ?></p>
            </td>
        </tr>
    </table>
</body>
</html>
