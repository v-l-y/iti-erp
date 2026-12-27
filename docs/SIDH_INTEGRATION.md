# SIDH / DET Integration

## Scope

The ERP tracks the institute's **Bihar DET / SIDH** portal work. It does not upload to, log in to, or automate the State or central portal. Portal actions are performed by institute staff outside the ERP; the ERP records the observed state and official references so the local register matches the portal.

## Trusted pull sync (CLI)

`php backend/bin/sidh-sync.php` is a trusted server-shell tool that can pull observed portal statuses from the SIDH API configured with `SIDH_API_*` (see `backend/.env.example`). It is a read/status sync only: it never uploads an admission, logs in to the portal or generates SRN/PRN values. Use `--test` to check the connection, `--dry-run` to preview without writing sync-log, audit or portal-history rows, `--srn=<SRN>` for one admission, or `--institute-id=<id>` when `SIDH_API_INSTITUTE_CODE` is not set. Every non-dry run writes `sidh_sync_log`, and pulled records pass the same `DETAILS_PENDING` and transition gates as the manual portal endpoint. There is no HTTP API route for sync.

## Portal status

`admissions.portal_status` has four values:

| Status | Meaning | What the ERP records |
|---|---|---|
| `NOT_TRACKED` | No portal observation yet (default) | Nothing |
| `SENT_BACK` | DET or SIDH returned the application for correction | Portal reference and the return source (`DET` or `SIDH`) |
| `DET_UPLOADED` | The admission has been uploaded to the State portal | State Registration Number (SRN), portal reference |
| `SIDH_VERIFIED` | SIDH verification is complete and a PRN exists | PRN, portal reference |

The local `admission_status` (`PENDING`, `CORRECTION_REQUIRED`, `APPROVED`, `REJECTED`, `WITHDRAWN`, `CANCELLED`) is separate from the portal status. Local approval does **not** imply portal verification, and the ERP never generates a PRN or SRN. The enrollment lifecycle is a third, separate fact: approval creates `PROVISIONAL`; only `SIDH_VERIFIED` with an official PRN changes it to confirmed `ACTIVE`.

## SRN and PRN rules

- **SRN** (State Registration Number) is issued by the State portal after the admission is uploaded. It is optional during admission capture, required from `DET_UPLOADED` onward (`SRN_REQUIRED`), unique (`SRN_IN_USE`), and locked once recorded (`OFFICIAL_SRN_LOCKED`).
- **PRN** is recorded only with `SIDH_VERIFIED` (`PRN_REQUIRED`) and is locked once recorded (`OFFICIAL_PRN_LOCKED`, `PRN_CONFLICT`).
- Neither SIDH verification nor a PRN is a prerequisite for internal admission approval. Approval creates a provisional enrollment and occupies a seat locally; official DET/SIDH progress is recorded separately.
- Exam results require a recorded PRN (`PRN_REQUIRED`), because only PRN holders sit the NCVET/DGT exam.
- Portal transitions are restricted: only an institute-approved record can advance; `DET_UPLOADED` with SRN must precede first-time `SIDH_VERIFIED` with PRN; a verified admission cannot be moved back. After an official `SENT_BACK`, the current policy also accepts a direct `SIDH_VERIFIED` observation; whether DET re-upload is required is the open DET/SIDH process decision #14 in `OPEN_DECISIONS.md`. `SENT_BACK` needs its `DET`/`SIDH` source (`RETURN_STAGE_REQUIRED`) and leaves the enrollment provisional. Records with a PRN or a DET-uploaded/verified state are protected from local edits (`INVALID_PORTAL_TRANSITION`, `OFFICIAL_ADMISSION_LOCKED`). An approved admission may still be edited locally while its portal state is `NOT_TRACKED` and no PRN exists (before the first DET upload); it stays `APPROVED` and the edit is audited as `ADMISSION_UPDATED_AFTER_APPROVAL`. Existing sent-back rows without a recorded source show `UNKNOWN` and are never guessed.

## Email and contact uniqueness

Email is required on a new application (owner decision 25 December 2026, replacing 17 December); older applications may lack one. SIDH needs a unique trainee email for the portal account, so `DET_UPLOADED` and `SIDH_VERIFIED` are refused when no email is on record (`EMAIL_REQUIRED_FOR_PORTAL`). The register's **Add email** action (`POST /api/institutes/{id}/admissions/{id}/email`, `admission.manage`) records a missing email.

Mobile, email and SRN are unique across the shared ERP database when recorded; Aadhaar is unique within an institute (`uid_hash`), and a cross-institute block is not enforced because no DGT rule was found. A future check is a logged soft check at the multi-institute/DET level, never a hard block at one ITI (project decision 6 December 2026, `docs/OPEN_DECISIONS.md`):

- `MOBILE_IN_USE`
- `EMAIL_IN_USE`
- `UID_IN_USE`
- `SRN_IN_USE`

## History and audit

- `admission_portal_history` stores append-only portal observations: status, return stage (when sent back), reference, PRN, actor and timestamp.
- `admission_review_history` stores local decisions, correction requests and resubmission resets.
- Full Aadhaar is never stored in clear. It is encrypted with AES-256-GCM (`AadhaarVault`), with a keyed hash for duplicate checks and the last four digits for display. Only the Principal (`admission.review`) can read the full number (`GET .../admissions/{id}/aadhaar`), and every view is audited as `AADHAAR_VIEWED`.
- The encryption and lookup keys are derived from `AADHAAR_ENCRYPTION_KEY`, or from `AUTH_HMAC_KEY` while that key is not set. Follow `DEPLOYMENT.md` section 2 before changing either key.
- The trainee bank account number is encrypted the same way (`BankAccountVault`). Only the Principal can read it in full (`GET .../admissions/{id}/bank-account`), audited as `BANK_ACCOUNT_VIEWED`.

## API routes

| Method | Path | Permission |
|---|---|---|
| POST | `/api/institutes/{id}/admissions/{admissionId}/portal-status` | `admission.portal` |
| POST | `/api/institutes/{id}/admissions/{admissionId}/resubmit` | `admission.manage` |
| GET | `/api/institutes/{id}/admissions/{admissionId}/history` | `admission.view` |
| POST | `/api/institutes/{id}/admissions/{admissionId}/email` | `admission.manage` |
| GET | `/api/institutes/{id}/admissions/{admissionId}/aadhaar` | `admission.review` (Principal-only) |

## Open items

- **SIDH field mapping (the "22-vs-23" question):** DGT CTS-2026 Annexure-II and the Annexure-I API sample both enumerate 22 fields; no DGT-notified 23rd field was found (a 23-field checklist circulates from a State portal). Confirm the accepted `TraineeType` value and the export mapping with DGT/State before any export claim or automatic upload is built (`docs/OPEN_DECISIONS.md`).
- **Export format:** no documented SIDH export file or field mapping exists in the repository. The ERP currently records portal observations; it does not generate a portal upload file.
- **Admission-type mapping:** no official mapping from a private/direct admission to a State quota, district or open seat was found. Trainee type and reservation category stay independent, and no quota is derived from trainee type (project decision 6 December 2026; `docs/OPEN_DECISIONS.md`).
- **Entry of trainees admitted before the last date:** not provided; see `docs/OPEN_DECISIONS.md`.

Do not claim upload compatibility, generate placeholder portal identifiers, or infer verification from local approval.
