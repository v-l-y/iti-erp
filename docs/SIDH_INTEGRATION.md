# SIDH / DET Integration

## Scope

The ERP tracks the institute's **Bihar DET / SIDH** portal work. It does not upload to, log in to, or automate the State or central portal. Portal actions are performed by institute staff outside the ERP; the ERP records the observed state and official references so the local register matches the portal.

DGT publishes one interface, the trainee upload, and only for the State's `admission_state_admin` role (CTS calendar 2026, Annexure-IV). No official document describes one for an institute to read statuses, so the ERP has none. The unused sync command that assumed one was removed on 31 December 2026.

## Official schedule and workflow verified on 1 January 2027

- The final admission date for CTS 2026-27 is **15.10.2026** (DGT order dated 09.10.2026, confirmed in the 31.12.2026 order). Only trainees admitted on or before that date may be migrated.
- DGT's order dated **16.12.2026** (File DGT-MIS011/1/2026-O/o DIR (TC) [77713]) moved trainee verification on SIDH from 21.12.2026 to **08.01.2027**. The ITI completes it from its own **ITI approver login** on SIDH: **Aadhaar eKYC**, or a **Nodal ITI** for non-Aadhaar trainees. Only a trainee whose verification is complete and whose PRN is generated is treated as duly admitted and eligible for examination activities. A profile not verified by 08.01.2027 is deactivated from the system, with no further chance.
- DGT's order dated **31.12.2026** extended trainee data migration and instructor mapping to **04.01.2027** at the existing late fee: **₹1,000 per trainee** for migration and **₹1,50,000 per ITSU** for instructor mapping. It expressly left the final admission date at 15.10.2026 and trainee verification at 08.01.2027 unchanged.
- DET's [ITIMS user manuals](https://det.bihar.gov.in/usermanual.html) describe the State portal flow: DET HQ sets the cut-off; the Admission In-Charge fills the form and obtains student consent; the Principal verifies and forwards it; the Nodal Officer, DET HQ Admission and NCVT process it. Send-back is part of that flow. The DET [homepage](https://det.bihar.gov.in/index.html) publicly lists notices for uploading admission data and the Error Log (letter 1994 dated 08.10.2026), admission according to the NIMI-portal seat matrix (letter 1995 dated 08.10.2026), rectifying `Sent Back` records and paying DGT API charges, data migration (letter 2179 dated 05.11.2026), mobile-number correction (letter 2413 dated 04.12.2026) and the SIDH verification extension.
- The State/DGT sources describe a **State-led** migration and correction process. This ERP still only records observations. It does not upload, read the portal, calculate a late fee or infer that a profile is active/deactivated.

## Portal status

`admissions.portal_status` has four values:

| Status | Meaning | What the ERP records |
|---|---|---|
| `NOT_TRACKED` | No portal observation yet (default) | Nothing |
| `SENT_BACK` | DET or SIDH returned the application for correction | Portal reference, return source (`DET` or `SIDH`), optional reason category and DET API late fee per trainee |
| `DET_UPLOADED` | The admission has been uploaded to the State portal | State Registration Number (SRN), portal reference |
| `SIDH_VERIFIED` | SIDH verification is complete and a PRN exists | PRN, portal reference, optional verification method (`AADHAAR_EKYC` or `NODAL_ITI`) and PRN generation date |

The local `admission_status` (`PENDING`, `CORRECTION_REQUIRED`, `APPROVED`, `REJECTED`, `WITHDRAWN`, `CANCELLED`) is separate from the portal status. Local approval does **not** imply portal verification, and the ERP never generates a PRN or SRN. The enrollment lifecycle is a third, separate fact: approval creates `PROVISIONAL`; only `SIDH_VERIFIED` with an official PRN changes it to confirmed `ACTIVE`.

For `SENT_BACK`, `return_reason` is optional and may be `ERROR_LOG`, `SEAT_MATRIX_MISMATCH`, `MOBILE_NUMBER` or `OTHER`; `api_fine_per_trainee` is an optional nonnegative amount recorded from the notice, not calculated by the ERP. The source does not provide a closed reason list, so an old row or an unknown cause stays NULL. On `SIDH_VERIFIED`, `verification_mode` is optional for historical rows and `prn_generated_on` cannot be in the future or before the admission date. The first recorded values are retained on a repeat observation.

## Verification deadline

`academic_sessions.verification_end_date` is the trusted session-level date from an official order. The migration sets it to **2027-01-08** for session year 2026, and the operator sets later sessions with:

```sh
php backend/bin/academic-session.php verification-end-date 2026 2027-01-08
```

The value is exposed by `GET /api/institutes/{id}/academic-sessions`. The dashboard (for a user with `admission.view`) returns `sidh_verification_warnings` grouped by session: approved trainees whose enrollment is `PROVISIONAL` or `ACTIVE`, whose `portal_status` is not `SIDH_VERIFIED`, for a session with a recorded deadline. Each warning carries `pending_trainees`, `days_remaining` and `overdue`. The Overview shows the warning before the deadline and as an error afterwards.

The warning does not itself block a local observation or change an enrollment. Only the real portal decides deactivation; staff must not record a PRN that SIDH did not issue. If the portal shows verification completed after the warning date, the actual observation is still recorded.

## SRN and PRN rules

- **SRN** (State Registration Number) is issued by the State portal after the admission is uploaded. It is optional during admission capture, required from `DET_UPLOADED` onward (`SRN_REQUIRED`), unique (`SRN_IN_USE`), and locked once recorded (`OFFICIAL_SRN_LOCKED`).
- **PRN** is recorded only with `SIDH_VERIFIED` (`PRN_REQUIRED`) and is locked once recorded (`OFFICIAL_PRN_LOCKED`, `PRN_CONFLICT`).
- Neither SIDH verification nor a PRN is a prerequisite for internal admission approval. Approval creates a provisional enrollment and occupies a seat locally; official DET/SIDH progress is recorded separately.
- Exam results require a recorded PRN (`PRN_REQUIRED`), because only PRN holders sit the NCVET/DGT exam.
- Portal transitions are restricted: only an institute-approved record can advance; `DET_UPLOADED` with SRN must precede `SIDH_VERIFIED` with PRN; a verified admission cannot be moved back. `SENT_BACK` needs its `DET`/`SIDH` source (`RETURN_STAGE_REQUIRED`) and leaves the enrollment provisional. Records with a PRN or a DET-uploaded/verified state are protected from local edits (`INVALID_PORTAL_TRANSITION`, `OFFICIAL_ADMISSION_LOCKED`). An approved admission may still be edited locally while its portal state is `NOT_TRACKED` and no PRN exists (before the first DET upload); it stays `APPROVED` and the edit is audited as `ADMISSION_UPDATED_AFTER_APPROVAL`. Existing sent-back rows without a recorded source show `UNKNOWN` and are never guessed.

## Email and contact uniqueness

Email is required on a new application (owner decision 25 December 2026, replacing 17 December); older applications may lack one. SIDH needs a unique trainee email for the portal account, so `DET_UPLOADED` and `SIDH_VERIFIED` are refused when no email is on record (`EMAIL_REQUIRED_FOR_PORTAL`). The register's **Add email** action (`POST /api/institutes/{id}/admissions/{id}/email`, `admission.manage`) records a missing email.

Mobile, email and SRN are unique across the shared ERP database when recorded; Aadhaar is unique within an institute (`uid_hash`), and a cross-institute block is not enforced because no DGT rule was found. A future check is a logged soft check at the multi-institute/DET level, never a hard block at one ITI (project decision 6 December 2026, `docs/OPEN_DECISIONS.md`):

- `MOBILE_IN_USE`
- `EMAIL_IN_USE`
- `UID_IN_USE`
- `SRN_IN_USE`

## History and audit

- `admission_portal_history` stores append-only portal observations: status, return stage and optional return reason/fine (when sent back), reference, PRN, optional verification method and PRN date, actor and timestamp. `GET .../admissions/{id}/history` returns them in `portal_history`.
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

- **SIDH field mapping (the "22-vs-23" question):** DGT CTS-2026 Annexure-II and the Annexure-I API sample both enumerate 22 fields; no DGT-notified 23rd field was found (a 23-field checklist circulates from a State portal). DET's admission manual confirms the portal captures a trainee type and dual course, but its dropdown values are not published. Confirm the accepted `TraineeType` value and the export mapping with DGT/State before any export claim or automatic upload is built (`docs/OPEN_DECISIONS.md`).
- **Export format:** no documented SIDH export file or field mapping exists in the repository. The ERP currently records portal observations; it does not generate a portal upload file.
- **Admission-type mapping:** no official mapping from a private/direct admission to a State quota, district or open seat was found. Trainee type and reservation category stay independent, and no quota is derived from trainee type (project decision 6 December 2026; `docs/OPEN_DECISIONS.md`).
- **Entry of trainees admitted before the last date:** not provided; see `docs/OPEN_DECISIONS.md`.
- **NIMI seat matrix / instructor mapping:** DET notices refer to the NIMI-portal matrix and DGT extends instructor mapping; this remains an owner scope decision and is not implemented (`docs/OPEN_DECISIONS.md`).

Do not claim upload compatibility, generate placeholder portal identifiers, or infer verification from local approval.
