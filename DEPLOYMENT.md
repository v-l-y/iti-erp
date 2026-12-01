# Deployment and backup

How to put ITI ERP on a server, start using it, keep it backed up and upgrade it. Commands run from the
repository root on the server unless noted.

## 1. Server

- PHP 8.3 with `pdo_mysql`, `mbstring` and `openssl`; MySQL 8 or MariaDB 10.6+; a web server (Apache shown).
- One HTTPS site, for example `https://erp.your-iti.example`. The frontend and the API share this origin.
- Build the frontend once per release (on the server or a build machine): `cd frontend && npm ci && npm run build`.
  This writes `frontend/dist/`. Leave `VITE_API_BASE_URL` empty so the browser calls `/api` on the same site.

Apache virtual host (an example to adapt, not tested on a live server; afterwards check that
`https://erp.your-iti.example/api/health` returns `{"status":"ok"}` and the login page loads):

```apache
<VirtualHost *:443>
    ServerName erp.your-iti.example
    DocumentRoot /srv/iti-erp/frontend/dist
    SSLEngine on
    SSLCertificateFile    /etc/ssl/certs/erp.your-iti.example.crt
    SSLCertificateKeyFile /etc/ssl/private/erp.your-iti.example.key

    # API: every /api request goes to the PHP front controller (mod_rewrite; REQUEST_URI keeps /api/...).
    RewriteEngine On
    RewriteRule ^/api(/.*)?$ /srv/iti-erp/backend/public/index.php [L]
    <Directory /srv/iti-erp/backend/public>
        Require all granted
    </Directory>

    # Frontend: serve built files; unknown paths fall back to the single-page app.
    <Directory /srv/iti-erp/frontend/dist>
        Require all granted
        FallbackResource /index.html
    </Directory>
</VirtualHost>
```

Only `frontend/dist` and `backend/public` may be reachable from the web. `backend/.env`, `backend/bin`,
`backend/src` and `backend/database` must stay outside the document root.

## 2. Environment

1. `php backend/bin/prepare-production-env.php https://erp.your-iti.example` creates `backend/.env.production`
   with `APP_ENV=production`, `APP_ORIGIN` and fresh random `AUTH_HMAC_KEY` and `CSRF_SECRET`. It never
   overwrites an existing file.
2. Fill in `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASSWORD` (a dedicated database user, not root),
   then rename the file to `backend/.env`. Readable only by the web server user (`chmod 600`).
3. `APP_ORIGIN` must exactly match the site address the browser uses (scheme and host, no trailing slash).
   With `APP_ENV=production` the session cookie is Secure and host-only, so the site must be served over HTTPS.

## 3. Database

- New installation: `php backend/bin/create-db.php` (creates `DB_NAME` if missing), then
  `php backend/bin/apply-schema.php` (applies `backend/database/schema.sql` to an empty database). Both ask you
  to type the database name to confirm; `apply-schema.php` refuses a database that already has tables.
- Check: `php backend/bin/schema-upgrade-check.php` must end with "all expected definitions present".

## 4. First use

1. Shared masters (trusted operator, server shell). For each CTS trade the ITI runs, record its DGT curriculum
   values with `php backend/bin/global-master.php` (trade name, DGT code, duration, unit strength, entry
   qualification, subjects, minimum age), create the shifts, and record each Academic Intake from the DGT
   training calendar with `php backend/bin/academic-intake.php` (verified dates and order reference only).
   `backend/README.md` shows the exact commands used for the verified 2025 and 2026 sessions.
2. First Principal: `php backend/bin/invite-principal.php <email> <username>` prints a one-time invitation code.
   Give it to the Principal through a trusted channel; they activate the account on the login screen and set up
   the institute. A Principal is replaced later with `php backend/bin/change-principal.php`.
3. In the ERP, the Principal adds trade units, ITSU, batches, fee heads and fee structures, and creates the
   Administrator account with the permissions it needs.

## 5. Backups

Take a full logical backup every day and keep at least 30 days, with one copy off the server.

```sh
# daily, for example from cron at 01:30
mysqldump --single-transaction --routines --triggers --no-tablespaces \
  -h "$DB_HOST" -P "$DB_PORT" -u "$BACKUP_USER" -p"$BACKUP_PASSWORD" "$DB_NAME" \
  | gzip > /var/backups/iti-erp/iti-erp-$(date +%F).sql.gz
find /var/backups/iti-erp -name 'iti-erp-*.sql.gz' -mtime +30 -delete
```

Test a restore at least once a month, into a separate database, never into the live one:

```sh
mysql -e "CREATE DATABASE iti_erp_restore_test"
gunzip -c /var/backups/iti-erp/iti-erp-YYYY-MM-DD.sql.gz | mysql iti_erp_restore_test
DB_NAME=iti_erp_restore_test php backend/bin/schema-upgrade-check.php
mysql -e "SELECT COUNT(*) FROM iti_erp_restore_test.admissions"   # compare with the live count
mysql -e "DROP DATABASE iti_erp_restore_test"
```

Also take a backup immediately before every upgrade.

## 6. Upgrading an existing database

1. Back up (section 5) and deploy the new code.
2. Run `php backend/bin/schema-upgrade-check.php`. It lists what is missing and which script adds it.
3. Run only the scripts it names, in this order. Each previews first and changes nothing without `--apply`
   (some also ask you to type a confirmation):

   1. `upgrade-auth-schema.php`
   2. `upgrade-admission-schema.php`
   3. `upgrade-affiliation-history-schema.php`
   4. `upgrade-itsu-schema.php`
   5. `upgrade-batch-schema.php`
   6. `upgrade-fee-schema.php`
   7. `upgrade-regulatory-schema.php`
   8. `upgrade-remove-admission-import.php --apply <backup-dir>` (drops the retired import table after a JSON backup)
   9. `upgrade-remove-role-permissions.php --apply <backup-dir>` (drops the legacy permissions table after a JSON backup)

4. Run `schema-upgrade-check.php` again; it must report all definitions present.

## 7. Sign-in protection and proxies

Failed sign-ins are limited per 15 minutes: 5 for one account from one address, 20 for one account from any
address, and 30 from one address for all accounts. Refused attempts do not extend a block.

The address is the one the PHP server sees. If the ERP runs behind a reverse proxy or load balancer, every user
appears to come from the proxy, so all staff share the per-address limit of 30. In that setup either serve PHP
directly, or have the proxy pass the real client address to PHP as `REMOTE_ADDR` (for Apache, `mod_remoteip`
with only your proxy listed as trusted). Never trust a client-supplied `X-Forwarded-For` header directly.
