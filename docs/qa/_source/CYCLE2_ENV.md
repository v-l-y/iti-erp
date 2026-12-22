# Cycle 2 (remaining 74 P1/P2) QA environment notes

Working directory: `C:\xampp\htdocs\myProject\iti-erp` (Windows, PowerShell 7 `pwsh`).

## What exists

- `ITI_ERP_QA_v1.0/execution_evidence/Cycle1_Execution_Report_2026-12-22.md` — Cycle 1 report (138 Pass / 0 Fail / 74 Not Run).
- `ITI_ERP_QA_v1.0/execution_evidence/remaining-scope-and-control-gaps.json` — the current state after Cycle 2 (no remaining case); the Cycle 1 74-case snapshot is `Cycle1_Remaining_Scope_and_Control_Gaps.json`.
- `ITI_ERP_QA_v1.0/execution_evidence/Cycle2_Execution_Report_2026-12-23.md` — Cycle 2 reported results (74 Pass / 0 Fail; cumulative 212 Pass; 33/33 controls Met).
- `.qa_work/rem74.json` — full case rows (Case ID, Priority, Steps, Expected Result, …) for the 74 remaining cases.
- `.qa_work/base-z.sql` — mysqldump of disposable DB `iti_erp_test_qa2212z` AFTER:
  `schema.sql` + `seed-test-data.sql` + Principal (`qa.principal@example.test`, username `qaprincipal`, password `QaPrincipal#2026x`)
  + the full `frontend/tests/e2e-api.mjs` suite (494/494 passed) on a fresh database.
  So it contains realistic fixture state: institute 1 "Test ITI (test)", Administrator `admin_9948f3b0`
  (`admin_9948f3b0@test.local`, password is the suite default — see createAdmin in e2e-api.mjs), 3 trade units,
  3 ITSUs, 3 batches, 23 admissions (PENDING/CORRECTION_REQUIRED/APPROVED at various portal states),
  10 enrollments, two fee structures, fee accounts/payments, exam attempts, etc.
- MySQL 8 is on 127.0.0.1:3307 (user root, password = `DB_PASSWORD` from `backend/.env`).
  MySQL binaries: `C:\xampp\mysql\bin\mysql.exe`, `mysqldump.exe`. PHP: `C:\xampp\php\php.exe` (8.3).
- The lead's API server is on http://127.0.0.1:8080 with DB `iti_erp_test_qa2212z`.
  The lead's Vite dev server is on http://127.0.0.1:5173.
  **Do not stop, restart, or point tests at those two; do not modify `iti_erp_test_qa2212z`.**
  (Read-only GETs against 8080 are harmless but use your own clone for mutation.)

## Clone the baseline into your own disposable database

Pick your own DB name (must start with `iti_erp_test_qa`), e.g. `iti_erp_test_qa2212zcore`:

```powershell
$pw=(Get-Content backend\.env | Where-Object { $_ -match '^DB_PASSWORD=' }) -replace '^DB_PASSWORD=','; $env:MYSQL_PWD=$pw
$m='C:\xampp\mysql\bin\mysql.exe'
& $m --host=127.0.0.1 --port=3307 --user=root -e "DROP DATABASE IF EXISTS iti_erp_test_qa2212zcore; CREATE DATABASE iti_erp_test_qa2212zcore CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
& $m --host=127.0.0.1 --port=3307 --user=root --default-character-set=utf8mb4 iti_erp_test_qa2212zcore -e "source .qa_work/base-z.sql"
```

Re-run the DROP/CREATE + `source` any time you need to reset to the baseline fixture.

## Start your own API server (background job, keep job id)

```powershell
$env:APP_ENV='testing'; $env:DB_NAME='iti_erp_test_qa2212zcore'; $env:SMTP_HOST='smtp.test.local'; $env:SMTP_USERNAME='test@test.local'; $env:SMTP_PASSWORD='dummy'
& 'C:\xampp\php\php.exe' -S 127.0.0.1:8121 -t backend/public 2>&1 | ForEach-Object { "$(Get-Date -Format o) $_" } | Tee-Object -FilePath .qa_work\php-api-core.log
```

Use the `pwsh` tool with `run_in_background: true`; health check: `GET http://127.0.0.1:8121/api/health`
must show `"test_database":"<your db>"`. Use a unique port per group (see your prompt). Node `fetch` works fine in the sandbox.
PHP CLI commands need the same `$env:DB_NAME` / `$env:APP_ENV='testing'` set in the call.

## UX probes (UX-001, UX-003, UX-005, UX-006)

`powershell -File docs/qa/_source/cycle2_ux_run.ps1 -Case keyboard|reflow|browsers|performance` resets its own clone, builds the
frontend into `.qa_work/ux-dist` and serves build and API from a private Apache on port 8146 (`-DbName`, `-Port`, `-Dist`, `-Out`,
`-NoBuild`, `-NoReset` change that). The XAMPP configuration is only read. Run one case at a time: on an 8 GB computer two browser
runs together cause timeouts. `QA_SHOTS` sends screenshots elsewhere; `QA_LOAD_MINUTES` shortens the load for a trial only.

## Sandbox note

Node `spawnSync('php', …)` is blocked with `EPERM` in the default workspace sandbox. When a probe/suite launches PHP
fixture scripts from Node, retry that exact `pwsh` call with `sandbox_permissions: "danger-full-access"` and a one-line
justification. Do not "fix" the product or tests to avoid this. Plain `php` CLI calls from PowerShell work normally.

## Probe conventions (mirror docs/qa/_source/*.mjs probes)

- One probe script per group: `docs/qa/_source/cycle2_<group>_probe.mjs` (ESM, Node 22; `fetch` global).
- Evidence JSON: `ITI_ERP_QA_v1.0/execution_evidence/cycle2_<group>_run1.json` (the complete ACA/ADM rerun with ADM cases is `cycle2_acad_adm_run2.json`).
  Shape: `{ group, database, apiBase, generatedAt, checks: [{caseId, name, pass, detail}], summary: {total, passed, failed}, cases: {CASE-ID: {pass, evidence…}} }`.
- Every check records the `caseId` of the QA case it supports and enough detail (HTTP status, error code, ids) to be auditable.
- A case is Pass only when every required expectation in its `Expected Result` is directly asserted (not inferred from titles).
- Print `PASS|FAIL | CASE | check | detail` lines and finish with a summary; exit non-zero if any check fails.
- Never write to `ITI_ERP_QA_v1.0/ITI_ERP_Execution_Record_Cycle1_2026-12-22.xlsx` or the baseline workbook; the lead
  assembles the Cycle 2 workbook. Do not modify other groups' probe/evidence files. Do not commit.
- Do not edit `frontend/tests/*` or existing `docs/qa/_source/*` probes unless strictly required to fix a test bug in
  your own new probe. Prefer new files.

## If a case fails

1. Confirm it is a real product defect (not fixture/probe bug) by reading the handler/docs (`docs/API_CONTRACT.md`,
   `docs/ERROR_CODES.md`, `docs/CHANGELOG.md`, `backend/src/...`).
2. Fix the product code in the narrowest correct place, keeping the documented contract; run `php -l` on changed files.
3. Re-clone a fresh baseline DB, rerun your probe; also run a relevant existing regression suite such as
   `frontend/tests/e2e-api.mjs` on a fresh baseline clone if your change touches shared code (needs the env
   `API_BASE`, `FRONTEND_URL=http://127.0.0.1:5173`, `TEST_DB_NAME`, `TEST_DB_DISPOSABLE=1`,
   `TEST_PRINCIPAL_EMAIL=qa.principal@example.test`, `TEST_PRINCIPAL_PASSWORD=QaPrincipal#2026x`; note the e2e-api suite's
   Origin header uses FRONTEND_URL 5173 so your API server's `APP_ORIGIN` must stay the default `http://127.0.0.1:5173`
   for that regression — if you need a different APP_ORIGIN for a UI server, run the regression with the default one).
4. Record defect id `QA-C2-<n>` and before/after evidence. Prefer minimal diffs; no unrelated refactors.

## Final report from a subagent

Return: per-case status table (Pass/Fail/Blocked + one-line evidence), total probe checks passed/failed,
defects (id, symptom, root cause, fix files), files changed, how to rerun, and any caveat/remaining gap.
