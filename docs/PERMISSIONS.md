# Permissions

## Model

Every permission is stored per institute membership in `user_institute_permissions`. Role names identify authority but do not grant access by themselves. A grant in one institute never applies in another.

`backend/src/Core/PermissionPolicy.php` defines three role catalogues:

- `ADMINISTRATOR` — the operational permissions an Administrator may hold.
- `PRINCIPAL_ONLY` — actions that only a Principal membership may hold.
- `STUDENT` — the portal reads a Student membership may hold.

`PermissionPolicy::effective()` intersects a membership's grants with the catalogue for its role. An Administrator can never obtain a Principal-only action, even if a row is inserted directly. Existing Principal grants are mapped through the compatibility table below, so older memberships do not need a mandatory migration.

## Administrator permissions

| Permission | Allows |
|---|---|
| `institute.view` | Read the institute profile, core masters, units, ITSU, academic records, admissions, exams and fee registers |
| `institute.manage` | Edit the ordinary institute profile (MIS code stays immutable) |
| `admission.view` | Read admissions and the full admission detail |
| `admission.manage` | Create/edit admissions, request correction, resubmit, record a missing email |
| `admission.portal` | Record the observed DET/SIDH status, reference and PRN |
| `batch.manage` | Create batches and course-year plans, change training dates |
| `examination.view` | Read exam records and certificate records |
| `examination.manage` | Record attempts, subject results and draft certificate details |
| `fees.view` | Read fee structures, accounts, ledger and registers |
| `fees.manage` | Draft fee structures, collect payments, open/close drawers, request waivers/refunds/reversals, execute an approved refund/reversal |
| `fees.assign` | Open a fee account and post its charges for an approved enrollment in `PROVISIONAL` or `ACTIVE` state (normal fee assignment only; recovery of an ended enrollment stays with the Principal) |
| `student.accounts.manage` | Create a student portal login for an approved admission and send its activation link again |
| `messages.bulk` | Send a fee reminder or other message to a whole session and trade; it also needs `fees.manage` or `admission.manage` |

Student portal reads each require their matching membership grant: `student.profile.view`, `student.admission.view`, `student.fee_account.view`, `student.exam_results.view`, `student.certificate.view`, or `student.payment_history.view`. A `STUDENT` role alone does not grant these reads.

## Principal-only permissions

| Permission | Allows |
|---|---|
| `users.manage` | Create/edit/revoke Administrator and Student memberships, manage grants, invite or replace the Principal |
| `units.manage` | Record affiliation orders, activate/deactivate ITSU, record affiliation changes |
| `batch.status` | Move a batch through its lifecycle |
| `admission.review` | Approve/reject/withdraw/cancel admissions, end enrollments, read full Aadhaar |
| `examination.correct` | Correct the latest exam result with history (asks for the password) |
| `certificate.issue` | Issue the official NTC record and correct issued details with a reason |
| `fees.approve` | Approve fee-structure activation, waivers, adjustments, refunds and reversals |
| `fees.sensitive` | Fee heads, manual charge/cash adjustments, due-date changes, account closing/reopening, month closing and recovery openings after an enrollment ended. Normal fee assignment is now the separately grantable `fees.assign` permission. |

## Compatibility mapping for existing Principal grants

`PermissionPolicy::LEGACY` keeps older Principal memberships working without a mandatory migration. When a Principal membership already holds the broader legacy grant, it also receives the newer, more specific action:

| Existing Principal grant | Also grants |
|---|---|
| `institute.manage` | `units.manage`, `batch.manage`, `batch.status` |
| `admission.review` | `admission.portal` |
| `examination.manage` | `examination.correct` |
| `fees.manage` | `fees.sensitive` |
| `fees.sensitive` | `fees.assign` |
| `users.manage` | `student.accounts.manage`, `messages.bulk` |

This expansion applies only to `PRINCIPAL` memberships. An Administrator's grants are intersected with the operational list and never expand into a Principal-only action.

## Key boundaries

- **Principal invitation and replacement:** only a Principal membership with `users.manage` can invite or replace the Principal. `users.manage` is Principal-only, so an Administrator cannot perform this action. The initial bootstrap invitation is a trusted CLI operation (`invite-principal.php`).
- **One Administrator per institute:** the Principal must revoke the active Administrator before creating a replacement (`ADMINISTRATOR_ALREADY_ACTIVE`).
- **No permanent delete, with two scoped exceptions:** no role has a general delete permission; deactivate or end records instead. Two records may be permanently removed before they are in use: a `DRAFT` fee structure (`fees.manage`) and an unreferenced certificate issuing authority (`institute.manage`). Activated or referenced records are always kept as history.
- **No role bypass:** an operation grant does not imply its view grant. An Administrator needs both (for example `fees.view` and `fees.manage`); the backend checks each endpoint independently. The permission picker adds the matching view when an operation is selected: `admission.manage`/`admission.portal`/`admission.review`/`student.accounts.manage` → `admission.view`, `examination.manage`/`examination.correct`/`certificate.issue` → `examination.view`, and `fees.manage`/`fees.assign`/`fees.approve`/`fees.sensitive` → `fees.view`.
- **Fee assignment can be delegated:** the Principal can tick **Assign student fee accounts** (`fees.assign`) in the Administrator permissions dialog. That grant lets the Administrator open a normal fee account (approved enrollment in `PROVISIONAL`/`ACTIVE` state) and nothing else sensitive. It does not include `fees.sensitive`: due-date changes, closures/reopenings, fee heads, manual adjustments, month closing and recovery after an enrollment ended remain Principal-only. Recovery without it is refused with `FEE_ACCOUNT_RECOVERY_PRINCIPAL_ONLY`.
- **Other sensitive fee actions:** an Administrator without `fees.sensitive` may collect a payment and set the account's first due date; once a due date exists, the Administrator cannot move it (`DUE_DATE_CHANGE_FORBIDDEN`). Only `fees.sensitive` (Principal) moves an existing due date or closes/reopens the account.
- **Aadhaar and bank account:** full-number read requires `admission.review` (Principal) and a recent password confirmation, and is audited. Everyone else sees the last four digits; lists include neither.
- **AITT attendance relaxation:** only the Principal may record an attendance relaxation for a main attempt of a regular trainee below 80%; another role supplying a reason is refused with `RELAXATION_PRINCIPAL_ONLY`.
- **Domain-scoped reports and registers:** the academic report and the batch register require `institute.view`, and each admission-derived count is included only when the caller also holds `admission.view`. Other report sections need their own domain grant (`examination.view` or `certificate.issue`). The audit report hides fee, exam and certificate events, including bulk fee starts and student-portal views of those domains, unless the caller holds the matching domain grant. An enrollment reopened after a result correction follows the exam grant.

## Route-to-permission map

| Area | Read | Write / action |
|---|---|---|
| Institute profile | `institute.view` | `institute.manage` |
| Memberships and grants | `users.manage` | `users.manage` (Principal-only) |
| Trade units and ITSU | `institute.view` | `units.manage` (Principal-only) |
| Batches | `institute.view` | `batch.manage`; lifecycle `batch.status` (Principal-only) |
| Course years and dates | `institute.view` | `batch.manage` |
| Academic sessions / intakes / history | `institute.view` | CLI only; no HTTP write |
| Admission lists and detail | `admission.view` | `admission.manage` (create/edit/resubmit/email) |
| Old admission file (check and save) | — | `admission.manage` and `admission.review` (Principal-only) |
| Admission decision and enrollment status | `admission.review` | `admission.review` (Principal-only) |
| Admission portal status / PRN | `admission.view` | `admission.portal` |
| Full Aadhaar, full bank account | `admission.review` | — |
| Exam records | `examination.view` | `examination.manage`; corrections `examination.correct` (Principal-only) |
| Certificate | `examination.view` | Draft `examination.manage`; issue `certificate.issue` (Principal-only) |
| Fee reads | `fees.view` | — |
| Fee collection and requests | `fees.view` | `fees.manage` |
| Normal fee assignment (approved provisional/active enrollment) | `fees.view` | `fees.assign` (Principal may grant it to the Administrator) |
| Fee approvals | `fees.approve` | `fees.approve` (Principal-only) |
| Fee heads, recovery openings, account close/reopen, due dates, month closing | `fees.view` | `fees.sensitive` (Principal-only) |
| Academic report | `institute.view`; domain sections also need `admission.view`, `examination.view`, or `certificate.issue` | — |
| Audit report | `users.manage`; fee/exam/certificate rows need the matching grant | — |

## Verification note

The permission policy is enforced in the backend (`InstituteAuthorizer`, module handlers) and reflected in `/api/me`. The frontend only uses `/api/me` for display; it is never the authorization boundary. Historical permission test counts are recorded in `docs/MASTER_BLUEPRINT.md` and are point-in-time results, not a guarantee about the current build.
