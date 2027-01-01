# ITI ERP — End-to-End Tests

## State-separation verification (16 December 2026)

The API suite covers the separated admission/enrollment flow: institute approval creates `PROVISIONAL`; direct SIDH verification before DET upload is refused; provisional exam recording and completion are refused; `DET_UPLOADED` with SRN leaves enrollment provisional; `SENT_BACK` requires DET/SIDH source; PRN activation sets `confirmed_at`/`confirmed_by`; and dashboard/admission-report counts remain separate. Rehearse migration separately on a copied legacy database before applying it to any real data.

Local verification on fresh disposable databases:
- **2 January 2027 (delegable fee assignment):** permission policy **246/246**, full API flow **802/802**, browser UI **38/38**, fee-structure client **19/19**, admission client **152/152**, frontend production build passed. The permission suite proved Principal can grant and revoke `fees.assign`; an Administrator granted it passed the fee-account authorization gate, while an Administrator without it got 403. The API suite opened a fee account as the granted Administrator; the browser check confirmed the new picker checkbox and enabled **Assign fee** dialog. Recovery stayed Principal-only.
- **2 January 2027 (full flow + browser UI/UX inspection):** API 802/802, browser UI 38/38 (repeated after the final UI fixes), authentication security 59/59, session-fee DB checks 30/30, admission-review DB constraints 5/5, fee-reminder rule checks passed, schema parity 1,640 definitions, fee-structure client 19/19, admission client 152/152, frontend build passed. Manual Chromium tour at 1440 and 390 px covered login, Overview, Fees, fee items, fee-board print, Admissions, View application, New admission, Batch and Academic Report: no console errors, no page-level overflow. It found and fixed a wrapped admission-form label and 12 px clipping of the mobile two-year fee table.
- **1 January 2027 (fee structure model and print review):** fee-structure client checks 19/19 and admission client checks 152/152 passed; the frontend production build passed. The new pure checks cover the single Course-session heading, plain First Year / Second Year columns, two-year and six-month totals, first-year-only heads, DGT-rate/starting-session disclosure, institute/phone/signature details and DRAFT/INACTIVE/not-yet-effective print markers. No database, schema or fee-amount rule changed.
- **1 January 2027 (Bihar DET source review, third-shift DST gate, SIDH deadline and return details):** API 802/802, browser UI 38/38, admission client 152/152, schema parity 1,640 definitions, frontend production build passed. The API run covered the shift-3 DST refusal for creation, session deadline exposure, the Overview warning, return reason/fine and verification method/PRN date in the admission and append-only history. Separate checks besides the suite covered the legacy non-DST reactivation and batch-use refusal (`THIRD_SHIFT_DST_ONLY`), and the session CLI. Cleanup removed the disposable database and test artifacts. Five later client-only checks cover the DGT whole-course session ranges and the rule that numbered SIDH field 16 shows only the official session number (`docs/SESSION_NOMENCLATURE.md`); the follow-up frontend build also passed.
- **31 December 2026 (full review):** API 736/736, authentication security 59/59, permission policy 229/229, student role 114/114, outbox worker 26/26, admission review DB checks 5/5, session fee DB checks 40/40, fee reminder DB checks, Aadhaar key versions 31/31, environment guard 21/21, admission client 144/144, UI 36/36, schema parity (PHP 8.3, MariaDB 10.4).
- **25 December 2026 (trainee search in the exam form):** API 676/676, authentication security 59/59, permission policy 228/228, student role 114/114, outbox worker 26/26, Aadhaar key versions 31/31, environment guard 21/21, admission client 144/144, UI 36/36 (PHP 8.3, MariaDB 10.11).
- **25 December 2026 (old admissions):** API 652/652, authentication security 59/59, admission review DB checks 10/10, permission policy 228/228, student role 114/114, admission client 144/144, UI 33/33, schema parity, environment guard 21/21.
- **24 December 2026 (Second Year confirmed by the calendar):** API 556/556 on a fresh disposable database, schema parity, environment guard 21/21.
- **22 December 2026 (batch/course-year review):** API 494/494 on a fresh disposable database, followed by admission review DB checks 10/10. The API suite now creates a two-year batch and checks its two course-year plans, the one-course-year REGULAR intake dates, the PLANNED Second Year before the next calendar, an out-of-order date refusal and the manual date history.
- **21 December 2026:** API 477/477, UI 32/32, authentication security 42/42, admission review DB checks 10/10, permission policy 210/210, student role 102/102, outbox worker 19/19, Aadhaar key versions 25/25, environment guard 19/19, admission client 140/140. The student role suite uses placeholder SMTP settings so the API queues the student activation email; no mail is sent.
- **19 December 2026 (earlier run):** API 475/475, authentication security 42/42, admission review DB checks 10/10, permission policy 210/210, student role 102/102, outbox worker 19/19, Aadhaar key versions 25/25, environment guard 19/19, admission client 140/140.

## Quick Start (Disposable Test Database)

```powershell
# Create a dedicated disposable database, then apply the schema and prepare the test fixtures.
# Never point these mutating suites at a development or production database.
php backend/bin/create-db.php --database=iti_erp_test
php backend/bin/apply-schema.php --database=iti_erp_test

# 1. Start backend API from the repository root in testing mode.
$env:APP_ENV='testing'
$env:DB_NAME='iti_erp_test'
$env:TEST_DB_NAME='iti_erp_test'
$env:TEST_DB_DISPOSABLE='1'
# Placeholder SMTP lets the student suite queue its activation email; no mail is sent.
$env:SMTP_HOST='smtp.test.local'
$env:SMTP_USERNAME='test@test.local'
$env:SMTP_PASSWORD='dummy'
php -S 127.0.0.1:8080 -t backend/public

# 2. In another terminal, pass the explicit disposable-database confirmation.
$env:TEST_DB_NAME='iti_erp_test'
$env:TEST_DB_DISPOSABLE='1'
Set-Location frontend
npm run dev

# 3. Run the mutating suites only against the disposable database.
$env:TEST_PRINCIPAL_EMAIL='principal@test.local'
$env:TEST_PRINCIPAL_PASSWORD='your-test-password'
npm run test:api
npm run test:security
npm run test:permissions
npm run test:student
npm run test:outbox
```

The API health response includes `test_database` only when `APP_ENV=testing`, `APP_ORIGIN` is a loopback address (for example `http://127.0.0.1:5173`) and the caller is loopback. Each mutating API suite verifies that value against `TEST_DB_NAME` and requires `TEST_DB_DISPOSABLE=1`; otherwise it stops before making test requests. The accepted database names are `iti_erp_test` and `iti_erp_test_<run-id>`.

Run `test:api` and then `test:security` on one fresh database. Run `test:permissions` and `test:student` each on a new fresh database, because each creates the institute Administrator. Prepare a valid test Principal and the master data required by the API workflows, then discard/recreate the disposable database after testing.

## Test Suites

| File | Description | Checks |
|------|-------------|--------|
| `e2e-api.mjs` | Full API workflow: auth → institute → academic → admission → exam → cert → fees → permissions | 802 |
| `e2e-ui.spec.mjs` | Playwright browser tests: login, navigation, forms, IST timestamps, no console/API errors | 38 |
| `permission-policy.mjs` | Permission boundary verification: Principal vs Admin, delegated `fees.assign`, injected forbidden grants, revoked permissions, cross-institute reads/writes across modules | 246 |
| `auth-security.mjs` | Negative checks: wrong origin, CSRF token guard, expired/logged-out sessions, invitation/reset replay, expired tokens, reset session revocation | 59 |
| `student-test.mjs` | Student role: activation, login, portal reads, permission boundaries, one mobile number per trainee and the shared-mobile sign-in safeguard | 114 |
| `outbox-worker-test.mjs` | Runs the real email worker against a small local SMTP server: valid and legacy tokens are sent and erased; superseded and used tokens are cancelled | 26 |
| `backend/tests/aadhaar-vault-test.php` | Aadhaar encryption key versions; no database | 31 |
| `backend/tests/env-guard-test.php` | Local-only relaxations need `APP_ENV` development/testing and a loopback `APP_ORIGIN`; no database | 21 |
| `admission-review-client.test.mjs` | Admission review client-side validation checks | 152 |
| `fee-structure-client.test.mjs` | Course-session fee table, totals, print state and fee-board disclosures; no database | 19 |
| `backend/tests/admission-review-db-tests.php` | Disposable-database constraints | 5 |

## CI (GitHub Actions)

The workflow `.github/workflows/ci.yml` runs on every push/PR:

1. **Backend PHP Lint** — `php -l` on all source files, then `aadhaar-vault-test.php` and `env-guard-test.php`
2. **Backend Schema Check** — PHP 8.3 on fresh MariaDB 10.4 and MySQL 8.0, apply `schema.sql`, and `schema-parity-test.php` (baseline plus migrations equals `schema.sql`)
3. **Frontend Build** — `npm run test:admission-client` and `npm run build`
4. **API Tests** — On MariaDB 10.4 and MySQL 8.0: start PHP + Vite servers, run `e2e-api.mjs`, then `auth-security.mjs` and `admission-review-db-tests.php` on the same database
5. **UI Tests** — Start PHP + Vite preview, run Playwright `e2e-ui.spec.mjs`
6. **Permission Policy** — Run `permission-policy.mjs` on a fresh database
7. **Student Role** — Run `student-test.mjs` on a fresh database with placeholder SMTP settings that only queue the activation email, then `outbox-worker-test.mjs`

Each test job invites the test Principal with `backend/bin/invite-principal.php` (positional email and username),
captures the printed one-time token and activates the account with `POST /api/auth/activate` before running its suite.
All test jobs run against disposable `iti_erp_test` databases with `APP_ENV=testing`.

### Required GitHub Secrets

| Secret | Description |
|--------|-------------|
| `AUTH_HMAC_KEY` | 32+ char key for login HMAC (set in repo Settings → Secrets) |
| `CSRF_SECRET` | 32+ char key for CSRF token HMAC |
| `JWT_SECRET` | 32+ char key for any JWT usage |

## Test Data

- `backend/database/seed-test-data.sql` — Minimal CTS trades, shifts, academic sessions/intakes, roles
- `backend/tests/seed-finished-trainee.php` — The API and student suites run this automatically before the exam/certificate section, so a fresh disposable database has a completed 2025 trainee for declared exam results and certificate checks. The seeded open-admission BATCH_I intake now has a training period that contains its admission window.
- CI activates the invited Principal through the API; the test creates its own Administrator
- Test institute is created via the first-institute bootstrap flow

## Writing New Tests

### API Tests (`e2e-api.mjs`)
- Use `req()`, `withCsrf()`, `login()`, `me()` helpers
- Follow pattern: `assertStatus(res, 200, 'label')`, `assertErrorCode(res, 'CODE', 'label')`
- Each test function: `testXxx()` → called from `run()`

### UI Tests (`e2e-ui.spec.mjs`)
- Playwright test syntax with `test.describe` / `test`
- `page.on('console')` / `page.on('response')` auto-fails on errors/5xx
- Use `await expect(page.locator(...)).toBeVisible()`

### Permission Tests (`permission-policy.mjs`)
- Requires the disposable test database variables shown above
- Injects Principal-only grants directly into an Administrator membership, verifies `/api/me` filters them and protected actions still return 403, then revokes those exact grants
- Creates and removes a second test institute to verify cross-institute reads and writes for both staff roles across admissions, enrollments, exams, certificates, fees, bulk operations, and reports
- Revokes and restores an Administrator permission to verify the change applies to an existing session

### Authentication Security Tests (`auth-security.mjs`)
- Needs the disposable API and database variables, plus the same `AUTH_HMAC_KEY` as the test API server
- Uses the guarded test fixtures to expire a session or reset token and to clear its own rate-limit probe
- Run after `test:api` on the same fresh database, or on its own fresh database with an activated Principal

## Troubleshooting

| Issue | Fix |
|-------|-----|
| `ECONNREFUSED` on API | Ensure PHP server running on 8080, `curl http://127.0.0.1:8080/api/health` |
| `ECONNREFUSED` on frontend | Ensure Vite running on 5173, `curl http://127.0.0.1:5173` |
| Login fails | Check `TEST_PRINCIPAL_EMAIL/PASSWORD` match invited principal |
| MySQL schema errors | Run `php backend/bin/create-db.php` then `php backend/bin/apply-schema.php --database=iti_erp_test` |
| Playwright timeout | Increase `test.setTimeout()` or check server logs |
| CSRF_FAILED | Ensure `csrfToken` refreshed after login/logout |

## Historical Verification (1 Dec 2026)

- API: 138/138 checks passed (regulatory gates, 2025-session trainee → NTC, Batch II path, cross-institute isolation)
- UI: 22/22 browser checks passed (IST timestamps, no console errors, no API 5xx)
- Permission Policy: 97/97 checks passed (Principal lifecycle, Admin boundaries, forged grants filtered)
