# Admission / enrollment state separation — implementation plan

Status date: 16 December 2026

## Goal

Stop treating a local Principal approval as a confirmed CTS enrollment. Keep three facts separate:

1. **Admission decision (institute):** `PENDING` → `APPROVED` (shown as institute-approved), with
   `CORRECTION_REQUIRED`, `REJECTED`, `WITHDRAWN`, `CANCELLED` as the existing local exceptions.
2. **Enrollment lifecycle (institute):** `PROVISIONAL` when the Principal approves; `ACTIVE` only when
   SIDH verification and the official PRN are recorded; then `COMPLETED`, `WITHDRAWN` or `CANCELLED`.
3. **Official registration (observed DET/SIDH):** `NOT_TRACKED` → `DET_UPLOADED` (SRN issued) →
   `SIDH_VERIFIED` (PRN generated). `SENT_BACK` is a correction branch with the stage it came from.

`DET_UPLOADED` replaces the old `MIGRATED` code. `APPROVED` remains the stored local decision because
renaming it would not add information; every UI label and report calls it institute-approved/provisional.

## Transition matrix

| Current official status | Requested official status | Local requirement | Result |
|---|---|---|---|
| `NOT_TRACKED` | `DET_UPLOADED` | institute-approved, email, SRN | official stage advances; enrollment stays `PROVISIONAL` |
| `DET_UPLOADED` | `SIDH_VERIFIED` | institute-approved, email, SRN, PRN | enrollment `PROVISIONAL` → `ACTIVE`; confirmed timestamp/actor recorded |
| `DET_UPLOADED` | `SENT_BACK` | institute-approved, `return_stage` `DET` or `SIDH` | enrollment stays `PROVISIONAL`; correction flag is the portal status |
| `SENT_BACK` | `DET_UPLOADED` / `SIDH_VERIFIED` | same evidence as the normal move | retry after correction; never clears an issued SRN/PRN |
| `SIDH_VERIFIED` | `SIDH_VERIFIED` | official PRN retained | idempotent observation; no downgrade |

Skipping `DET_UPLOADED` and going directly from `NOT_TRACKED` to `SIDH_VERIFIED` is refused. A local
`CORRECTION_REQUIRED` is not the same event as DET/SIDH `SENT_BACK`. Existing `SENT_BACK` rows without
a recorded stage are backfilled as `UNKNOWN`; new returns must choose DET or SIDH.

## Database changes

- `admissions.portal_status`: `MIGRATED` → `DET_UPLOADED`.
- Add `admissions.portal_return_stage ENUM('DET','SIDH','UNKNOWN') NULL`.
- `admission_portal_history.portal_status`: same rename; add nullable `return_stage`.
- `enrollments.status`: add `PROVISIONAL`, default `PROVISIONAL`.
- Add nullable `enrollments.confirmed_at`, `confirmed_by` with FK to `users`.
- Add generated `live_student_id` for `PROVISIONAL`/`ACTIVE` and unique index; this prevents a trainee
  holding two live enrollments during the provisional window.
- Replace the open-enrollment check so `PROVISIONAL` requires all end fields to be NULL. Confirmed
  `ACTIVE`/`COMPLETED` must have `confirmed_at`.
- Add an additive, preview/apply migration `backend/bin/upgrade-admission-enrollment-states.php`.
  Backfill rules:
  - existing `ACTIVE` rows with both `SIDH_VERIFIED` and a non-empty PRN remain `ACTIVE`;
  - existing `ACTIVE` rows without that evidence become `PROVISIONAL`;
  - `COMPLETED`, `WITHDRAWN`, `CANCELLED` keep their lifecycle status;
  - confirmation time/actor come from the earliest verified portal history, then the admission's portal
    observation, then the enrollment timestamps; no invented PRN or verification is created;
  - historical `SENT_BACK` gets `UNKNOWN` because the original sender cannot be established.
- Update the fresh-install `schema.sql`, preflight checks, and deployment/upgrade documentation.

## Backend changes

- `AdmissionPortalPolicy`: implement the transition matrix, return-stage branch, and activation result.
- `AcademicAdmissionApi`:
  - approval inserts `PROVISIONAL`; fee-account opening remains available for provisional trainees;
  - SIDH verification with PRN activates the provisional enrollment in the same transaction and records
    `confirmed_at`/`confirmed_by`;
  - only `PROVISIONAL` or `ACTIVE` may be withdrawn/cancelled; provisional cannot be completed;
  - confirmed active enrollment is required before exam recording (existing gate retained);
  - batch close and trainee re-admission treat provisional as an open/live enrollment;
  - portal/list/detail responses include the return stage and confirmation fields.
- `sidh-sync.php`: accept `return_stage` for returned observations, pass it through the same policy, and
  activate on verified observations.
- `FeeApi` and fee reads: provisional is an open enrollment for opening/recovery, not an “ended” one.
- Dashboards, admission report and academic report: count `PROVISIONAL` separately from confirmed
  `ACTIVE`; replace the migration label with DET-uploaded; confirmed-enrollment conversion uses only
  confirmed active records.
- Student portal keeps showing a provisional current enrollment until it is confirmed or ended.

## Frontend changes

- Admissions labels and copy say “Institute approved” creates a provisional enrollment; confirmation
  happens only after SIDH verification/PRN.
- Portal update form offers DET uploaded, SIDH verified and sent back; sent back requires the source.
- Enrollment register shows lifecycle status, confirmation time/actor, and the official stage.
- Enrollment completion/ending form offers provisional and active records; completion is refused for
  provisional records.
- Fee-account form treats provisional as open, not ended/recovery.
- Home and report screens show provisional admissions separately from confirmed active enrollments.
- Status labels/colours add provisional and DET uploaded; remove the old migrated wording.

## Verification

- PHP lint on every changed PHP file.
- Fresh schema on a disposable test database; `schema-upgrade-check.php`.
- Migration test on an isolated copy of the pre-change test database: preview, apply, rerun idempotently,
  verify row counts, statuses, confirmation timestamps, foreign keys and constraints.
- API regression with new assertions:
  - approval creates `PROVISIONAL` and opens the fee account;
  - provisional exam recording is refused and cannot be completed;
  - DET upload needs SRN, SIDH verification needs PRN and prior DET upload;
  - sent-back requires its source and leaves the enrollment provisional;
  - successful SIDH verification activates it once, with confirmation actor/time;
  - confirmed enrollment can take exams and be completed; reports count provisional separately;
  - existing student, permission and UI suites pass.
- Build the production frontend, then package, deploy, back up the live database, apply the additive
  migration, sync files, and run read-only live health/API/bundle checks.

## Deployment order and rollback

1. Commit and push after all local tests pass.
2. Take and verify a live database backup.
3. Deploy code plus run the new additive migration; no fresh schema import and no data deletion.
4. Run live preflight and read-only smoke checks.
5. Rollback is the database backup plus the previous application package; never reverse-migrate live
   records by hand.
