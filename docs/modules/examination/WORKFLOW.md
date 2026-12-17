# Examination and Certification - Workflow

This is the governing design workflow. Initial exam-attempt, subject-result and certificate record/issue APIs are implemented.

1. Select a SIDH-confirmed `ACTIVE` enrollment (with PRN) in the active institute and its planned Course Year. A `PROVISIONAL` enrollment must first reach `SIDH_VERIFIED` with the official PRN.
2. Select the applicable Course Year and create a MAIN attempt with its exam date (not before the admission date) and its CTS subjects: Trade Practical, Formative Assessment, Trade Theory, Employability Skills, plus Workshop Calculation and Science and Engineering Drawing for engineering (Science-and-Mathematics entry) trades.
3. Record the declared official outcome (PASS, FAIL or ABSENT) for every paper, the AITT exam date and the result declaration date. The exam date must fall after the course year's training end date (`EXAM_BEFORE_TRAINING_END`; DGT calendar 2026: training to 29.05.2027, AITT June/July 2027; AITT 2026: session ended 16.06.2026, practicals 06-10.07.2026, result 10.08.2026). The declaration date cannot precede the exam date or be in the future. Undeclared (pending) results are not recorded; enter the attempt once DGT declares the result.
4. If papers are failed or absent, retain those results and create a new SUPPLEMENTARY attempt when the student takes it; its exam date must follow the previous result's declaration date (`SUPPLEMENTARY_BEFORE_RESULT`). A course year allows the main attempt plus at most three supplementary attempts; a fourth is refused (`SUPPLEMENTARY_LIMIT_REACHED`; DGT order DGT-18011/4/2023-O/o DIR (TT), FTS E-62494, 14.11.2025: "the three permissible number of supplementary attempts"). Include every paper still failed or absent from the previous attempt, record each once, and retain the new outcomes as a separate attempt.
5. Repeat supplementary attempts as needed without changing previous attempts. Determine course completion from the required course-year outcomes.
6. Record the CTS final certificate as NOT_ISSUED until authorized issuance is confirmed. The issue date cannot precede the latest result declaration or be in the future (`CERTIFICATE_DATE_INVALID`). On issue, record a non-blank certificate number, issue date and issuing user (`issued_by`); `recorded_by` remains the user who created the certificate record.

The local action is labelled **Record official NTC**. It creates the local certificate record; actual official issuance details remain separately recorded with the official number, issue date, and recording/issuing actors. The ERP records one attendance percentage per attempt (80% required for a regular trainee, with the Principal's relaxation below it), but it does not maintain a separate AITT readiness submission, formative-assessment evidence file or CBT/practical fee status. Add a cycle-specific checklist only after the applicable DGT circular and approved local workflow are confirmed.

## Failure and control paths
- Reject an attempt for an enrollment from another institute, one without an approved admission, or one that is still provisional or already ended.
- Reject an invalid Course Year for the linked CTS trade duration.
- Corrections are allowed only for the latest attempt on an active or completed enrollment before certificate issue. Require a reason, recalculate the overall result from paper outcomes, and retain before/after snapshots and the correcting user. A correction that makes a completed enrollment's latest attempt fail or absent reopens the enrollment as ACTIVE; a passing correction leaves it COMPLETED. Do not alter earlier attempts after a later attempt exists.
- Do not mark a certificate ISSUED without its non-blank number, date and issuing user, or allow issuance when required course-year results are not passed.
- Do not issue a certificate for a withdrawn or cancelled enrollment.
- Restrict entry and correction of results and certificate status to explicitly authorized institute roles.

## Open design inputs
The passing thresholds are approved and enforced: **60% for Trade Practical and Formative Assessment, 33% for other applicable subjects** (`SUBJECT_PASS_MARK_MISMATCH`; DGT trade curriculum "pass regulation"; see `docs/MASTER_BLUEPRINT.md` Regulatory rules). Official exam identifiers/terminology and authority-required certificate fields remain **OPEN** until an official source is approved; do not infer them. Track them in `docs/OPEN_DECISIONS.md`.
