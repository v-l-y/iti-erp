# Cycle 1 Sign-off and Residual-Risk Acceptance Packet

> **Post-Cycle-2 update (23-Dec-2026):** This packet remains the historical Cycle 1 conditional-closure record dated 22-Dec-2026 (138 Pass / 0 Fail / 74 Not Run; 2/33 controls Met). Cycle 2 subsequently executed 70 of those 74 P1/P2 cases (70 Pass, 0 Fail, 4 UX Not Run), giving cumulative 208 Pass / 0 Fail / 4 Not Run and 31/33 controls Met / 2 Partial. The Cycle 1 conditional approvals were for Cycle 1 closure only and do not approve production; Cycle 2 has no production sign-off. See `Cycle2_Execution_Report_2026-12-23.md`. Production Go/No-Go remains NOT APPROVED.

**Document:** ITIERP-QA-PACKET-001  
**Date:** 22 December 2026 (Asia/Kolkata)  
**Status:** **USER-SUPPLIED CONDITIONAL APPROVALS RECORDED FOR CYCLE 1 CLOSURE — NOT A PRODUCTION GO-LIVE APPROVAL.** QA-C1-004 subsequently fixed and retested; remaining 74 P1/P2 cases still deferred.  
**QA evidence basis:** execution workbook CYC-01; 115/115 P0 Pass; overall **138 Pass / 0 Fail / 74 Not Run**; operational rehearsal 15/15 technical checks pass on disposable copies; **QA-C1-004 S3/P2 fixed in `b362565`, Closed on QA evidence**.  
**Candidate:** `4373cb9` + `67c8a2a` (QA-C1-001) + `79d23a5` (QA-C1-002) + `2c219e4` (QA-C1-003) + `b362565` (QA-C1-004).

> QA prepared this packet and recorded the approvals below from the user-supplied typed sign-off in this session on 22-Dec-2026. QA did not self-sign these roles. The user stated Varun Lal Yadav is the sole owner signing all four roles; QA has not independently verified the signer's identity or authority. The approval is **conditional and limited to Cycle 1 closure**; it does not authorise production deployment. After that approval, QA as technical owner decided to fix and retest QA-C1-004 under `b362565`; that item is now Closed on QA evidence, while the remaining 74 P1/P2 cases and production rehearsals remain deferred to Cycle 2 / pre-production.

## 1. Already recorded approvals

- **Compliance / Regulatory Owner — Varun Lal Yadav**, 22-Dec-2026: approved RCARD-01 to RCARD-04 (`>=14` on 2026-08-17).
- **Product Owner / Business Owner — Varun Lal Yadav**, 22-Dec-2026: approved RCARD-01, RCARD-02, RCARD-04, RCARD-05.
- Source: user-supplied signed `ITIERP-QA-RC-001` register recorded in the session and in the QA evidence folder. RCARD-06 is acknowledged QA execution policy.

## 2. Sign-offs — user-supplied conditional approvals recorded 22-Dec-2026

| Role | Name | Decision / acknowledgement | Signature / typed approval | Date | Conditions as supplied |
|---|---|---|---|---|---|
| QA Lead | Varun Lal Yadav | **Approved (Conditional)** | Varun Lal Yadav | 22-Dec-2026 | Cycle 1 closure only; remaining 74 P1/P2 cases and QA-C1-004 deferred to Cycle 2 / pre-production check |
| Security / Privacy Reviewer | Varun Lal Yadav | **Approved (Conditional)** | Varun Lal Yadav | 22-Dec-2026 | Cycle 1 closure only; remaining 74 P1/P2 cases and QA-C1-004 deferred to Cycle 2 / pre-production check |
| Engineering / Release Manager | Varun Lal Yadav | **Approved (Conditional)** | Varun Lal Yadav | 22-Dec-2026 | Cycle 1 closure only; remaining 74 P1/P2 cases and QA-C1-004 deferred to Cycle 2 / pre-production check |
| UAT Representative (Principal/Admin) | Varun Lal Yadav | **Approved (Conditional)** | Varun Lal Yadav | 22-Dec-2026 | Cycle 1 closure only; remaining 74 P1/P2 cases and QA-C1-004 deferred to Cycle 2 / pre-production check |

**Provenance:** all four rows above are user-supplied typed approvals in session on 22-Dec-2026; the user named Varun Lal Yadav for every role as stated sole owner. QA recorded the supplied decision verbatim ("Approved (Conditional)"). These are conditional Cycle 1 closure approvals, not production release approvals. QA does not warrant that one person legally holds all four roles.

**Subsequent QA decision (technical):** QA decided to implement the DB-aware health fix rather than rely on the deferral for QA-C1-004. Commit `b362565` makes `/api/health` query the data service; DB outage now returns sanitized 503 SERVICE_UNAVAILABLE, healthy returns 200 status ok. Retest passed and fresh-fixture API regression passed 494/494. QA-C1-004 is Closed on QA evidence; the owner-supplied deferral for that item is now satisfied. Remaining 74 P1/P2 Not Run are still deferred to Cycle 2 / pre-production.

## 3. Residual-risk register — user-supplied conditional acceptance 22-Dec-2026

**Acceptance supplied by the user:** accepted by stated sole owner Varun Lal Yadav for Cycle 1 closure; **remaining 74 P1/P2 cases and QA-C1-004 deferred to Cycle 2 / pre-production check**. Signature: Varun Lal Yadav. Date: 22-Dec-2026. Checkbox supplied: ☑ Conditional. This accepts risk for closure only; it does not convert Not Run cases to Pass or approve production deployment. QA subsequently fixed/retested QA-C1-004.

| Risk ID | Residual risk / gap | Evidence / current state | Suggested owner | Acceptance required from | Status after supplied approval and QA fix |
|---|---|---|---|---|---|
| RR-01 | 74 P1/P2 Not Run (62 P1, 12 P2) | `remaining-scope-and-control-gaps.json`; modules incl admission, core, fees, exams, security, student portal, reports, UX | QA Lead | Product Owner + QA Lead | **ACCEPTED (CONDITIONAL) — Cycle 1 closure; deferred to Cycle 2 / pre-production** |
| RR-02 | Full 33-control coverage not complete | 2/33 controls fully Met (RC-08, RC-10); 31 Partial; see gap matrix `controls` | QA Lead / control owners | QA Lead + Product Owner | **ACCEPTED (CONDITIONAL) — Cycle 1 closure; full evidence deferred to Cycle 2 / pre-production** |
| RR-03 | QA Lead sign-off and defect-closure governance acknowledgement | User-supplied QA Lead conditional approval 22-Dec-2026; QA-C1-001 S4, QA-C1-002 S2, QA-C1-003 S3 and QA-C1-004 S3 fixed/retested | QA Lead | QA Lead | **SIGNED (CONDITIONAL) — user-supplied approval recorded 22-Dec-2026** |
| RR-04 | Security/Privacy Reviewer signature for RCARD-04/06 and security residual risk | P0 security/privacy checks Pass; user-supplied Security/Privacy Reviewer conditional approval 22-Dec-2026 recorded | Security/Privacy Reviewer | Security/Privacy Reviewer | **SIGNED (CONDITIONAL) — user-supplied approval recorded 22-Dec-2026** |
| RR-05 | UAT scope/sign-off | User-supplied UAT Representative conditional approval 22-Dec-2026 recorded; UAT row filled in workbook `11 Sign-off` | UAT Representative | UAT Representative + Product Owner | **SIGNED (CONDITIONAL) — user-supplied approval recorded 22-Dec-2026** |
| RR-06 | Operational readiness rehearsed only on disposable synthetic copies; no production maintenance window/DR test | Upgrade parity1515, API494/494 post-upgrade, backup/restore 59 tables/379 rows zero mismatch, pre-upgrade backup, outbox retry/dead-letter, DB outage/recovery; 15/15 checks; observed restore+smoke ~20.5s but no approved RTO target | DBA/DevOps | Engineering/Product Owner | **ACCEPTED (CONDITIONAL) — synthetic scope only; production rehearsal deferred to pre-production** |
| RR-07 | **QA-C1-004 S3/P2 — FIXED `b362565`, Closed on QA evidence.** Before: `/api/health` was liveness-only and returned ok during DB outage; login correctly returned structured503 | `ops-db-outage-run2-healthfix.json`; DB down -> health sanitized503 SERVICE_UNAVAILABLE with request_id; healthy ->200 status ok; recovery200; `api-suite-run20-healthfix-y.log` 494/494. Server-side driver context only; no client stack/secret leak. | Engineering/DevOps | Security/Privacy Reviewer + Engineering | **CLOSED ON QA EVIDENCE — fix/retest passed; owner-supplied deferral satisfied for this item; human closure acknowledgement pending** |
| RR-08 | Multi-FY fee report date-boundary slicing not separately exercised; P1/P2 reports/controls pending | FEE-030 reconciliation passed on current-month synthetic dataset; RR-01 covers remaining report cases | QA Lead / Finance Owner | Product Owner + QA Lead | **ACCEPTED (CONDITIONAL) — Cycle 1 closure; deferred to Cycle 2 / pre-production** |
| RR-09 | Production master correctness for every trade was not directly queried | QA seed verified against signed RCARD-02 source after QA-C1-003; production DB was not accessed | Engineering / Compliance | Compliance + Product Owner | **ACCEPTED (CONDITIONAL) — approved production pre-check still required before production** |

## 4. Current Go/No-Go recommendation

**Cycle 1 closure: CONDITIONALLY APPROVED by user-supplied sole-owner sign-off dated 22-Dec-2026. Production Go/No-Go: NOT APPROVED / deferred.** All 115 P0 cases have direct Pass evidence on the QA candidate. The user-supplied conditional approvals and conditional RR acceptance are recorded. Following a technical QA decision, **QA-C1-004 was fixed in `b362565` and retested**: health is now DB-aware and returns sanitized503 during an outage; fresh-fixture API regression is 494/494. Overall evidence is **138 Pass / 0 Fail / 74 Not Run** and controls are **2/33 fully Met, 31 Partial**. Production remains **NOT APPROVED** because 74 P1/P2 cases are still Not Run, full control coverage is incomplete, and production operational rehearsals have not been performed; the supplied condition defers these to Cycle 2 / pre-production.

**What must happen next:** (1) complete the remaining P1/P2 high-risk tranches and 33-control coverage in Cycle 2; (2) perform pre-production operational rehearsals and production master pre-check; (3) QA re-runs exit criteria and issues a separate production Go/No-Go. QA-C1-004 fix/retest is closed on evidence. Do not cite this Cycle 1 closure approval as production deployment authorisation.

## 5. Sign-off record — user-supplied entries, recorded 22-Dec-2026

- QA Lead decision: Approved (Conditional)   Signature: Varun Lal Yadav   Date: 22-Dec-2026
- Security/Privacy Reviewer decision: Approved (Conditional)   Signature: Varun Lal Yadav   Date: 22-Dec-2026
- Engineering/Release Manager decision: Approved (Conditional)   Signature: Varun Lal Yadav   Date: 22-Dec-2026
- UAT Representative decision: Approved (Conditional)   Signature: Varun Lal Yadav   Date: 22-Dec-2026
- Residual-risk acceptance (Product Owner / accountable owner): ☐ Accepted  ☐ Rejected  ☑ Conditional (conditions: Accepted by sole owner Varun Lal Yadav for Cycle 1 closure; remaining 74 P1/P2 cases and QA-C1-004 deferred to Cycle 2 / pre-production check)   Signature: Varun Lal Yadav   Date: 22-Dec-2026

**Post-acceptance QA action:** QA-C1-004 has since been fixed/retested under `b362565`; that item no longer remains open. The original user-supplied acceptance text above is preserved verbatim as the supplied record. The remaining 74 P1/P2 and production rehearsals/checks are still deferred as stated.
