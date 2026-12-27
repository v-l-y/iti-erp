# Open Decisions Register

This register holds unresolved regulatory or business questions. Nothing here is approved by being listed; do not implement a guess. When a decision is confirmed, move it to `docs/CHANGELOG.md`, update the affected blueprint or workflow, and remove it from this list.

## Confirmed decisions (not open)

These are settled and recorded here only so they are not reopened by mistake:

- Only the **Principal** can invite or replace an institute Principal (`users.manage` is Principal-only).
- The **4 December 2026 nine-section admission form** is the approved baseline.
- The fields that DGT makes mandatory for the SIDH upload are required on a new application: email, Aadhaar number or No Aadhaar, PwD category when disabled, and the highest qualification when a card is Other (owner decision 25 December 2026, replacing 17 December for these three). The SRN is issued at the upload. Applications saved earlier without them, and old admissions, stay editable and complete them before DET upload.
- Optional admission details may be blank at save and approval and completed later until DET upload; approval checks legal eligibility only, and an approved admission stays approved while its details are corrected before DET upload (owner decision 17 December 2026).
- SIDH verification and PRN are not prerequisites for internal admission approval. Approval creates a PROVISIONAL enrollment; PRN confirmation is required before it becomes confirmed ACTIVE for exams/completion (owner instruction, 16 December 2026).
- Exam pass marks are 60% Trade Practical/Formative and 33% other applicable subjects.
- Fee structure selection uses the structure in force on the trainee's admission date.
- Bihar reservation categories follow the implemented schema rules (RCG female-only; EWS only with General + EWS Yes; SC/ST agreement; domicile required).
- Bihar `EBC`/`BC` and central `OBC` are distinct lists; there is no automatic conversion between them. A reservation is valid only under the Bihar rules for a Bihar-domicile candidate, and the certificate's issuing authority and domicile must be checked where a reserved category is claimed (confirmed 6 December 2026).
- Seat matrix and instructor IPRN are removed from the current Private ITI ERP scope. The owner wants both checked by the ERP in future (25 December 2026); until then they are looked up on SIDH.
- Late admission dates beyond the permitted cutoff are rejected.
- There is no permanent delete functionality.
- Admission document upload and mobile OTP verification are **future features** (owner decision 9 December 2026); until then the ERP keeps the document checklist and printed form only.
- "Backward-class woman" is recorded as the Bihar category RCG, not a separate question (project decision 9 December 2026).

## Open items

| # | Topic | Current state | What is needed |
|---|---|---|---|
| 1 | **SIDH field mapping (the "22-vs-23" question)** | DGT CTS-2026 Annexure-II and the Annexure-I API sample both enumerate **22 fields**; calendar para 2.5 says that SIDH "accepts 23 data fields", but no DGT document names the 23rd. A separate 23-field checklist circulates from a State portal. The ERP stores the form but makes no upload-compatibility claim. | Confirm the accepted `TraineeType` value (Annexure-II says `Private`/`Trainee`; the API sample shows `Regular`) and the exact export mapping with DGT/State. Until then, no export claim or automatic upload. |
| 2 | **Late data entry for trainees admitted before the cutoff** | Not provided. The server rejects post-cutoff admission dates (`INVALID_ADMISSION_DATE`). | Owner decision on whether a controlled migration path is allowed, and what evidence/reference it must record. Do not backdate admissions without an approved rule. |
| 3 | **Admission-type mapping** | Local values are `PRIVATE` and `TRAINEE` (shown as "Admission type"). The December 2026 review found no official mapping from a private/direct admission to a State quota, district or open seat. Government ITIs use the ITICAT 75% district + 25% open split; private ITIs largely admit directly outside that seat matrix. **Project decision (6 December 2026):** keep trainee type and reservation category independent; never derive quota from trainee type; apply quota logic only for a government institute with an ITICAT-sourced admission. | An official State/DGT mapping, if one is ever issued. Until then, no auto-mapping and no quota enforcement for private direct admissions. |
| 4 | **Official exam identifiers and terminology** | The ERP records declared outcomes and AITT dates but does not claim official exam codes. | Approved DGT/NCVET terminology and identifiers. |
| 5 | **Authority-required certificate fields** | The ERP records NTC number, issue date and actors; it does not invent additional fields. | Official certificate-field list from DGT/NCVET before adding fields. |
| 6 | **Cross-institute Aadhaar / identity matching** | Mobile and email are unique across the ERP, but the same Aadhaar is not blocked at another institute. The December 2026 review found de-duplication only at the central NCVT/SIDH/PRN and DET levels; no published Bihar rule requires an ITI-to-ITI block. **Project decision (6 December 2026):** a future soft conflict check may compare Aadhaar/PRN/mobile + name + date of birth at the multi-institute/DET level and log conflicts for administrator review; do not hard-block at the individual ITI unless DET issues an explicit circular. | A DET circular (if a hard block is ever required) and legal review. A trainee who left one ITI may legitimately join another, so a block must not be assumed. |
| 7 | **APAAR consent for under-18 trainees** | APAAR ID and a separate consent flag are stored; the DDL requires consent when an APAAR ID exists. | Whether a specific signed consent form is required for minors, and in what form. |
| 9 | **Non-domicile trainee treated as UR** | **ITICAT / government seats:** reserved categories require Bihar domicile; a non-domicile candidate is considered only in the open/UR pool and is not eligible for a reserved seat, subject to the prospectus exceptions. **Private direct admission:** no published statewide rule was found. **Project decision (6 December 2026):** keep this configurable, defaulting to allowing a non-domicile trainee under UR/Management with an explicit flag; do not hard-code "non-domicile = UR only". | A DET circular for private direct admission. Do not apply the ITICAT domicile gate blindly to private admissions. |
| 10 | **Trade-wise PwD eligibility** | Not enforced. The ERP has no mapping from curriculum codes (for example "LD, LC, DW, AA, DEAF, HH") to SIDH's four PwD categories. | Official DGT mapping. |
| 11 | **SIDH/DET export file and automated upload** | The ERP records observed portal status; it does not generate an upload file or automate the portal. | Approved export format and a decision on whether automation is in scope. |
| 12 | **Session cut-offs for sessions other than 2025/2026** | The 2025/2026 cut-offs are loaded from the calendar. The 2026-27 session is notified and closed (final admission date 15.10.2026) and its ITICAT-2026 seat/round data is published. No CTS-2027/2028 calendar or cut-off was found. **Project decision (6 December 2026):** load only a notified session; keep cut-off and seat-matrix data year-driven and empty until the official calendar/seat matrix is released; never carry forward a previous year's numbers. | The DGT CTS-2027 calendar (and later) and the matching seat matrix; enter them as verified master data. |
| 13 | **Reopening a corrected result after the trainee is re-admitted** | A failed correction of a COMPLETED enrollment is supposed to reopen it as ACTIVE before certificate issue. If the same trainee already has a new PROVISIONAL or ACTIVE enrollment, the API now returns `409 ENROLLMENT_REOPEN_CONFLICT` before committing and rolls the whole correction back. | Decide the precedence: block re-admission until the certificate is issued, or require the current live enrollment to be ended before correcting and reopening the old result. The technical explicit-refusal guard is verified; the policy outcome remains undecided. |
| 14 | **SIDH verification directly after an official return** | `AdmissionPortalPolicy` currently accepts `SENT_BACK → SIDH_VERIFIED` with an official PRN without recording another `DET_UPLOADED`. The API contract and SIDH notes say DET upload normally precedes verification and do not establish whether a returned record needs a re-upload. | Obtain a written DET/SIDH process decision: either require `DET_UPLOADED` again after every return, or confirm that SIDH can verify a returned record directly. Do not lock either transition until confirmed. |

Item 8 (Bihar BC/EBC vs central OBC) was confirmed on 6 December 2026 and moved to **Confirmed decisions**; the other item numbers are kept stable for existing references.

## How to close an item

1. Record the official source or owner decision.
2. Update the affected document(s): `MASTER_BLUEPRINT.md`, the module blueprint/workflow, `DATABASE.md` or `PERMISSIONS.md`.
3. Add a dated entry to `CHANGELOG.md`.
4. Remove the row from this register.

## Clarification request draft (for the owner to send)

Public-source check on 26 December 2026: DGT's affiliation/admission page listed CTS/SIDH admission circulars up
to 13 October 2026 (latest: SIDH de-activation of migrated discontinued trainees, Session 2026-27), and a DGT
site search returned no CTS-2027 calendar. No official reply was found for the open items below. Until a
written answer arrives, keep the current conservative handling; do not implement a guess.

Copy this text onto the institute's letterhead or send it by email to the concerned DET / DGT / NCVET office:

> **Subject:** Clarification on CTS-2026, SIDH upload fields, and NTC records for a Private ITI ERP
>
> Respected Sir/Madam,
>
> We maintain the institute's internal ERP register and map each trainee record to the DGT CTS-2026 and SIDH
> requirements. Our register records only observed portal status; it does not upload to, log in to, or automate
> the portal. Please clarify the following in writing so that our internal records follow the official rule:
>
> **A. SIDH upload and export**
> 1. CTS-2026 Annexure-II and the Annexure-I API sample list 22 fields, while calendar para 2.5 mentions 23 data
>    fields. What is the 23rd field, and what is the exact field mapping?
> 2. What value should a Private ITI use for `TraineeType`: `Private` or `Trainee` (Annexure-II) or `Regular`
>    (Annexure-I sample)?
> 3. For a Private ITI's direct admissions, is there an official mapping to State quota, district or open seats,
>    or should these admissions stay outside the ITICAT seat matrix?
> 4. Is there an approved export file format or API for SIDH admission data, and is automated upload permitted?
>    If yes, please share the specification.
>
> **B. Admission records and identity**
> 5. For trainees admitted before the last date, is any late-data-entry or migration process permitted, and what
>    evidence or approval must it record?
> 6. In a Private ITI direct admission, how should a non-domicile candidate be treated - as UR/Management only,
>    or as per the prospectus?
> 7. Does DET require a hard block when the same Aadhaar/identity exists at another institute, or only a logged
>    soft conflict? If a circular exists, please share it.
>
> **C. Exams, certificate, PwD and APAAR**
> 8. What are the official exam identifiers/terminology and the complete mandatory field list for an NTC record
>    or print recognised by DGT/NCVET?
> 9. How do trade curriculum PwD eligibility codes (for example LD, LC, DW, AA, DEAF, HH) map to the four SIDH
>    PwD categories (Blind, Deaf, Motor Disability, Mental Disability)?
> 10. For trainees under 18, is a specific signed APAAR consent form required, and is there a prescribed format?
>
> **D. Future sessions**
> 11. When will the CTS-2027 and later calendars, admission cut-offs and seat matrix be notified? We will load
>    them as verified master data only after publication.
>
> We will update our internal register after receiving your written confirmation.
>
> Thanking you,
> [Name], Principal
> [Institute name, address, phone, email]
