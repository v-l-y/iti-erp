# Bihar Private ITI ERP Review - 1 January 2027

## Executive result

The existing architecture and protected workflows were preserved. The remaining failed browser test was caused by test-state/configuration, not application authorization or permissions:

- The application intentionally allows only one active Administrator.
- The API end-to-end suite creates an active Administrator in the shared disposable test database.
- The browser test later assumed that no Administrator existed.
- The test therefore found the Create Administrator button correctly disabled.
- The test now resets active Administrator test memberships through the guarded disposable-test fixture before exercising the step-up dialog.
- The test now uses unique rerun credentials and verifies the dynamically generated username.

No application logic change was needed for the Administrator failure.

## Fixes completed

| Area | Fix | Verification |
| --- | --- | --- |
| Browser test isolation | Added `revoke-active-administrators` to the disposable test fixture and invoked it before the Administrator step-up test. | Focused test passed; complete UI suite passed. |
| Rerunnable browser test | Generated unique Administrator username/email for every run. | Complete UI suite passed. |
| Browser assertion | Corrected the retained-form assertion to match the generated username. | Focused and complete UI suites passed. |

## Automated verification

| Check | Result |
| --- | --- |
| Schema parity | 1,640 definitions matched |
| PHP syntax | All reviewed backend PHP files passed |
| Frontend production build | Passed |
| Admission client checks | 152 passed |
| API end-to-end workflow checks | 802 passed, 0 failed |
| Authentication security negative checks | 59 passed, 0 failed |
| Browser UI checks | 38 passed, 0 failed |

The API suite exercised institute setup, core masters, affiliation/ITSU gates, batches/course years, admissions, provisional and active enrollment, DET/SIDH stages, exam attempts/results, certificate eligibility/issue, fees, payments, waivers/refunds/reversals, permissions and cross-institute isolation.

## Verified functionality

- Multi-institute tenant scoping and institute-selected access.
- Principal-only user/permission administration.
- Administrator creation and temporary-password change.
- Origin/CSRF/session protections and login throttling.
- Trade Unit affiliation and ITSU prerequisites.
- Batch and course-year creation, activation and date rules.
- Admission eligibility, date-window, capacity and approval gates.
- Provisional enrollment followed by PRN-based ACTIVE confirmation.
- Exam attempt/result/correction rules and certificate issue.
- Fee assignment, payment, receipt, ledger, due-date, waiver, refund and reversal workflows.
- Browser navigation, responsive layout, dialogs, IST timestamp rendering and major module screens.

## Untested functionality

- Live DGT/NCVT/SIDH/DET portal submission or file exchange.
- Live email/SMS delivery through production credentials.
- Production TLS, reverse proxy, WAF, backup/restore and disaster-recovery procedures.
- Production-scale load, concurrency and database failover.
- Real government-issued Aadhaar/APAAR/PRN/SRN/NTC values.
- Real Bihar Private ITI affiliation and inspection evidence.

## Regulatory compliance matrix

The project is a private-ITI ERP, not a government-ITICAT workflow. Rules below are limited to what was verifiable through official sources available on 1 January 2027. The source-by-source record, including the newer DGT order dated 31.12.2026, is in [Bihar DET / SIDH official sources](BIHAR_DET_OFFICIAL_SOURCES_2027-01-01.md).

| Requirement area | ERP treatment | Official source | Verification status |
| --- | --- | --- | --- |
| DGT examination/AITT and NTC | Records official attempt/outcome data and issues/records NTC details; does not publish or generate an official exam calendar. | [DGT Examination](https://dgt.gov.in/en/examination/examination-information) | Verified for the general AITT/NTC process. |
| 2026 CTS training calendar | The ERP consumes a trusted, operator-entered calendar and preserves calendar history. | [CTS-2026 Training Calendar with Annexures, revised 08-05-2026](https://dgt.gov.in/sites/default/files/2026-05/CTS-2026%20Training%20Calendar%20with%20Annexures_08_05_2026_Revised.pdf) | URL returned HTTP 200 and 7.9 MB PDF with a Last-Modified date of 11 May 2026. Full PDF text extraction was not reliable in the available web-fetch tooling; detailed clause-by-clause verification remains pending. |
| DGT affiliation and the third-shift rule | The ERP records affiliation status/order and blocks dependent mappings until affiliation is confirmed. A shift-3 ITSU now requires DST affiliation when created or reactivated, and a legacy non-DST shift-3 mapping cannot be used for a new batch/admission (`THIRD_SHIFT_DST_ONLY`). | [Affiliation Norms 2025](https://dgt.gov.in/en/node/3975), paras 2.1(iii), 4.3(i)-(viii); [de-affiliation order dated 30.04.2026](https://dgt.gov.in/en/node/4279) | **Verified and partly enforced.** Gate implemented 1 January 2027. The DST base-unit cap, MoU register and expiry/reversion remain open. |
| NCVT/SIDH/PRN/DET workflow | Local approval creates PROVISIONAL enrollment; DET upload/SRN and SIDH verification/PRN remain separate. The ERP now records an optional verification method (`AADHAAR_EKYC` or `NODAL_ITI`), PRN generation date, return reason and DET API late fee per trainee. | [DGT verification extension dated 16.12.2026](https://dgt.gov.in/en/node/5206), [migration/instructor-mapping extension dated 31.12.2026](https://dgt.gov.in/en/node/5229), [DET manuals](https://det.bihar.gov.in/usermanual.html) | **Verified for the schedule and local workflow.** Live portal mapping/upload is not implemented or tested. |
| Private ITI trade-unit capacity | Capacity derives from the affiliated CTS trade unit strength. | Project implementation plus trade curriculum master data | Verified for application behavior and API gates. Official per-trade curriculum values must remain trusted master data. |
| Bihar DET portal registration and admission process | The ERP models local trade units, shifts, SCVT/NCVT-agnostic CTS trades, admission, SENT_BACK and approval records. It does not submit DET forms or act as the DET portal. | [DET portal](https://det.bihar.gov.in/index.html); ITIMS [Private ITI Registration](https://det.bihar.gov.in/assets/manual/ITIMS_DET_PDF_V_1.0/DET_ITIMS_Private%20ITI%20Registration_V%201.0.pdf) and [Student Admission](https://det.bihar.gov.in/assets/manual/ITIMS_DET_PDF_V_1.0/DET_ITIMS_Student%20admisson%20UM_V%201.0.pdf) manuals; public notices 1994, 1995, 2179, 2413 and the SIDH correction notice | **Verified as public portal workflow evidence.** Dropdown values, current fee rates and portal integration remain unverified. |
| Bihar private-ITI affiliation, fee, SCVT and statutory rules | The ERP keeps the existing state fields but does not invent State rules. | [DET portal](https://det.bihar.gov.in/index.html) and public ITIMS manuals | **Still a compliance gap.** A current State affiliation norms order, binding private reservation/domicile order, 2027-28 fee order, full SCVT trade list and Bihar ITI Act/Rules were not located. |
| Bihar reservation/domicile handling | ERP stores Bihar categories and applies implemented validation, while retaining central OBC separately. | BCECEB ITICAT prospectus rules are cited for the Government/ITICAT route; no binding private-direct-admission order was located. | **Compliance gap for private direct admission.** Implementation remains configurable as recorded in Open Decisions. |
| NIMI seat matrix and instructor mapping | Capacity in the ERP is still the CTS unit strength; NIMI seat-matrix entry and instructor IPRN mapping remain removed from current code scope. | DET notice **1995 dated 08.10.2026** refers to admission according to the NIMI portal seat matrix; DGT's 31.12.2026 order extends instructor mapping to 04.01.2027. | **Open scope decision.** Official process evidence exists, but the owner's scope decision and the State matrix detail are still needed. |
| SIDH field mapping/export | ERP stores observed portal status, return details and form data but does not claim automatic upload/export compatibility. | DET manuals show the portal fields and workflow but do not publish the export specification. | **Gap documented in [Open Decisions](OPEN_DECISIONS.md).** |
| 2027+ CTS cut-offs and calendars | ERP accepts operator-entered master data and does not invent or carry forward cut-offs. The 2026-27 SIDH verification end date (08.01.2027) is recorded on the session and shown as a dashboard warning. | [DGT order dated 16.12.2026](https://dgt.gov.in/en/node/5206); [31.12.2026 extension](https://dgt.gov.in/en/node/5229) | **Partial.** 2026-27 dates are entered. No current 2027-28 DGT CTS calendar was found, so its master data stays empty. |

## Cross-module and database consistency

The API end-to-end suite passed 802 checks, including:

- Admission approval and seat consumption under the batch lock.
- Provisional-to-ACTIVE transition only after SIDH/PRN confirmation.
- Fee-account consistency with admission-date fee structures.
- Exam and certificate eligibility against the latest course-year outcomes.
- Cross-institute isolation.
- Concurrent/negative authorization checks.
- Audit-sensitive actions and permission boundaries.

The fresh-schema versus baseline/migration parity test matched 1,640 definitions. No database inconsistency was identified in the tested disposable database.

## Remaining regulatory compliance gaps

1. The DET portal workflow and several notices are now verified, but a current State-level private-ITI affiliation norms order, binding private admission/reservation/domicile rule, fee notification for 2027-28 and Bihar ITI Act/Rules were not located.
2. The 2026 CTS calendar PDF was reachable earlier, but a reliable clause-by-clause extract was not available through the fetch tooling. The third-shift rule itself was checked in the Affiliation Norms and the 30.04.2026 order.
3. The SIDH/DET export format and exact 22-vs-23 field mapping remain unresolved. The DET admission manual confirms the portal has `Trainee Type` and dual-course fields but does not give the accepted option values.
4. Live SIDH/DET upload, PRN/SRN exchange and the DET `Sent Back` correction workflow were not tested. The migration and verification notices describe a State-led process.
5. Official 2027-28 cut-offs and calendars are not present.
6. Trade-wise PwD curriculum mapping and official certificate-field terminology remain unresolved.
7. The NIMI seat-matrix and instructor-mapping scope has not been approved for code; the owner's removal decision remains recorded, with the official notices listed as an open decision.
8. SCVT/NCVT portal registration is visible, but the complete SCVT trade list and State Trade Certificate path are not implemented or verified.

## Production deployment blockers

The system must not be claimed production-ready until all critical blockers below are closed:

- Obtain and document the still-missing Bihar rules for private-ITI affiliation, private admission/reservation, 2027-28 fees and the SCVT/statutory position. The DET manual and notice set is already recorded.
- Complete a clause-by-clause review of the applicable DGT CTS calendar/curricula.
- Confirm SIDH/DET field mapping and obtain a documented export/import decision.
- Execute live or government-authorized test-environment portal exchanges.
- Validate production TLS, secrets, backups, monitoring, alerting and restore procedures.
- Approve a production database upgrade plan from a database-specific preflight; never import the fresh schema over a populated database.
- Complete legal/privacy review for Aadhaar, APAAR, student identity and document retention.

## Final classification

- **Verified functionality:** local automated API, security, schema and browser workflows.
- **Untested functionality:** live government portal, live email and production infrastructure.
- **Regulatory compliance gaps:** missing State private-ITI norms/fees/SCVT law, unresolved NIMI seat-matrix scope, and unresolved SIDH/export/certificate mappings. DET portal workflow, the DGT third-shift rule and the 2026-27 SIDH schedule are now documented from official sources.
- **Production blockers:** official-source sign-off, live portal verification and production operations/security validation.
