# Database Structure

## Source and scope

`backend/database/schema.sql` is the **consolidated fresh-install DDL** for MySQL/MariaDB. It contains **67 tables**: 15 authentication/access, 6 institute and core masters, 6 academic calendar and structure, 12 student/admission/enrollment, 5 examination/certificate, 22 fee/global-fee, and 1 schema-metadata table. It is not a migration: existing databases must be upgraded with the confirmation-gated scripts in `backend/bin/` (see [DEPLOYMENT.md](../DEPLOYMENT.md), section 6). Changes after the frozen `baseline.sql` (19 December 2026) are numbered files in [migrations](../backend/database/migrations/README.md), recorded in `schema_migrations`; CI checks that the baseline plus migrations equals `schema.sql`.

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

### Authentication and access (15 tables)

| Table | Purpose |
|---|---|
| `users` | Global login identity, password hash, activation, first-institute setup authorization, `must_change_password`, `auth_version` |
| `roles` | Fixed `PRINCIPAL`, `ADMINISTRATOR` and `STUDENT` |
| `user_institute_roles` | Membership and role history per institute |
| `user_institute_permissions` | Per-membership permission grants and revocations |
| `auth_sessions` | Hashed session token, expiry and revocation |
| `password_reset_tokens` | Hashed invitation and password-reset tokens |
| `pending_principal_changes` | Pending Principal handover |
| `pending_principal_permissions` | Permissions applied atomically at handover |
| `auth_login_attempts` | Rate-limit history using a privacy-preserving identifier hash |
| `auth_password_reset_attempts` | Forgot-password request throttling history |
| `email_outbox` | Queued emails (`PASSWORD_RESET`, `STUDENT_ACTIVATION`, `PRINCIPAL_INVITATION`, `FEE_REMINDER`) and SMS or WhatsApp fee reminders (`FEE_REMINDER_SMS`, `FEE_REMINDER_WHATSAPP`) and notices and other messages (`CUSTOM_EMAIL`, `CUSTOM_SMS`, `CUSTOM_WHATSAPP`), delivered by the outbox worker |
| `institute_message_senders` | The college's own SMS and WhatsApp accounts, with encrypted keys |
| `institute_message_types` | The college's saved messages other than fee reminders: title and text, with the DLT message ID for SMS and the Meta template for WhatsApp |
| `institute_mailboxes` | The college's own mailbox, with an encrypted password |
| `auth_audit_logs` | Security and sensitive-action audit; `record_type` and `record_id` name the record (entries before 23 December 2026 have none) |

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

### Student, admission and enrollment (12 tables)

| Table | Purpose |
|---|---|
| `students` | Institute-scoped trainee identity, contact, address, Aadhaar (encrypted), APAAR and consent, SIDH category, Bihar reservation category/domicile |
| `student_portal_audit_logs` | Student-portal read audit trail |
| `student_qualifications` | One qualification record per level (six levels) |
| `student_qualification_history` | Append-only qualification add/correct/remove/restore |
| `certificate_issuing_authorities` | Institute certificate-issuing authorities |
| `bulk_operations` | Bulk import/payment/waiver/refund operation headers |
| `bulk_operation_items` | Per-row status, input, result and error for bulk operations |
| `admissions` | Admission application, local status, official registration stage/return source, SRN/PRN, undertaking and declaration. `old_record` marks one entered from the old admission file; only such a trainee may have an empty birth date, gender, mother name, category, disability or EWS answer |
| `admission_review_history` | Local decisions and resubmission resets |
| `admission_portal_history` | Append-only DET/SIDH observations |
| `sidh_sync_log` | Trusted CLI SIDH sync run history |
| `enrollments` | One provisional/active enrollment per student; confirmation timestamp and actor; completion/withdrawal/cancellation |

### Examination and certificate (5 tables)

| Table | Purpose |
|---|---|
| `student_exam_attempts` | Main/supplementary attempt per enrollment and course year |
| `student_exam_subject_results` | Paper/subject outcomes for an attempt |
| `student_exam_result_corrections` | Before/after snapshots for authorised corrections |
| `student_certificates` | NOT_ISSUED/ISSUED NTC record, official and draft fields |
| `student_certificate_corrections` | Before/after values and reason of every change to an issued certificate |

### Fee management and global fees (22 tables)

`fee_heads`, `fee_structures`, `fee_structure_items`, `student_fee_accounts`, `student_fee_charges`, `student_fee_charge_adjustments`, `fee_extra_charges`, `cash_drawer_sessions`, `fee_payments`, `fee_payment_allocations`, `fee_due_updates`, `fee_receipts`, `fee_concessions`, `fee_waivers`, `fee_waiver_allocations`, `fee_refunds`, `fee_refund_allocations`, `fee_payment_reversals`, `cash_drawer_movements`, `student_fee_ledger_entries`, `global_fee_heads`, `global_fees`.

Refunds are checked against verified net refundable account credit and recorded in the ledger; `fee_refund_allocations` links each paid refund back to the charges it was paid from so charge-level collectable balances reconcile with the ledger after later payment reversals.

`fee_extra_charges` holds staff requests for one-off charges outside the fee structure and the Principal's decision; an approved request posts a normal `student_fee_charges` row and ledger entry. `fee_payments.agreed_due_date` stores the due date immediately after that payment. Fee reminders use it for the latest posted payment; rows created before this column existed fall back to the due-date history. `fee_due_updates.change_source` includes `EXTRA_CHARGE`. `global_fee_heads` and `global_fees` hold the shared DGT-category fees copied into an institute's session fee structure; they are not tenant data.

### Schema metadata (1 table)

| Table | Purpose |
|---|---|
| `schema_migrations` | Applied upgrade names, read by the migration runner and schema parity checks |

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

A trainee may have historical admissions, but only one live enrollment (`PROVISIONAL` or `ACTIVE`). Both states count as live for duplicate/re-admission checks; completed, withdrawn and cancelled are historical. A fee account is created once per enrollment and is never reopened; a later recovery uses the same account.

## Important constraints

- `institutes.mis_code` is unique and immutable after setup.
- `(academic_session_id, training_pattern)` is unique on `academic_intakes`.
- `(institute_id, itsu_register_id, academic_intake_id)` is unique on `batches`.
- `students.mobile_number` and `students.email` are unique when present; `admissions.state_registration_number` and `prn` are unique when present.
- `students.uid_hash` enforces the per-institute Aadhaar duplicate check (`institute_id, uid_hash`); `uid_cipher` and `uid_last4` support masked display. `bank_account_cipher` and `bank_account_last4` do the same for the bank account.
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

Existing databases: later schema changes are the numbered files in `backend/database/migrations`, applied with
`php backend/bin/migrate.php` after a backup ([DEPLOYMENT.md](../DEPLOYMENT.md), section 6). `schema-upgrade-check.php`
reports what its checks know is missing; it is a guide, not a complete column-by-column diff.

## Removed structures

The current schema deliberately omits:

- the imported-admission-list table (`admission_import_rows`) and its API;
- the legacy `role_permissions` table;
- the batch seat-matrix columns and screen;
- `itsu_register.instructor_name`;
- per-mapping ITSU approval columns.

These were retired by dated owner decisions; the corresponding upgrade scripts remove them from old databases. Do not reintroduce them without a new approved decision recorded in `docs/OPEN_DECISIONS.md` and `docs/CHANGELOG.md`.
