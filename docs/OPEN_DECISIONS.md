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
- Daily attendance is not kept in the ERP (owner decision, 31 December 2026). DGT's Affiliation Norms 2025 require a biometric machine with GPS for staff and another for trainees, and the inspection asks whether attendance is marked on it. The institute keeps its register and the machine; the ERP records only the resulting percentage for the 80% AITT rule.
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
| 7 | **APAAR consent for under-18 trainees** | A trainee under 18 (on the admission date) who gives an APAAR ID needs the parent's or guardian's signed consent form: its number, date and who signed are stored (`APAAR_CONSENT_FORM_REQUIRED`, December 2026). An APAAR ID always needs the consent answer. | Only the wording of the paper form, if DGT or the State prescribes one for ITIs. |
| 9 | **Non-domicile trainee treated as UR** | **ITICAT / government seats:** reserved categories require Bihar domicile; a non-domicile candidate is considered only in the open/UR pool and is not eligible for a reserved seat, subject to the prospectus exceptions. **Private direct admission:** no published statewide rule was found. **Project decision (6 December 2026):** keep this configurable, defaulting to allowing a non-domicile trainee under UR/Management with an explicit flag; do not hard-code "non-domicile = UR only". | A DET circular for private direct admission. Do not apply the ITICAT domicile gate blindly to private admissions. |
| 10 | **Trade-wise PwD eligibility** | Not enforced. The ERP has no mapping from curriculum codes (for example "LD, LC, DW, AA, DEAF, HH") to SIDH's four PwD categories. | Official DGT mapping. |
| 11 | **SIDH/DET export file and automated upload** | The ERP records observed portal status; it does not generate an upload file or automate the portal. | Approved export format and a decision on whether automation is in scope. |
| 12 | **Session cut-offs for sessions other than 2025/2026** | The 2025/2026 cut-offs are recorded with their session (`academic-session.php birth-date`). The 2026-27 session is notified and closed (final admission date 15.10.2026) and its ITICAT-2026 seat/round data is published. No CTS-2027/2028 calendar or cut-off was found. **Project decision (6 December 2026):** load only a notified session; keep cut-off and seat-matrix data year-driven and empty until the official calendar/seat matrix is released; never carry forward a previous year's numbers. | The DGT CTS-2027 calendar (and later) and the matching seat matrix; enter them as verified master data. |

Item 8 (Bihar BC/EBC vs central OBC) was confirmed on 6 December 2026 and moved to **Confirmed decisions**; the other item numbers are kept stable for existing references.

## How to close an item

1. Record the official source or owner decision.
2. Update the affected document(s): `MASTER_BLUEPRINT.md`, the module blueprint/workflow, `DATABASE.md` or `PERMISSIONS.md`.
3. Add a dated entry to `CHANGELOG.md`.
4. Remove the row from this register.
