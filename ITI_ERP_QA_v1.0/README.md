# ITI ERP — End-to-End QA Pack v1.0

**Controlled QA baseline | 22 December 2026 | Cycle 2 results integrated 23 December 2026 | Status: Cycle 1 conditionally closed for scope (user-supplied sole-owner conditional approvals, 22-Dec-2026); Cycle 2 74/74 remaining P1/P2 cases Pass (overall 212 Pass / 0 Fail / 0 Not Run; 33/33 controls Met) - PRODUCTION NOT APPROVED**

This folder contains the independent, regulatory-aligned end-to-end QA suite for the Bihar private-ITI ERP (Craftsmen Training Scheme scope). It is an assurance artefact, **not** a publication or certification of DGT, MSDE, NCVT, NCVET, SIDH, BCECEB or any Government authority.

## Deliverables

| File | What it is for |
|---|---|
| `ITI_ERP_E2E_QA_Master_Plan_and_Scenario_Suite_v1.0.pdf` | Read-only formal pack (32 pages): QA strategy, regulatory traceability, risk, governance, 32 E2E scenarios and narrative cards. |
| `ITI_ERP_E2E_QA_Master_Plan_and_Scenario_Suite_v1.0.docx` | Editable controlled master plan and scenario suite. |
| `ITI_ERP_Detailed_Test_Cases_v1.0.xlsx` | Execution workbook (13 sheets): 212 detailed cases, E2E index, 33-control traceability, decision tables, data packs, permission matrix, open decisions, sources, defect log and sign-off templates. |
| `ITI_ERP_Test_Cases_Import_v1.0.csv` | UTF-8 CSV of the 212 case-design columns with default status `Not Run`, for import to a test-management tool. |

### Cycle 1 execution artefacts (22-Dec-2026 - historical snapshot)

| File | Status / use |
|---|---|
| `execution_evidence/Cycle1_Remaining_Work_Handoff.md` | Historical Cycle 1 handoff: 74 P1/P2 Not Run at that time, 2/33 controls Met; QA-C1-004 fixed b362565/retested; user-supplied conditional Cycle1 closure recorded. Superseded for current status by `Cycle2_Execution_Report_2026-12-23.md`. |
| `execution_evidence/Cycle1_Signoff_and_Residual_Risk_Packet.md` | **User-supplied conditional approvals recorded 22-Dec-2026** - QA Lead, Security/Privacy Reviewer, Engineering/Release Manager and UAT Representative signed Varun Lal Yadav (stated sole owner); RR-01..09 conditionally accepted for Cycle 1 closure only; NOT production approval. |
| `execution_evidence/Rule_Card_and_Decision_Pack_v1.0.md` | Rule-card/decision register - **RCARD-01 to RCARD-05 APPROVED by Compliance & Product Owner (22-Dec-2026, user-supplied signed register)**; QA Lead and Security/Privacy Reviewer conditional sign-offs recorded separately from user-supplied packet 22-Dec-2026. |
| `execution_evidence/Cycle1_Execution_Report_2026-12-22.md` | Historical Cycle1 conditional closure: P0 **115 Pass / 0 Blocked / 0 Not Run**; overall **138 Pass / 0 Fail / 74 Not Run** at Cycle 1 close; QA-C1-001/002/003/004 fixed/retested; 2/33 controls fully Met, 31 Partial; operational rehearsal 15/15; **production NOT approved**. Cycle 2 results are in the Cycle 2 section below. |
| `execution_evidence/Cycle1_Evidence_Manifest.json` | Cycle 1 evidence manifest with current SHA-256/size for the tracked Cycle 1 evidence files. |
| `ITI_ERP_Execution_Record_Cycle1_2026-12-22.xlsx` | Cycle 1 copy of the test workbook with directly evidenced P0 statuses, QA-C1-001..004 defect entries, cycle identity and dashboard formulas. Historical artifact; cumulative Cycle 2 copy is separate. |
| `P0_Case_Outcomes_Cycle1_2026-12-22.csv` | Cycle 1 P0 outcome extract. |

### Cycle 2 execution artefacts (23-Dec-2026)

| File | Status / use |
|---|---|
| `execution_evidence/Cycle2_Execution_Report_2026-12-23.md` | Current Cycle 2 report: **74/74 remaining P1/P2 cases Pass, 0 Fail**; **412/412 probe checks** across 9 evidence files; **33/33 controls Met**; 11 UX defects fixed and retested; **production NOT approved**. |
| `ITI_ERP_Execution_Record_Cycle2_2026-12-23.xlsx` | Cumulative execution workbook: **212 Pass / 0 Fail / 0 Not Run** out of 212; CYC-02 row records the nine-group Cycle 2 result (74/74 remaining cases) and the defect log lists QA-C2-001 to QA-C2-011 with evidence references; baseline workbook remains unchanged. |
| `Cycle2_Case_Outcomes_2026-12-23.csv` | Per-case outcome extract for the 74 Cycle 2 remaining-scope cases (74 Pass). |
| `execution_evidence/remaining-scope-and-control-gaps.json` | Current machine-readable gaps: no remaining case, 33-control matrix with **33 Met / 0 Partial**, Cycle 2 coverage summary and historical Cycle 1 baseline counts. |
| `execution_evidence/Cycle1_Remaining_Scope_and_Control_Gaps.json` | Archived Cycle 1 snapshot (74 remaining P1/P2 cases, 2 Met / 31 Partial). |
| `execution_evidence/Cycle2_Evidence_Manifest.json` | Cycle 2 evidence manifest with SHA-256/size and result summary; links the current gap matrix and evidence files. |
| `execution_evidence/cycle2_*.json` | Raw Cycle 2 probe evidence (9 complete files; 74 cases / 412 checks; all pass): ACA/ADM, core/auth, exams/SIDH/certificates, fees, student/security/reports/ops, UX keyboard, small screens, browsers and performance. The three `*_before.json` files show the state before the UX fixes; `ux00*.png` are screenshots. |
| `docs/qa/_source/apply_cycle2_results.py` | Reproducible builder for the cumulative Cycle 2 workbook, outcome CSV and current gap matrix. |

**Cycle 2 decision:** CYC-02 completed the remaining Cycle 1 P1/P2 scope with **74 Pass / 0 Fail / 0 Not Run**; cumulative pack is **212 Pass / 0 Fail / 0 Not Run**, with **33/33 controls Met**. The browser matrix and the performance limits were decided by Claude under the user's delegation, 23-Dec-2026 IST, before the measurements; they are not a signed Product Owner approval. **Production Go/No-Go remains NOT APPROVED**; Cycle 2 has no production sign-off and the production operational rehearsal/master pre-check and separate production decision remain required.

**Cycle 1 decision:** CONDITIONALLY APPROVED FOR CYCLE1 CLOSURE ONLY by user-supplied typed conditional approvals dated 22-Dec-2026, naming Varun Lal Yadav as stated sole owner for QA Lead, Security/Privacy Reviewer, Engineering/Release Manager and UAT Representative, with conditional RR-01..RR-09 acceptance deferring remaining 74 P1/P2 cases and QA-C1-004 to Cycle 2/pre-production. **Production Go/No-Go: NOT APPROVED.** QA recorded the supplied approvals and did not self-sign or independently verify authority. **Technical update:** QA-C1-004 was fixed in b362565 and retested Pass after the supplied conditional acceptance; `/api/health` is now DB-aware, API regression494/494. Remaining 74 P1/P2 and production checks remain deferred; production NOT approved.

**Product / seed fixes committed:** `67c8a2a` (QA-C1-001 S4 batch-transition contract), `79d23a5` (QA-C1-002 S2 inclusive age boundary at 2026-08-17) and `2c219e4` (QA-C1-003 S3 DEO seed trade code DGT/2015). Baseline `4373cb9` plus those three fixes. QA evidence folders and the reproducible authoring source (`docs/qa/`) are tracked in the repository for governance review.

## Baseline at a glance

- **212** detailed test cases: **115 P0**, **82 P1**, **15 P2**.
- **32** end-to-end scenarios across foundation, admission, DET/SIDH, fees, assessment, certification, cross-cutting and operations.
- **33** testable controls; every control and every scenario is linked to at least one detailed case.
- **13** open regulatory/business decisions are treated as gated design matters, not guessed requirements.
- **16** official/ecosystem sources were reviewed on 22-Dec-2026 and supplemented by 8 internal baseline references.
- All cases start as **Not Run**. The workbook dashboard and sign-off sheets auto-calculate once statuses are updated.

## How to use it

1. Start with the PDF chapters 1–7 for the assurance frame, then use the workbook **`02 E2E Scenarios`** and **`03 Test Cases`**.
2. Before execution, have Compliance sign the current rule cards (session code/cut-offs/admission window, applicable trade curriculum edition/pass marks/unit strength, active fee/exam rules). The live DGT register and curricula can change after this baseline.
3. Review **`08 Open Decisions`** and the **Regulatory drift watch** in Chapter 3.3 of the PDF. Do not invent SIDH mappings, official IDs or regulatory cut-offs.
4. Use only synthetic data in an isolated environment. Never use real trainee/Aadhaar data or upload QA records to DET/SIDH/NCVT MIS.
5. The 2026 regular/BATCH_I admission window was closed at the baseline date. Positive in-window admission cases need an approved isolated clock-controlled environment frozen inside the officially notified window, or a later officially notified open session.
6. Record build/commit, environment, virtual business date (if applicable), actual result and privacy-safe evidence for each case. Raise defects in **`10 Defect Log`** and sign off in **`11 Sign-off`** only after executing the exit gates.

## Key caution: dynamic regulatory values

This pack was authored against the repository's controlled baseline and official/ecosystem material reviewed on **22 December 2026**. It deliberately flags:

- SIDH 22-vs-23 field and `TraineeType` mapping as unresolved (no upload/export compatibility assumed).
- A newer DGT-hosted Electrician curriculum edition (CTS 3.0, Aug-2026) alongside the CTS 2.0 edition cited by the repository; applicable edition must be confirmed by Compliance.
- A potential wording difference between “minimum 14 years as on the first day of the academic session” in admission notices and “greater than 14 years” in the project's transcribed SIDH checklist; trade-entry and SIDH upload gates must be confirmed separately.
- Post-baseline DGT circulars live on the official Affiliation/Admission register. A disposition is required before Cycle 1.

Do not treat “aligned” as “certified compliant”. Legal/certification decisions remain with the competent authority and institutional counsel/DPO.

## Change control

On any material rule, curriculum, scope, data-model, fee/exam logic, role/security or build change, update the controlled source/rule card, re-run impact analysis by control ID, revise affected cases/scenarios, increment the pack version and re-issue. Earlier evidence remains tied to its original baseline/version.

---

Document ID: **ITIERP-QA-E2E-001** • Version **1.0** • Baseline date **22 December 2026 (Asia/Kolkata)**


**Latest integrated status (23-Dec-2026):** Baseline date **22 December 2026 (Asia/Kolkata)**; Cycle 2 integrated **23 December 2026**. Cycle 1 closed conditionally for scope with 138 Pass / 0 Fail / 74 Not Run at that time; Cycle 2 executed all remaining 74 P1/P2 cases with 74 Pass / 0 Fail. Cumulative pack: **212 Pass / 0 Fail / 0 Not Run** (P0 115/115, P1 82/82, P2 15/15); controls **33/33 Met**; Cycle 2 checks **412/412**. QA-C1-004 fixed in b362565 and retested. Human sign-offs, the production operational rehearsal and the production-master pre-check remain open; **production Go/No-Go remains NOT APPROVED**.
