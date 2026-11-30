# Admission - Workflow

1. Principal/authorized Administrator establishes institute, trade unit and ITSU through the permitted core setup.
2. Confirm the Trade Unit affiliation order, register the active ITSU. Then select a compatible active Academic Intake. Create and activate the batch. Use shifts 1-3 for Regular and Batch I, or 6-8 for Batch II. Capacity is derived from CTS unit strength. In **Batches > Seat Availability**, select an intake/trade and use **New Admission** on an eligible vacant batch to open the admission modal with its batch selected.
3. Batch creation records Course Year 1 automatically. For a two-year trade, Course Year 2 is planned for the next applicable intake and may remain PLANNED with NULL dates until that calendar is known.
4. Capture DGT Annexure-I fields; derive institute, MIS code, trade, shift, unit and session from the selected batch/ITSU. Validate required information, trainee identity uniqueness, session/age rules, a nonfuture admission date and any known opening date, undertaking receipt, and that Dual Mode matches the selected ITSU's DST affiliation.
5. Admission dates after the intake's effective closing date are refused on entry, correction and approval; DGT extensions are applied to the intake by the trusted operator. Supporting admission references are optional. Edit eligible pending or returned applications on the original batch and intake; choosing the application in **Edit admission** fills in its saved details so only the corrected values need changing. Migrated or verified records retain the existing protection and official correction process.
6. In **Admissions → Bihar DET / SIDH**, record the observed portal status and reference. Add the official PRN for `SIDH_VERIFIED`. In **Admission review**, approve after checking trainee details and available capacity. SIDH verification and PRN are separate portal observations. The API locks the batch, rechecks eligibility and capacity, then creates the enrollment in the same transaction. Corrections and local decisions retain an operator, timestamp and note where applicable.
7. Pass approved enrollment reference to Fee Management to open the institute-scoped student fee account and assess applicable institute/CTS trade charges.
8. Withdrawals/cancellations are explicit transitions preserving the historical application/enrollment; they do not silently delete fees or admission evidence. The fee account stays OPEN; the response and screen show its balance so staff settle dues or refund credit in Fees. No automatic refund is made.
9. A batch cannot be completed or cancelled while it has pending admissions or active enrollments (`BATCH_HAS_OPEN_TRAINEES`).

## Failure and control paths
Missing trade-unit affiliation evidence, a full batch, an invalid shift or future/pre-opening admission date, an unavailable batch, duplicate enrollment or insufficient permissions all block the relevant save.

**Status:** Admission fields and local-preview form are represented in the proposed schema/UI. Base enrollment persistence, one active enrollment per student record, course-year plans, institute-managed training dates and date-change history are represented in the DDL. PRN is recorded after trainee verification. Admission create/list, correction request/resubmission with review history, atomic enrollment creation, and authorized completion/withdrawal/cancellation transitions are implemented. APAAR consent persistence remains open. End-to-end API and browser tests for this workflow are in `frontend/tests`.


## Incomplete historical lists
1. The trusted operator imports the supplied list with `php backend/bin/admission-import.php <institute-id> <intake-id> <json-file> [actor-user-id]` as source rows for the correct institute/intake, without changing live admissions or enrollments. Keep the JSON file outside the repository. Preserve raw entries and flag unclear dates/numbers.
2. In Admissions > Imported admission list, open Complete details, enter available verified details and save even while others remain unknown. Concurrent stale saves are rejected.
3. After the source is reviewed and mandatory details are complete, Start admission prefills the standard form. Select the original intake/trade/unit/shift batch; wrong mapping or duplicate source linking is rejected. The normal affiliation/capacity/date/undertaking checks still apply.
4. Actual admission date evidence is optional. A later data migration is not a new admission. SIDH verification and approval remain separate.
