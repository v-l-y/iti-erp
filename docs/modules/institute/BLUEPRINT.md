# Institute Setup and Core Masters — Blueprint

## Scope

This module covers the creation of an institute, its profile, its memberships and permissions, and the core masters that every academic record depends on: global CTS trades and shifts, institute trade units, trade-unit affiliation history and ITSU registrations.

It does not cover batches, admissions, examinations or fees; those are separate modules that consume these records.

## Data model

| Table | Purpose |
|---|---|
| `institutes` | Institute profile, unique ITI MIS code and status |
| `users` | Global login identity, password hash, activation and first-institute setup authorization |
| `roles` | Fixed `PRINCIPAL`, `ADMINISTRATOR` and `STUDENT` roles |
| `user_institute_roles` | Per-institute membership and role history |
| `user_institute_permissions` | Per-membership permission grants and revocations |
| `cts_trades` | Global CTS trade master, including DGT code, duration, unit strength and entry rules |
| `shifts` | Global shift master |
| `trade_units` | Institute trade unit, unit number, affiliation status/order and active/inactive status |
| `trade_unit_affiliation_history` | Append-only affiliation changes with reason and actor |
| `itsu_register` | Active mapping of institute trade unit, shift and DST affiliation |

The DDL is in `backend/database/schema.sql`. The reference catalogue is in `docs/DATABASE.md`.

## Business rules

### Institute creation and profile

- The only institute-creation path is the one-time first-institute setup: a verified, trusted-invited Principal candidate with an unconsumed 24-hour authorization creates their first institute. Creating the institute, granting `PRINCIPAL` membership and consuming the authorization are atomic; the account must not already hold a Principal membership (`BOOTSTRAP_ALREADY_USED`). No API creates an additional institute for an existing Principal in the current implementation; that is not documented as available.
- The ITI MIS code is required, unique and read-only after setup (`MIS_CODE_READ_ONLY`, `MIS_CODE_EXISTS`).
- Institute profile reads require `institute.view`; ordinary profile edits require `institute.manage`.
- There is **no permanent delete** for an institute or any core record. Deactivate instead.

### Global masters

- CTS trades and shifts are shared across all institutes and are maintained by a trusted operator through `backend/bin/global-master.php`.
- The institute UI reads global trades and shifts; it does not create, edit or delete them.
- Trades and shifts may be set `INACTIVE` and later reactivated. Inactive trades or shifts cannot be used for new ITSU mappings or batches; existing records remain readable.
- A trade's DGT entry rules (qualification level, subject condition, minimum age, optional maximum age, syllabus text) are master data. Admissions are refused with `TRADE_ENTRY_RULES_MISSING` until required entry rules are recorded.
- The master keeps no separate official-reference column; sources are recorded in `backend/README.md`.

### Trade units and ITSU

- A trade unit belongs to one institute and one CTS trade. The unit number is unique within the institute (`TRADE_UNIT_EXISTS`).
- `affiliation_status` is `PENDING`, `AFFILIATED`, `SUSPENDED` or `DEAFFILIATED`. Only `AFFILIATED` with an order number is eligible for ITSU creation, batch creation/activation and admission (`AFFILIATION_REQUIRED`, `TRADE_UNIT_NOT_ELIGIBLE`).
- Every affiliation change requires a reason and writes `trade_unit_affiliation_history` plus an audit entry (`AFFILIATION_UNCHANGED` when there is no change).
- An ITSU registration maps one active, affiliated trade unit to one active shift. The dual-mode answer on an admission must match the ITSU's `is_dst_affiliated` value (`DUAL_MODE_MISMATCH`).
- DGT [Affiliation Norms 2025](https://dgt.gov.in/en/node/3975) paras 2.1(iii) and 4.3, and the de-affiliation order dated 30.04.2026, permit third-shift training only under the Dual System of Training. Creating or reactivating an ITSU for shift number 3 with `is_dst_affiliated = 0` is refused (`422 THIRD_SHIFT_DST_ONLY`). A legacy active non-DST shift-3 row remains readable but cannot be used for a new batch/activation or admission. The ITSU form says this beside the DST field. DGT's base-unit cap, MoU register/expiry and minimum-trade rules are Open Decision 16 and not yet enforced.
- ITSU and trade-unit records are deactivated, never deleted. Deactivation retains historical batches and admissions.
- There is no separate unit-shift approval step, no seat-matrix entry, and no instructor/IPRN eligibility. Both were removed from the current Private ITI ERP scope.

### Membership and permissions

- Every account has one global login identity and may hold independent memberships in multiple institutes.
- A membership has exactly one active role: `PRINCIPAL`, `ADMINISTRATOR` or `STUDENT`. Roles identify authority but do not grant permissions; access requires an explicit grant on that membership.
- A newly created Administrator has `must_change_password = TRUE`; all authenticated routes except password change and logout are blocked until the password is replaced.
- An institute may have at most one active Administrator. The Principal must revoke the active Administrator before creating a replacement.
- Only the Principal (`users.manage`, Principal-only) can create/edit/revoke Administrator memberships, update permissions or revoke an active Student membership, invite or replace the Principal, and manage institute-scoped grants. An Administrator cannot obtain Principal-only authority through a grant.
- Revoking a Student membership blocks the student portal immediately through the active-membership checks and cancels a still-pending activation invitation. The `students.user_id` link is kept for history and audit.
- For the full permission catalogue, see `docs/PERMISSIONS.md`.

## API routes

All routes are under `/api` and require an authenticated session unless stated otherwise.

| Method | Path | Permission |
|---|---|---|
| POST | `/api/institutes/initial` | First-institute setup authorization |
| GET | `/api/institutes/{id}` | `institute.view` |
| POST | `/api/institutes/{id}` | `institute.manage` |
| GET | `/api/institutes/{id}/memberships` | `users.manage` |
| POST | `/api/institutes/{id}/memberships` | `users.manage` (Principal-only) |
| GET/POST | `/api/institutes/{id}/memberships/{membershipId}/permissions` | `users.manage` (Principal-only) |
| POST | `/api/institutes/{id}/memberships/{membershipId}/revoke` | `users.manage` (Principal-only) |
| POST | `/api/institutes/{id}/principal-invitations` | `users.manage` (Principal-only) |
| GET | `/api/master/cts-trades?institute_id={id}` | `institute.view` |
| GET | `/api/master/shifts?institute_id={id}` | `institute.view` |
| GET/POST | `/api/institutes/{id}/trade-units` | `institute.view` / `units.manage` |
| POST | `/api/institutes/{id}/trade-units/{unitId}/status` | `units.manage` |
| POST | `/api/institutes/{id}/trade-units/{unitId}/affiliation` | `units.manage` |
| GET | `/api/institutes/{id}/trade-units/{unitId}/affiliation-history` | `institute.view` |
| GET/POST | `/api/institutes/{id}/itsu` | `institute.view` / `units.manage` |
| POST | `/api/institutes/{id}/itsu/{itsuId}/status` | `units.manage` |

## Failure and control paths

- `FORBIDDEN` when the membership lacks the required grant.
- `MIS_CODE_EXISTS` and `MIS_CODE_READ_ONLY` for profile conflicts.
- `AFFILIATION_REQUIRED` and `TRADE_UNIT_NOT_ELIGIBLE` for unaffiliated or inactive units.
- `ITSU_EXISTS` and `ITSU_NOT_ELIGIBLE` for duplicate or invalid mappings.
- `THIRD_SHIFT_DST_ONLY` when shift number 3 is created or reactivated without DST affiliation, or a legacy non-DST shift-3 mapping is used for a batch or admission.
- `DUAL_MODE_MISMATCH` when the admission's dual-mode answer disagrees with the ITSU.
- `ADMINISTRATOR_ALREADY_ACTIVE`, `MEMBERSHIP_NOT_FOUND`, `SELF_REVOCATION_DENIED` and `PRINCIPAL_REVOCATION_DENIED` for membership transitions.

## Open items

- No official mapping exists between the two "Admission type" values and a State quota, district or open seat; trainee type and reservation category stay independent and no quota is derived (project decision 6 December 2026, `docs/OPEN_DECISIONS.md`).
- Trade-wise PwD eligibility is not enforced because no official mapping to the four SIDH PwD categories was found.
- Cross-institute identity matching for Aadhaar is not enforced; mobile and email are unique when recorded. A future check is a logged soft check at the multi-institute/DET level, never a hard block at one ITI (project decision 6 December 2026).
