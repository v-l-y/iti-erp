# ITI ERP — End-to-End Tests

## State-separation verification (16 December 2026)

The API suite covers the separated admission/enrollment flow: institute approval creates `PROVISIONAL`; direct SIDH verification before DET upload is refused; provisional exam recording and completion are refused; `DET_UPLOADED` with SRN leaves enrollment provisional; `SENT_BACK` requires DET/SIDH source; PRN activation sets `confirmed_at`/`confirmed_by`; and dashboard/admission-report counts remain separate. Rehearse migration separately on a copied legacy database before applying it to any real data.

Latest local verification: API 336/336, permission policy 106/106, Playwright UI 29/29, fresh-schema preflight all expected definitions present. The legacy student portal suite reached the new DET-upload → PRN → exam/certificate → fee path, but its later student-login section needs a configured SMTP server and an elevated PHP fixture-spawn permission; it is not part of the tracked CI jobs.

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
npm run test:student
npm run test:permissions
```

The API health response includes `test_database` only when `APP_ENV=testing`. Each mutating API suite verifies that value against `TEST_DB_NAME` and requires `TEST_DB_DISPOSABLE=1`; otherwise it stops before making test requests. The accepted database names are `iti_erp_test` and `iti_erp_test_<run-id>`. Prepare a valid test Principal and the master data required by the API workflows in that database, then discard/recreate the disposable database after testing.

## Test Suites

| File | Description | Checks |
|------|-------------|--------|
| `e2e-api.mjs` | Full API workflow: auth → institute → academic → admission → exam → cert → fees → permissions | 138+ |
| `e2e-ui.spec.mjs` | Playwright browser tests: login, navigation, forms, IST timestamps, no console/API errors | 22+ |
| `permission-policy.mjs` | Permission boundary verification: Principal vs Admin, injected forbidden grants, cross-institute reads/writes | 97+ |

## CI (GitHub Actions)

The workflow `.github/workflows/ci.yml` runs on every push/PR:

1. **Backend PHP Lint** — `php -l` on all source files
2. **Backend Schema Check** — Fresh MySQL 8.0, apply `schema.sql` + `seed-test-data.sql`
3. **Frontend Build** — `npm run build`
4. **API Tests** — Start PHP + Vite servers, run `e2e-api.mjs`
5. **UI Tests** — Start PHP + Vite preview, run Playwright `e2e-ui.spec.mjs`
6. **Permission Policy** — Run `permission-policy.mjs` with seeded data

Each test job invites the test Principal with `backend/bin/invite-principal.php` (positional email and username),
captures the printed one-time token and activates the account with `POST /api/auth/activate` before running its suite.
All three suites run against the disposable `iti_erp_test` database with `APP_ENV=testing`.

### Required GitHub Secrets

| Secret | Description |
|--------|-------------|
| `AUTH_HMAC_KEY` | 32+ char key for login HMAC (set in repo Settings → Secrets) |
| `JWT_SECRET` | 32+ char key for any JWT usage |

## Test Data

- `backend/database/seed-test-data.sql` — Minimal CTS trades, shifts, academic sessions/intakes, roles
- `backend/tests/seed-finished-trainee.php` — The API suite runs this automatically before the exam/certificate section, so a fresh disposable database has a completed 2025 trainee for declared exam results and certificate checks. The seeded open-admission BATCH_I intake now has a training period that contains its admission window.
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
- Creates and removes a second test institute to verify cross-institute reads and writes for both staff roles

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
