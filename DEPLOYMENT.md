# Deployment and backup

How to put ITI ERP on a server, start using it, keep it backed up and upgrade it (Hostinger shared hosting:
section 8). Commands run from the
repository root on the server unless noted.

## 1. Server

- PHP 8.3 with `pdo_mysql`, `ctype`, `json`, `mbstring` and `openssl`; MariaDB 10.4 or later, or MySQL 8.0.19 or later (used on MariaDB
  10.4.32 and Hostinger's MariaDB; a new installation and the API tests also pass on MariaDB 10.6 and 10.11 and MySQL
  8.0.46; the older `upgrade-*.php` scripts were only run on MariaDB); a web server (Apache shown).
  `openssl` is required for Aadhaar encryption (`AadhaarVault`).
- This section shows a **single-origin** HTTPS layout, for example `https://erp.your-iti.example`, where the frontend and
  the API share one host. Section 8 documents the **two-host** production layout used on Hostinger (`https://<domain>` and
  `https://api.<domain>`); use one layout, not both.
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
   with `APP_ENV=production`, `APP_ORIGIN` and fresh random `AUTH_HMAC_KEY`, `CSRF_SECRET`,
   `AADHAAR_ENCRYPTION_KEY` and `OUTBOX_ENCRYPTION_KEY`. It never overwrites an existing file.
2. Fill in `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASSWORD` (a dedicated database user, not root),
   then rename the file to `backend/.env`. Readable only by the web server user (`chmod 600`).
3. `APP_ORIGIN` must exactly match the site address the browser uses (scheme and host, no trailing slash).
   With `APP_ENV=production` the session cookie is Secure and host-only, so the site must be served over HTTPS.
   Links in emails use it too; set `APP_URL` only when they must open another address.
   `APP_ENV=testing` is local-only: it gives an insecure cookie and a `test_database` health field only when
   `APP_ORIGIN` is a loopback address and the caller is loopback. Any other origin keeps the Secure cookie.

### Encryption keys and rotation

Aadhaar numbers, trainee bank account numbers and queued email tokens are encrypted at rest. Bank accounts use a key
derived from `AADHAAR_ENCRYPTION_KEY`. Each ciphertext stores its key version
(`v2:` prefix with a dedicated key; older rows have no prefix or `v1:` and use `AUTH_HMAC_KEY`).

- **New deployments:** the prepared `.env` already has `AADHAAR_ENCRYPTION_KEY` and `OUTBOX_ENCRYPTION_KEY`.
- **Existing installations:** add `AADHAAR_ENCRYPTION_KEY` (32+ random characters) to `backend/.env` and run:

  ```sh
  php backend/bin/reencrypt-aadhaar.php            # preview: verifies every row decrypts, changes nothing
  php backend/bin/reencrypt-aadhaar.php --apply    # rewrites legacy rows to the v2 key
  php backend/bin/reencrypt-aadhaar.php            # expect legacy_found = 0 in every section
  ```

- **Rotation order:** 1) add the dedicated key (or rotate it only after keeping the old key for the tool);
  2) run the re-encrypt tool until the preview shows no legacy rows and no errors; 3) change `AUTH_HMAC_KEY`
  (this signs out every session and makes old-version queued emails fail safely; users request a new link).
  Never change `AUTH_HMAC_KEY` first: rows still at the old version could not be decrypted.
- Keep a copy of `AADHAAR_ENCRYPTION_KEY` and `AUTH_HMAC_KEY` **away from the database backups**, for example in a
  password manager or a sealed envelope. Without the key the Aadhaar and bank account numbers of a backup cannot be
  read; with the key beside it, anyone who gets the backup can read them. Never put `.env` in the backup folder.
- Pending outbox tokens are short-lived (24 hours or less). Set `OUTBOX_ENCRYPTION_KEY` at the same time;
  older queued rows drain or are cancelled by the worker automatically.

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
   the institute. A Principal is replaced later by the **current Principal** from **Users & permissions** in the ERP:
   only the Principal holds `users.manage`, a Principal-only permission, so an Administrator cannot invite or replace a
   Principal. `php backend/bin/change-principal.php` remains a trusted-maintenance fallback.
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

1. Back up (section 5). Run previews and apply the missing upgrades below, then deploy the new code (or put the
   site in maintenance mode while doing both). New code expects the new columns and tables, so do not leave a
   migrated database serving old code or new code serving an unmigrated database for long.
2. Run `php backend/bin/schema-upgrade-check.php`. It lists the missing definitions it checks and, for most of
   them, the script that adds them. It is not a complete column-by-column diff, so an existing database that was
   not built from the latest schema may still need a script it does not mention.
3. Run the applicable scripts below, in this order (the order they were introduced). The preflight is a guide, not
   the only input: every script that adds something your database lacks must be run, even when the preflight does
   not name it. Each previews first and changes nothing without `--apply`; most also need `--database=<name>`
   matching the configured database, and some ask for a backup directory or a typed confirmation. The first
   lines of each script show its exact arguments. To check this list is complete, run `ls backend/bin/upgrade-*.php`
   and confirm every script appears above.

   1. `upgrade-auth-schema.php`
   2. `upgrade-admission-schema.php`
   3. `upgrade-batch-schema.php`
   4. `upgrade-fee-schema.php`
   5. `upgrade-itsu-schema.php`
   6. `upgrade-regulatory-schema.php`
   7. `upgrade-affiliation-history-schema.php`
   8. `upgrade-remove-admission-import.php --apply <backup-dir>` (drops the retired import table after a JSON backup)
   9. `upgrade-remove-role-permissions.php --apply <backup-dir>` (drops the legacy permissions table after a JSON backup)
   10. `upgrade-administrator-policy.php`
   11. `upgrade-certificate-drafts.php`
   12. `upgrade-academic-sessions.php` (needs a verified `--session=<year>:<code>` for every existing year)
   13. `upgrade-course-year-intakes.php`
   14. `upgrade-trade-entry-text.php`
   15. `upgrade-admission-official-fields.php --backup-dir=<dir>`
   16. `upgrade-fee-account-recovery.php`
   17. `upgrade-remove-itsu-instructor.php`
   18. `upgrade-admission-srn-optional.php`
   19. `upgrade-admission-form-baseline.php`
   20. `upgrade-admission-review-fixes.php` (encrypts stored Aadhaar numbers and drops the clear column: back up first)
   21. `upgrade-bihar-reservation.php` (adds the Bihar reservation category and domicile, and the admissions `quota_type_applied` / `non_domicile_quota_flag` columns; additive)
   22. `upgrade-admission-qualification-evidence.php` (Mathematics/Science result and roll-number exception)
   23. `upgrade-qualification-institution.php` (school / college on qualification records)
   24. `upgrade-qualification-subject-marks.php` (optional subject-wise marks)
   25. `upgrade-qualification-cgpa-certificate.php` (CGPA and certificate number; widens the roll-number check)
   26. `upgrade-qualification-card.php` (OTHER qualification, roll code, result type, grade; backfills result type)
   27. `upgrade-apaar-consent-form.php` (parent/guardian consent form for a minor's APAAR ID)
   28. `upgrade-admission-form-v2.php` (admission source/counselling, Hindi name, guardian, personal, bank and certificate details)
   29. `upgrade-certificate-authority.php` (certificate issuing authorities and the admissions references; idempotent)
   30. `upgrade-bulk-operations.php` (queued bulk operation tables)
   31. `upgrade-student-user.php` (STUDENT role, student login link and portal audit table)
   32. `upgrade-sidh-sync-log.php` (SIDH sync log table used by `php bin/sidh-sync.php`)
   33. `upgrade-fee-cancelled-state.php` (CANCELLED state and cancellation details for fee refunds and reversals)
   34. `upgrade-fee-receipt-book.php` (optional printed receipt-book cross-reference)
   35. `upgrade-auth-review-fixes.php` (newest authentication hardening)
   36. `upgrade-fee-integrity.php` (newest fee integrity changes)
   37. `upgrade-academic-hardening.php` (academic-data hardening)
   38. `upgrade-admission-enrollment-states.php` (provisional enrollment and official DET-uploaded/return-source states; converts unverified legacy ACTIVE enrollments to PROVISIONAL and preserves ended records; also refreshes the NULL-safe student checks and adds the portal-state/history CHECK constraints)
   39. `upgrade-admission-document-details.php` (optional EWS / residential certificate dates and authorities, medical and TC certificate details, and previous ITI / CTS training history; additive)
   40. `upgrade-pwd-category-optional.php` (allows the PwD category to be NULL when the trainee is marked as disabled; replaces the student check constraint)
   41. `upgrade-enrollment-seat-release.php` (adds enrollments.seat_released; records the seat decision at withdrawal time and does not backfill or recalculate it from the closing date)
    42. `upgrade-admission-iticat-roll-release.php` (adds `admissions.iticat_roll_released`, rebuilds the generated ITICAT-roll unique key and releases the roll when an approved enrollment is withdrawn or cancelled)
   43. `upgrade-fee-decision-reason.php` (records the Principal's reason when a fee request is rejected)
   44. `upgrade-security-hardening.php` (email outbox expiry and wider encrypted token column; bulk operation claim tokens; additive)

4. Run `schema-upgrade-check.php` again; it must report all definitions present. Then record the baseline once with
   `php backend/bin/schema-upgrade-check.php --baseline`. The 44 scripts above are the history up to 19 December
   2026; they are not changed, and nothing runs them automatically.
5. Later schema changes are numbered files in `backend/database/migrations`. After a backup, list them with
   `php backend/bin/migrate.php` and apply them with `php backend/bin/migrate.php --database=<name> --apply`. A new
   installation made with `apply-schema.php` already has them recorded.
   Migrations 0004 to 0006 (23 December 2026) come with code that needs them: run them directly after uploading that
   code, at a quiet hour, because every action that writes an audit entry fails until they are applied. Migration 0006
   encrypts the trainee bank account numbers and drops the clear column, so older backups still hold them in clear.

## 7. Sign-in protection and proxies

Failed sign-ins are limited per 15 minutes: 5 for one identifier from one address, 20 for one resolved account
from any address (email, username and mobile share the bucket), and 30 from one address for all accounts.
Refused attempts do not extend a block. The limits of 5 and 30 refuse even a correct password; a password reset by
email ends the block of 5, and the limit of 30 does not hold back an account that has signed in from that address in
the last 90 days. The limit of 20 still accepts a correct password, so nobody can lock an account from elsewhere.
Sign-ins from one address are checked one after another. When a whole class signs in together, a request waits up to
15 seconds for its turn; after that it is asked to try again in a few seconds, and no attempt is counted.

The address is the one the PHP server sees. If the ERP runs behind a reverse proxy or load balancer, every user
appears to come from the proxy, so all staff share the per-address limit of 30. In that setup either serve PHP
directly, or have the proxy pass the real client address to PHP as `REMOTE_ADDR` (for Apache, `mod_remoteip`
with only your proxy listed as trusted). Never trust a client-supplied `X-Forwarded-For` header directly.

All outgoing account emails (password reset, Principal invitation and student activation) are queued in the
database and delivered outside the HTTP request. Run the outbox worker every minute from cron (it is safe to
overlap):

```sh
* * * * * cd /path/to/backend && php bin/send-email-outbox.php >> /var/log/iti-email-outbox.log 2>&1
```

Without this worker, no reset, invitation or activation link is emailed. The account and the queued email are
saved together in one transaction; the worker sends the email later. A queued email whose token was replaced,
consumed, invalidated or expired is cancelled without sending, and its stored token is erased. Forgot-password
requests are limited to 3 per identifier and 20 per IP address per 15 minutes. The worker needs the same `.env`
(database, SMTP and outbox encryption settings) as the API. Run it as a separate cron job as shown above.

## 8. Hostinger shared hosting (hPanel)

This is the layout used for `iti-erp.in`. Shared hosting has no Node.js build step and no long-running
processes, so the frontend is built on your own computer and uploaded as files. The frontend and the API use two
hosts: `https://<domain>` (main site) and `https://api.<domain>` (API subdomain). The browser calls the API
across these two hosts with credentials. The API answers only `APP_ORIGIN`, and its session cookie
(`__Host-iti_session`, Secure, HttpOnly, SameSite=Lax) is sent because both hosts are the same site.

Status: the package and the `.htaccess` files were tested under Apache 2.4 + PHP 8.3 with the same two-host
layout and production cookie settings. The ERP runs on Hostinger at `iti-erp.in` (deployed 4 December 2026; health,
page, unauthenticated-API and `.env` protection checks passed). The regression suites (API 271 checks, permission
policy 115, browser 27, on 4 December 2026) run only against a local disposable test database; the tracked suites
are in `frontend/tests` and CI runs them on every push, never against the live site.

**1. Build the package (on your computer, from the repository root):**

```sh
bash deploy/hostinger/make-package.sh ../iti-erp-backups/<date>-hostinger-package https://api.<domain>
```

The package holds the production frontend build in `public_html/` and the backend in `api/`, which is a
sibling of `public_html/` and outside every web root. The API subdomain document root is `api/public/`. The
main `public_html/.htaccess` denies the `/api` path on the main host, and `api/.htaccess` is a second layer that
allows only `public/index.php` if the subdomain root is set to `api/` by mistake. It holds no `.env`, tests,
dummy-data loader, `node_modules` or dev-server `router.php`, and the script refuses to finish if any appear.
Its `README.txt` repeats where each folder goes.

**2. hPanel steps you do yourself:**

- Websites → `<domain>` → Advanced → PHP Configuration: PHP 8.3. The app needs `pdo_mysql` (`nd_pdo_mysql` in hPanel),
  `ctype`, `json`, `mbstring` and `openssl`, which are on by default. `openssl` is required for Aadhaar encryption. It uses none of
  the functions shared hosting disables (`exec`, `proc_open` and so on).
- Domains → Subdomains: `api.<domain>` with document root `domains/<domain>/api/public` (outside
  `public_html`). If hPanel forces a folder inside `public_html`, put `api/` in `public_html/api/` and set
  the document root to `domains/<domain>/public_html/api/public`; code and `.env` stay in the parent `api/`
  folder, outside the document root.
- Security → SSL: install the free certificate for `<domain>` and `api.<domain>` and switch on Force HTTPS.
  The `.htaccess` files also redirect HTTP to HTTPS. Login cannot work over plain HTTP, because the cookie is
  Secure.
- Databases → MySQL: create the database and its user, for example `u123_itierp`. Note the name, user and
  password. From the app the host is `127.0.0.1` and the port is `3306`. The `srvNNNN.hstgr.io` host is only for
  remote connections.
- Advanced → SSH Access: enable it. The setup scripts read confirmations from the keyboard, so they are run
  over SSH. If your plan has no SSH, a one-time cron job can run a non-interactive command, as shown below.

**3. Upload (File Manager or SFTP):** put the contents of the package's `public_html/` into
`domains/<domain>/public_html/`, and upload the package's `api/` folder to `domains/<domain>/api/` (a sibling
of `public_html/`). Remove any old installation's files first, after taking a backup. Remove the old
`public_html/api/` folder after the new API works.

**4. Environment file:** on your computer run
`php backend/bin/prepare-production-env.php https://<domain>`. Fill in `DB_NAME`, `DB_USER` and
`DB_PASSWORD`, and keep `DB_HOST=127.0.0.1` and `DB_PORT=3306` (not the local development port). Upload the
file as `domains/<domain>/api/.env`. It is outside the document root of the API subdomain; check it in step 6.
Never commit this file and never put it anywhere else under a web root.

**5. Database and first use (SSH, in `domains/<domain>/api`):**

```sh
php bin/create-db.php                      # reports "already exists": hPanel created it
php bin/apply-schema.php                   # new, empty database only; type APPLY <db_name>
php bin/schema-upgrade-check.php           # must report all definitions present
php bin/global-master.php ...              # verified DGT trade values only (section 4)
php bin/academic-intake.php ...            # verified DGT calendar entries only
php bin/invite-principal.php <email> <username>   # prints a one-time code; give it to the Principal privately
```

For an existing database, use section 6 (`schema-upgrade-check.php`, then only the upgrade scripts it names)
instead of `apply-schema.php`. Without SSH, a one-time cron job can run
`cd ~/domains/<domain>/api && echo "APPLY <db_name>" | php bin/apply-schema.php`.
Delete the cron job after it runs once and read its output in hPanel. Do not run `invite-principal.php` that way:
its code would remain in the cron output.

Never run the dummy-data loader (`frontend/tests/dummy-data.mjs`, not kept in the repository; recreate it from Git history only for local testing) or any
test script against the live site or its database. They are not in the repository or the package.

**6. Checks after upload:**

| URL | Expected |
|---|---|
| `https://api.<domain>/api/health` | `{"status":"ok"}` |
| `https://api.<domain>/.env`, `/bin/create-db.php`, `/src/Core/bootstrap.php` | 403 or 404 (outside the document root) |
| `https://<domain>/api/` | 403 |
| `https://<domain>/` and `https://<domain>/app/admissions` | the login page (the single-page app) |
| `http://<domain>/` | redirect to `https://` |

Then do a first run in the browser:

1. Sign in as the Principal and set up the institute.
2. Add a trade unit, an ITSU and a batch on a verified intake.
3. Record one admission, enroll it and record one payment.
4. In the browser's developer tools, check that the cookie `__Host-iti_session` is Secure and HttpOnly, the
   console shows no errors, and no request returned a 5xx.

Leave this first institute in place only if its data is real.

**7. Daily backup on shared hosting (hPanel → Advanced → Cron Jobs):**

1. The package contains `api/bin/daily-backup.sh`. It reads the database login from `~/.my.cnf`
   (permission 600, outside `public_html`) and creates that file once from the live `.env` if it is missing, so
   no password appears in the cron line. If the database password changes, delete `~/.my.cnf` once.

2. Add a daily cron job at 02:00 IST (the server clock may be UTC: 20:30 UTC is 02:00 IST):

   ```sh
   bash ~/domains/<domain>/api/bin/daily-backup.sh
   ```

   This keeps 30 days outside the web root. Download one copy a week to another place, because the hosting
   account is a single point of failure.

3. Do the monthly restore test from section 5 into a second, empty database created in hPanel. Never restore
   into the live one.

4. Optional, a few times a year: `php ~/domains/<domain>/api/bin/clean-sign-in-records.php` counts sign-in attempts
   and ended sessions older than 180 days; with `--apply` it deletes them. The audit log is not touched.

**Upgrading later:**

1. Take a backup.
2. Commit the local work, then build a package from it:
   `bash deploy/hostinger/make-package.sh ../iti-erp-backups/<date>-hostinger-package https://api.<domain>`.
   The package includes `api/deploy-manifest.txt`, which lists the md5 of every packaged file, and
   `api/deploy-sync.php`.
3. Upload it over the old files and keep `api/.env`. An upload adds and replaces files but does not
   remove files that the new package no longer has.
4. Make the server match the package exactly. Run each command as a one-time cron job, or over SSH, from
   `domains/<domain>/api`:
   - `php deploy-sync.php` only reports. It lists files whose content differs, files the package has but
     the server lacks, and extra files on the server.
   - `php deploy-sync.php --apply` deletes the extra files and any folders left empty. It never touches
     `api/.env` or anything outside `public_html` and `api`, so the database, `~/.my.cnf`, `~/backups`
     and cron jobs are safe.
   - Run the report once more. It must show `differ: 0`, `missing: 0` and `extra: 0`.
5. Run `php bin/schema-upgrade-check.php` and then the applicable upgrade scripts in section 6, in that order.
