# Admission — Workflow

1. Principal/authorized Administrator establishes institute, trade unit and ITSU through the permitted core foundation.
2. Select common Academic Year, ITSU and the applicable DGT training calendar period; establish a valid batch. A six-month trade chooses Batch I/II; longer trade uses Regular.
3. For two-year trades, plan Course Years 1 and 2; keep future Year 2 dates NULL in PLANNED state if the applicable published calendar is not yet available.
4. Capture admission application and the exact approved Annexure-I fields; validate required information, institute ownership and that Dual Mode matches the selected ITSU's DST affiliation.
5. Submit -> review -> request correction, reject or approve with auditable operator, timestamp and reason where applicable.
6. On approval, lock the original admission batch and admission Academic Year, create the appropriate enrollment and prevent disallowed duplicate admissions.
7. Pass approved enrollment reference to Fee Management to open the institute-scoped student fee account and assess applicable institute/CTS trade charges.
8. Withdrawals/cancellations are explicit transitions preserving the historical application/enrollment; they do not silently delete fees or admission evidence.

## Failure and control paths
Missing ITSU, no valid batch/calendar period, invalid required field, duplicated enrollment, unauthorized reviewer or cross-institute identifier: reject transition without partial writes. Use the current DGT State Upload checklist and session-specific calendar validations; do not assume every State uses the same applicant-facing form.

**Status:** DGT field list and local-preview form are represented in the proposed schema/UI. Base enrollment persistence, one active enrollment per student record, and the fee-account FK are represented in DDL. PRN is recorded after external trainee verification. Admission create/list/decision API and atomic enrollment creation are now implemented. DGT calendar history/linkage, APAAR consent persistence, later withdrawal/enrollment status API, migration and tests remain open.
