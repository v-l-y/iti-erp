# Admission - Workflow

1. Principal/authorized Administrator establishes institute, trade unit and ITSU through the permitted core setup.
2. Select common Academic Year and ITSU, then establish a valid batch. A six-month trade chooses Batch I/II; longer trade uses Regular.
3. Record Course Year 1 for each batch. For a two-year trade, record Course Year 2 in the next consecutive Academic Year. A future year may remain PLANNED with NULL dates until the institute has them.
4. Capture admission application and the exact approved Annexure-I fields; validate required information, institute ownership and that Dual Mode matches the selected ITSU's DST affiliation.
5. Submit -> review -> request correction, reject or approve with auditable operator, timestamp and reason where applicable. Correction requests retain their review note and actor; resubmission returns the same admission to PENDING without changing its original batch or Academic Year.
6. On approval, lock the original admission batch and admission Academic Year, create the appropriate enrollment and prevent disallowed duplicate admissions.
7. Pass approved enrollment reference to Fee Management to open the institute-scoped student fee account and assess applicable institute/CTS trade charges.
8. Withdrawals/cancellations are explicit transitions preserving the historical application/enrollment; they do not silently delete fees or admission evidence.

## Failure and control paths
Missing ITSU, no valid batch or course-year plan, invalid required field, duplicated enrollment, unauthorized reviewer or cross-institute identifier: reject transition without partial writes. Keep the approved DGT trainee upload fields while letting the institute record its own training dates; the ERP does not publish a regulator calendar.

**Status:** Admission fields and local-preview form are represented in the proposed schema/UI. Base enrollment persistence, one active enrollment per student record, course-year plans, institute-managed training dates and date-change history are represented in the DDL. PRN is recorded after trainee verification. Admission create/list, correction request/resubmission with review history, atomic enrollment creation, and authorized completion/withdrawal/cancellation transitions are implemented. APAAR consent persistence, migration and tests remain open.

