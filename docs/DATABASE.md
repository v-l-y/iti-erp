# Database Structure

## Source and scope

`backend/database/schema.sql` is the **consolidated fresh-install DDL** for MySQL/MariaDB. It contains **50 tables** (17 of them fee tables). It is not a migration: existing databases must be upgraded with the confirmation-gated scripts in `backend/bin/` (see [DEPLOYMENT.md](../DEPLOYMENT.md), section 6).

This document is a map, not a replacement for the DDL. Column types, enums, checks and foreign keys are authoritative in `schema.sql`.

## Conventions

- Engine `InnoDB`, charset `utf8mb4`, collation `utf8mb4_unicode_ci`.
- Every operational row is institute-scoped through `institute_id` where applicable, with composite tenant foreign keys.
- Timestamps are stored in UTC (the API sets the session time zone to `+00:00`); the UI renders them in `Asia/Kolkata`.
- Financial amounts use fixed-precision `DECIMAL`, never floating point.
- Business records are not permanently deleted. Use status transitions (for example `INACTIVE`, `CANCELLED`, `WITHDRAWN`, `VOID`) and append-only histories. The API exposes no permanent-delete permission.
- Posted financial records are append-only in substance: correct with adjustments, waivers, refunds or reversals, never by overwriting posted evidence.
- Audit and history tables are append-only.

## Table groups

### Authentication and access (10 tables)

| Table | Purpose |
|---|---|
| `users` | Global login identity, password hash, activation, first-institute setup authorization, `must_change_password`, `auth_version` |
| `roles` | Fixed `PRINCIPAL` and `ADMINISTRATOR` |
| `user_institute_roles` | Membership and role history per institute |
| `user_institute_permissions` | Per-membership permission grants and revocations |
| `auth_sessions` | Hashed session token, expiry and revocation |
| `password_reset_tokens` | Hashed invitation and password-reset tokens |
| `pending_principal_changes` | Pending Principal handover |
| `pending_principal_permissions` | Permissions applied atomically at handover |
| `auth_login_attempts` | Rate-limit history using a privacy-preserving identifier hash |
| `auth_audit_logs` | Security and sensitive-action audit |

### Institute and core masters (6 tables)

| Table | Purpose |
|---|---|
| `institutes` | Institute profile, unique MIS code and status |
| `cts_trades` | Global CTS trade master, duration, unit strength and DGT entry rules |
| `shifts` | Global shift master |
| `trade_units` | Institute trade unit and affiliation status/order |
| `trade_unit_affiliation_history` | Append-only affiliation changes |
| `itsu_register` | Active trade-unit + shift mapping, DST-affiliation flag |

### Academic calendar and structure (6 tables)

| Table | Purpose |
|---|---|
| `academic_sessions` | Official DGT session year and session code |
| `academic_intakes` | Session + training pattern with admission/training dates |
| `academic_intake_date_history` | Append-only calendar amendments |
| `batches` | Institute batch linked to one ITSU and one intake |
| `batch_course_years` | Course-year training plan |
| `batch_course_year_date_history` | Append-only training-date changes |

### Student, admission and enrollment (7 tables)

| Table | Purpose |
|---|---|
| `students` | Institute-scoped trainee identity, contact, address, Aadhaar (encrypted), APAAR and consent, SIDH category, Bihar reservation category/domicile |
| `student_qualifications` | Up to five qualification records per trainee |
| `student_qualification_history` | Append-only qualification add/correct/remove/restore |
| `admissions` | Admission application, status, portal status, SRN/PRN, undertaking and declaration |
| `admission_review_history` | Local decisions and resubmission resets |
| `admission_portal_history` | Append-only DET/SIDH observations |
| `enrollments` | One enrollment per admission; one active enrollment per student |

### Examination and certificate (4 tables)

| Table | Purpose |
|---|---|
| `student_exam_attempts` | Main/supplementary attempt per enrollment and course year |
| `student_exam_subject_results` | Paper/subject outcomes for an attempt |
| `student_exam_result_corrections` | Before/after snapshots for authorised corrections |
| `student_certificates` | NOT_ISSUED/ISSUED NTC record, official and draft fields |

### Fee management (17 tables)

`fee_heads`, `fee_structures`, `fee_structure_items`, `student_fee_accounts`, `student_fee_charges`, `student_fee_charge_adjustments`, `cash_drawer_sessions`, `fee_payments`, `fee_payment_allocations`, `fee_due_updates`, `fee_receipts`, `fee_waivers`, `fee_waiver_allocations`, `fee_refunds`, `fee_payment_reversals`, `cash_drawer_movements`, `student_fee_ledger_entries`.

The earlier 18-table draft is superseded; `fee_refund_allocations` is intentionally omitted because refunds are checked against verified net refundable account credit and recorded in the ledger.

## Key relationships

```text
institutes 1---* user_institute_roles *---1 users
institutes 1---* trade_units *---1 cts_trades
trade_units 1---* itsu_register *---1 shifts
academic_sessions 1---* academic_intakes
academic_intakes 1---* batches
itsu_register 1---* batches
batches 1---* batch_course_years
students 1---* admissions *---1 batches
admissions 1---1 enrollments
enrollments 1---* student_exam_attempts 1---* student_exam_subject_results
enrollments 1---1 student_certificates
enrollments 1---1 student_fee_accounts
student_fee_accounts 1---* student_fee_charges / fee_payments / fee_waivers / fee_refunds / fee_payment_reversals
student_fee_accounts 1---* student_fee_ledger_entries
```

A trainee may have historical admissions, but only one active enrollment. A fee account is created once per enrollment and is never reopened; a later recovery uses the same account.

## Important constraints

- `institutes.mis_code` is unique and immutable after setup.
- `(academic_session_id, training_pattern)` is unique on `academic_intakes`.
- `(institute_id, itsu_register_id, academic_intake_id)` is unique on `batches`.
- `students.mobile_number` and `students.email` are unique when present; `admissions.state_registration_number` and `prn` are unique when present.
- `students.uid_hash` enforces the per-institute Aadhaar duplicate check (`institute_id, uid_hash`); `uid_cipher` and `uid_last4` support masked display.
- `students.state_reservation_category` is `UR`, `EWS`, `BC`, `EBC`, `RCG`, `SC` or `ST`; a CHECK requires `bihar_domicile` when it is set, allows `RCG` only for female trainees, requires `SC`/`ST` agreement with the SIDH category, and requires `EWS` to be `GENERAL` with EWS `TRUE`.
- `student_certificates.certificate_number` is unique across every institute when issued.
- Fee idempotency: `(institute_id, idempotency_key)` is unique on `fee_payments`.

## Setup and upgrade scripts

Setup (fresh, empty database only):

```sh
php backend/bin/create-db.php
php backend/bin/apply-schema.php
php backend/bin/schema-upgrade-check.php
```

Upgrade scripts (existing databases; always back up and preview first):

`upgrade-auth-schema.php`, `upgrade-admission-schema.php`, `upgrade-batch-schema.php`, `upgrade-fee-schema.php`, `upgrade-itsu-schema.php`, `upgrade-regulatory-schema.php`, `upgrade-affiliation-history-schema.php`, `upgrade-remove-admission-import.php`, `upgrade-remove-role-permissions.php`, `upgrade-administrator-policy.php`, `upgrade-certificate-drafts.php`, `upgrade-academic-sessions.php`, `upgrade-course-year-intakes.php`, `upgrade-trade-entry-text.php`, `upgrade-admission-official-fields.php`, `upgrade-fee-account-recovery.php`, `upgrade-remove-itsu-instructor.php`, `upgrade-admission-srn-optional.php`, `upgrade-admission-form-baseline.php`, `upgrade-admission-review-fixes.php`, `upgrade-bihar-reservation.php`.

The order in which to run them is in [DEPLOYMENT.md](../DEPLOYMENT.md), section 6. `schema-upgrade-check.php` reports what is missing; run only the scripts it names.

## Removed structures

The current schema deliberately omits:

- the imported-admission-list table (`admission_import_rows`) and its API;
- the legacy `role_permissions` table;
- the batch seat-matrix columns and screen;
- `itsu_register.instructor_name`;
- per-mapping ITSU approval columns.

These were retired by dated owner decisions; the corresponding upgrade scripts remove them from old databases. Do not reintroduce them without a new approved decision recorded in `docs/OPEN_DECISIONS.md` and `docs/CHANGELOG.md`.
