<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Principal Invitation</title>
</head>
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
<body style="margin:0;padding:0;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;background-color:#f5f5f5;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:600px;margin:40px auto;background:#ffffff;border-radius:8px;box-shadow:0 2px 4px rgba(0,0,0,0.1);">
        <tr>
            <td style="padding:40px 30px;">
                <h1 style="margin:0 0 24px;font-size:24px;color:#1a1a2e;text-align:center;"><?= htmlspecialchars($appName ?? '', ENT_QUOTES, 'UTF-8') ?></h1>
                <p style="margin:0 0 16px;font-size:16px;color:#333;">Hello <?= htmlspecialchars($toName ?? '', ENT_QUOTES, 'UTF-8') ?>,</p>
                <p style="margin:0 0 16px;font-size:16px;color:#333;">You have been invited to become the <strong>Principal</strong> of an institute on <?= htmlspecialchars($appName ?? '', ENT_QUOTES, 'UTF-8') ?>.</p>
                <p style="margin:0 0 24px;font-size:16px;color:#333;">Click the button below to accept the invitation and set up your account:</p>
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0">
                    <tr>
                        <td style="text-align:center;padding:8px 0;">
                            <a href="<?= htmlspecialchars($acceptUrl ?? '', ENT_QUOTES, 'UTF-8') ?>" style="display:inline-block;padding:14px 28px;background:#059669;color:#ffffff;text-decoration:none;border-radius:6px;font-size:16px;font-weight:600;">Accept Invitation</a>
                        </td>
                    </tr>
                </table>
                <p style="margin:24px 0 0;font-size:14px;color:#666;">Or copy and paste this link into your browser:</p>
                <p style="margin:8px 0 0;font-size:13px;color:#059669;word-break:break-all;"><a href="<?= htmlspecialchars($acceptUrl ?? '', ENT_QUOTES, 'UTF-8') ?>" style="color:#059669;text-decoration:none;"><?= htmlspecialchars($acceptUrl ?? '', ENT_QUOTES, 'UTF-8') ?></a></p>
                <hr style="border:none;border-top:1px solid #eee;margin:24px 0;">
                <p style="margin:0 0 8px;font-size:13px;color:#888;">This invitation expires in <strong><?= (int)($expiryHours ?? 0) ?></strong> hours.</p>
                <p style="margin:0 0 8px;font-size:13px;color:#888;">You will be asked to set a secure password (minimum 12 characters) when you accept.</p>
                <p style="margin:0;font-size:13px;color:#888;">If you were not expecting this invitation, please contact the sender or ignore this email.</p>
                <hr style="border:none;border-top:1px solid #eee;margin:24px 0;">
                <?php if (!empty($supportEmail)): ?><p style="margin:0 0 12px;font-size:12px;color:#888;text-align:center;">Problem with the ERP itself? Email <a href="mailto:<?= htmlspecialchars($supportEmail, ENT_QUOTES, 'UTF-8') ?>" style="color:#2563eb;"><?= htmlspecialchars($supportEmail, ENT_QUOTES, 'UTF-8') ?></a>. For admission, fee or exam questions, contact your institute office.</p><?php endif; ?>
                <p style="margin:0;font-size:12px;color:#aaa;text-align:center;">&copy; <?= date('Y') ?> <?= htmlspecialchars($appName ?? '', ENT_QUOTES, 'UTF-8') ?></p>
            </td>
        </tr>
    </table>
</body>
</html>