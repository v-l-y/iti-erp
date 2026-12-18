# Email Configuration Guide

## Overview
This guide explains how to configure email for the ITI ERP system using Hostinger's mail servers for the domain `iti-erp.in`.

## Email Accounts
Currently **2 mailboxes** are set up in Hostinger (limit: 2):
- **Administrator**: `administrator@iti-erp.in` (Active, 0% used)
- **System/No-Reply**: `noreply@iti-erp.in` (Active, 21 KB used)

> **Note**: `principal@iti-erp.in` is not created yet due to mailbox limit. Replies for principal emails are routed to `administrator@iti-erp.in` instead.

Both accounts use Hostinger's mail servers.

## SMTP Configuration (Outgoing Emails)
The ERP uses a **single SMTP account** for sending all outgoing emails (password resets, invitations, etc.). Replies are directed to the appropriate account via Reply-To headers.

### .env Configuration
Add these settings to `backend/.env`:

```ini
# Email/SMTP (Hostinger configuration for iti-erp.in)
SMTP_HOST=smtp.hostinger.com
SMTP_PORT=465
SMTP_USERNAME=noreply@iti-erp.in
SMTP_PASSWORD=your-smtp-password-here
SMTP_ENCRYPTION=ssl
MAIL_FROM_ADDRESS=noreply@iti-erp.in
MAIL_FROM_NAME=ITI ERP

# Email addresses for different purposes (used as Reply-To)
EMAIL_PRINCIPAL=principal@iti-erp.in
EMAIL_ADMINISTRATOR=administrator@iti-erp.in
```

### Institute name in emails

`MAIL_FROM_NAME` is the From display name of every email and stays the same for all institutes. Emails sent for
an institute name it in the subject and text, from the institute's official name in the ERP: the Administrator
account and student login emails, and a password reset for a user who belongs to exactly one institute (for example
"SRI SANT LOCHAN PVT ITI: your ITI ERP student login"). The Principal invitation, sent before the institute exists,
and a reset for a user with no single institute use `MAIL_FROM_NAME` instead.

### ERP support mailbox

`EMAIL_ADMINISTRATOR` (administrator@iti-erp.in) is the ERP's own support address, for problems with the app
itself (a bug, an error, a page that does not work). Every email names it in its footer and uses it as Reply-To
("ITI ERP support"). The login page shows it, and every signed-in user, student included, has a "Report a problem"
button in the header that opens an email to it with their username, role, institute, page and time (IST) filled in;
no trainee details are added. Admission, fee and exam questions go to the institute office, not to this mailbox.

### How It Works
| Email Type | From Address | Reply-To Address |
|------------|--------------|------------------|
| Password Reset | noreply@iti-erp.in | administrator@iti-erp.in |
| Principal Invitation | noreply@iti-erp.in | principal@iti-erp.in |
| Administrator Invitation | noreply@iti-erp.in | administrator@iti-erp.in |

This approach:
- Uses a single SMTP connection (simpler, more reliable)
- Ensures replies go to the correct role-based email
- Works with Hostinger's SMTP restrictions (no arbitrary From addresses)

## IMAP/POP3 Configuration (Incoming Emails)
For reading emails in email clients (Gmail, Outlook, Thunderbird, etc.):

### Administrator Account (administrator@iti-erp.in)
| Protocol | Hostname | Port | Encryption |
|----------|----------|------|------------|
| IMAP (Recommended) | imap.hostinger.com | 993 | SSL/TLS |
| POP3 (Not Recommended) | pop.hostinger.com | 995 | SSL/TLS |

### System/No-Reply Account (noreply@iti-erp.in)
| Protocol | Hostname | Port | Encryption |
|----------|----------|------|------------|
| IMAP (Recommended) | imap.hostinger.com | 993 | SSL/TLS |
| POP3 (Not Recommended) | pop.hostinger.com | 995 | SSL/TLS |

> **Principal emails**: Since `principal@iti-erp.in` doesn't exist yet, principal invitation replies go to `administrator@iti-erp.in`. When you add a 3rd mailbox (upgrade Hostinger plan), create `principal@iti-erp.in` and update `EMAIL_PRINCIPAL` in `.env`.

### SMTP (Outgoing) for Email Clients
| Protocol | Hostname | Port | Encryption |
|----------|----------|------|------------|
| SMTP | smtp.hostinger.com | 465 | SSL/TLS |

## Automatic Email Client Setup (Autodiscover/Autoconfig)

To enable automatic configuration in email clients (Outlook, Thunderbird, mobile mail apps), add these **CNAME records** to your DNS (Hostinger hPanel → Domains → DNS Zone Editor):

| Type | Host | Points To | TTL |
|------|------|-----------|-----|
| CNAME | autodiscover | autodiscover.mail.hostinger.com | 300 |
| CNAME | autoconfig | autoconfig.mail.hostinger.com | 300 |

### How to Add in Hostinger hPanel:
1. Log in to Hostinger hPanel
2. Go to **Domains** → **DNS Zone Editor** for `iti-erp.in`
3. Click **Add Record** → Select **CNAME**
4. Add first record:
   - **Name**: `autodiscover`
   - **Target**: `autodiscover.mail.hostinger.com`
   - **TTL**: `300`
5. Click **Add Record** → Select **CNAME**
6. Add second record:
   - **Name**: `autoconfig`
   - **Target**: `autoconfig.mail.hostinger.com`
   - **TTL**: `300`
7. Save changes

### What This Does
- **autodiscover**: Used by Microsoft Outlook and Windows Mail for automatic setup
- **autoconfig**: Used by Mozilla Thunderbird and other clients for automatic setup

After adding these records (may take up to 24 hours to propagate), users can:
1. Open their email client
2. Choose "Add Account" → Enter `administrator@iti-erp.in` or `noreply@iti-erp.in`
3. The client will automatically detect server settings
4. Enter password → Done!

> **Note**: Autodiscover for `principal@iti-erp.in` will work once the mailbox is created (requires upgrading Hostinger plan for more mailboxes).

## Gmail App Setup (Manual)
If autodiscover doesn't work, follow these steps in the Gmail app:

### For Administrator Account (administrator@iti-erp.in):
1. Open Gmail app → Tap profile photo → **Add another account**
2. Choose **Other (IMAP)**
3. Enter email: `administrator@iti-erp.in`
4. Enter password
5. **Incoming server (IMAP)**: `imap.hostinger.com` | Port: `993` | Security: `SSL/TLS`
6. **Outgoing server (SMTP)**: `smtp.hostinger.com` | Port: `465` | Security: `SSL/TLS`
7. Tap **Next** → Inbox will start syncing

### For System/No-Reply Account (noreply@iti-erp.in):
1. Open Gmail app → Tap profile photo → **Add another account**
2. Choose **Other (IMAP)**
3. Enter email: `noreply@iti-erp.in`
4. Enter password
5. **Incoming server (IMAP)**: `imap.hostinger.com` | Port: `993` | Security: `SSL/TLS`
6. **Outgoing server (SMTP)**: `smtp.hostinger.com` | Port: `465` | Security: `SSL/TLS`
7. Tap **Next** → Inbox will start syncing

> **Note**: `principal@iti-erp.in` mailbox doesn't exist yet (2/2 mailboxes used). When you upgrade Hostinger plan to add more mailboxes, create `principal@iti-erp.in` and update `EMAIL_PRINCIPAL=principal@iti-erp.in` in `.env`.

## Testing Email Configuration

### Test via CLI
```bash
# Test principal invitation email
php backend/bin/invite-principal.php principal@iti-erp.in principal_user --send-email

# Test password reset email
php backend/bin/issue-password-reset.php administrator@iti-erp.in --send-email
```

### Verify SMTP Connection
```bash
# Test SMTP connectivity
openssl s_client -connect smtp.hostinger.com:465 -crlf
```

## Production Deployment Notes

### Email outbox worker

Password-reset, student activation and principal invitation emails are queued in `email_outbox` and sent by a CLI worker. A cron job is required on the server to process the outbox. Add this cron job (every minute):

```sh
* * * * * cd /path/to/backend && php bin/send-email-outbox.php >> /var/log/iti-email-outbox.log 2>&1
```

The worker retries temporary failures and discards links that were superseded, consumed or expired. Without the cron, reset, activation and invitation emails remain queued and users receive no link.

### For Hostinger Shared Hosting:
1. The `.env` file must be placed at: `domains/<domain>/api/.env` (outside the API document root `api/public`)
2. Ensure the file permissions are `600` (readable only by web server user)
3. Never commit `.env` to version control

### Generate Secure Secrets:
```bash
# Run on server to generate production .env
php backend/bin/prepare-production-env.php https://iti-erp.in
# Then edit the generated .env.production with DB credentials and SMTP settings
# Rename to .env and upload
```

## Troubleshooting

| Issue | Solution |
|-------|----------|
| "SMTP not configured" error | Check `.env` has all SMTP_* variables set correctly |
| "Authentication failed" | Verify SMTP_PASSWORD is correct; check Hostinger email password |
| "Connection timeout" | Ensure port 465 is not blocked by firewall; try port 587 with TLS |
| Emails not received | Check spam folder; verify DNS MX records for iti-erp.in |
| "principal@iti-erp.in" not found | Mailbox doesn't exist yet (2/2 limit). Upgrade Hostinger plan or delete a mailbox to create it. |
| Autodiscover not working | Wait 24 hours for DNS propagation; verify CNAME records with `dig autodiscover.iti-erp.in CNAME` |

## Security Notes
- The `noreply@iti-erp.in` account should have a strong, unique password
- Store SMTP_PASSWORD securely; never commit to git
- Consider using app-specific passwords if Hostinger supports them
- Regularly rotate SMTP credentials
- Monitor email sending logs for unusual activity

## Related Files
- `backend/src/Core/EmailService.php` - Email sending implementation
- `backend/.env` - Environment configuration (create from this guide)
- `backend/.env.example` - Template with all available options
- `backend/bin/invite-principal.php` - CLI for principal invitations
- `backend/bin/issue-password-reset.php` - CLI for password resets
