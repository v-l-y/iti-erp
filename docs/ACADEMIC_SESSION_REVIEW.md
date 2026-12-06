# Academic Session implementation and local review

**Point-in-time record:** this review describes the 2 December 2026 verification run. Counts and test paths below are historical; the test scripts are not kept in the repository (recreate them temporarily from Git history as described in `backend/README.md`). For current policy, see `docs/MASTER_BLUEPRINT.md`.

Date: 2 December 2026

## Plan and resulting behavior

| Layer | Implemented change |
| --- | --- |
| Schema | New `academic_sessions` with unique year/code; required Intake FK; unique session/pattern; duplicate admission code removed |
| Upgrade | Local-only explicit year/code mappings, preview, conflict refusal, resumable DDL, preserved IDs/dates/history |
| Backend | Trusted session CLI; intake CLI resolves parent; institute-authorized read API; batch/admission/enrollment/course-year queries use the master |
| Validation | Submitted admission code must match its linked master for every year; existing age/date/seat/affiliation checks retained |
| Frontend | Read-only Academic Sessions tab under Academic Intake; linked intake code; duration/pattern display labels; admission and correction code read-only |
| Search | Batch register search includes its displayed session range |

Dates, effective calendar amendments, intake history, course-year history, batch identifiers and ITSU links keep their existing structure. API fields `dgt_session` and `dgt_session_code` remain derived aliases, not stored duplicates. Official codes are not calculated from years. Existing session master records have no CLI edit/delete operation.

## Fresh verification

| Check | Result |
| --- | --- |
| Fresh consolidated schema on MariaDB 10.4.32 | PASS |
| Schema preflight | PASS |
| API workflow regression, including session authorization, read-only API and wrong-code rejection | 176/176 PASS |
| Real installed Chrome workflow, headed; session list, intake code, one-year batch label, admission through certificate | 24/24 PASS |
| Browser console errors / API 5xx in final browser run | None |
| Populated legacy-schema migration; missing/conflicting mapping refusal, preview, preserved data, constraints and rerun | 20/20 PASS |
| Display labels: one year, two years, both six-month patterns and missing values | 6/6 PASS |
| Targeted Chrome checks: derived batch-range search and read-only correction code | 2/2 PASS |
| PHP lint | All 60 files present at that date PASS (the repository now contains 70 PHP files under `backend/`) |
| Frontend production build | PASS |
| Diff whitespace (respecting the existing README CRLF format) | PASS |

The first API run exposed a missing outer route registration; it was fixed before the passing regression run. The first browser run stopped in the existing picker typing helper after the admission/payment steps. Its captured form was open and no console/API errors were reported. The helper now fills a search term atomically rather than clearing and typing character by character; the complete subsequent browser run passed.

## Review and environment boundary

Reviewed schema relationships, query consumers, compatibility aliases, server validation, permissions, migration failure/retry paths, UI read-only behavior and search. No unresolved material finding was identified in this change after the fixes and checks above.

The configured original XAMPP server at 127.0.0.1:3307 was stopped. Starting it failed because its data folder was not writable. It was not migrated. Verification used a separate local MariaDB instance on 127.0.0.1:3311 with a fresh `iti_erp_test` database and uniquely named migration fixtures. `backend/.env` was not changed. The PHP development server on :8080 uses process-level overrides for that isolated instance; Vite runs on :5173. Do not point the new code at the old schema until the documented backed-up upgrade has been applied.

No production database, deployment, Git commit or GitHub push was performed.
