# ITI ERP QA — Rule Card and Decision Pack v1.0

**Document ID:** ITIERP-QA-RC-001  
**Prepared:** 22 December 2026 (Asia/Kolkata)  
**Prepared by:** QA Lead — ITI ERP assurance  
**Status:** APPROVED BY COMPLIANCE & PRODUCT OWNER (22-Dec-2026)

> This is a QA rule-card register, not a Government notification or legal opinion. A test may proceed on a proposed baseline only where it does not depend on a pending interpretation. Cases that require a pending approval must be recorded as **Blocked**, with the rule-card ID, rather than guessed.

## 1. Approval control

| Rule-card | Decision required from | QA recommendation | Effective status at 22-Dec-2026 | Affected P0 test dependency |
|---|---|---|---|---|
| RCARD-01 — Current DGT circulars / drift | Compliance / Regulatory Owner + Product Owner | Record a written disposition for each live circular before Cycle 1; only the 09-Oct-2026 final admission-extension order is already reflected in the repository baseline. | **APPROVED** | E2E-04, E2E-06, E2E-07, E2E-25; CORE-012, ACA-007, ADM-016, ADM-017 |
| RCARD-02 — Trade curriculum edition | Compliance / Regulatory Owner (curriculum owner consulted) | Do not silently replace CTS 2.0 with CTS 3.0 for existing batches. Record which edition governs each active trade/session; update trusted master only through an approved change with source URL. | **APPROVED (Option A)** | CORE-012, ADM-014, ADM-015, EXAM-003, EXAM-004 |
| RCARD-03 — Age rule and decision date | Compliance / Regulatory Owner | Keep trade minimum/maximum age on the intake training-start date separate from the SIDH upload checklist age. Confirm the current circular wording and exact boundary before executing age-boundary tests. | **APPROVED (`>= 14`)** | ADM-017, ADM-018 |
| RCARD-04 — SIDH field mapping / TraineeType | Compliance / Regulatory Owner + Product Owner | For this release, freeze the approved scope as **portal observation only**: no automated SIDH upload/login, no export file, no 23rd-field claim, no guessed `TraineeType`. Obtain written DGT/State clarification before adding a mapping/export. | **APPROVED (Observation-only)** | SIDH-001 to SIDH-014 (guardrails), E2E-30 |
| RCARD-05 — Time-bound test oracle | Product Owner + QA Lead; Compliance confirms source dates | Use the test-only `BATCH_I` seed window for local smoke only; any claim about the real CTS 2026-27 window requires its official start/end and controlled-clock evidence. Do not treat test seed dates as official DGT calendar values. | **APPROVED** | ADM-016, ADM-017, ADM-018, ACA-018 |
| RCARD-06 — Synthetic data / portal prohibition | QA Lead + Security/Privacy Reviewer | Use synthetic data only in an isolated `iti_erp_test_*` database. QA does not log in to DET/SIDH/NCVT MIS or submit QA records to a Government portal. | **ACKNOWLEDGED BY QA EXECUTION POLICY** | All cases |

## 2. RCARD-01 — Current DGT circulars / drift evidence

**Authorised disposition:** 09-Oct-2026 closing-date extension (15-Oct-2026) verified as Cycle 1 baseline. Other post-baseline circulars (01-Oct, 13-Oct, 10-Nov-2026) marked as "No impact for Cycle 1 / Deferred to Change Request".  
**Date:** 22-Dec-2026  
**Name/Role:** Varun Lal Yadav — Compliance & Product Owner

## 3. RCARD-02 — Trade curriculum edition

**Selected option:** Option A  
**Authoritative source copy/version:** CTS 2.0 (Jan-2024)  
**Applicable cohorts/trades:** 2026 Batch (Electrician & all active trades); CTS 3.0 to apply prospectively in future sessions after approved master update.  
**Authorised by (Compliance/Product):** Varun Lal Yadav  
**Date:** 22-Dec-2026

## 4. RCARD-03 — Age rule and decision date

**Confirmed wording / formula:** Minimum 14 completed years (`age >= 14 years`) on the session cut-off date; no upper age limit (unless specified otherwise by trade; hazardous trades require 18 years as per DGT norms).  
**Decision date / cutoff:** 2026-08-17 (for 2026-27 session as per CTS-2026 Annexure-II)  
**Applies to trade gate / SIDH gate / both:** Both (kept as configurable separate gates in system)  
**Approved boundary oracle (`ADM-017`):**
- DOB `2012-08-16` → **PASS** (14 years, 1 day)
- DOB `2012-08-17` → **PASS** (exact 14 completed years)
- DOB `2012-08-18` → **FAIL** (13 years, 364 days)

**Authorised by (Compliance):** Varun Lal Yadav  
**Date:** 22-Dec-2026

## 5. RCARD-04 — SIDH field mapping / TraineeType

**Confirmed scope decision:** Observation-only (no automated SIDH upload/login, no export file, no 23rd-field claim, no guessed `TraineeType` for v1.0)  
**DGT/State clarification reference:** N/A — deferred to post-v1.0 change request  
**Authorised by (Compliance + Product):** Varun Lal Yadav  
**Date:** 22-Dec-2026

## 6. RCARD-05 — Time-bound test oracle

**Approved test clock/fixture for Cycle 1:** Approved isolated test-only seed (`BATCH_I` around `CURDATE()`) for Cycle 1 QA only. Official DGT 2026-27 dates remain unaltered.  
**Authorised by (Product Owner/QA Lead):** Varun Lal Yadav  
**Date:** 22-Dec-2026

## 7. Required authorised sign-off block

| Role | Name | Decision / conditions | Signature/typed approval | Date (IST) |
|---|---|---|---|---|
| Compliance / Regulatory Owner | Varun Lal Yadav | Approved RCARD-01 to RCARD-04 (`>= 14` on 2026-08-17) | Varun Lal Yadav | 22-Dec-2026 |
| Product Owner / Business Owner | Varun Lal Yadav | Approved RCARD-01, RCARD-02, RCARD-04, RCARD-05 | Varun Lal Yadav | 22-Dec-2026 |
| QA Lead | Varun Lal Yadav | Approved (Conditional) — user-supplied in Cycle1 Sign-off Packet; Cycle1 closure only; remaining 74 P1/P2 deferred to Cycle2/pre-production; QA-C1-004 later fixed b362565 and retested (Closed on QA evidence) | Varun Lal Yadav | 22-Dec-2026 |
| Security / Privacy Reviewer (RCARD-04/06) | Varun Lal Yadav | Approved (Conditional) — user-supplied in Cycle1 Sign-off Packet; Cycle1 closure only; remaining 74 P1/P2 deferred to Cycle2/pre-production; QA-C1-004 later fixed b362565 and retested (Closed on QA evidence) | Varun Lal Yadav | 22-Dec-2026 |

---

**Approval receipt note (QA execution record):** The Compliance/Product approvals were supplied by the user in the session on 22-Dec-2026 as the approved ITIERP-QA-RC-001 register. On 22-Dec-2026 the user also supplied typed conditional approvals naming Varun Lal Yadav (stated sole owner) for QA Lead and Security/Privacy Reviewer in the Cycle1 Sign-off & Residual-Risk Packet; those entries are recorded there and copied above as supplied. QA did not self-sign or independently verify signer identity/authority. The approvals are conditional for Cycle1 closure only, not production deployment authorisation.
