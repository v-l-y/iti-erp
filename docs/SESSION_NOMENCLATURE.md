# CTS session nomenclature and ERP use

Verified against DGT documents on 1 January 2027. This note explains why the same ERP shows one-year and six-month courses as **2026-2027** and two-year courses as **2026-2028** for admission in 2026.

## Short answer

| Course starting in 2026 | Whole-course session label | Official first training-year master | Value recorded as SIDH `Session` |
| --- | --- | --- | --- |
| 12-month trade | **2026-2027** | `session_year = 2026` | **82026** (`session_code`) |
| 24-month trade | **2026-2028** | `session_year = 2026` | **82026** (`session_code`) |
| 6-month trade (Batch-I or Batch-II) | **2026-2027** | `session_year = 2026` | **82026** (`session_code`) |

The range is the **course-cohort label** as DGT uses it. For a two-year course it spans both training years; for a one-year or six-month course it is the academic-session range, not a claim that a six-month course runs for twelve months. It is a derived display value. The stored shared master is the **academic session**: its start year 2026 and SIDH code 82026. A two-year trainee does not get a second `academic_sessions` row for 2026-2028.

## What DGT says

1. **The SIDH upload field is numeric.** The DGT [CTS 2026 Training Calendar, Annexure-II](https://dgt.gov.in/sites/default/files/2026-05/CTS-2026%20Training%20Calendar%20with%20Annexures_08_05_2026_Revised.pdf), row 16, says: `Session — Session number must be 82026`. The ERP's `academic_sessions.session_code` holds that value; the year range is never sent as the session number.
2. **DGT uses the whole-course range in examination notifications.** The [Tentative Schedule of CTS Mains Examination for 2026](https://dgt.gov.in/sites/default/files/2026-05/CTS-Mains-2026-Schedule.pdf), File No. MSDE-18011/08/CTS/CTS/Dec-21/2021-TTC, is for:
   - `2024-26` — second year of the two-year course;
   - `2025-27` — first year of the two-year course;
   - `2025-26` — one-year course and six-month courses (Batch II).
   Thus the two-year label adds two years to the admission/start year, while a one-year or six-month course is under the one-year label. The [centralised practical examination circular](https://dgt.gov.in/sites/default/files/2026-06/Guideline-for-Implementation-of-Centralized-Practical-Examination-Question-Papers.pdf) uses the same three session names.
3. **DGT's SCAA minutes use the same range for admissions.** The [Minutes of the 34th SCAA meeting](https://dgt.gov.in/sites/default/files/2026-08/34th_SCAA_Approved_Minutes_19.08.2026%20Signed.pdf), letter dated 19.08.2026, p. 6, para 4.3.1, records admissions for the `session 2026-27 (for one-year trades)` and `session 2026-28 (for two-year trades)`.

DGT therefore uses **"Session 2026-27"** for the shared academic/admission year, and also names a two-year cohort **"Session 2026-28"** in AITT/SCAA usage. These are two views of the same admission; neither replaces the SIDH number `82026`.

## How the ERP stores it

| Record | What is stored | Created by |
| --- | --- | --- |
| `academic_sessions` | One row per official academic session: start year `2026`, code `82026`, birth-date limit and (when notified) SIDH verification end date | Trusted operator CLI: `php backend/bin/academic-session.php create 2026 82026` |
| `academic_intakes` | The admission/training calendar for that academic session and one pattern (`REGULAR`, `BATCH_I` or `BATCH_II`) | Trusted operator CLI: `backend/bin/academic-intake.php` |
| `batches` | The original `itsu_register_id` and `academic_intake_id` chosen by the institute | Institute UI/API |
| `batch_course_years` | One training year for a 1-year/6-month trade; two for a 2-year trade. Year 1 uses the batch's original intake. Year 2 uses the next session's `REGULAR` intake (2027 / code 82027 when notified) | Created with the batch; operated by the institute for dates |
| `admissions` | Links to the original batch; no duplicate session-year or course-end column | Institute UI/API |

Only the trusted operator creates sessions and intakes. The institute selects an active intake when creating a batch. The session year and code cannot be edited or deleted.

## How the range is calculated and shown

`frontend/src/lib/labels.js` contains the display-only helpers:

```js
sessionLabel(2026)              // "2026-2027" — one training-year master
courseSession(2026, 24)         // "2026-2028" — two-year course cohort
courseSession(2026, 12)         // "2026-2027"
courseSession(2026, 6)          // "2026-2027"
```

`courseSession(year, months)` adds two years when `months > 12` and otherwise shows the one-year academic range. The API selects the batch/trade's start year (`acs.session_year AS dgt_session`) and `duration_months`; the screens calculate the label. It is used only under an explicit **Course session** label on the admission form and print, batch register, academic/admission reports, trainee portal and fee structure labels. It is not written back to the database.

### Screen labels after the 1 January 2027 correction

- The admission form's read-only section 1 shows three separate fields: **Academic session** (`sessionLabel`: 2026-2027), **Course session** (`courseSession`: 2026-2028 for a two-year trade) and **SIDH session number** (`dgt_session_code`: 82026). The view and trainee portal use the longer label **Course session (DGT exam cohort)** for the same value; the shorter form label prevents the bilingual label wrapping onto a second row.
- The SIDH-style **View application** keeps DGT's numbered fields 1-22 in order. Its field **`16. Session` now carries only the official session number, e.g. `82026`**. The local training-year and course-cohort labels are two separate, non-numbered lines, so they cannot be mistaken for the upload value.
- The printed admission form shows **Academic session**, **Course session** and **Session number (SIDH)** separately. The trainee portal shows the same three concepts.
- The batch register and the academic/admission report call the whole-course range **Course session**. The Course Year Plans keep **Academic Session** for each training year. The session master and SIDH-code columns say **SIDH session number**, not the ambiguous "Session".
- Fee structures cover the whole course and are labelled **Course session**. The DGT global fee, which is one year of training, remains **Academic session**.

The current CTS scope uses one-year, two-year and six-month trades. If a new course duration is added later, check that its official session label is still represented correctly by this helper; do not silently treat every length above twelve months as a 24-month course.

## Correct use and things not to do

- Do **not** create a second session master for 2026-2028, and do not use `82028`; the shared session is 2026 with code 82026.
- Do **not** put `82027` on the original admission of a two-year trainee. Only the second **course-year plan** links to the next academic session's calendar (2027).
- Do **not** derive the session code from the year. Read the official `session_code`; DGT publishes both the year and code.
- Keep the labels distinct in reports: **Course session** for the whole cohort, **Academic session** for the single training-year master, and **SIDH session number** for the upload value. A two-year batch shows `Course session 2026-2028` beside its Course Year 1 calendar `2026-2027` and Course Year 2 calendar `2027-2028`.
- Batch-I and Batch-II are `training_pattern` values, not different session masters. Both six-month patterns in academic session 2026 use SIDH session number 82026 when the batch belongs to that session; shift numbers distinguish the timetable.

The stored ERP model already followed this rule. The follow-up correction changed the display labels/read-only fields so the official SIDH `Session` value is shown by itself in the numbered field. No schema change or data rewrite was needed for session naming.
