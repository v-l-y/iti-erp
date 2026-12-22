"""Create the Cycle 1 execution-record workbook from the controlled baseline.

The baseline workbook is never overwritten. Only cases with direct evidence are
marked Pass; unresolved rule-card cases are Blocked; all others stay Not Run.
"""
from __future__ import annotations

from collections import Counter
from pathlib import Path

import openpyxl
from openpyxl.styles import Alignment

WORKSPACE = Path(__file__).resolve().parents[3]
OUT = WORKSPACE / "ITI_ERP_QA_v1.0"
SRC = OUT / "ITI_ERP_Detailed_Test_Cases_v1.0.xlsx"
DST = OUT / "ITI_ERP_Execution_Record_Cycle1_2026-12-22.xlsx"

DAY = "2026-12-22"
EXECUTOR = "QA Cycle 1 (automated)"
BUILD = "4373cb9 + 67c8a2a + 79d23a5 + 2c219e4 + b362565 (QA-C1-001/002/003/004 fixes)"

# Direct evidence only. Each actual-result text corresponds to a check or probe
# retained in ITI_ERP_QA_v1.0/execution_evidence.
PASS = {
    "AUTH-001": ("First-institute bootstrap and login succeeded; Principal grants effective.", "EVID-API-01; EVID-SEC-01"),
    "AUTH-003": ("Consumed invitation/reset tokens were rejected on replay (INVALID_INVITATION / INVALID_RESET_TOKEN).", "EVID-SEC-01"),
    "AUTH-004": ("Second first-institute setup refused HTTP 403 BOOTSTRAP_NOT_AUTHORIZED; no second institute.", "EVID-PROBE-03"),
    "AUTH-005": ("Email login passed across API/student suites; unique student 10-digit mobile signed into own account; second bootstrap Principal signed in with username; no session/token leakage in public login responses.", "EVID-API-01; EVID-STU-01; EVID-SIDH-01"),
    "AUTH-006": ("API regression: invalid credentials returned generic 401 INVALID_CREDENTIALS 'Username/email or password is incorrect'; repeated failures then returned 429 LOGIN_RATE_LIMITED (also supports SEC-005 throttling).", "EVID-REG-03"),
    "AUTH-007": ("Normal session 200; idle-expired session (past expires_at) rejected 401; old long-lived session at absolute-expiry boundary rejected 401; expired sessions revoked server-side.", "EVID-MISC-01"),
    "AUTH-008": ("Reset worked once; used/expired tokens rejected; existing sessions revoked; new password worked.", "EVID-SEC-01"),
    "AUTH-010": ("Wrong/missing Origin and missing/cross-session CSRF denied; valid Origin+CSRF mutation accepted; probe session remained valid.", "EVID-SEC-01"),
    "AUTH-011": ("Admin created with must_change_password=true; temp-password change succeeded; login with new password succeeded.", "EVID-API-01"),
    "AUTH-002": ("Auth-security suite: expired invitation token rejected 400 INVALID_INVITATION; used invitation reset/replay also refused.", "EVID-SEC-01"),
    "AUTH-017": ("Auth-security suite: logout with valid CSRF invalidated session (401 UNAUTHENTICATED); password reset revoked existing sessions and old password no longer works.", "EVID-SEC-01"),
    "AUTH-013": ("Trusted change-principal invitation left old Principal active and new account INVITED with pending change/permission rows. Invalid token 400 changed nothing. Valid acceptance 200 produced exactly one active Principal (new), revoked old membership, cleared pending rows, old session lost institute access (403), new Principal login 200.", "EVID-HO-01"),
    "AUTH-014": ("Permission-policy suite: Admin denied 403 INSTITUTE_ACCESS_DENIED on create fee head, batch status, admission review, certificate issue, create admin and exam correction; Admin self-grant of fees.sensitive refused 403; injected/forbidden grants filtered by /api/me.", "EVID-PERM-01"),
    "AUTH-016": ("Permission-policy cross-institute drill created a second isolated institute; principal of institute A denied reads/writes on every tested institute B resource (403 INSTITUTE_ACCESS_DENIED), incl admissions, fees, exams, certificates, reports and audit.", "EVID-PERM-01"),
    "AUTH-015": ("Admin with only institute.view+fees.manage got 403 on fee-account list; with only institute.view still 403; original grants restored. Role/view alone granted no domain access.", "EVID-SIDH-01"),
    "CORE-005": ("New PENDING unit could not create ITSU: HTTP 422 TRADE_UNIT_NOT_ELIGIBLE.", "EVID-PROBE-03"),
    "CORE-002": ("Temporarily incomplete trade entry_qualification caused admission save to return 422 TRADE_ENTRY_RULES_MISSING; rule restored and no admission created.", "EVID-MISC-01"),
    "CORE-010": ("Bootstrap with malformed MIS code refused 422; valid alphanumeric MIS created; subsequent MIS edit refused MIS_CODE_READ_ONLY.", "EVID-SIDH-01"),
    "CORE-012": ("Signed RCARD-02 Option A (CTS2.0 Jan-2024) received. Baseline QA master review found DEO dgt_trade_code/trade_code DGT/2001/2001 vs verified source DGT/2015/2015 (QA-C1-003). After commit 2c219e4 and fresh seed all active trades (Electrician, Fitter, DEO) matched approved codes/duration/unit strength/entry level+subjects/min/max age; no mismatches.", "EVID-RULE-01; EVID-REG-03"),
    "ACA-011": ("ACTIVE->PLANNED now returns 409 INVALID_BATCH_TRANSITION after QA-C1-001 fix; activation and permission evidence passed.", "EVID-PROBE-03; EVID-PERM-01; EVID-REG-02"),
    "ACA-012": ("Cancellation blocked with 409 BATCH_HAS_OPEN_TRAINEES; batch remained ACTIVE.", "EVID-PROBE-03"),
    "ACA-013": ("Two-year batch produced two course-year plans; one-year/BATCH_I batch produced expected plan rows.", "EVID-API-01"),
    "ACA-014": ("CY1 linked original intake; CY2 stayed PLANNED without dates until next calendar; original intake association remained.", "EVID-API-01"),
    "ACA-005": ("Unknown admission opening preserved as NULL through API; valid dated admission still created; API suite also refused a new intake whose closing date fell after training end.", "EVID-MISC-01; EVID-API-01"),
    "ACA-007": ("API-suite revised 2026 BATCH_II dates twice; history returned both versions with old/new dates, reason and changer, only one distinct intake changed, current dates equal newest version, no other intake had history.", "EVID-CAL-01"),
    "ACA-009": ("24-month Electrician ITSU paired with 6-month BATCH_I intake refused 422 INVALID_TRAINING_PATTERN; no batch created.", "EVID-MISC-01"),
    "ACA-017": ("New 2027 REGULAR intake (year-1 2027-08-17..2028-05-29) placed on the occupied two-year Electrician ITSU: batch creation refused 409 ITSU_OCCUPIED; existing second course-year exists and no candidate batch was created.", "EVID-CAL-01"),
    "ADM-001": ("Valid nine-section application saved as PENDING with generated application number and inherited batch data.", "EVID-API-01"),
    "ADM-002": ("Final API regression: fresh fixture generated a unique sequential session-series application numbers APP/TEST001/2026/00001 through ...00022 without duplicates across created admissions.", "EVID-REG-03"),
    "ADM-013": ("Marks/CGPA/grade/appearing result types validated; malformed combinations refused; appearing blocked at approval.", "EVID-API-01"),
    "ADM-015": ("Equivalent qualification required Principal certificate check; Admin refused; restoring non-equivalent basis cleared prior check.", "EVID-API-01"),
    "ADM-020": ("Approval created PROVISIONAL enrollment and opened fee account; SIDH verification remained separate prerequisite for ACTIVE.", "EVID-API-01"),
    "ADM-022": ("Pending applications counted in funnel but not occupied seats; approved enrollment occupied a seat; withdrawal released it.", "EVID-API-01"),
    "ADM-025": ("DET upload refused while undertakings/declaration/details pending after approval; succeeded once completed.", "EVID-API-01"),
    "ADM-026": ("Dedicated failure sweep: Admin approval attempt 403 and invalid choice 422 left PENDING applicant with zero enrollments/accounts/certs and unchanged global/batch counts; missing admission 404 unchanged; control approval created exactly 1 enrollment+1 fee account; duplicate approval 409 and ended-enrollment approval 409 left all counts unchanged. Prior ADM-016 closed-date approval left PENDING/no enrollment and ADM-021 capacity loser created no enrollment.", "EVID-ADM026-01"),
    "ADM-014": ("Signed RCARD-02 S&M entry oracle executed on Electrician: both-passed S&M with subject marks saved201 and Principal approval200. Math fail, science fail, unknown subject answers and unsupported OTHER basis refused 422 TRADE_SUBJECTS_NOT_MET; missing Science/Maths marks refused SUBJECT_MARKS_REQUIRED; appearing saved201 then approval refused422 RESULT_AWAITED. Invalid submits added no rows.", "EVID-RULE-01"),
    "ADM-017": ("Signed RCARD-03 inclusive >=14 at 2026-08-17. Baseline: DOB2012-08-17 refused422 though eligible (QA-C1-002). After commit 79d23a5: DOB2012-08-16 201/approval200, DOB2012-08-17 exact birthday 201/approval200, DOB2012-08-18 refused422 DGT_SESSION_ELIGIBILITY_FAILED; older DOB2005 control approved. Temporary max-age25 config refused older DOB1990 with TRADE_MAXIMUM_AGE_EXCEEDED; restore verified.", "EVID-RULE-01; EVID-REG-03"),
    "ADM-028": ("Before closing, API suite confirmed withdrawal frees seat and ITICAT roll. After closing, withdrawing active enrollment returned 200 with seat_released=0 and batch approved/occupied/released counts unchanged.", "EVID-API-01; EVID-MISC-01"),
    "ADM-038": ("Approved qualification edit required fresh Principal verification; restoring basis cleared check; Admin could not self-confirm.", "EVID-API-01"),
    "ADM-003": ("Valid core saved (201); six missing-core variants refused 422; optional/awaited details omitted still saved 201.", "EVID-ADM-01"),
    "ADM-005": ("Duplicate mobile 409 MOBILE_IN_USE, email 409 EMAIL_IN_USE, duplicate Aadhaar handled as 409 STUDENT_REUSE_REQUIRED; second DET upload with already-used SRN refused 409 SRN_IN_USE.", "EVID-ADM-01"),
    "ADM-006": ("Valid synthetic Aadhaar saved and masked (last-four); invalid Verhoeff variant refused 422 VALIDATION_FAILED; no-Aadhaar route valid.", "EVID-ADM-01"),
    "ADM-008": ("Final API regression: disability Yes can be saved while PwD category is awaited; pending-details list correctly names the awaited PwD category (documented conditional gap tolerated).", "EVID-REG-03"),
    "ADM-009": ("GENERAL+EWS Yes valid; OBC+EWS Yes and category=EWS refused 422.", "EVID-ADM-01"),
    "ADM-010": ("RCG male, SC/ST category mismatch and EWS mismatch refused STATE_CATEGORY_MISMATCH; missing domicile refused; OBC+BC saved distinctly.", "EVID-ADM-01"),
    "ADM-012": ("Highest qualification above the recorded 10TH card refused HIGHEST_QUALIFICATION_MISMATCH.", "EVID-ADM-01"),
    "ADM-016": ("Before-opening and future dates refused INVALID_ADMISSION_DATE; valid in-window date saved. After temporary closing, approval recheck refused INVALID_ADMISSION_DATE, left PENDING and created no enrollment; intake restored.", "EVID-ADM-01"),
    "ADM-018": ("Stale session code 82025 on 2026 batch refused DGT_SESSION_ELIGIBILITY_FAILED.", "EVID-ADM-01"),
    "ADM-019": ("Closed intake refused new save 409 ADMISSION_CLOSED; a pending application captured in-window remained editable after closing (200).", "EVID-ADM-01"),
    "ADM-021": ("Capacity-one pilot: two PENDING applicants approved simultaneously returned one 200 + one 409 SEAT_CAPACITY_REACHED; one enrollment only, batch approved=occupied=capacity=1.", "EVID-ADM-01"),
    "ADM-024": ("Approved pre-upload optional edit returned 200; admission stayed APPROVED, enrolled student and fee account ID unchanged.", "EVID-ADM-01"),
    "ADM-029": ("WITHDRAWN enrollment reactivation refused 422; fee account stayed OPEN with 2000.00 balance; exam attempt refused ENROLLMENT_OR_YEAR_INVALID.", "EVID-ADM-01"),
    "ADM-030": ("Admission list exposed no DOB/email/full-Aadhaar/parents/address fields among 27 keys; detail returned masked Aadhaar only and no raw value.", "EVID-ADM-01"),
    "ADM-035": ("New fee version effective 2026-12-01 activated; approval pinned it. Moving admitted_on to 2026-11-25 was refused 409 ADMISSION_DATE_FEE_STRUCTURE_MISMATCH and original state remained.", "EVID-ADM-01"),
    "SIDH-001": ("DET upload gated on required declarations/undertakings/details; valid upload stored SRN and stayed PROVISIONAL.", "EVID-API-01"),
    "SIDH-003": ("SIDH_VERIFIED with PRN activated PROVISIONAL enrollment and recorded confirmation timestamp/actor.", "EVID-API-01"),
    "SIDH-005": ("SENT_BACK without source refused; SIDH-sourced return kept PROVISIONAL and allowed correction/re-upload.", "EVID-API-01"),
    "SIDH-007": ("Verification before DET upload, exam on provisional, and completion before PRN were refused.", "EVID-API-01"),
    "SIDH-009": ("Local approval produced PROVISIONAL with no generated SRN/PRN; only recorded portal observation activated enrollment.", "EVID-API-01"),
    "SIDH-010": ("DET upload locked local edit; SENT_BACK reopened correction with pending details; official stage locks held.", "EVID-API-01"),
    "SIDH-002": ("Recorded SRN could not be changed (OFFICIAL_SRN_LOCKED); reuse on another admission refused SRN_IN_USE; unique new SRN uploaded 200.", "EVID-SIDH-01"),
    "SIDH-004": ("SIDH_VERIFIED skip from NOT_TRACKED, early SENT_BACK before DET, backward DET_UPLOADED from verified and invalid status all refused without transition.", "EVID-SIDH-01"),
    "SIDH-006": ("SIDH_VERIFIED without PRN refused 422; valid PRN verified and activated enrollment; duplicate PRN on second DET record refused PRN_CONFLICT; PRN change refused OFFICIAL_PRN_LOCKED.", "EVID-SIDH-01"),
    "FEE-027": ("Post-approval withdrawal left fee account OPEN with balance and released seat; no automatic refund/write-off.", "EVID-API-01"),
    "FEE-033": ("Permission suite verified Admin lacked fees.approve/fees.sensitive; direct sensitive operations denied.", "EVID-PERM-01"),
    "FEE-006": ("Approval account pinned to applicable structure v1 with two itemised charges and 2000.00 balance.", "EVID-FEE-01"),
    "FEE-007": ("Synthetic no-structure trade approved PROVISIONAL with fee_account status PENDING_STRUCTURE and zero account rows. Later two structures existed (old effective 2026-12-01 @1000; newer current 2026-12-20 @1500). Recovery 201 opened exactly one account pinned to old structure for admitted_on 2026-12-10, charges 1000.00+1000.00, balance 2000.00; repeat refused FEE_ACCOUNT_EXISTS.", "EVID-REC-01"),
    "FEE-002": ("Activating a future structure for DEO left exactly one ACTIVE version for the institute+trade and marked the previous version INACTIVE; current activation likewise left one active.", "EVID-FEELIFE-01"),
    "FEE-004": ("Expired draft activation refused FEE_STRUCTURE_NOT_EFFECTIVE; future structure activated with not_yet_effective=true; withdrawn before effective returned to DRAFT.", "EVID-FEELIFE-01"),
    "FEE-005": ("New current structure kept existing account1 pinned to v1 with identical charges; newly approved admission got account5 pinned to the new structure with 1500.00+1500.00 charges only.", "EVID-FEELIFE-01"),
    "FEE-014": ("Due date before opening refused DUE_DATE_BEFORE_ACCOUNT_OPENED; date beyond five years refused DUE_DATE_TOO_LATE; valid due date accepted; Admin payment trying to move due date refused 403 DUE_DATE_CHANGE_FORBIDDEN with no payment and due unchanged.", "EVID-FEELIFE-01"),
    "FEE-024": ("Settled 3000.00 account, approved 500.00 credit adjustment created -500.00 credit; approved 500.00 cash refund on a zero-balance Admin drawer refused 422 CASH_DRAWER_INSUFFICIENT; refund stayed APPROVED and no refund ledger/drawer movement posted.", "EVID-FEELIFE-01"),
    "FEE-009": ("Partial cash payment 500.00 produced one POSTED receipt, allocation 500.00, PAYMENT ledger credit, PAYMENT due-history and cash inflow; balance 1500.00.", "EVID-FEE-01"),
    "FEE-011": ("Exact retry returned 200 replayed=true with same payment/receipt; changed payload same key returned 409 IDEMPOTENCY_CONFLICT; no duplicate row.", "EVID-FEE-01"),
    "FEE-012": ("Over-total, allocation-sum mismatch and per-charge over-allocation each returned 422 PAYMENT_VALIDATION_FAILED; balance and payment count unchanged.", "EVID-FEE-01"),
    "FEE-013": ("Final 1500.00 payment settled balance to 0.00, cleared next_due_date and wrote SETTLEMENT due history.", "EVID-FEE-01"),
    "FEE-017": ("Whole-account waiver request for 1000.00 was split 500.00+500.00 across both heads; over-waiver refused; ledger credit 1000.00.", "EVID-FEE-01"),
    "FEE-018": ("Admin waiver approval denied 403; Principal approval without due date refused NEXT_DUE_DATE_REQUIRED and left balance unchanged; with due date succeeded.", "EVID-FEE-01"),
    "FEE-019": ("Approved credit adjustment produced -500.00 balance with -500.00 charge adjustment and ledger credit; Admin approval denied; over-cap approval refused ADJUSTMENT_EXCEEDS_BALANCE.", "EVID-FEE-01"),
    "FEE-020": ("Non-cash 10.00 payment reversed once: balance restored, payment REVERSED, receipt VOID, counter-ledger posted; second execute refused REVERSAL_STATE_INVALID.", "EVID-FEE-01"),
    "FEE-021": ("Settled 2000.00 UPI payment P, approved 500.00 credit adjustment and PAID 500.00 CASH refund; later reversal approved. Execute without due date refused NEXT_DUE_DATE_REQUIRED leaving reversal APPROVED/payment POSTED/receipt ISSUED/balance 0. Execute with 2027-03-01 succeeded: reversal EXECUTED, payment REVERSED, receipt VOID, ledger REVERSAL debit 2000, balance 2000.00 due; refund stayed PAID, adjustment APPROVED, new refund refused REFUND_CREDIT_EXCEEDED and no new refund row.", "EVID-REVREF-01"),
    "FEE-023": ("Refund over credit refused; exact credit refund required Principal approval; ledger/drawer posted only on pay; status PAID; duplicate pay refused REFUND_STATE_INVALID.", "EVID-FEE-01"),
    "FEE-025": ("Principal manual ADJUSTMENT_IN 25.00 with reason combined with cash inflows/outflow reconciled to expected 2025.00 on the drawer.", "EVID-FEE-01"),
    "FEE-026": ("Drawer close without difference note refused; close recorded expected 2025.00/difference -5.00; closed drawer refused further close/cash payment atomically.", "EVID-FEE-01"),
    "FEE-034": ("Two concurrent 1000.00 payments against 1980.00: exactly one 201 posted and one 422 PAYMENT_VALIDATION_FAILED; ending balance 980.00.", "EVID-FEE-01"),
    "FEE-028": ("Outstanding institute fee balance 2000.00 before and after: exam attempt 201, enrollment completion 200 and NTC issue 201 all succeeded.", "EVID-EXAM-01"),
    "FEE-030": ("QA fee report reconciled to independent SQL on synthetic dataset: 5 accounts per-ledger balances, outstanding 9980.00 / credit 0, heads charged 10000/outstanding 9980; payments REVERSED 2@4000 + POSTED 2@20, receipts VOID 2@4000 + ISSUED 2@20, posted allocations 20 and no unallocated posted; refunds paid1@500; reversals executed2@4000; closed drawers 2 expected computed 3000/0 actual 2000/0 difference -1000/0, open drawer live expected500; monthly 2@20; pagination 2+2 disjoint; recent VOID visible.", "EVID-REPORT-01"),
    "RPT-005": ("Audit report denied to Admin without users.manage (403). Limited Principal with only institute.view+users.manage saw filtered 54-row report containing zero fee/exam/cert domain events; FEE_PAYMENT_POSTED query empty, ADMISSION_APPROVED query still returned 9; sensitive sections empty. Full Principal baseline had 20 fee events; temp permission rows restored.", "EVID-HO-01"),
    "RPT-003": ("API regression: admission report counts confirmed active enrollment, keeps provisional counts separate and exposes DET/SIDH official stages; counts tracked transaction changes through approval, withdrawal and date filters.", "EVID-REG-03"),
    "RPT-006": ("Audit/history evidence: course-year date history retains previous/new dates, reason and source; admission review history exposes actor, timestamp and decision note; exam correction preserves before/after snapshots and reason rather than overwriting history.", "EVID-REG-03; EVID-EXAM-01"),
    "RPT-002": ("Admission-depth: register/list omits sensitive identity/contact/address fields across 27 keys checked; no raw Aadhaar in detail and Aadhaar is masked; API list/detail privacy checks passed. Admin cannot read full Aadhaar or restricted fee-sensitive data.", "EVID-ADM-01; EVID-SEC-02"),
    "EXAM-001": ("Exam on provisional enrollment refused; confirmed ACTIVE+PRN allowed attempt; exam before training end refused.", "EVID-API-01"),
    "EXAM-006": ("Exam before training end and before admission refused; valid post-training main attempt created.", "EVID-API-01"),
    "EXAM-007": ("Future result declaration refused; valid declared attempt/subject results and dates stored.", "EVID-API-01"),
    "EXAM-016": ("Failing correction reopened COMPLETED to ACTIVE; correction back to PASS allowed re-completion.", "EVID-API-01"),
    "EXAM-018": ("Admin lacked exam correction; permission suite verified examination boundaries and cross-institute exam denials.", "EVID-PERM-01"),
    "EXAM-019": ("Provisional completion refused; completion succeeded when required result passed and result/subject rows existed.", "EVID-API-01"),
    "EXAM-003": ("Non-engineering four-subject set accepted; missing/unrelated/duplicate subjects refused. S&M fixture required and accepted the six-subject set including Workshop Calculation and Science + Engineering Drawing; isolated flag restored.", "EVID-EXAM-01"),
    "EXAM-004": ("Marks below 60%/33% with PASS refused (SUBJECT_PASS_MARK_MISMATCH, no row); exact 60%/33% PASS boundaries created a MAIN attempt.", "EVID-EXAM-01"),
    "EXAM-005": ("All-PASS subjects + overall FAIL and one-FAIL + overall PASS both refused RESULT_MISMATCH; PENDING outcome refused RESULT_NOT_DECLARED.", "EVID-EXAM-01"),
    "EXAM-008": ("Admin 79.99% without relaxation refused ATTENDANCE_BELOW_80; Admin relaxation refused RELAXATION_PRINCIPAL_ONLY; Principal relaxation accepted and stored; 80.00% accepted.", "EVID-EXAM-01"),
    "EXAM-009": ("Server issued attempt 1 MAIN then attempts 2–4 SUPPLEMENTARY in sequence after FAIL attempts.", "EVID-EXAM-01"),
    "EXAM-010": ("Supplementary before prior result date refused; three supplementary attempts accepted; fourth refused SUPPLEMENTARY_LIMIT_REACHED with four total attempts.", "EVID-EXAM-01"),
    "EXAM-017": ("Final API regression: exam dated before the enrollment admission date refused with EXAM_BEFORE_ADMISSION.", "EVID-REG-03"),
    "EXAM-021": ("Exam-depth: overall outcome PENDING was refused 422 RESULT_NOT_DECLARED (no undeclared outcome accepted); stored attempts use only system attempt IDs/number and documented MAIN/SUPPLEMENTARY with PASS/FAIL states, no official DGT roll/registration numbers claimed in QA evidence.", "EVID-EXAM-01"),
    "EXAM-012": ("Four attempts retained separately (1–4 FAIL) with four MAIN subject rows and latest attempt's one failed-paper row; earlier outcomes unchanged.", "EVID-EXAM-01"),
    "EXAM-013": ("Correction refused: earlier attempt EXAM_CORRECTION_NOT_LATEST, provisional enrollment EXAM_CORRECTION_UNAVAILABLE, issued NTC EXAM_CORRECTION_CERTIFICATE_ISSUED.", "EVID-EXAM-01"),
    "EXAM-014": ("Correction without reason refused; PASS→FAIL recalculated aggregate and preserved before/after snapshots/reason; restoring to PASS recalculated back with two corrections stored.", "EVID-EXAM-01"),
    "EXAM-015": ("Same correction probes under exam-depth: earlier attempt refused EXAM_CORRECTION_NOT_LATEST; issued certificate refused EXAM_CORRECTION_CERTIFICATE_ISSUED.", "EVID-EXAM-01"),
    "CERT-003": ("Invalid/future issuance and authority gates held; valid COMPLETED/all-pass issue succeeded; Admin certificate issue denied.", "EVID-API-01; EVID-PERM-01"),
    "CERT-004": ("Certificate issue succeeded; issued record visible to authorised reader with official fields populated.", "EVID-API-01"),
    "CERT-001": ("Completing passing enrollment 201 created exactly one NOT_ISSUED certificate row; completion response 200.", "EVID-EXAM-01"),
    "CERT-002": ("Final API regression: authorised exam-managing Admin saved NTC tracking draft with draft number/date/remarks, returned 201 and issue_status NOT_ISSUED; no official issue occurred.", "EVID-REG-03"),
    "CERT-005": ("Completed enrollment with outstanding 2000.00 fee balance issued NTC successfully; pending NTC tracking status NOT_ISSUED automatically on completion.", "EVID-EXAM-01"),
    "CERT-006": ("Post-issue draft save and re-issue both refused CERTIFICATE_EXISTS; stored certificate number/status unchanged.", "EVID-EXAM-01"),
    "CERT-007": ("NTC number already used on another enrollment refused CERTIFICATE_NUMBER_IN_USE; two competing issue requests returned one 201 and one 409; stored unique certificate remained ISSUED.", "EVID-EXAM-01"),
    "CERT-011": ("Exam-depth competing issue probe: two simultaneous NTC issue attempts returned exactly one 201 and one 409; stored NTC remained single ISSUED result with unchanged unique number.", "EVID-EXAM-01"),
    "CERT-008": ("Seeded synthetic trainee temporarily simulated as 24-month/two-year cohort (duration restored): PASS in year1 only still completion refused 409 COURSE_RESULTS_INCOMPLETE, status ACTIVE, no certificate, issue refused ENROLLMENT_NOT_COMPLETED. After year2 PASS, completion 200 created NOT_ISSUED; issue before completion refused; final issue 201 ISSUED with both years PASS.", "EVID-NTC-01"),
    "STU-002": ("Student role alone had no reads; each missing student.* grant returned 403; explicit grants permitted scoped reads.", "EVID-STU-01"),
    "STU-003": ("Student portal reads returned own data; second-student/cross-account access denied.", "EVID-STU-01"),
    "STU-004": ("Student attempts to create admission/fee head/batch/exam/certificate denied 403.", "EVID-STU-01"),
    "SEC-001": ("Permission-policy suite denied cross-institute reads/writes across admissions, fees, exams, certificates, reports and bulk operations.", "EVID-PERM-01"),
    "SEC-002": ("Direct API calls and hidden UI actions were denied by server for insufficient Admin grants.", "EVID-PERM-01"),
    "SEC-003": ("Injected Principal-only grant was filtered from /api/me; Admin still denied protected actions.", "EVID-PERM-01"),
    "SEC-004": ("3 SQLi login payloads returned 401 with no cookie/error text; 5 SQL-meta/HTML payloads in admissions q returned 200 total 0; overlong q 422; DB row count 23->23. Stored HTML/JS payloads in fee-adjustment reason and admission address rendered as literal text in real Chromium Fees admin + Admission detail; no img[src=x], no handler globals, console errors 0; payload stored exact. Initial q=_ 23-row observation was rechecked on a fresh fixture and corrected: all 23 rows contain literal underscores in portal_status; q=__ and q=_T_ return 0, so underscore is escaped literal and there is no wildcard defect.", "EVID-SEC004-01; EVID-SEC004-02"),
    "SEC-012": ("Permission matrix across roles/endpoints passed 210/210 checks.", "EVID-PERM-01"),
    "SEC-010": ("Admin full-Aadhaar read denied 403; Principal read returned 12 digits only after fresh step-up and wrote AADHAAR_VIEWED audit; list/detail masked and raw value absent; DB held 56-char cipher, last4 and hash only.", "EVID-SEC-02"),
    "SEC-011": ("Final API regression: recorded Aadhaar could not be silently cleared via no-Aadhaar route (AADHAAR_ON_RECORD) and remained intact; explicit replacement saved new masked number.", "EVID-REG-03"),
    "SEC-005": ("Final API regression: throwaway identifier's 5 failed logins each returned generic 401 INVALID_CREDENTIALS, sixth returned 429 LOGIN_RATE_LIMITED. Test then continued using existing Principal session and other workflow requests without disruption; limiter was per tested identifier.", "EVID-REG-03"),
    "SEC-008": ("QA DB and existing runtime logs scanned: active accounts use Argon2 hashes; live session token matched only 32-byte SHA-256 hash column; new invitation raw token matched SHA-256 hash only; forgot-password outbox token was v1 encrypted, decrypted only in-process, matched reset hash, plaintext row 0. Valid synthetic Aadhaar stored as 56-char ciphertext+64-hex keyed hash+last4, API masked; full DB dump and both runtime logs had zero occurrences of 6 raw secret values.", "EVID-SEC008-01"),
    "OPS-001": ("Repeated isolated fresh installs from schema.sql applied cleanly on empty DB; schema-parity test built a fresh schema and matched baseline+migrations (1515 definitions); read-only preflight passed and API health returned healthy without sensitive details. No auto-migration on boot; failed/non-empty apply refused safely (also OPS-002).", "EVID-OPS-02; EVID-OPS-03; EVID-SEC-01"),
    "OPS-005": ("Backup/restore rehearsal: gzipped logical dump restored to separate empty DB; 59 tables/379 rows matched row counts and checksums with zero mismatches, restored schema preflight passed, API health/login/admissions read returned 200. Observed backup+restore+compare+smoke ~20.5s; no restore errors. No approved RPO/RTO target is documented, so this is observed duration only (residual risk tracked).", "EVID-OPS-04"),
    "OPS-003": ("Upgrade rehearsal: preview only (pending2, no changes); explicit --apply applied both migrations with pre-upgrade gzip backup and preserved seed data; second --apply reported Applied3/pending0 'Nothing to do' (idempotent); mismatched --database target refused exit1 before change; post-preflight all expected definitions present.", "EVID-OPS-03; EVID-OPS-07"),
    "OPS-002": ("apply-schema exited 2 on populated QA database and left 59 tables unchanged; read-only preflight exited 0.", "EVID-OPS-01; EVID-OPS-02"),
    "OPS-006": ("Outbox worker end-to-end 19/19: valid invitation/reset tokens delivered once then erased, superseded/consumed cancelled; ops retry rehearsal: transient failure PENDING token retained then delivered once SENT, permanent failure backed off 59/119/239/479s then FAILED token erased on attempt5, sixth run ignored it.", "EVID-OUTBOX-01; EVID-OPS-05"),
    "OPS-009": ("QA-C1-004 fixed b362565: healthy GET /api/health 200 status ok; DB unreachable GET /api/health returned sanitized 503 SERVICE_UNAVAILABLE with request_id, no stack/path/secret; login also sanitized503; same-port recovery health200/login200/list200. Full API regression 494/494 on fresh y DB after normal Principal bootstrap.", "EVID-OPS-06; EVID-OPS-08"),
    "UX-004": ("UI suite 32/32 passed: closing a filled admission form asks for confirmation first; sensitive action requires password in a masked confirmation dialog; prompt/confirmation/details dialogs send and show the intended values.", "EVID-UI-01"),
    "UX-002": ("UI suite 32/32: admission form labels verified in English/Hindi, dynamic marks/CGPA fields use explicit aria-labels, validation errors are listed beside/within the dialog and dialog remains open; explicit labels for controls.", "EVID-UI-01"),
}

FAIL = {}

LEGACY_BLOCKED = {
    "CORE-012": ("Not executed: curriculum-edition rule card RCARD-02 is pending authorised sign-off; do not assume CTS 2.0 or 3.0 governs this cycle.", "RCARD-02 pending — Compliance/Product"),
    "ADM-014": ("Not executed: Science-and-Mathematics trade-rule verification for the Electrician fixture is blocked by pending curriculum-edition decision RCARD-02.", "RCARD-02 pending — Compliance/Product"),
    "ADM-017": ("Not executed: age wording/date rule RCARD-03 is pending authorised sign-off; exact-boundary assertions were not guessed.", "RCARD-03 pending — Compliance"),
}

BLOCKED = {}

assert len(PASS) == 138, len(PASS)
assert len(BLOCKED) == 0, len(BLOCKED)


def main():
    wb = openpyxl.load_workbook(SRC)
    ws = wb["03 Test Cases"]
    headers = {ws.cell(4, c).value: c for c in range(1, ws.max_column + 1)}
    id_col = headers["Case ID"]
    status_col = headers["Execution Status"]
    actual_col = headers["Actual Result / Evidence Ref"]
    defect_col = headers["Defect ID"]
    by_col = headers["Executed By"]
    on_col = headers["Executed On"]
    notes_col = headers["Notes / Blockers"]
    found = set()
    for r in range(5, ws.max_row + 1):
        cid = ws.cell(r, id_col).value
        if cid in PASS:
            actual, evidence = PASS[cid]
            ws.cell(r, status_col).value = "Pass"
            ws.cell(r, actual_col).value = actual
            ws.cell(r, notes_col).value = f"Evidence: {evidence}"
            ws.cell(r, by_col).value = EXECUTOR
            ws.cell(r, on_col).value = DAY
            found.add(cid)
        elif cid in FAIL:
            actual, evidence, defect_id = FAIL[cid]
            ws.cell(r, status_col).value = "Fail"
            ws.cell(r, actual_col).value = actual
            ws.cell(r, notes_col).value = f"Evidence: {evidence}"
            ws.cell(r, defect_col).value = defect_id
            ws.cell(r, by_col).value = EXECUTOR
            ws.cell(r, on_col).value = DAY
            found.add(cid)
        elif cid in BLOCKED:
            actual, note = BLOCKED[cid]
            ws.cell(r, status_col).value = "Blocked"
            ws.cell(r, actual_col).value = actual
            ws.cell(r, notes_col).value = note
            ws.cell(r, by_col).value = EXECUTOR
            ws.cell(r, on_col).value = DAY
            found.add(cid)
    assert found == set(PASS) | set(BLOCKED) | set(FAIL), sorted((set(PASS) | set(BLOCKED) | set(FAIL)) - found)

    # Defect log: one S4 observation, fixed and retested.
    dl = wb["10 Defect Log"]
    defect = [
        "QA-C1-001", DAY, BUILD, "Academic — batch lifecycle", "ACA-011",
        "Invalid ACTIVE->PLANNED transition returned VALIDATION_FAILED (422) instead of documented INVALID_BATCH_TRANSITION (409)",
        "As Principal on isolated QA DB, POST /api/institutes/{id}/batches/{activeBatchId}/status with {\"status\":\"PLANNED\"}.",
        "Invalid lifecycle transition returns 409 INVALID_BATCH_TRANSITION and batch remains ACTIVE.",
        "Before fix: HTTP 422 VALIDATION_FAILED. Request refusal safe; batch unchanged. After fix: HTTP 409 INVALID_BATCH_TRANSITION.",
        "S4", "P3", "Low — API error-code contract/specificity only; no data change, regulatory or financial impact.",
        "Engineering", "Closed", "67c8a2a (QA-C1-001 fix)", "Pass", "EVID-PROBE-01/03; EVID-REG-02",
        "QA Cycle 1 evidence review — human QA/Product closure acknowledgement pending",
    ]
    defect_002 = [
        "QA-C1-002", DAY, "4373cb9 + 67c8a2a baseline; fixed in 79d23a5", "Academic — age/session eligibility", "ADM-017",
        "Exact 14th-birthday applicant (DOB 2012-08-17) was refused DGT_SESSION_ELIGIBILITY_FAILED although signed RCARD-03 makes age >=14 inclusive on 2026-08-17",
        "On isolated 2026 REGULAR Electrician batch with intake training_start_date 2026-08-17, submit admission with session code 82026, DOB 2012-08-17 and valid 2026 10th passing year.",
        "Approved oracle: DOB 2012-08-16 PASS, DOB 2012-08-17 exact 14 completed years PASS, DOB 2012-08-18 FAIL; applicable at trade and SIDH session age gates.",
        "Before fix: DOB16 saved201/approved200; DOB17 returned 422 DGT_SESSION_ELIGIBILITY_FAILED; DOB18 returned422. After fix 79d23a5: DOB16 and DOB17 both saved201/approved200; DOB18 still422 DGT_SESSION_ELIGIBILITY_FAILED; older control approved.",
        "S2", "P1", "Signed mandatory age-eligibility rule rejected an exact-boundary eligible applicant; no legitimate workaround (DOB is fixed), though only the one-day boundary cohort is affected.",
        "Engineering", "Closed on QA evidence", "79d23a5", "Pass", "EVID-RULE-01; EVID-REG-03",
        "QA retest passed; human QA/Product closure acknowledgement pending",
    ]
    defect_003 = [
        "QA-C1-003", DAY, "4373cb9 baseline; fixed in 2c219e4", "Core master / QA seed data", "CORE-012",
        "QA seed trade master used DGT/2001 (trade_code 2001) for Data Entry Operator instead of verified CTS 2.0 source DGT/2015 (trade_code 2015)",
        "Apply backend/database/seed-test-data.sql to a fresh isolated QA DB and read cts_trades where trade_name='Data Entry Operator'.",
        "Signed RCARD-02 Option A and backend/README verified CTS 2.0 source: DGT/2015, 6 months, unit strength 24, 10th pass, minimum age 14, no maximum; trade_code digits 2015.",
        "Before fix seed produced DGT/2001 and trade_code 2001. After fix 2c219e4 fresh seed produced DGT/2015 and 2015; CORE-012 master comparison found no mismatches and full API regression stayed 494/494.",
        "S3", "P2", "QA test-only seed master mismatch could flow a wrong DGT trade code into six-month batch identifiers/reports; production master was not accessed or changed and DEO was not in the documented production master set.",
        "QA Engineering", "Closed on QA evidence", "2c219e4", "Pass", "EVID-RULE-01; EVID-REG-03",
        "QA retest passed; human QA/Product closure acknowledgement pending",
    ]
    defect_004 = [
        "QA-C1-004", DAY, "4373cb9 + 67c8a2a + 79d23a5 + 2c219e4; fixed b362565", "Operations â€” health observability", "OPS-009",
        "Liveness-only GET /api/health returned 200 status ok while the data service was unreachable and login correctly returned 503",
        "Disposable restored DB API pointed at closed DB port 3399: GET /api/health, then POST /api/auth/login with synthetic credentials; log responses and recover on same port with DB reachable.",
        "Health reflects service availability without exposing secrets/DSN/paths; errors carry request_id and data path returns safe structured 503.",
        "Before fix: health returned 200 {\"status\":\"ok\"} during outage; login returned 503 SERVICE_UNAVAILABLE generic with request_id, no cookie/stack/SQLSTATE/secret. After b362565: unhealthy /api/health returned 503 SERVICE_UNAVAILABLE generic with request_id, healthy returned 200 status ok, same-port recovery health200/login200/list200. Full API regression 494/494 on fresh y DB.",
        "S3", "P2", "Uptime monitor using /api/health can report green while the database-dependent application is unavailable; API data paths themselves fail safely and recover.", 
        "Engineering / DevOps", "Closed on QA evidence", "b362565", "Pass", "EVID-OPS-06; EVID-OPS-08",
        "QA retest passed; user-supplied conditional risk acceptance 22-Dec-2026 recorded earlier for deferred scope; human closure acknowledgement pending",
    ]
    for offset, record in enumerate([defect, defect_002, defect_003, defect_004]):
        for j, value in enumerate(record, 1):
            dl.cell(5 + offset, j).value = value
        dl.row_dimensions[5 + offset].height = 110

    # Sign-off sheet: identity, user-supplied approvals and their conditions; QA does not self-sign.
    so = wb["11 Sign-off"]
    values = {
        5: f"QA Cycle 1 on {BUILD}; PHP 8.3.33; MariaDB 10.4.32",
        6: "4373cb9 baseline + 67c8a2a QA-C1-001 fix",
        7: "Isolated local QA APIs 127.0.0.1:8080-8084 and Vite 127.0.0.1:5173",
        8: "Fresh schema + backend/database/seed-test-data.sql on iti_erp_test_qa2212b/c/d/e/f; synthetic only",
        9: "ITIERP-QA-RC-001 draft v1.0 (22-Dec-2026) — NOT authorised signed; dependent cases Blocked",
        10: "Cycle 1 — smoke/access gate + initial P0 tranche, 22-Dec-2026",
        11: EXECUTOR,
        12: "PENDING — Compliance/Product sign-off not yet recorded",
    }
    for r, val in values.items():
        so.cell(r, 2).value = val
        so.cell(r, 2).alignment = Alignment(vertical="top", wrap_text=True)
        so.row_dimensions[r].height = 36
    so.cell(6, 2).value = "4373cb9 baseline + 67c8a2a + 79d23a5 + 2c219e4 (QA-C1-001/002/003 fixes)"
    so.cell(8, 2).value = "Fresh schema + corrected backend/database/seed-test-data.sql on iti_erp_test_qa2212b..u; synthetic only"
    so.cell(9, 2).value = "ITIERP-QA-RC-001 v1.0 APPROVED by Compliance & Product Owner 22-Dec-2026 (user-supplied signed register); QA Lead and Security/Privacy Reviewer conditional sign-offs recorded from user-supplied packet 22-Dec-2026"
    so.cell(10, 2).value = "Cycle 1 - smoke/access gate + all P0 tranches, 22-Dec-2026"
    so.cell(12, 2).value = "User-supplied conditional approvals recorded 22-Dec-2026: QA Lead, Security/Privacy Reviewer, Engineering/Release Manager, UAT Representative (Varun Lal Yadav, stated sole owner); Cycle 1 closure only; production deployment not approved; RR-01..RR-09 conditionally accepted, 74 P1/P2 and QA-C1-004 deferred to Cycle2/pre-production"
    # Record only the user-supplied Compliance and Product Owner approvals; do not invent other signatures.
    for r, name, decision, signature, date in [
        (39, "Varun Lal Yadav", "APPROVED RCARD-01 to RCARD-04 (>=14 on 2026-08-17)", "Varun Lal Yadav", "22-Dec-2026"),
        (40, "Varun Lal Yadav", "APPROVED RCARD-01, RCARD-02, RCARD-04, RCARD-05", "Varun Lal Yadav", "22-Dec-2026"),
        (38, "Varun Lal Yadav", "Approved (Conditional)", "Varun Lal Yadav", "22-Dec-2026"),
        (41, "Varun Lal Yadav", "Approved (Conditional)", "Varun Lal Yadav", "22-Dec-2026"),
        (42, "Varun Lal Yadav", "Approved (Conditional)", "Varun Lal Yadav", "22-Dec-2026"),
        (43, "Varun Lal Yadav", "Approved (Conditional)", "Varun Lal Yadav", "22-Dec-2026"),
    ]:
        so.cell(r, 2).value = name
        so.cell(r, 3).value = decision
        so.cell(r, 4).value = signature
        so.cell(r, 5).value = date
        so.cell(r, 6).value = ("User-supplied typed approval in ITIERP-QA-RC-001 (22-Dec-2026 session receipt)" if r in (39, 40)
            else "User-supplied typed conditional approval in session 22-Dec-2026, signed Varun Lal Yadav (stated sole owner); Cycle 1 closure only; 74 P1/P2 and QA-C1-004 deferred to Cycle2/pre-production check")
    so.cell(46, 1).value = ("Residual-risk acceptance — user-supplied 22-Dec-2026, signature Varun Lal Yadav (stated sole owner): Conditional — "
        "Accepted for Cycle 1 closure only; remaining 74 P1/P2 cases and QA-C1-004 deferred to Cycle 2 / pre-production check. "
        "This is a conditional closure acceptance, not production deployment approval. QA recorded the supplied text; it did not self-sign. "
        "Post-acceptance QA action: QA-C1-004 was subsequently fixed in b362565 and retested Closed on QA evidence; the remaining 74 P1/P2 cases and production rehearsals remain deferred.")
    so.cell(46, 1).alignment = Alignment(vertical="top", wrap_text=True)
    for r, status, evidence in [
        (27, "Met", "All 115 P0 cases Pass after signed-rule re-execution; EVID-RULE-01 + earlier P0 evidence"),
        (28, "Met", "QA-C1-001 S4, QA-C1-002 S2, QA-C1-003 S3 and QA-C1-004 S3 fixed/retested on QA evidence; no open S1-S3 known in executed scope; user-supplied conditional Cycle1 closure approval recorded"),
        (29, "Met", "Current gap matrix coverage recorded; user-supplied sole-owner conditional acceptance 22-Dec-2026 covers the remaining evidence exception for Cycle1 closure and defers full coverage to Cycle2/pre-production"),
        (30, "Met", "RCARD-01..05 approved by Compliance & Product Owner 22-Dec-2026; QA Lead and Security/Privacy Reviewer conditional sign-offs recorded from user-supplied packet 22-Dec-2026"),
        (31, "Met", "P0 security/privacy checks Pass in executed scope; Security/Privacy Reviewer conditional sign-off recorded from user-supplied packet 22-Dec-2026; QA-C1-004 fixed/retested b362565"),
        (32, "Met", "Fee report/reversal/refund/drawer reconciliation passed on executed synthetic dataset; multi-FY boundary not separately rehearsed"),
        (33, "Met", "Isolated rehearsal passed: baseline->current migrations, parity1515, upgraded API494/494, pre-upgrade backup, backup/restore59 tables379 rows zero mismatch, outbox retry/dead-letter, DB outage/recovery; EVID-OPS-03..06"),
        (34, "Met", "User-supplied UAT Representative conditional signature (Varun Lal Yadav, 22-Dec-2026) recorded; RR-01..RR-09 conditional acceptance recorded; Cycle1 closure only"),
    ]:
        so.cell(r, 2).value = status
        so.cell(r, 3).value = evidence
    # Gate rows start after quality-gates header; set only those supported by evidence, leave the rest Not Met/blank.
    # Stop at first blank gate; sign-off decisions remain untouched.

    cy = wb["12 Execution Cycles"]
    # Row 6 is CYC-01 in the baseline template.
    cycle = {
        1: "CYC-01", 2: "4373cb9 + 67c8a2a QA-C1-001 fix", 3: "Isolated local QA — disposable DBs b/c/d/e/f/g/h/i/j/k/l/m/n/o/p/q/r/s/t",
        4: DAY, 5: DAY, 6: "Smoke/access gate + P0 tranches 1–14 (directly evidenced cases only)",
        7: EXECUTOR, 8: 115, 9: 112, 10: 0, 11: 3, 12: "NO-GO: 3 P0 blocked on rule cards; 112 Pass; 0 executable P0 Not Run",
        13: "ITI_ERP_QA_v1.0/execution_evidence",
        14: "1093 existing checks passed; targeted probes through SEC-004 SQLi/XSS Chromium checks passed; 494-check API regression passed post-fix; P0 112 Pass / 3 Blocked / 0 Not Run; NO-GO because rule cards/sign-offs pending.",
    }
    for c, val in cycle.items():
        cy.cell(6, c).value = val
        cy.cell(6, c).alignment = Alignment(vertical="top", wrap_text=True)
    cy.row_dimensions[6].height = 58
    cy.cell(6, 2).value = "4373cb9 + 67c8a2a + 79d23a5 + 2c219e4"
    cy.cell(6, 3).value = "Isolated local QA - disposable DBs b/c/d/e/f/g/h/i/j/k/l/m/n/o/p/q/r/s/t/u"
    cy.cell(6, 6).value = "Smoke/access gate + P0 tranches 1-15 + P1/P2 evidence tranches and operational rehearsal; Cycle1 conditional closure"
    cy.cell(6, 8).value = 115
    cy.cell(6, 9).value = 115
    cy.cell(6, 10).value = 0
    cy.cell(6, 11).value = 0
    cy.cell(6, 12).value = "CONDITIONALLY APPROVED FOR CYCLE 1 CLOSURE: user-supplied conditional sign-offs for QA Lead, Security/Privacy, Engineering and UAT (Varun Lal Yadav, stated sole owner) and RR-01..RR-09 acceptance recorded 22-Dec-2026; production NOT approved; QA-C1-004 fixed/retested b362565; remaining 74 P1/P2 and production rehearsal deferred to Cycle2/pre-production"
    cy.cell(6, 14).value = "P0 115 Pass / 0 Blocked / 0 Not Run; overall 138 Pass / 0 Fail / 74 Not Run; operational rehearsal 15/15 technical checks. QA-C1-004 fixed in b362565 and retested (health/logging sanitized503; API regression 494/494). User-supplied conditional Cycle1 closure approvals and RR acceptance recorded. Production Go/No-Go remains NOT APPROVED pending Cycle2/pre-production conditions."

    # Update workbook metadata without touching the controlled baseline file.
    wb.properties.title = "ITI ERP — QA Cycle 1 Execution Record (2026-12-22)"
    wb.properties.description = (
        "Execution copy of the controlled baseline. 112 P0 Pass, 3 P0 Blocked, 0 P0 Not Run; NO-GO remains because rule cards are unsigned. "
        "Existing suites 1093 checks passed; targeted probes through SQLi/XSS Chromium checks passed; 1 S4 defect fixed and retested. "
        "Authorised Compliance/Product sign-off is still pending; not a go-live approval."
    )
    wb.properties.description = (
        "Execution copy of the controlled baseline. 115 P0 Pass, 0 Blocked, 0 P0 Not Run after user-supplied Compliance/Product approvals and re-execution of CORE-012/ADM-014/ADM-017. "
        "Existing suites 1093 checks passed; post-rulefix API regression 494/494; QA-C1-001 S4, QA-C1-002 S2 and QA-C1-003 S3 fixed/retested on QA evidence. "
        "QA-C1-004 S3/P2 fixed in b362565 and retested: health is now DB-aware and returns sanitized503 during DB outage; full API regression494/494. User-supplied conditional approvals recorded 22-Dec-2026 for QA Lead, Security/Privacy Reviewer, Engineering/Release Manager and UAT Representative (Varun Lal Yadav, stated sole owner) for Cycle1 closure only; RR-01..RR-09 conditionally accepted; overall138Pass/0Fail/74NotRun; remaining P1/P2 and production rehearsal deferred to Cycle2/pre-production. NOT a production go-live approval."
    )
    wb.save(DST)
    counts = Counter(ws.cell(r, status_col).value for r in range(5, ws.max_row + 1))
    print(f"Wrote {DST}")
    print("Status counts:", dict(counts))
    print("P0 counts:", dict(Counter(ws.cell(r, status_col).value for r in range(5, ws.max_row + 1) if ws.cell(r, headers["Priority"]).value == "P0")))


if __name__ == "__main__":
    main()
