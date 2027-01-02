# Changelog

Dated owner decisions and documentation changes. This consolidates notes that were previously scattered across blueprints. It is not a Git commit log.

## 2 January 2027 — Affiliation orders by shift

- Trade Unit now takes one affiliation order for a trade with its units in each shift, as DGT writes it, for example 4 (2+2), and makes the ITSU itself. Units of a later order are added after the existing ones. Shift 3 is asked only for DST.
- Affiliation status, order number, order date and session w.e.f. moved from the trade unit to each ITSU (migrations 0037 to 0041), so one shift can be suspended or renewed on its own. Existing ITSU keep their status, order number and history; the order date and session stay blank until they are entered from the official order.
- The separate ITSU creation form and the trade unit's own active/inactive status were removed.

## 2 January 2027 — Principal can delegate fee assignment

- **Corrected permission model.** Normal fee-account opening was wrongly tied to Principal-only `fees.sensitive`. It is now the separate permission **`fees.assign`** ("Assign student fee accounts"), which the Principal can grant to the Administrator from **Users & permissions**. Selecting it also selects the required `fees.view` grant. Existing Principals keep the new action through the compatibility mapping (`fees.sensitive` → `fees.assign`); existing Administrators do not receive it until the Principal grants it.
- **Scope is limited.** `fees.assign` opens the fee account for an approved `PROVISIONAL` or `ACTIVE` enrollment and posts its charges. It does not grant fee-head changes, due-date changes, account close/reopen, manual adjustments, month closing or recovery after an enrollment ended. Recovery remains Principal-only `fees.sensitive` and is refused with `FEE_ACCOUNT_RECOVERY_PRINCIPAL_ONLY` for an Administrator who has only `fees.assign`.
- **UI:** Principal's permission picker now shows the new checkbox; an Administrator granted it sees an enabled **Assign fee** button on Fees and on the Enrollment register. The picker on Fees lists only normal provisional/active enrollments for such an Administrator; ended-enrollment recovery stays available to the Principal with a reason. Without the grant, the button stays disabled and the API refuses the request.
- **Verification:** permission-policy **246/246**, full API flow **802/802**, browser UI **38/38**, fee-structure client **19/19**, admission client **152/152**, and frontend production build passed. The API suite assigned a fee as an Administrator granted `fees.assign`; the browser check confirmed the permission checkbox and enabled Assign button. No database schema change.

## 2 January 2027 — Full-flow automated run and browser UI/UX inspection

- **Automated run on isolated disposable data:** API workflow **802/802**, browser workflow **38/38**, authentication security **59/59**, session-fee DB checks **30/30**, admission-review DB constraints **5/5**, fee-reminder rule checks all passed, schema parity **1,640 definitions**, fee-structure client checks **19/19**, admission client checks **152/152**, and frontend production build passed. The existing local servers and local database were not used for the mutating run.
- **Browser inspection:** opened the isolated app in Chromium at 1440×1000 and 390×844, walked login → Overview → Fees → fee items → fee-board print → Admissions → View application → New admission → Batch → Academic Report. Console errors were **0**; no page-level horizontal overflow was found. Overview showed the SIDH verification warning and aligned cards; the fee detail now shows the 2026-2028 course session once with plain **First Year / Second Year** columns; `View application` field `16. Session` showed only **82026** with the two local explanatory labels below the numbered fields; the two-year fee-board print showed the same columns and totals, state, institute details, DGT-rate disclosure and signature line.
- **UX fixes from the inspection:** the admission form's bilingual `Course session (DGT exam cohort) / कोर्स सत्र (DGT परीक्षा समूह)` label wrapped to two lines and pushed its input out of alignment at 1440 px. The read-only form label is now the shorter **Course session / कोर्स सत्र**; the detail and trainee portal keep the explanatory full label. On a 390 px phone the two-year fee table needed 12 px of internal horizontal scroll and clipped the end of the Second Year column; tighter mobile-only cell padding made the table fit exactly (client 327 px / scroll 327 px) without changing desktop spacing.
- **Not changed:** wide record lists remain horizontally scrollable inside their card on narrow screens, which is the existing table pattern. The browser inspection also confirmed the final table heading change from the previous entry. No backend, database or fee-amount rule was modified in this run.

## 1 January 2027 — Fee table columns say only First Year / Second Year

- The fee-structure screen and printed fee board no longer repeat the academic session in every table column. The columns are **First Year** and **Second Year** only (or `6 months` for a six-month course).
- The whole-course range remains **once above the table**, as **Course session 2026-2028** for a two-year trade. It is DGT's whole-course session label; the word "cohort" was only our explanatory term, not a DGT field label. The SIDH number 82026 remains a separate master value.
- Amounts and posting rules are unchanged. `docs/modules/fee-management/BLUEPRINT.md`, `WORKFLOW.md` and the fee-structure client checks now assert the simpler headers.

## 1 January 2027 — Fee structure model and fee-board print reviewed

- **Current model recorded.** The fee-module blueprint/workflow still described the retired `(institute + trade)` model and 17/18 tables. They now describe the implemented 22-table model: DGT global fee by trade category + academic session; institute structure by institute + trade + academic session; the original admission batch's session chooses the structure; the account pins it; one-year structure amounts are posted for each course year; `TRAINING` is prorated for a part-year and `FIRST_YEAR` heads once. Legacy `session_year IS NULL` whole-course structures remain history/fallback only.
- **Print clarified, amounts unchanged.** The fee-board print now explains that DGT's ₹26,000/₹21,200 base with 5% annual escalation is used up to the starting academic session and that this structure applies that starting-session training rate to every course year. It also says examination fees are as DGT sets them from time to time. This is the existing owner rule, not a claim that DGT mandates the same second-year rate.
- **Print state fixed.** Previously only a DRAFT board was marked; an INACTIVE/superseded structure could print looking current. The print now marks `DRAFT`, `INACTIVE`, or `ACTIVE — NOT YET EFFECTIVE`; only a current active structure prints without a state label. The screen footnote gives the same rate disclosure.
- **Open question added.** [Open Decisions](OPEN_DECISIONS.md) item 17 records the unresolved DGT/State position on whether a continuing two-year trainee's second year needs the next annual 5% escalation. Until clarified, no automatic raise or repricing of existing accounts.
- **Verification:** new `npm run test:fee-structure` checks the course-session table, totals for 2-year/6-month courses, first-year-only heads, print labels, state markers, phone/signature and disclosures: **19/19 passed**. No database or fee-amount logic changed in this review.

## 1 January 2027 — SIDH Session field corrected; training year and course cohort labelled separately

- The numbered SIDH-style **View application** field `16. Session` now shows **only the official session number**, e.g. `82026`, as DGT's Annexure-II requires. It no longer appends or substitutes the course range. The printed form says **Session number (SIDH)** for the same value.
- The admission form now shows three read-only fields: **Academic session** (2026-2027), **Course session (DGT exam cohort)** (2026-2028 for a two-year trade) and **SIDH session number** (82026). The trainee portal shows the same three concepts. This removes the ambiguity left by showing `2026-2028 (SIDH code 82026)` as one field.
- Reports and fee labels now say **Course session** where they mean the whole-course display range; true academic-session columns remain **Academic session**. Batch master/session-code columns say **SIDH session number**. The Overview verification warning names its academic session (e.g. 2026-2027), not a bare start year.
- No database row, session value, fee amount or backend rule changed; this is a display and copy correction. The earlier 31 December wording that combined the range and SIDH code is replaced. Frontend production build passed; admission client checks are now **152/152**.

## 1 January 2027 — Session range verified: cohort label, not a second session master

- Checked the session names against DGT's [CTS Mains Examination 2026 schedule](https://dgt.gov.in/sites/default/files/2026-05/CTS-Mains-2026-Schedule.pdf): `2024-26` is the second year and `2025-27` the first year of a two-year course, while `2025-26` covers one-year and six-month courses. DGT's [34th SCAA minutes](https://dgt.gov.in/sites/default/files/2026-08/34th_SCAA_Approved_Minutes_19.08.2026%20Signed.pdf), p. 6, para 4.3.1, likewise records admission `session 2026-27` for one-year and `session 2026-28` for two-year trades. The [CTS 2026 calendar, Annexure-II row 16](https://dgt.gov.in/sites/default/files/2026-05/CTS-2026%20Training%20Calendar%20with%20Annexures_08_05_2026_Revised.pdf) requires the SIDH `Session` value to be **82026**.
- The ERP data model already uses this correctly: `academic_sessions` stores start year **2026** and code **82026** once; the display helper derives **2026-2027** for one-year/six-month and **2026-2028** for two-year courses. A two-year trainee's original admission stays in 2026, and only the second course-year plan links to the 2027 session calendar. No schema or business-logic change was needed. The screen labels were corrected in the later entry above.
- The rule and sources are recorded in [CTS session nomenclature](SESSION_NOMENCLATURE.md), referenced from the master and academic blueprints. Added four regression checks for the display helpers; admission client checks are now **151/151**.

## 1 January 2027 — Bihar DET source review, third-shift DST gate and SIDH verification deadline

- **Official sources recorded.** The [Bihar DET / SIDH source register](BIHAR_DET_OFFICIAL_SOURCES_2027-01-01.md) records the public DET ITIMS registration/admission manuals and notices, DGT Affiliation Norms 2025, the 30.04.2026 third-shift de-affiliation order, and DGT's orders dated 16.12.2026 and 31.12.2026. DET's portal and manuals verify the registration/admission workflow and fields; they do not supply the still-missing State affiliation norms, a binding private-direct-admission reservation/domicile order, 2027-28 fee rates, a complete SCVT trade list or a Bihar ITI Act/Rules. The earlier statement that no authoritative DET source was reachable was replaced.
- **Schedule updated.** DGT's 16.12.2026 order fixes SIDH trainee verification for CTS 2026-27 at **08.01.2027** and says an unverified profile is deactivated; verification is from the ITI approver login by Aadhaar eKYC or, for non-Aadhaar trainees, a Nodal ITI. DGT's 31.12.2026 order extended trainee migration and instructor mapping to **04.01.2027** at ₹1,000 per trainee and ₹1,50,000 per ITSU, while leaving final admission at 15.10.2026 and verification at 08.01.2027 unchanged.
- **Third-shift enforcement.** Creating or reactivating a shift-3 ITSU without DST affiliation now returns `422 THIRD_SHIFT_DST_ONLY`. A legacy active non-DST shift-3 ITSU cannot be used for a new batch/activation or admission. DGT Affiliation Norms 2025 paras 2.1(iii) and 4.3, and the order dated 30.04.2026, are the source. The ITSU form explains the rule. DST base-unit cap, MoU tracking/expiry and minimum-trade rules remain Open Decision 16.
- **SIDH observations.** `academic_sessions.verification_end_date` stores the session's official last verification date; the Overview warns about approved, live-enrollment trainees still awaiting SIDH verification, with days remaining or overdue. It is a warning, not a local status change. A `SENT_BACK` observation may now record optional `return_reason` (`ERROR_LOG`, `SEAT_MATRIX_MISMATCH`, `MOBILE_NUMBER`, `OTHER`) and `api_fine_per_trainee`; a `SIDH_VERIFIED` observation may record optional `verification_mode` (`AADHAAR_EKYC`, `NODAL_ITI`) and `prn_generated_on`. The API returns them in admission detail/history, the portal form shows them, and the admission report can filter by return reason. Values are recorded, never invented or time-calculated.
- **Database:** migration 0036 adds the session verification date, the optional return/verification observation columns and their checks, and sets 08.01.2027 for session year 2026 where the date is still NULL. Fresh installs and test seeds carry the same fields. `academic-session.php verification-end-date <year> <YYYY-MM-DD>` sets a later session's official date.
- **Still open, not guessed:** the remaining Bihar private-ITI rules/fees/SCVT position, NIMI dynamic seat-matrix and instructor mapping, SCVT/State Trade Certificate support, and DST base-unit/MoU enforcement. They are in [Open Decisions](OPEN_DECISIONS.md), items 13-16. Seat matrix/IPRN code remains out of scope until the owner decides; the official notices are now recorded.

## 1 January 2027 — A fee structure names the session of the whole course

- The fee structure of a two-year trade showed "Academic Session 2026-2027" above the fee of both years. The print, the screen, the list and the form now say **Session 2026-2028** (2026-2027 for one year or six months), and the columns say First Year (2026-2027) and Second Year (2027-2028). The trainee portal names the fee account the same way. Amounts and stored data are unchanged.

## 1 January 2027 — Help line of the medical fitness question

- The line under "Medical fitness certificate received" now says what the rules ask. The Bihar ITICAT 2026 prospectus (paras 4.3 and 14.1) needs a medical check before admission through ITICAT; the DGT syllabus of Electrician, Fitter and Mechanic Diesel asks for no medical certificate. The approval rule is unchanged: approval is not stopped without it.

## 1 January 2027 — Full review and clean-up

- **Fixed:** a mismatch of a returning trainee's Aadhaar was named "uid last4" beside "Aadhaar number"; dates in the "admissions closed" and "after the intake closing date" messages now read DD/MM/YYYY; a due date sent in the wrong form answers `VALIDATION_FAILED` instead of a server error; an extra fee in the audit report needs the fee permission like every other fee entry.
- **Removed:** the old CSV admission import (nothing could queue one since 25 December 2026; the Excel files of new and old admissions stay), `POST /api/student/login` (one login for everyone: `/api/auth/login`), and report fields no screen used. The trainee portal's profile call returns only what its header shows.
- **Commands that had done their one job are removed** from `backend/bin`: `session-fees.php`, `receipt-dates.php` and `due-date.php` (below, 31 December). `ERROR_CODES.md` lists every code the API returns and none it no longer does.
- **Database:** migration 0035 drops `students.full_name_hindi` (not on the form since December 2026) and cancels any admission file still queued from the CSV import, with its Aadhaar numbers.

## 1 January 2027 — No question about the signature

- The trainee signs section 9 on the printed form, so the form, the Excel file and the review no longer ask whether it is signed, by whom, or where. The print has a line for the date and place. The review reminds the Principal to approve with the signed print in hand (DGT calendar 2026, para 6.2).
- Printed form: the right-hand table border shows, and a section is no longer split over two pages.
- The approval and the DET upload no longer check it. This replaces those points of the entry below and of 25 December.
- **Database:** migration 0034 drops `admission_undertaking`, `declared_by`, `declared_by_name`, `declared_on` and `declared_place` from `admissions`. The Excel file of new admissions has four columns less.

## 31 December 2026 — One declaration on the admission form

- The admission undertaking (section 6) and the declaration (section 9) said the same thing in three of four points. They are one list of five points in section 9, with one signature and one answer. "No other active CTS admission" stays, as DGT's calendar (para 6.2) asks for it.
- The document checklist names the signature on section 9 once instead of three times.
- The form, its print, the application view and the trainee portal showed the academic session beside the session, two years for one thing. They show one **Session** (2026-2028) with its SIDH code, and the course duration on its own, as DGT's field list has one Session field (calendar 2026, Annexure-I, row 16).
- Approval still needs the signed paper. The DET upload also needs the name of who signed; an application without it shows under pending details.
- **Anti-ragging undertaking removed.** No order asking an ITI for one was found: DGT's CTS calendar 2026 and Affiliation Norms 2025 and the Bihar ITICAT 2026 prospectus do not mention it, and the UGC and AICTE regulations of 2009 are for colleges. Delhi and Goa ask for it under their own State rules. Point 5 still covers the institute's discipline.
- **Database:** migrations 0032 and 0033 drop `admissions.declaration_accepted` and `admissions.anti_ragging_undertaking`. The Excel file of new admissions has two columns less; download a fresh template, as the signature columns of an earlier file are not read.

## 31 December 2026 — Fee controls for audit

- **Collection Register** (Fee Report): money received, reversed and refunded between two dates, by trainee, method and fee head, with print and an Excel file. A payment reversed later stays on its own day, so past totals do not change.
- **Month closing** (Fees, Principal): no payment can be dated in a closed month. A drawer opened in the period must be counted first. Taking a closing back needs a reason, and both are in the audit report.
- **Above the DGT fee:** an additional fee head must say what it is for, and activating a structure shows the amount above the DGT fee (Affiliation Norms 2025, para 7.2(vi)).
- **Batch Extra Fee** (Bulk Operations): one extra fee for the chosen trainees of a batch. The same list sent twice charges nobody twice.
- A cheque receipt says it is subject to realisation of the cheque.
- **Kept:** the whole course's fee is due at once (owner's rule). DGT's letter of 6 April 2022 sets the fee per year but not when it is collected.
- **Database:** migration 0030 adds `fee_month_closings`.

## 31 December 2026 — Clean-up

- The QA pack of 22-23 December (`ITI_ERP_QA_v1.0`) is no longer in the repository; it stays in the git history. The unused `playwright` package entry is gone; `@playwright/test` brings its own.
- Migration 0031 removes three columns nothing used: `student_qualifications.roll_number_absent_reason`, `fee_structures.effective_to` (both always empty) and `bulk_operations.error_summary` (the message stays on each row of the operation).
- Browser check: registers show a loading line until their records are there, so the page no longer jumps; the browser tab names the open screen; the Audit Report opens with 50 rows; the API no longer sends the PHP version.

## 31 December 2026 — Extra fee for one trainee

- **Owner's request:** a fee after admission that is not in the fee structure (supplementary exam, I-card) had to be added to an old fee line, so its receipt named the wrong fee. The Principal or an Administrator with daily fee operations now uses "Add extra fee" on the trainee's fee account, with an additional fee head, amount and optional note.
- "Record payment" offers "Pay first" when an extra fee is unpaid, so the money and the receipt go to that fee while the course fee stays due. The Fee Report counts it under its own head.
- Fee structures, the DGT fee and waivers (training fee only) are unchanged. No database change.

## 31 December 2026 — Role-wise run over sessions 2023 to 2026

- The exam form now opens on Year 2 for a trainee who has passed Year 1; it stayed on Year 1, and saving there was refused as a supplementary attempt.
- The trainee portal calls the unpaid amount "Fee Balance". "Fee Due Now" was wrong once the whole course's fee is assigned at once and has a later due date.

## 31 December 2026 — Session and academic session

- A batch's **session** runs to the end of its course: 2026-2028 for a two-year trade, 2026-2027 for a one-year or six-month one. The **academic session** is one training year (2026-2027), with its SIDH session code. This is how DGT writes them: its AITT July 2026 guidelines list the second year of the two-year course as (2024-26), the first year as (2025-27) and the one-year and six-month courses as (2025-26).
- The batch register, course-year plans, academic and admission reports, admission form and print, and trainee portal showed one year for a two-year trade; they now show the batch's session. Calendars, fees and the message filters say "Academic session". Only the display changed; the stored year and code stay.

## 31 December 2026 — Fee assigned by hand, whole course at once

- **Owner's decision:** approving an admission, or saving old admissions from a file, no longer assigns the fee. The enrollment register shows "Fee not assigned" and the Principal uses "Assign fee" there or in Fees.
- The whole course's fee is due at once for a one-year and a two-year course. "Later course year, not due yet" is gone from the Overview, Fee Report, reminders, fee statement and trainee portal, and a payment no longer moves the due date to the start of the second year. The lines per year stay, because waivers by year and "Remove next year fee" for a trainee who left use them.
- A part payment needs a next due date when none is recorded or the recorded one has passed; the fee clerk may then enter it. A date still to come is the Principal's to change. A fee paid in full has no due date.

## 31 December 2026 — Payment dates from the printed receipt book

- `php backend/bin/receipt-dates.php --database=<name> --institute=<MIS code> --file=<csv>` moves payments to the dates of the institute's printed receipt book (owner); `--apply` saves it. The payment, its ledger entry and its receipt move together; numbers, amounts, balances and due dates stay, and each change is in the audit report.
- `php backend/bin/due-date.php --database=<name> --institute=<MIS code> --date=<YYYY-MM-DD>` gives every open account with a balance the same next due date (owner), with the rules and history entry of "Change due date"; `--apply` saves it.

## 31 December 2026 — From whole-course fees to DGT's session fee

- **Owner's decision:** every institute gets the DGT fee structures of 2025-26 and 2026-27. Trainees already admitted on the older whole-course fee move to the DGT fee of their session, with a waiver of the same amount, so nobody's balance or due date changes.
- The older whole-course structures are not kept (owner): the trainee's account moves to the structure of its session, and an old structure that no account uses is deleted.
- Only DGT's fee lines stay on a trainee's account (owner): the older lines (Tuition, Workshop and others) and the adjustment give way to Training, Practical and CBT for each course year. Payments and waivers keep their numbers, dates and amounts; waivers are matched to the training fee only, from the last year backwards, and payments from the first year onwards. The old fee heads of the two live institutes were deleted once, with the owner's yes; the script no longer deletes any fee head.
- The waiver that `session-fees.php` made for the rise is added to the waiver the trainee already had, which keeps its number, date and reason, so each trainee has one (owner).
- Waivers and concessions are given on the training fee only (owner), for the whole course or one year; the "Whole fee" choice is gone from Fees and Bulk Operations and the API refuses it. A waiver given earlier on the whole fee keeps that note unless its account was moved as above.
- The "Additional fee heads" list and the additional fees of a fee structure stay on the screens (owner): an institute may charge its own heads besides the global fee. They were removed for a few hours on 2026-12-31 by a misreading and are back.
- A page whose file fails to load (connection dropped, or a new version was uploaded while the tab was open) now loads afresh once instead of doing nothing.
- `php backend/bin/session-fees.php --database=<name>` shows what it would do; `--apply` saves it and `--institute=<MIS code>` keeps it to one institute. It adds and activates the structures, then posts one charge adjustment and one waiver for each such trainee, in the name of the institute's Principal. All in one transaction: if a single balance or due date would change, nothing is saved. A second run finds nothing to do.

## 31 December 2026 — Printed papers checked

Every print was saved as a PDF and read page by page: receipt, cancelled receipt, fee statement, fee structure, fee report and admission form. Corrected:

- **Fee statement:** the balance table no longer lists a reversed payment next to payments that already leave it out, so its figures add up to the balance.
- **Cancelled receipt:** says "Amount cancelled", not "Received".
- **Admission form:** each page carries the application number and "Page 1 of 2", so loose sheets stay together. A form with every certificate fits two pages instead of three, and no table heading or undertaking is split between pages. The category reads General.
- **Fee report:** the batches of a unit are listed in the order of their sessions.

## 31 December 2026 — Every screen checked as Principal, Administrator and trainee

Each menu entry, tab, form and dialog was opened at desktop, tablet and phone width. Corrected:

- **Home icon** in the top bar opens the Overview; before, it did nothing and had no name for a screen reader.
- **Tabs:** another section of the same page opens at once instead of waiting for the server to confirm the sign-in again; its own requests are still checked. A table starts at its first column after a change of section.
- **Tablet:** the menu opens from its button below 992 px, so the page gets the full width.
- **Phone:** a page with more than five sections (Fees has 13) shows them as one list to choose from. Forms no longer run past the edge of the screen, and the trainee's initial stays round.
- **Colours:** red, green and orange buttons, notices and figures are dark enough to read (at least 4.5:1).
- **Admission Report:** the search box has a name for a screen reader.

## 31 December 2026 — Waivers: single and batch compared

- **Batch waivers and refunds:** a row above what is left after the requests already waiting is refused before anything is saved, and the trainee's line shows that amount. Before, it passed the check and then failed in the history.
- **Reason:** a batch waiver or refund shows only the reason staff wrote; the internal row marker (`[bulk-op:…]`) no longer appears in the lists, account history and fee statement.
- **Request waiver:** the trainee list has only accounts with money due, and says when a waiver is already waiting.

## 31 December 2026 — Review of fees and bulk operations

- **Batch waivers:** asked for by amount, percent or a concession of the institute, on the whole or only the training fee, for the course or one year, as in Fees. The rupees of every row are shown before the list is sent.
- **Batch payments:** a transaction or cheque number used twice in the list, or already on a receipt, is refused before anything is saved. Before, the first row was posted and the second failed.
- **Batch payments, due date:** no due date is asked when only the second year's fee is left, as in Record payment; when only the Principal can change the date, it is shown and cannot be typed over.
- **Stopped batch:** when the server stops in the middle of a batch, its row in Operation History gets a Continue button after 30 minutes. Rows already posted are not posted again.
- **Operation History:** shows who made the batch; the actions fit on the screen. The internal worker token is no longer sent to the browser.
- **Charge adjustment:** a credit above what is left of the charge is refused at the request (`ADJUSTMENT_EXCEEDS_BALANCE`), not only when the Principal approves it.
- **Messages:** due dates as DD/MM/YYYY, the refundable credit with its amount, and a voided receipt names the reversal number instead of an internal id.

## 31 December 2026 — Two years of use, played through the screens

Principal, Administrator and trainee worked through 2024 to 2026 in the browser: 5 batches, 16 applications, 22 payments, a supplementary exam, a trainee who left, a waiver, a reversal, a refund and the certificates. Found and corrected:

- **Payment form:** a trainee who has paid the whole first year is no longer asked for a due date; it is the start of the second year. When only the Principal can change the due date, the form shows the date instead of asking for another. The trainee and balance show in full in the picker.
- **Overview:** a new institute shows 0 instead of blanks; the pass rate leaves out results still pending.
- **Batch:** a completed or cancelled batch shows its admission status as Closed.
- **Exam:** results are chosen and shown as Pass, Fail and Absent, and the correction history is in words instead of raw data.
- **Approvals:** the question before approving, paying or reversing names the trainee and the amount; the reversal list has the amount.
- **Forms and lists:** a field under a section heading lines up with the others; trainee names and statuses stay on one line; messages use words and DD/MM/YYYY dates instead of codes; the phone header stays on one line.

## 31 December 2026 — Full review: only what ITI rules or ITI work need

The project was compared with DGT's CTS calendar 2026, the AITT guidelines of July 2025, November 2025, April 2026 and July 2026, and the Affiliation Norms 2025.

- **Removed, SIDH sync:** `sidh-sync.php` and its API client called DET / SIDH addresses and expected an answer that no official document describes. It was never configured. The manual DET / SIDH stages stay as they are.
- **Removed, unused:** the certificate-authority API and table (no screen used them; the form keeps the issuing authority as text), the never-written `student_portal_audit_logs` (portal views are in the audit log), two bulk operation routes that repeated others, and the permission `masters.manage`, which allowed nothing.
- **Age limit of a session is data now:** the latest birth date SIDH accepts was written in the code twice, for 2025 and 2026. It is a value of the session, recorded with `academic-session.php birth-date <year> <date>` when DGT publishes a calendar.
- **PHPMailer 7.5.3** replaces 7.5.0 (advisory GHSA-p23h-7qxh-jj2j). The ERP sends UTF-8 mail only, which the fault does not concern.
- **Attendance (owner decision):** no daily attendance register in the ERP; the institute's biometric machine and register give the percentage entered with the exam.
- **Database:** migrations 0024 to 0029. Each removal stops by itself if the table or column holds data.

## 31 December 2026 — Official calendar dates in the test data

- **Test data (`backend/tests/seed-4year-test-data.php`):** the closing, training and AITT dates of sessions 2023 to 2026 are those of the DGT training calendars and their extensions, and the fee is the DGT normative fee with the practical and CBT exam fees, one structure a session. Before, both were invented. The refund sample, which never ran because of a wrong balance query, now works. The exam fees of 2023 and session code 82023 are not proved by an order.
- **Page heading at about 1024 px:** the buttons go to a second line instead of squeezing the description into a narrow column.

## 26 December 2026 — Global fee and fee structures by trade and session (owner's instruction)

- **Global fee (DGT):** the training, practical exam and CBT exam fees of Engineering and Non-Engineering trades for each academic session are one master for every institute, read only on the Fees page. Sessions 2024-25 to 2026-27 are included. `php backend/bin/global-master.php fee next-session` adds the next one with 5% on the training fee; `fee set` changes one amount after a new order.
- **No State column:** DGT letter DGE&T-19/19/2012-CD (Pt), 6 April 2022, sets ₹26,000 and ₹21,200 a year with 5% a year from 2024 for all States. Bihar notification 1308 of 27 June 2022 adopts it, and Bihar DET letter 2970 of 24 October 2024 gives the practical fee ₹200 and theory ₹213.
- **Fee structure of an institute:** choose one of its trades and the session; the global fee comes in by itself and cannot be changed. The institute may add its own heads with amounts, charged every year or in the first year only. The form shows the First Year / Second Year table before saving. Next session copies the additional fees with the next global fee.
- An additional fee is the institute's responsibility: DGT's Affiliation Norms 2025, para 7.2(vi), make charging above the normative fee a ground of de-affiliation. The form says so.
- A trainee is charged for every year of the course at the rate of the batch's session, whatever the admission date. Only the latest session of a trade is Active; earlier ones still apply to their own session. A new session without a fee structure is not charged an old rate: the account waits until the structure is made.
- An activated structure keeps its amounts when the global fee changes later; a draft must be saved again before it can be activated (`409 GLOBAL_FEE_CHANGED`). Withdrawing a structure whose session has not started makes the one before it Active again. Older whole-course structures, and the accounts opened from them, stay as they are, on their own tab. An admission date can be changed when the fee stays the same on both dates.
- A fee reminder asks only for the course years that have started: the second year's fee is left out until its training starts, by the batch's course year date or one year after the first. A trainee who has paid the first year gets no reminder until then. The fee account, statement and Fee Report still show the whole course.
- A structure can be printed for the fee board at the gate with the trade, its category and duration (letter 2970: institute name, Principal's or Director's signature, office phone).
- **Source note (1 Jan 2027):** the project relied earlier on Bihar notification 1308 (27.06.2022) and DET letter 2970 (24.10.2024) for these fee points. Source copies were not independently re-verified in the [1 January 2027 review](BIHAR_DET_OFFICIAL_SOURCES_2027-01-01.md); they remain historical project citations, not confirmation of the rates for 2027-28.
- The screen lists only fee structures by session. The older whole-course ones stay in the database for the trainees admitted on them; their charges are in the account history.
- Each trade has a category from the DGT trade list: `php backend/bin/global-master.php trade category <id> <ENGINEERING|NON_ENGINEERING>`.
- No order covers a course shorter than a year (the part fee) or says whether the 5% also applies to a trainee's second year; both follow the ERP's own rule above.
- **Waivers and concessions:** a waiver is asked for in rupees, by percent, or by a concession of the institute. It covers the whole fee or only the training fee, for the whole course or one year. The Principal sets the concessions in Fees → Concessions (percent, group, what it is given on). A new fee account asks by itself for the highest concession of the trainee's group (girls and women, SC/ST, BC/EBC, EWS, PwD, by the admission record); one for a brother or sister, or for paying at once, is chosen by the staff. The same concession is not given twice. The fee goes down only after the Principal approves. If the chosen year is paid before that, the waiver goes to the other year; the payment form says when a waiver is waiting. Requests waiting on the same part of the fee are counted together. An account is not closed while a waiver waits, and the Audit Report shows who added or changed a concession.
- No concession is set beforehand: DGT's fee letter of 2022, its Affiliation Norms 2025 and the Bihar orders read name none for private ITIs. Concessions found are for government institutes (such as DGT's order of 16 February 2023 for women in NSTIs). The default is the training fee, because the CBT fee goes to NIMI and the practical fee to the State.
- **A trainee who leaves:** the fee of a course year that had not started on the leaving date can be removed by the Principal, with a reason and password (Fees → Student accounts & charges → Remove next year fee). Money already paid for it becomes credit for a normal refund, and a waiting waiver is rejected. Nothing is removed by itself. No DGT or Bihar order was found on this; it is the ERP's own rule.
- **Reports and refunds:** the Overview and the Fee Report show the fee due now apart from the fee of a course year that has not started (the reminder's rule). A UPI or bank refund is paid only with its transaction number. The printed fee statement no longer shows an internal number. An account that owes only a later course year is not counted as overdue, and the statement and the student portal show the due-now part. The receipt prints in the same A4 layout as the report, statement and fee structure.
- **Request by staff:** staff with daily fee duties can request the same removal; it waits in Charge adjustments, and the fee stays until the Principal approves it. The Overview counts pending adjustments. An account is not closed while an adjustment is waiting.
- **Fee screens:** the status stands early in every fee list, the statement and portal lead with the fee due now, and the Fee Report counts charge adjustments.
- **Fixes from the 2024-2026 browser test of admission and fees:** once everything due now is paid, the due date moves to the day the next course year starts, so its fee is not overdue on the first day; a reversal brings the old date back. Approving a waiver or executing a reversal asks for a due date only when a balance is left without one. A waiver over two years is shared in whole rupees. An admission date before the year of the batch's session is refused. A re-admission that differs from the earlier record names the details that differ, and the trainee list there shows no internal number. The Overview counts pending reversals. Payment and receipt dates are shown without a clock time.
- **Database:** migrations 0016 to 0023.

## 25 December 2026 — Trainee search in the exam and certificate forms

- The Exam and Certificate screens no longer load every enrollment of the institute. The trainee field searches the server by name, application number, mobile, PRN, SRN or batch, 20 at a time, so it stays quick with many years of records.
- `GET /api/institutes/{id}/enrollments` is paged like every other register, also when no `limit` is given, and accepts `batch_id`.
- In every form with a trainee search, closing the list without choosing no longer makes the chosen trainee look cleared.
- The project folder has an `.htaccess` that stops Apache (XAMPP) from serving the source, settings or backups in it. The live package does not contain it.
- CI uses PHP 8.3 and runs the schema check and the API tests on MariaDB 10.4 and MySQL 8.0.

## 25 December 2026 — Old admissions from one Excel file

- **Bulk Operations → Import Admissions → Old Admissions (Excel):** for trainees of a running or past session who are not in the ERP yet. The Principal ticks batches (only those with open admission and a free seat are listed, with filled/total seats) and downloads a template with one row for each free seat, trade, unit, shift and session code filled in. Each trainee's own admission date is written in the file. Every column is required: Student Name, Father Name, Mobile 1, Mobile 2, Email, Batch, Admission Date, PRN and SRN. The headings say the letter case (names, PRN and SRN in capital letters, email in small letters), a blank cell of a started row turns red in Excel, other letter case and extra spaces are corrected on upload, and rows left blank are ignored. The CSV import for new admissions is unchanged.
- **Check first:** every row is shown as it will be saved, or with the reason it is stopped, and each batch says whether a fee structure applies. **The file is saved as a whole or not at all:** one wrong row, or any error while saving, leaves nothing saved. The whole file is kept as Enrolled (Provisional) or SIDH Verified. With SIDH Verified, the trainees become verified and active; provisional ones can be verified later.
- **New Admissions (Excel)** now uses the same screen and the same steps (it was a CSV file for one batch, and a file with a mistake was saved in part): tick batches with open admission and a free seat, download the template, upload, see every wrong row, then the whole file is saved or nothing. The rows are pending applications under the rules of the admission form, and the Principal approves them as before. **The file follows the admission form (owner decision, 25 December 2026):** its columns, starting values, checks and request are made from the form's own definition (`newAdmissionFile.js`, `formChecks.js`), so both ask for the same fields in the same cases and accept the same answers. The template has the columns that the form requires, always or because of another answer; a tick box adds the optional ones. A value in a cell that the form would not show is named, not dropped. Not in the file: a second qualification and the re-admission of an earlier trainee. The Aadhaar and bank account numbers are not kept in the import history.
- Both templates have the trade, unit, shift and session code filled in; the batch code, which staff cannot read, is not in the file and is looked up from these four. Both screens have an Upload button and the list of columns.
- **Missing details stay empty, never filled in.** They are listed as pending on the trainee and can be completed through Edit, also after SIDH verification. For these trainees only, they do not hold up fees, SIDH verification, exam or certificate, and SIDH verification does not need the DET step or undertakings first. Age and qualification are checked when they are entered.
- The batch must be active and its admission closing date must not have passed, as for every admission.
- **Database:** migrations 0014 and 0015.

## 25 December 2026 — SIDH mandatory fields required on a new admission

- A new admission, by form or Excel, needs every trainee field that DGT makes mandatory for the SIDH upload (CTS calendar 2026, Annexure-II). New among them: **Email**, **Aadhaar number** (or the answer No Aadhaar, because Annexure-II lets the number stay blank when the trainee has none) and **PwD Category** when the trainee has a disability. This replaces the 17 December decision for these three; the other details can still be completed until DET upload.
- Applications saved earlier without them and old admissions can still be edited while the detail stays blank; a detail on record cannot be removed.
- **Signed admission undertaking before approval:** DGT has the ITI obtain it at the time of admission (calendar para 6.2(b)). The Principal's review asks for it when the application does not have it yet, so no separate edit is needed. Admissions approved earlier and old admissions are not affected; the anti-ragging undertaking and the declaration are still needed only before the DET upload.
- **Highest Qualification for an Other qualification:** SIDH takes only 8th, 10th, 12th, Diploma or Graduate and Above (Annexure-II row 11). When a card is Other, the form, the Excel file and the API need the level it is equal to; it cannot be below the other cards, and for the trade's own qualification it has to meet the trade's entry level. Without an Other card it still comes from the cards. An application saved earlier with it blank lists it as pending, and the DET upload waits for it.
- No Aadhaar is also for a trainee who does not agree to Aadhaar verification (DGT letter 09.01.2026); the hint says so.
- The Excel template of new admissions has these columns too. A row refused by the server names the column as the template does.

## 25 December 2026 — Payment date in batch payments

- **Bulk Operations → Batch Payments** now has the Payment date that Fees → Record payment already had. Empty means today. Before, a payment received earlier but entered here was recorded with the day it was entered. A date in the future, or before the admission or the opening of the fee account, stops the list before anything is saved.
- The list to check before posting also shows the payment date and the receipt book number.

## 24 December 2026 — Fee reminder

- **Fees → Fee reminder:** lists every trainee who owes fees. A group email goes to one session and one trade: its button works only when both are chosen, and there is no "email everyone". A trainee whose last payment agreed (or kept) a due date that has not arrived yet is left out; nobody else is. The list shows who gets the email, who is left out and why, and who has no email and must be called.
- **One trainee:** Send in a row offers two named groups. “From the college” sends by each way that is set up. “From your own app” opens the staff member's email app, WhatsApp or SMS app with the message ready; it works without any setting, costs no gateway fee and is not recorded in the ERP.
- **Bulk Email, SMS and WhatsApp:** three buttons, each off until the Principal sets that way up in Send message → Settings (College accounts), where each way shows its setting, its message and whether it is on. SMS uses the college's Fast2SMS account (DLT sender ID and approved message), WhatsApp the college's number on Meta's WhatsApp Business Platform (approved template). A test message must be accepted before a setting is saved; keys are stored encrypted and never shown again.
- Nothing is sent by itself. A trainee gets at most one reminder a day by each way, and none if the fee is paid before the message leaves. An SMS or WhatsApp message whose result is unclear is not tried again, so nobody is messaged or charged twice. Administrator and Principal (`fees.manage`) can send to one trainee; bulk also needs the new permission `messages.bulk`, which the Principal has and can give to the Administrator.
- **College email:** the reminder leaves from the college's own mailbox, in the college's name, never from the ERP's address. The Principal adds it once in Send message → Settings (Gmail app password, Hostinger or another mail server). A test email must go out before it is saved; the password is stored encrypted and never shown again. Until then no email reminder can be sent. Account emails (activation, password reset) still come from the ERP's address.
- **Message:** the Principal can change the wording used by email and by the buttons for one trainee, with {name}, {amount} and {institute} filled in. SMS and WhatsApp bulk text is fixed, because DLT or Meta must approve it.
- **Send message:** notices, invitations and other messages by the college's email, WhatsApp or SMS, to one trainee or to one session and trade. The Principal saves the messages under Message types (notice, invitation, holiday, exam date). By email a saved message, or any text staff write themselves, can go at once. By WhatsApp and SMS only a saved message can go, with its Meta template name or its Fast2SMS message ID, because Meta and DLT must approve the text first. The same message goes to a number or an email once a day; trainees without an email are counted and left out. Any text can also go to one trainee from the staff member's own email, WhatsApp or SMS app.
- **Confirmation:** every message from the college account asks first, with the number of trainees and, for a notice, an example of the text.
- **Message history:** Send message → History lists every fee reminder, notice and other message, and for the Principal the account emails, for the dates chosen: waiting, sent, not sure, failed or not sent, with the reason, the text and who sent it. It warns when messages wait too long. A new Administrator's account email and the amount in a fee reminder are now recorded too. The reminder list shows today's state by each way; “sent today” now means sent, not queued.
- **No double sending:** a message is marked before it is handed over. If the worker stops halfway, or the service gives no clear answer, it becomes “not sure” and is not repeated that day. This holds for email too, and an address the mail server refuses is not tried again. A college account that does not answer holds up only its own messages until the next run, never another college's or an account email. One bad message no longer stops the ones behind it, and a long Hindi reason from the service is stored safely.
- **Limits:** at most 500 SMS and 500 WhatsApp messages a day for each institute (`SMS_DAILY_LIMIT`, `WHATSAPP_DAILY_LIMIT`). Queued messages of an institute that has become inactive are cancelled.
- A trainee who withdrew but still owes fees stays on the reminder list, marked with the enrollment status.
- **Database:** migrations 0007 to 0013.

## 24 December 2026 — Age cut-off and session code

- **Admission form:** a trainee who turns 14 exactly on the session cut-off date (born 17 August 2012 for 2026) is accepted, as the API already did under the signed rule RCARD-03. DGT's SIDH checklist says "greater than 14 years", so SIDH may refuse that one birth date.
- **Academic Session command:** 2025 and 2026 accept only the codes DGT published, 82025 and 82026. Other years are still entered from the official document.
- **Approval:** a session code check that compared the batch's code with itself is removed. The submitted code is still checked when an application is saved.

## 24 December 2026 — Second Year confirmed by itself, and old scripts removed

- **Course Year Plans:** when a two-year batch is created and the next session's REGULAR calendar is already active, its Second Year is saved as Dates confirmed with the DGT dates. A batch waiting for that calendar is confirmed when the calendar is activated. This applies to every institute. Without a calendar the Second Year stays Planned with dates pending, and dates changed by hand are never overwritten.
- **Removed:** the 44 one-time `upgrade-*.php` scripts (every database in use is past the 19 December 2026 baseline), the finished QA probe scripts in `docs/qa`, one completed plan and a few unused functions. All remain in Git history (commit 9fc7406). A backup taken before 19 December 2026 needs those scripts after a restore.

## 23 December 2026 — Exam papers as DGT declares them

- **Record attempt:** an engineering trade no longer needs separate Workshop Calculation and Science and Engineering Drawing results. DGT examines both inside the Trade Theory paper (AITT guidelines July 2025 and July 2026), so a real result could not be entered before. Both papers can still be added for older admission years.
- **Student portal:** a trainee who has finished or left the course sees that status with the batch and trade, not "No active enrollment".
- **Reminders from DGT orders:** the certificate issue form says that OJT / project work marks must be on SIDH first. The exam form warns when the Principal relaxes attendance below 50%, and when a Year 2 result is entered while Year 1 is not passed. None of them refuses the entry.
- **Admission form and import:** a date of birth too recent for the qualification asks to check the date of birth. Before, it named an impossible range such as "between 2028 and 2026".
- **Layout:** the section menu inside Fees and Admission is aligned to the left, and the "Start institute setup" button is no longer cut off on a narrow screen.
- **Dashboard:** a user whose access was revoked is told to ask the Principal for access, not to select an institute.
- **Exam and Certificate:** Cancel, X or Escape asks before it closes a form with unsaved input, as the admission form does.
- **Two admissions at the same time:** saving, importing or approving admissions for two batches of the same ITSU at one moment no longer makes one of them fail.
- **Exam and Certificate forms:** the trainee list has a search box.
- **Batch payments:** a name typed while the trainee list is still opening is searched. Before, the list could stay empty.
- **Receipts:** the register shows the trainee's name and the amount beside the receipt number, and the payment reference.
- **Audit report:** student portal views, bulk operations and a few other events have readable names.
- **Student portal:** the SRN is labelled State Registration Number (it said "Security Registration Number"), and the admission and portal status are shown in words.
- **Exam and Certificate:** without the exam permission, the disabled buttons say which permission is needed.
- **Course Year dates:** an end date before the start date is refused with that reason. Before, the message asked for dates that were already filled in.
- **Fee Report:** the drawer opening total says that it covers open drawers only.

## 23 December 2026 — Hindi text limits, whole months in the Fee Report and smaller fixes

- **Hindi text:** length limits count characters. Before, they counted bytes, so a Hindi name or reason was refused at about a third of the stated limit.
- **Fee Report:** Monthly Collections covers this month and the 11 before it, each in full. Before, the oldest month started part-way through and looked too low.
- **Password confirmation:** the limit of 5 wrong passwords in 15 minutes also holds for requests sent at the same moment.
- **Result correction:** correcting an exam result asks the Principal to confirm the password, like correcting a certificate.
- **Wrongly formed requests:** a list in place of a single value is answered with `VALIDATION_FAILED` instead of a server error. Fee request, reversal, adjustment and cancellation reasons are limited to 2000 characters.
- **Audit report:** the filters have labels that screen readers announce.
- **Old sign-in records:** `backend/bin/clean-sign-in-records.php` deletes sign-in attempts and ended sessions older than 180 days. It never touches the audit log.

## 23 December 2026 — Audit records, bank account encryption and smaller review fixes

- **Audit log:** each entry names its record, for example the payment, application or waiver number (new column "Record" in the Audit report). Older entries stay without one. Needs migration `0004`.
- **Bank account:** the trainee's account number is stored encrypted and shown as its last four digits, also on the printed admission form. The Principal can show the full number after confirming the password, and every view is audited. When editing an application, a blank account number keeps the one on record. Needs migrations `0005` and `0006`.
- **Exam and Certificate registers:** the server sends one page at a time and searches every record.
- **Record attempt:** choosing another trainee clears the papers at once, so the earlier trainee's papers do not stay when the exam history is slow or cannot be loaded.
- **Sign-in:** an unknown account takes as long to refuse as a wrong password, so the response time does not show which accounts exist.
- **Student login:** application numbers of up to 60 characters are accepted, for institutes with a long MIS code.
- **Certificate authority:** creating one returns its own id; it returned the id of the audit entry.
- **Deployment guide:** keep the encryption keys away from the backups; `mbstring` is required.

## 23 December 2026 — Login limit and email links

- **Login limit:** after 5 wrong passwords for one identifier from one address, or 30 wrong passwords from one address, sign-in is refused for 15 minutes even with the correct password. Before, the correct password was still accepted, so a guesser could go on. A password reset by email ends the first block. The 30 limit does not hold back an account that has signed in from that address in the last 90 days, so a class on one connection cannot lock the office out. The account-wide limit of 20 still accepts a correct password, so nobody can lock another person's account from elsewhere.
- **Email links:** links in emails use `APP_ORIGIN` when `APP_URL` is not set. Before, they pointed to `http://127.0.0.1:5173`, and the deployment steps did not mention `APP_URL`.
- **CI:** the student role job installs the Composer dependencies that its outbox worker test needs.

## 23 December 2026 — Full review fixes

- **Student login:** a login that was never activated can be sent a new activation link from the admission register ("Send activation link again"), also after the trainee's email was corrected. Before, an expired or lost link left the trainee without any way in.
- **Waiver and payment at the same moment:** approving a waiver while a payment of the same account is being saved now uses the balance after that payment. Before, the waiver could go above what was still due.
- **Issued certificate:** the Principal can correct a wrongly recorded number, date or remarks with a reason; the earlier values stay in the correction history. Needs migration `0003_certificate_corrections.php` (one new table).
- **Class sign-in:** when many people sign in from one connection, a request waits up to 15 seconds for its turn and then says that the connection is busy (`LOGIN_BUSY`), instead of "Too many login attempts". The limits on wrong passwords are unchanged.
- **Overview and student portal:** Available Seats counts planned and active batches only; the student no longer sees draft certificate details.
- **Newer databases:** a new installation and Bulk Operations also work on MariaDB 10.7+ and MySQL 8, where `row_number` is a reserved word.

## 23 December 2026 — Keyboard, small-screen, slow-connection and simultaneous-work fixes

- **Keyboard:** the first Tab stop of every workspace page is "Skip to main content". When a form closes, is discarded, is saved or is refused by the server, the focus goes back to the button that opened it or to the error message, and a focused control no longer hides under the top bar.
- **Small screens:** the Actions column of a register scrolls with the table below 992 px instead of covering it; the marks fields of the exam form no longer overlap; long buttons wrap inside the admission form.
- **Searched lists:** the whole list arriving late no longer replaces the result of a search.
- **Record payment:** posting before the charges of the account have loaded waits for them instead of saying that the amount is more than the outstanding charges.
- **Work at the same moment:** saving an admission no longer makes a payment, result or approval of another trainee fail with a server error. Finding the next application, payment or receipt number locks only that number, not every record of the institute.
- **QA:** Cycle 2 is complete (212 of 212 cases Pass, 33 of 33 controls Met). Production Go/No-Go remains NOT APPROVED.

## 22 December 2026 — Batch and Course Year plan review fixes

- **Seeded calendars:** the test seed's 2025 and 2026 REGULAR intakes now each cover one course year (ending 29 May 2026 and 29 May 2027). Previously they carried the whole two-year span, so a two-year trade's First Year plan ended a year too late and activating the next session's REGULAR intake was refused with `COURSE_YEAR_SEQUENCE_INVALID`.
- **Preflight:** `schema-upgrade-check.php` now reports an Academic Intake whose training period is longer than one year, beside the closing-date check. One intake is one course-year calendar.
- **Second Year initialization race:** creating a two-year batch now reads the next session's REGULAR intake with a locking read. It serializes with `academic-intake.php status ... ACTIVE`/`COMPLETED`, so a Second Year row cannot be inserted after the activation scan and be left linked but without dates.
- **Academic Intake status history:** the status reason is now cut by characters (`mb_substr`), not bytes. Long or Hindi reasons no longer lose text or fail the insert when the 255-character history column is reached.
- **Docs:** the blueprint now matches the 17 December warning-only rule for revising an existing intake's closing date and names the one-year span rule. The API contract no longer says `seat_capacity` becomes zero while affiliation is not `AFFILIATED`: the register keeps the CTS unit strength, and batch creation/activation and admission are refused.

## 21 December 2026 — Role-wise review: remaining domain scoping

- **Batch register:** `GET /api/institutes/{id}/batches` now omits `approved_admissions`, `occupied_seats` and `released_seats` for callers without `admission.view`; the Batch screen hides those columns at the same time. Batch structure and the intake calendar remain available to `institute.view`.
- **Audit report:** the domain filters also hide student-portal fee/payment views, the student exam-results view, the student certificate view and the enrollment-reopened-after-result-correction event unless the matching fee, exam or certificate grant is held. The fee prefix filter was escaped incorrectly (`FEE!%` matched only the literal text `FEE%`, so it matched no real event) and now uses `FEE!_%` to hide every `FEE_` event. The new event labels are shown in the Audit report.
- **Permission picker:** selecting `fees.sensitive` now also selects `fees.view`; selecting `examination.correct` also selects `examination.view`; selecting `student.accounts.manage` also selects `admission.view`. The Principal invitation picker also uses the same required-view rule as the Administrator picker, so a required view becomes checked and disabled while its operation remains selected. This keeps every granted operation reachable from its register.

## 21 December 2026 — Role-wise permissions and feature review fixes

- **Student context:** the student portal context and login `student_id`/`institute_id` resolve only through an active `STUDENT` membership in an active institute, in the same institute order as `/api/me`; a revoked membership or inactive institute no longer supplies student context.
- **Bootstrap and memberships:** first institute setup grants the Principal the complete explicit permission catalog. The Principal can update permissions or revoke an active Student membership through the membership endpoints, as well as an Administrator membership. Revoking a Student membership cancels a still-pending activation invitation and keeps the historical student link.
- **Examination:** an attendance relaxation is accepted only from the Principal for a main attempt of a regular trainee below 80% (`RELAXATION_PRINCIPAL_ONLY`); the form hides the relaxation field from non-Principals and the server refuses a reason from another role.
- **Reports:** the academic report includes each domain section only for callers with the matching grant and hides unavailable tabs in the UI. The audit report's Principal Actions summary includes revoked Principal memberships without duplicating events, and bulk fee start events are hidden from callers without `fees.sensitive`.
- **Account screens:** reset/invite links keep their one-time code until success and reset form state when switching modes; bulk import clears History filters before showing the processed operation and ignores stale filter responses; the student dashboard totals fee balances across accounts and labels enrollments without a fee account.
- **Registers and bulk fees:** paged register search ignores stale responses, and deep links reset on removal, close or failure; bulk fee pre-validation accepts the legacy `fee_account_id` alias consistently; frontend permission checks use the role-aware `can()` helper.
- **Docs:** hard-delete exceptions are documented in `PERMISSIONS.md`, and the authentication blueprint lists the `STUDENT` role.

## 21 December 2026 — Optional payment date

- The Record payment form has an optional **Payment date**. Leave it empty to use today in India. A future date is refused with `PAYMENT_DATE_IN_FUTURE`; a date before the admission or fee account opening date (whichever is earlier) is refused with `PAYMENT_DATE_BEFORE_ACCOUNT_OPENED`.
- A chosen payment date is used for the payment row, its ledger entry (`posted_at`) and its receipt snapshot (`issued_at`), so a back-dated payment appears on that date in account history, the ledger register and the receipt register. Bulk payments accept the same optional field.
- For a back-dated payment, the chosen date is the accounting/ledger/receipt date. The cash drawer movement's `created_at` still records the actual posting time (pending owner confirmation if this behavior should change).

## 19 December 2026 — Bulk fee entry by trainee name

- Batch payments, waivers and refunds choose the trainee by name, application number or mobile and show the balance; account and charge numbers are no longer typed. A list with the total is confirmed once, then the rows are posted at once.
- The server refuses a batch with unusable rows before anything is queued (`BULK_ROWS_INVALID`, naming each row); posting rules are unchanged.
- The history shows the trainee, amount and receipt, waiver or refund number of each row. A queued operation can be cancelled before it is processed (migration `0002_bulk_operation_cancelled`).

## 19 December 2026 — Code review: encryption keys, sign-in and environment checks

- Aadhaar numbers and queued email tokens can use their own keys (`AADHAAR_ENCRYPTION_KEY`, `OUTBOX_ENCRYPTION_KEY`). Until a key is set, the server keeps using `AUTH_HMAC_KEY`, and older values stay readable after it is set. `backend/bin/reencrypt-aadhaar.php` converts stored Aadhaar numbers; see `DEPLOYMENT.md` for the order.
- The non-Secure cookie and the `test_database` health field need a development/testing `APP_ENV` and a loopback `APP_ORIGIN`.
- Sign-in and password reset by mobile number never choose between accounts. The database already keeps trainee mobile numbers unique, so this is a second safeguard.
- A duplicate Aadhaar number is also refused when an application is edited.
- New tests: mobile number safeguards, email worker end to end, key versions and the environment guard.

## 19 December 2026 — Four-year test data follows the exam and fee rules

- **Test data (`backend/tests/seed-4year-test-data.php`):** a failed attempt always has a failed subject, no supplementary attempt follows a pass, Mechanic Diesel gets Workshop Calculation and Science and Engineering Drawing, a reversed payment sets the next due date, and the edge-case admissions have portal history.

## 19 December 2026 — Full MIS code in document numbers

- New application, receipt, payment, adjustment, waiver, refund and reversal numbers carry the institute's full MIS code: `APP/{MIS code}/{session year}/{00001}`, `RCT/{MIS code}/{Indian FY}/{000001}` and `PAY/{MIS code}/{000001}` (also `ADJ`, `WVR`, `RFD`, `REV`), so two institutes never share a number. Numbers already issued do not change, and each series continues from its highest earlier serial.
- Migration `0001_widen_application_number` widens `admissions.application_number` to 60 characters.

## 19 December 2026 — Student fee accounts list

- "Change due date" is offered only while an open account has a balance to pay, or still carries a due date to clear. The server already refused a due date on a settled account.
- The trainee name stays in view when the list scrolls sideways on a desktop screen.

## 19 December 2026 — Admission form pages fill to the bottom margin

- The printed admission form breaks between table rows at the bottom margin instead of moving a whole section to the next page. A row or list point is never split, a heading stays with its section, and the acceptance line stays with the signatures. Label columns are wider and spacing slightly tighter, so a form without the optional certificates takes two A4 pages instead of three.

## 19 December 2026 — Academic year and course duration on the printed admission form

- The printed admission form shows the academic year as a session (2026-2027, as on every other screen) instead of only its start year, and now also the course duration. The admission detail API returns `duration_months` for it.

## 19 December 2026 — Exam and Certificate notice for provisional trainees

- When trainees are still provisional and none is confirmed, the Exam and Certificate pages now say that SIDH verification and the PRN are needed, instead of asking to approve an admission.

## 18 December 2026 — Admission form and flow review fixes

- **Recorded Aadhaar is retained:** selecting “No Aadhaar” or omitting the number on Edit no longer clears a stored Aadhaar. The API refuses the clear with `409 AADHAAR_ON_RECORD` and keeps the ciphertext/hash/last four; a different valid number can still replace it. The Edit form offers only “Trainee has Aadhaar” when a number is on record.
- **Edit/Resubmit eligibility pointer:** the hidden qualification used for trade eligibility is kept equal to the first qualification card on every Edit/Resubmit change, not only when the application is first prefilled. Removing or changing that card no longer leaves a stale level that the server rejects. A legacy admission with no saved eligibility level also derives one from its first card.
- **Awaited Aadhaar and PwD fields on returning/shared trainees:** the fillable NULL-column set now includes the encrypted Aadhaar fields and `pwd_category`. A re-admission or Edit can complete these awaited fields without tripping `STUDENT_DETAILS_MISMATCH` or `SHARED_TRAINEE_PROFILE_LOCKED`; changes to already-recorded values remain locked.
- **ITICAT roll release:** new `admissions.iticat_roll_released` is set when an enrollment is withdrawn or cancelled. The generated active-roll unique key ignores released rolls (and `requireFreeIticatRoll` does too), so the same candidate can be re-admitted with the same roll. **Existing databases:** after a verified backup, preview then apply `php backend/bin/upgrade-admission-iticat-roll-release.php --database=<name>` (add `--apply`); it rebuilds the generated column and unique key. Fresh `schema.sql` has the replaced definition.
- **DET / SIDH parity:** the trusted `sidh-sync.php` now applies the same awaited-details `DETAILS_PENDING` gate as the manual portal endpoint, through shared `AdmissionPortalPolicy::pendingDetailLabels()`. An incomplete admission cannot be advanced or activated by sync alone.
- **Form polish:** the DET/SIDH status row action is offered only for approved admissions; decision/resubmission notes have a 500-character client limit and readable length validation; Review list/picker respect `?batch_id=`; optional admission-source and Bihar-category/domicile/PwD selects can be cleared; primary mobile is trimmed before sending.
- **Fresh-DB test fixtures:** the seed BATCH_I intake now keeps its training period around its open admission window, so `schema-upgrade-check.php` reports no closing-after-training data warning on a fresh seed. The API suite runs `backend/tests/seed-finished-trainee.php` automatically before exam/certificate checks, making a fresh disposable run self-contained (now tracked through a `.gitignore` exception).

## 17 December 2026 — Low-priority follow-up: highest qualification, reopen account, large waiver split

- **Highest qualification comes from the cards:** `student.highest_qualification` may still be omitted (the highest recorded card is stored), but when supplied it must equal the highest recorded level. The comparison uses the form's rule for the equal 12th / Diploma rank (the later passing year wins, the first card on a tie) and ignores Other, which has no known level. A higher declared value is refused with `HIGHEST_QUALIFICATION_MISMATCH` instead of being stored; `QUALIFICATION_ABOVE_HIGHEST` still covers a record above the declared highest. Edit/save therefore corrects an old inflated value from the actual cards.
- **Reopen account works for a normally closed (settled) account:** close only permits a settled OPEN account, so a CLOSED account can now be reopened with a reason and no due date (it stays settled, `next_due_date` NULL, until a later charge creates a balance). A legacy CLOSED account that still carries an outstanding debit requires a valid `next_due_date` (`NEXT_DUE_DATE_REQUIRED`); a date supplied for a settled account is refused (`DUE_DATE_BALANCE_MISMATCH`). The Fee accounts action is offered for every CLOSED account, the reopen form shows the date only when that account has a balance, and the reason is kept as a `fee_due_updates` note (both dates NULL for a settled reopen, source MANUAL) plus the existing audit event.
- **Whole-structure waiver split does not overflow:** the proportional share uses integer binary long division instead of `amount * left`, whose intermediate product can exceed 64-bit PHP for schema-legal DECIMAL(12,2) fees (about ₹3.1 crore and above). No bcmath/gmp extension is needed and the allocations are unchanged for ordinary amounts.

## 17 December 2026 — Admission form and fee management review fixes

- **Approved edit keeps the Principal's certificate check:** approval requires the Principal to confirm an Other qualification, an equivalent qualification or a same-sector vocational subject for a Science-and-Mathematics trade (`ELIGIBILITY_VERIFICATION_REQUIRED`). Editing an already approved admission could change the qualification used for trade eligibility to one of these bases while staying APPROVED and leaving that confirmation empty (or keeping an old confirmation for a different basis). Now an approved edit that changes the verified eligibility facts (the basis, or the board / school / passing year / roll or certificate number that identifies the certificate) needs the Principal (`admission.review`) to confirm the certificate check again; the edit form shows the certificate-check answer only for that case. An approved edit that leaves the verified basis unchanged (for example an address correction) keeps the recorded verifier, and changing to a basis that needs no certificate check clears the old verification. The API returns `ELIGIBILITY_VERIFICATION_REQUIRED` without changing anything until the check is confirmed.
- **Legacy fill-in no longer bypasses the shared-trainee lock:** the edit and re-admission paths treated every column in a form group as fillable when one trigger column was NULL (for example `nationality`), so a change to an already-recorded guardian, marital status, bank or address value was not counted as a profile change and could overwrite a shared trainee. Only the individual NULL columns are fillable now; a change to any recorded column is a profile change and the shared-profile lock (`SHARED_TRAINEE_PROFILE_LOCKED`) / existing-trainee match applies.
- **Legacy qualification without a result type:** an older qualification saved with `result_type` NULL prefills the edit form as Marks and blocked every save until marks were invented. The form now carries “Not recorded (older form)”, sends NULL back unchanged, and other fields on that application can be corrected or completed. Entering the real result is still required where the trade needs the Science and Mathematics subject results.
- **Credit adjustment on an account with no due date:** approving a CREDIT charge adjustment used to discard any supplied `next_due_date`; on a freshly opened account (balance, no due date yet) it failed with `NEXT_DUE_DATE_REQUIRED` and the UI never offered a date for credit adjustments. The approval now accepts the date for both adjustment types (still required only when a balance remains and the account has no due date), and the Charge adjustments Approve row opens the same next-due-date dialog as waivers.

## 17 December 2026 — Hands-on review fixes

- **Flow review fixes:** (1) a waiver is also capped at the account's ledger balance, so a credit on one head (for example after a credit adjustment) cannot let a waiver exceed what the trainee owes and turn into refundable credit. (2) `upgrade-admission-enrollment-states.php` now lists enrollments without SIDH_VERIFIED + PRN that already have exam results or a certificate and stops, instead of turning them PROVISIONAL. (3) The 4-year test seed follows the workflow: exams only for SIDH-confirmed enrollments and only results already declared, completion before the certificate on the latest PASS of every course year, DET_UPLOADED instead of the retired MIGRATED, SENT_BACK with its return stage and SRN, and waiver amounts equal to their allocation.
- **Fee review fixes:** the Principal approves or rejects a waiver with buttons on its row, like adjustments, refunds and reversals. Rejecting any fee request needs a reason, shown as Decision reason (existing databases: `php backend/bin/upgrade-fee-decision-reason.php --database=<name>`, then `--apply`). A waiver request counts the account's other pending waivers against the unpaid fee. The receipt, payment and ledger registers load one page at a time. The fee report no longer shows the outstanding total twice as Debit Balance.
- **Fee waiver on the whole fee structure (owner decision):** a waiver is no longer given against one chosen fee head. The Administrator (or the Principal) requests an amount up to the unpaid fee of all heads; the Principal approves, and the server splits it over every unpaid head in proportion to what is unpaid on each.
- **Exam subjects by trade:** Workshop Calculation and Science and Engineering Drawing are required on a main attempt only for trades with the Science-and-Mathematics entry rule (engineering trades). Other trades (e.g. Data Entry Operator, CTS 2.0: Trade Practical, Trade Theory, Employability Skills, with Formative Assessment) need the four common subjects and may still record the two papers. The exam form fills four or six subjects to match. Caveat: an 8th-pass engineering trade with the ANY entry rule (e.g. Welder) is not forced to record the two papers.
- **Exam date:** an attempt dated before the admission date is refused (`EXAM_BEFORE_ADMISSION`).
- **DET / SIDH upload:** refused while admission details are still pending (`DETAILS_PENDING`, naming them), since the application cannot be edited after the upload.
- **Certificate issue:** specific messages for a missing number, invalid date and future issue date. Exam and certificate dates use the DD/MM/YYYY date picker.
- **Fee dues (owner left the call to Claude):** still not a block on completion or certificate recording, as the NTC is issued by DGT/NCVET and institute fees are not one of its conditions. The Complete-enrollment and certificate dialogs show a non-blocking warning with the balance due; the enrollments list returns `fee_balance`.
- **Intake dates:** `academic-intake.php create` refuses an admission closing date after the training end (and a start after the end), as before. `update` of an existing intake now only warns about a closing date after the training end, so a closing date held open on purpose can still be revised.
- Wording: date-of-birth hint, approved-edit notice, payment due-date hint, fee-account dialog note, undertaking message; plain `*_date` register columns show DD/MM/YYYY.

## 17 December 2026 — Admission-to-certificate follow-up review fixes

- **DET / SIDH gates:** the upload now really requires both signed undertakings and the accepted declaration (`UNDERTAKING_REQUIRED`, `DECLARATION_REQUIRED`), after approval as well. Approval may still await them. The declaration is included in the portal check.
- **Edit window after approval:** an approved admission can be corrected while `portal_status` is `NOT_TRACKED` (before the first DET upload) or `SENT_BACK` (after an official return), with no PRN and an active or provisional enrollment. Editing keeps `APPROVED`, the provisional enrollment and the fee account. After DET upload without a return, or after SIDH verification, the official process applies.
- **Eligibility corrections:** an approved edit may correct the qualification used for trade eligibility; the trade-entry checks run again. `APPROVED_ELIGIBILITY_LOCKED` is no longer returned. An approved admission still cannot be saved with an awaited (`APPEARING`) result (`RESULT_AWAITED`).
- **Pending details:** the count and detail labels cover only admissions that can still be edited. A `DET_UPLOADED`, `SIDH_VERIFIED` or ended admission reads Complete; an official `SENT_BACK` reopens the pending list. Medical and TC details stay excluded.
- **Examination:** a main attempt must record all six CTS subjects (Trade Practical, Formative Assessment, Trade Theory, Employability Skills, Workshop Calculation and Science, Engineering Drawing); `&` and `and` are treated alike. The default exam form fills all six.
- **Completed result correction:** before the certificate is issued the latest result of a COMPLETED enrollment can be corrected. If the correction makes the attempt fail or absent, the enrollment reopens automatically as ACTIVE for the next attempt; a passing correction leaves it COMPLETED. Certificate issue is still refused after a certificate exists.
- **Seat release decision:** whether a withdrawal/cancellation frees the seat is stored in `enrollments.seat_released` at that moment. Changing the intake closing date later, extending or shortening, does not recalculate it. `upgrade-enrollment-seat-release.php` now only adds the column and does not backfill old withdrawals. Fix a temporary live closing-date value as data before this is relied on.
- **Fee policy unchanged:** fee dues do not block exam entry, course completion or NTC issue (no DGT/NCVET rule ties them to institute fees); the fee account and its balance remain visible under Fees.

## 17 December 2026 — Details pending screen removed

- **Admission → Details pending** and its list filter (`?pending_details=`) are removed (owner decision). Admission keeps Admission applications and Admission review; an old `?tab=pendingDetails` link opens Admission applications.
- Unchanged: the **Pending details** column of the register, the missing list in View application, and the DET / SIDH upload checks (for example `EMAIL_REQUIRED_FOR_PORTAL`). No schema change.

## 17 December 2026 — Admission flow fixes and seats after withdrawal

- **Seats (owner decision):** withdrawing or cancelling an enrollment frees its batch seat while admissions are open; after the intake's closing date the seat stays occupied. The decision is recorded then in `enrollments.seat_released`; a later closing-date change (shortening or extension) does not recalculate it (follow-up, 17 December 2026). Batch lists, the admission form, dashboard and reports count `occupied_seats`; `approved_admissions` still counts every approved admission. Audit: `SEAT_RELEASED` / `SEAT_KEPT_OCCUPIED`.
- **Edit after approval (updated):** the approved eligibility qualification can be corrected through Edit while the admission is editable; the trade-entry checks run again. `APPROVED_ELIGIBILITY_LOCKED` is no longer returned. DET / SIDH upload is still refused while that result is recorded as Appearing, and an approved admission cannot be saved with an awaited result.
- **Admission date after approval:** a date on which another fee structure applies is refused, naming both structures and amounts (`ADMISSION_DATE_FEE_STRUCTURE_MISMATCH`); posted charges are never rewritten.
- **Ended enrollment:** a withdrawn or cancelled admission takes no DET / SIDH stage (screen or sync) and no edit (`ENROLLMENT_ENDED`), and leaves the pending-details list.
- **Form:** Edit keeps the saved declaration, declarant, place and date; "Declared by" is required only when the declaration is accepted; Approve / Return / Reject in View application open the review with that decision chosen; Review is not offered on an approved admission.
- **Existing databases:** after a verified backup, preview then apply `php backend/bin/upgrade-enrollment-seat-release.php --database=<name>` (add `--apply`) **before** deploying this version. `schema-upgrade-check.php` reports it.

## 17 December 2026 — Pending-details indicator and optional PwD category

- **Pending details:** the admission list now returns `pending_details_count`, the detail endpoint returns `pending_details` (readable labels) and its count, and `GET /api/institutes/{id}/admissions?pending_details=1` filters live (`PENDING`, `CORRECTION_REQUIRED`, `APPROVED`) applications still awaiting optional details (`0` gives complete ones; ended admissions always read as complete). The counts cover email, Aadhaar, nationality, admission source / ITICAT details, Bihar category + domicile, conditional caste / EWS / residential / PwD / quota certificate details, permanent address, declaration, signed undertakings and previous ITI training answer / details. Medical fitness and TC / character certificate details are not required and never count as pending; they may stay NULL.
- **Admission → Details pending** is a new register section listing open (`PENDING`, `CORRECTION_REQUIRED`, `APPROVED`) admissions with pending details and the count. The main admission register shows a **Pending details** column, and View application lists the missing labels.
- **PwD category optional:** `pwd_category` may be NULL when `has_disability` is TRUE; the category, percentage and UDID can be completed later. `pwd_category` is still refused when the trainee is marked as not disabled. **Existing databases:** after a verified backup, preview then apply `php backend/bin/upgrade-pwd-category-optional.php --database=<name>` (add `--apply`). Fresh `schema.sql` has the updated check. No other schema change.

## 17 December 2026 — Missing admission details can be filled later

- Admission save and Principal approval now allow optional details to be awaited: email, nationality, admission source / ITICAT details (only when a source is chosen), the Aadhaar answer or number, the Bihar category + domicile pair, caste / EWS / PwD certificate details, address, declaration, signed undertakings and other optional certificate fields. Missing values are stored as NULL (false for an absent undertaking answer), never fabricated.
- Principal approval now checks admission legality only: batch and admission-date window, session age, trade entry qualification and result, seat capacity, ITICAT roll uniqueness and equivalent / vocational qualification verification. The state-category / declaration `APPLICATION_INCOMPLETE` gate and the signed-undertaking approval gate are removed. No schema change.
- Still required to save: batch, admission date, trainee type and dual mode, the trainee's core identity (full name, parents' names, date of birth, gender, mobile, category, disability and EWS Yes/No answers) and at least one complete qualification record with the one used for eligibility. Those legal and identity fields are still re-checked at approval.
- Email is no longer required at admission entry (replacing the 11 December decision). Student login and the DET / SIDH upload still need it (`EMAIL_REQUIRED_FOR_PORTAL`); **Add email** or **Edit application** records it before the upload. A pending / awaited Aadhaar answer and address parts may be left blank; certificate details can be completed later.
- Approved applications can be corrected with these details until DET upload under the edit-window rule above; pending / returned applications return to Principal review.

## 17 December 2026 — Approved admission editable until DET upload

- An **`APPROVED` admission stays editable** while `portal_status` is `NOT_TRACKED` and no PRN is recorded — i.e. until the first DET upload (owner decision). Editing keeps it `APPROVED`; its provisional enrollment and fee account are neither recreated nor closed. The change is audited as `ADMISSION_UPDATED_AFTER_APPROVAL`.
- Pending / `CORRECTION_REQUIRED` edits keep the existing flow: the application returns to `PENDING` for Principal review. `APPROVED` edits re-run the same validation and cannot change the batch.
- After `DET_UPLOADED` (including an official `SENT_BACK`) or `SIDH_VERIFIED` the local edit is refused with `OFFICIAL_ADMISSION_LOCKED`; corrections then follow the official process. No database change.
- UI: **Edit application** is offered for approved applications before DET upload and the application picker includes them; its saved message distinguishes an approved edit from a resubmission.

## 17 December 2026 — Admission certificate details and previous ITI / CTS training

- **Admission form fields added:** EWS certificate issue date and issuing authority, and residential (domicile) certificate issue date and issuing authority (section 3); medical certificate number, issue date and issuer/doctor; TC / character certificate number, issue date and issuing school; and previous ITI / CTS training (Yes / No) with previous ITI name, trade, session / year and enrolment / roll / certificate number (section 6).
- All new fields are optional and never block saving or Principal approval. Details are cleared when their answer does not apply (EWS not claimed, not a Bihar resident, medical certificate not received, previous training not Yes). A certificate date cannot be after the admission date. Existing admissions keep NULL until edited.
- The fields are available in New admission / Edit application (English / हिंदी), admission detail and View application, the printed admission form, and the admission CSV import (new optional columns; its stale medical-fitness "approval only with Yes" note is corrected).
- The four-year dummy seed (`backend/tests/seed-4year-test-data.php`) fills deterministic samples of the new fields for local testing (medical and TC details, EWS / residential certificate dates and authorities, previous ITI training for one in seven).
- **Existing databases:** after a verified backup, preview then apply `php backend/bin/upgrade-admission-document-details.php --database=<name>` (add `--apply`). `schema-upgrade-check.php` reports the 15 expected columns.

## 16 December 2026 — Admission approval, provisional enrollment and official SIDH confirmation separated

- **Institute approval no longer claims a confirmed enrollment.** Approval creates a `PROVISIONAL` enrollment, holds the seat and opens the fee account from the applicable trade structure. Only `SIDH_VERIFIED` with an official PRN changes it to confirmed `ACTIVE` and records `confirmed_at`/`confirmed_by`. A provisional record cannot take exams or be completed.
- **Official stage names follow the DET/SIDH process.** `DET_UPLOADED` (with SRN) replaces the old `MIGRATED` code. `SIDH_VERIFIED` requires a prior DET upload and an official PRN. Only an institute-approved admission can advance officially; local approval/SIDH verification/PRN remain separate facts.
- **Sent-back records carry their source.** `SENT_BACK` requires `portal_return_stage` `DET` or `SIDH`; it leaves the enrollment provisional. Legacy sent-back rows without a source are backfilled as `UNKNOWN`, never guessed. Portal observations retain the return stage in history.
- **Counts and UI are separated.** Dashboards and reports show provisional admissions separately from confirmed active enrollments and DET-uploaded from SIDH-verified records. Fee handling treats provisional as open, not ended/recovery; completion transition and exam recording keep the confirmed-active gate.
- **Existing databases:** after a verified backup, preview then apply `php backend/bin/upgrade-admission-enrollment-states.php --database=<configured-name>` (add `--apply`). Existing `ACTIVE` rows without `SIDH_VERIFIED` + non-empty PRN become `PROVISIONAL`; ended statuses remain. The migration is additive/idempotent and does not invent an SRN, PRN or verification.
- **Main verification:** migration rehearsed on a copy of the legacy local database (preview, apply, rerun `Nothing to do`, schema preflight); fresh-schema API regression covers provisional creation, DET upload, sent-back source, PRN activation, confirmation evidence, provisional exam/completion refusal and separated report counts.

## 15 December 2026 — Fee structure scheduling, draft edit/delete and fee-head edit (owner's instruction)

- **Future-dated fee structures can be activated now.** Activation no longer refuses a future `effective_from`. The structure applies from that date under the existing admission-date rule; earlier admission dates keep the earlier structure and existing accounts stay pinned. No scheduler is needed. Only an already-ended draft is refused.
- **Fee structure drafts can be edited or deleted** (`POST .../fee-structures/{id}/update`, `.../delete`, both `fees.manage`). The CTS trade of a saved draft cannot change; delete and create a new draft for another trade. Items are replaced as a set by the edit.
- **A future activation can be withdrawn back to DRAFT** (`POST .../fee-structures/{id}/withdraw`, `fees.approve`) while its `effective_from` is still ahead and no fee account uses it. A structure that has started is kept as history.
- **Fee heads can be edited and deactivated/reactivated** (`POST .../fee-heads/{id}/update`, `fees.sensitive`). An inactive head cannot be used in new or edited drafts, or in a draft that is being activated (`FEE_STRUCTURE_HEAD_INACTIVE`); already activated structures keep posting it.
- **Expired ACTIVE structures are retired to INACTIVE** on the next fee-structure read or activation, so the register no longer shows an ended structure as ACTIVE. `GET .../fee-structures` also returns `not_yet_effective` per row and `fee_head_id` in each `fee_items` line (used by the edit form).
- No database change is needed for this release.

## 15 December 2026 — Medical fitness is not an approval gate (owner's instruction)

- The Principal can approve a pending admission even when `medical_fitness_certified` is No or unanswered. The `MEDICAL_FITNESS_REQUIRED` approval refusal is removed; the field is still saved and printed as recorded.
- The signed admission undertaking and anti-ragging undertaking, declaration, trade eligibility, seat capacity and other approval checks remain unchanged.

## 12 December 2026 — Qualification card (owner's instruction)

- Each card has the qualification (8th, 10th / Matriculation, 12th / Intermediate, Diploma, Graduation, Other), subjects, board (BSEB, CBSE, ICSE, NIOS or Other with its name), school (optional), roll code (BSEB), roll number, certificate number, passing year and result type. At least one of roll and certificate number is needed.
- **Result type:** Marks (percentage calculated), CGPA, Grade or Appearing. Appearing saves the application; the Principal cannot approve it until the result is recorded (`RESULT_AWAITED`).
- **10th card on a trade that needs Science and Mathematics:** the Science and Mathematics marks are required with Marks, next to the Passed / Not passed answers. An older application is asked for them when it is next edited.
- **Highest qualification** is optional; left blank, the highest recorded qualification is saved. It stays blank when only an Other qualification is recorded.
- **Other** counts for trade eligibility only as an equivalent qualification with its basis, checked by the Principal against the certificate.
- The API keeps its fields. New optional ones: `qualification_name`, `roll_code`, `result_type`, `grade`; `highest_qualification` and `institution_name` may be blank. The CSV import has the same new columns and the subject marks.
- Fix: Edit application and Review opened from a row failed when many other applications matched the record's number; the form now uses the row itself.
- **Upgrade, before the new code is deployed:** `php backend/bin/upgrade-qualification-card.php --database=<name>` (preview), then `--apply`.

## 12 December 2026 — Trainee type (owner's instruction)

- The admission form offers **Regular (CTS)**, **DST** and **Private Candidate**; Regular is the default. Choosing a batch affiliated under DST sets DST, and Regular/DST must match the batch. Apprentice (ATS) is not an ITI admission and is not offered.
- Nothing changes in the database or the API: SIDH has two fields, trainee type (`TRAINEE` / `PRIVATE`) and Dual Mode. Regular is `TRAINEE` with Dual Mode No, DST is `TRAINEE` with Dual Mode Yes. The 80% attendance rule therefore covers Regular and DST, not Private.
- CSV import: `trainee_type` takes REGULAR, DST or PRIVATE, or may be blank to follow the batch. `TRAINEE` in older files still works.

## 12 December 2026 — Admission review in the menu (owner's instruction)

- Admission now always shows **Admission applications** and **Admission review** to those who may review. Admission review lists only applications waiting for a decision (pending or returned for correction); the full register stays under Admission applications.

## 12 December 2026 — Fee report printing (owner's instruction)

- **Print fee report** (Fee management and Fee Report screens) prints the whole Fee Collection Report on A4: summary, months, batches, fee heads, due dates, requests, cash drawers and the latest receipts. VOID receipts are marked and left out of the total. It covers the whole institute; the report has no filters.
- **Print statement** (Fee management → account → Account history) prints one trainee's charges, payments, waivers, adjustments, refunds and balance.
- Fee-head "Outstanding" is now counted per charge, so caution money that was returned no longer shows as a negative due. Who can see the report can print it; no permission changed.

## 12 December 2026 — Admission CSV import (owner's instruction)

- The import failed on every row because the chosen batch was not stored with the rows. It now works.
- Every row is saved by the same code as the admission form (`AcademicAdmissionApi::saveNewAdmission`), so all rules are the same. Placeholder address, board and marks are gone: a missing detail rejects the row with its reason.
- The file is read by its column names. A template and the column list come from the server; a file with a missing, unknown or repeated column is refused as a whole. Correct rows are saved as pending applications even when other rows fail.
- Aadhaar numbers wait for processing encrypted, are removed from the import row afterwards, and are not shown in the operation history. At most 500 trainees per file.

## 12 December 2026 — Fee management fixes (owner's instruction)

- **One posting path:** single and bulk payments, waivers and refunds use `FeePosting`. Bulk rows post once (key `bulk-{operation}-{item}`); bulk waivers and refunds wait for the Principal. Bulk fee operations need `fees.view` to read, and another institute's operation is not found.
- **Payment input:** UPI, bank transfer, card and cheque need a reference number; the same method and reference cannot be used on two posted payments. A new due date may be in the past (trainees entered late) but not before the admission or the fee account opening, whichever is earlier, nor more than five years after the opening.
- **Reversal after a refund** is allowed (a cheque can bounce later): the balance becomes due again. This replaces `REVERSAL_BLOCKED_BY_REFUND`. Only one reversal request can be open for a payment.
- **Cancel:** the Principal can cancel a refund that is not paid and a reversal that is not executed, with a reason.
- **Cash drawer:** cash cannot go out beyond what the drawer holds. The Principal can close another collector's drawer with a note; any difference needs a note.
- **Audit report:** every fee decision, payment and drawer action is recorded with the action itself, also rejections.
- **Fee report:** outstanding, debit and credit are sums of account balances; Pending Structure counts active enrollments without a fee account; months and due dates follow India dates; void receipts are marked.
- **Student portal:** correct paid, waived and adjusted amounts; reversed payments are shown as reversed.
- **Receipt:** trade, application number, fee-head split, amount in words, issuer, and a large VOID mark.
- **Upgrade, before the new code is deployed:** `php backend/bin/upgrade-fee-cancelled-state.php --database=<name>` (preview), then `--apply`.

## 11 December 2026 — Admission form review fixes (owner's instruction)

- **APAAR consent form:** asked only of a trainee under 18 (on the admission date) who gives an APAAR ID: form number, date and who signed (father, mother or guardian). Stored on the trainee; code `APAAR_CONSENT_FORM_REQUIRED`.
- **Mathematics / Science passed** is now stored and shown. A Science-and-Mathematics trade refuses a record with either not passed, and needs both answered when a Science & Maths record is used. Older records without an answer are not blocked at approval.
- **Signed undertakings** (admission and anti-ragging) start as No and the application saves, so it can be printed and signed. Approval and the DET / SIDH upload need both Yes (`UNDERTAKING_REQUIRED`); applications saved before the 9 December form are not asked for the anti-ragging one.
- **Bihar resident:** the residential certificate number may be left blank and added later through Edit.
- **Form:** the error list shows its entries, hidden fields no longer block saving, closing a filled form asks first, required qualification cells carry `*`, and errors and shared wording are English / हिंदी. The printed form is also English / हिंदी.
- **Print:** the admission form fits 2 to 3 A4 pages (two fields to a line, documents in two columns).
- **CBSE CGPA × 9.5** applies to class 10 only. Codes such as BSEB keep their capitals.
- **Upgrade, before the new code is deployed:** `php backend/bin/upgrade-apaar-consent-form.php --database=<name>` (preview), then `--apply`.

## 11 December 2026 — Admission form in English / हिंदी, CGPA and certificate number (owner's instruction)

- **Wording:** every heading, label, option and hint of New admission and Edit admission shows as English / हिंदी (`frontend/src/lib/admissionHindi.js`). Values, field names and rules are unchanged.
- **Name in Hindi** is no longer asked for or printed (reverses the 9 December field). Saved values stay in `students.full_name_hindi`.
- **Defaults on a new form:** Bihar permanent resident Yes, hostel No, medical certificate No, APAAR consent No, marital status Unmarried, admission source ITICAT, declared by Applicant. The admission undertaking, declaration and anti-ragging answers stay blank so staff confirm the signed paper.
- **Entry qualification of the trade** is the first line of section 5, also when editing.
- **Qualification records:** the roll number or the certificate number is required (or both); the "no roll number" reason is no longer asked for. The result is marks or a CGPA out of 10. A CBSE CGPA shows the derived percentage (CGPA × 9.5); other boards show none. Percentage is never used for eligibility.
- **Test data:** `backend/tests/seed-4year-test-data.php` now fills the 9 December form fields and includes CGPA and certificate-number-only records.
- **Test data:** the seed's ITSU register is now Electrician and Fitter, units 1 and 2, shifts 1 and 2, plus Mechanic Diesel (unit 1, shifts 1 and 2); the Data Entry Operator and shift 3 records are gone.
- **Upgrade, before the new code is deployed:** `php backend/bin/upgrade-qualification-cgpa-certificate.php --database=<name>` (preview), then `--apply`.

## 11 December 2026 — Student login needs a delivered email (owner decision)

- Email is required on the admission form and in the bulk CSV import.
- **Create student login** (Admission register) emails the sign-in details first; if that fails nothing is created (`422 EMAIL_NOT_SENT`). The credentials are no longer shown on screen.
- The separate **Create Student** form on Users & permissions is removed.

## 10 December 2026 — Student accounts, single login and server-issued numbers

- **A1 — Student logins:** `student.accounts.manage` is a new Administrator grant (the Principal receives it through `users.manage`). A login can be created only for an `APPROVED` admission (`ADMISSION_NOT_APPROVED`); the Admissions register has a **Create student login** action. The account email contains the username, temporary password and login link; the API returns `email_sent`, and the UI shows the credentials once when email was not sent. `STUDENT_CREATED` is audited with the actor. *(Superseded on 11 December 2026: creation now emails a single-use activation link and returns no password or token.)*
- **A2 — Administrator email:** creating an Administrator returns `email_sent`; the invitation text now includes the username, and the UI shows the username and temporary password once when delivery fails.
- **A3 — One login:** `POST /api/auth/login` accepts an email, username or 10-digit mobile number (a mobile resolves through `students.mobile_number`). `POST /api/student/login` remains a thin alias. The login screen is one form for every role, and forgot-password accepts the same three identifiers.
- **A4 — Application numbers:** new admissions use `APP/{last 4 of MIS code}/{session year}/{00001}`. A year that already has old `APP/{year}/...` numbers continues from the highest serial of either shape. Both admission generators call `DocumentNumber::nextApplicationNumber`; the institute row lock and `FOR UPDATE` keep the series gap-free.
- **A5 — Receipt numbers:** the server issues `RCT/{last 4 of MIS code}/{Indian FY}/{000001}` inside the payment transaction (April–March, restarts each FY); a rollback returns the number. The request `receipt_number` is no longer accepted or fingerprinted; `fee_receipts.receipt_book_number` stores the optional printed-book cross-reference. The payment form keeps only that optional input, and the ERP number and book number are shown on the receipt, payment history and fee report.
- **Upgrade:** `php backend/bin/upgrade-fee-receipt-book.php --database=<name>` (preview), then `--apply`. No backfill: existing receipts keep their numbers, with `receipt_book_number` NULL.

## 10 December 2026 — Fixes from the full test run

- **Two-year batches on an earlier session:** one Academic Intake is one course-year calendar (training to 29 May, AITT June/July); a two-year trade's Second Year uses the next session's REGULAR calendar. An intake entered with the whole two-year span made First Year end after Second Year starts, so every new two-year batch on that session was refused (`COURSE_YEAR_SEQUENCE_INVALID`). `academic-intake.php` now refuses a training period longer than one year, and the batch error says to correct the intake's end date. Existing databases: check REGULAR intakes and correct any two-year span with `academic-intake.php update`.
- **Student login on a fresh install:** `schema.sql` now creates the PRINCIPAL, ADMINISTRATOR and STUDENT roles; before, creating a student login failed with a server error until `upgrade-student-user.php` was run, and that script itself failed on a fresh schema (it now adds `students.user_id` only when missing).
- **Test data (`backend/tests/seed-4year-test-data.php`):** REGULAR calendars end in May of the next year; each two-year trade unit admits every other year and BATCH_II uses shifts 6-8, so no seeded batch overlaps another on its ITSU (`ITSU_OCCUPIED`); one ACTIVE fee structure per trade (version 1 INACTIVE from 31 December 2024) instead of the version-2 structures being silently dropped.
- **Docs:** `ERROR_CODES.md` explains that institute endpoints answer a non-member with `FORBIDDEN` (as for a missing grant) and that `EXAM_CORRECTION_CERTIFICATE_ISSUED` is defensive.

## 9 December 2026 — Admission form update (owner's field list)

- **Owner decision:** the admission form follows the owner's Bihar private-ITI field list (DGT trainee data, SIDH verification, BCECEB ITICAT). Existing databases: `php backend/bin/upgrade-admission-form-v2.php --database=<name>` (preview, then `--apply` after a backup; additive only; older records keep NULL until edited).
- **Admission source** (required): ITICAT counselling, spot / mop-up, or management seat. ITICAT roll number, allotment letter number and counselling round are required for ITICAT counselling; rank and registration number are optional. One ITICAT roll number per open or approved admission in an institute (`ITICAT_ROLL_IN_USE`).
- **Personal:** name in Hindi (Devanagari, required), guardian (optional), marital status, blood group and religion (optional), nationality (required), alternate mobile (optional). Aadhaar is now asked of every trainee: either the number (Verhoeff, first digit 2-9) or "No Aadhaar" for SIDH's non-Aadhaar route (`AADHAAR_REQUIRED`).
- **Address:** post office and police station (thana) required in each address.
- **Category:** caste certificate number, issue date and issuing authority (text) required for SC, ST, BC, EBC and RCG (`CASTE_CERTIFICATE_REQUIRED`); this replaces the BC/EBC authority-master selection, which had no screen to add authorities and so blocked every BC/EBC admission. EWS certificate number with EWS; residential certificate number with Bihar domicile; disability percentage and UDID / certificate number with PwD; other quota (ex-serviceman ward, freedom-fighter ward, sports, other) with its certificate details. No reservation percentage is stored.
- **Bank (optional, for scholarship / DBT):** holder, bank, IFSC (RBI format) and account number (9-18 digits, typed twice on the form), all four or none.
- **Admission / declaration:** medical fitness certificate received Yes/No (approval refused while it is No: `MEDICAL_FITNESS_REQUIRED`), hostel required, signed anti-ragging undertaking (required), place of declaration (required); declaration and anti-ragging points in English and Hindi. The document checklist adds ITICAT admit card, rank card and allotment letter, residential, EWS, medical fitness, character / transfer certificate and the anti-ragging undertaking.
- **Fixed on the way:** Edit application failed with a server error (the quota values were compared with trainee columns); notes without a section heading showed as empty input boxes.
- **Owner decisions (9 December 2026):** document upload is a future feature (until then the ERP stores no documents: checklist and printed form only); the admission form takes the mobile number only, with OTP verification a future feature, and email stays optional at admission (required at the SIDH/DET stage). Left to the project: "backward-class woman" stays the Bihar category RCG (reserved category girls, BCECEB ITICAT prospectus section 5, female only), not a separate Yes/No question, so one category answer drives the caste certificate and the reservation. Not built: mobile OTP (future; needs an SMS provider), fee payment mode / transaction ID on the form (payments are recorded in Fees after approval), SCVT trades and engineering / non-engineering type (the ERP holds NCVT CTS trades only).

## 6 December 2026 — Open-decision status review

- Recorded the December 2026 DET/BCECEB/ITICAT review of the still-open regulatory items.
- **SIDH fields:** DGT CTS-2026 Annexure-II and the Annexure-I API sample both enumerate 22 fields; no DGT-notified 23rd field was found (a 23-field checklist circulates from a State portal). The export mapping and the accepted `TraineeType` value remain open.
- **Admission type vs State quota:** no official mapping from `PRIVATE`/`TRAINEE` to a quota, district or open seat was found. Trainee type and reservation category stay independent; quota logic applies only to a government institute with an ITICAT-sourced admission (project decision).
- **Cross-institute identity:** de-duplication is central (NCVT/SIDH/PRN and DET). A future check is a logged soft check at the multi-institute/DET level, never a hard block at one ITI (project decision).
- **Bihar BC/EBC vs central OBC:** confirmed as distinct lists with no auto-conversion; a reservation is valid only under the Bihar rules for a Bihar-domicile candidate. Item 8 is closed and moved to `docs/OPEN_DECISIONS.md` Confirmed decisions.
- **Non-domicile:** for ITICAT/government seats, reserved categories require Bihar domicile and a non-domicile candidate is considered only in the open/UR pool; private direct admission is configurable, defaulting to UR/Management with an explicit flag (project decision; a DET rule is still open).
- **Session cut-offs:** 2026-27 is notified and closed (15.10.2026); no CTS-2027/2028 calendar was found. Cut-off and seat-matrix data stay year-driven and empty until the official calendar is released; previous-year numbers are never carried forward (project decision).
- Updated `docs/OPEN_DECISIONS.md`, `docs/SIDH_INTEGRATION.md`, `docs/MASTER_BLUEPRINT.md`, `docs/API_CONTRACT.md`, `docs/modules/admission/BLUEPRINT.md`, `docs/modules/admission/WORKFLOW.md`, `docs/modules/institute/BLUEPRINT.md` and `docs/modules/academic/BLUEPRINT.md`. Documentation-only; no application code, schema or migration was modified.

## 6 December 2026 — Documentation alignment

- Completed a read-only audit of all project Markdown files and aligned the documents with the approved decisions and the implemented code/schema.
- Fixed the Principal/Administrator authority contradiction: only the **Principal** (`users.manage`, Principal-only) invites or replaces a Principal. Updated `backend/README.md`, the authentication blueprint/workflow, `README.md` and `DEPLOYMENT.md`.
- Rewrote the admission API section for the **4 December 2026 nine-section form** and removed the stale "22 fields only" and "email mandatory" claims.
- Removed obsolete seat-matrix/instructor-IPRN and post-cutoff late-entry claims; corrected the ITSU upgrade description (it removes five columns, not adds them).
- Corrected exam pass marks (60% practical/formative, 33% other) and the fee-structure rule (structure in force on the admission date).
- Reconciled Bihar reservation categories with the schema: `UR`, `EWS`, `BC`, `EBC`, `RCG`, `SC`, `ST` plus domicile; documented RCG female-only, SC/ST agreement and EWS restrictions.
- Separated the **module sequence** from the **operational workflow**.
- Added `docs/README.md`, `docs/DATABASE.md`, `docs/PERMISSIONS.md`, `docs/ERROR_CODES.md`, `docs/SIDH_INTEGRATION.md`, `docs/CERTIFICATE_WORKFLOW.md`, `docs/OPEN_DECISIONS.md`, `docs/CHANGELOG.md`, `docs/modules/institute/BLUEPRINT.md` and `docs/modules/academic/BLUEPRINT.md`.
- Corrected deployment requirements: `openssl` is required; `mbstring` is not used.
- This change is documentation-only; no application code, schema or migration was modified.

## 5 December 2026 — Bihar reservation category

- Added the Bihar reservation category `UR`, `EWS`, `BC`, `EBC`, `RCG`, `SC`, `ST` and the Bihar permanent-resident (`bihar_domicile`) answer beside the SIDH category.
- Schema rules: domicile required with the category; `RCG` female-only; `SC`/`ST` must agree with the SIDH category; `EWS` requires SIDH `GENERAL` with EWS Yes.
- Migration: `upgrade-bihar-reservation.php` (additive).

## 4 December 2026 — Admission baseline and scope decisions

- Approved the **nine-section final admission form**: institute/batch, personal details, category/disability, address, educational qualifications, admission details/undertaking, identity/APAAR, supporting-document checklist, declaration.
- Admission review fixes: qualification subject basis, Principal certificate/equivalence verification, append-only qualification history, encrypted Aadhaar, optional email with portal-stage requirement (`EMAIL_REQUIRED_FOR_PORTAL`).
- Removed the NCVT MIS **seat matrix** screen and **instructor IPRN** from the current Private ITI ERP scope; batch capacity comes solely from CTS unit strength.
- Added certificate draft columns (`draft_certificate_number`, `draft_issued_on`) with Principal-only final issue.
- Second review: only the Principal activates an already-active batch; global masters are deactivated, never deleted; NTC number unique across every institute; approved seat-matrix evidence and instructor IPRN are not in scope.
- Loaded the institute's existing paper admission list once as pending applications (loader outside the ERP); approval now requires the undertaking and declaration (`APPLICATION_INCOMPLETE`).
- SIDH verification and PRN are recorded after local approval; they are not approval prerequisites.

## 3 December 2026 — Fee account opening and SRN timing

- Fee rate rule: an account always charges the trade's activated structure **in force on the trainee's admission date** (latest `effective_from` on or before that date, then the higher version), including a late recovery opening.
- Approval opens the fee account when such a structure exists; otherwise the enrollment shows "Fee account pending: fee structure required" and the Principal opens it later with a reason.
- SRN is not known at admission; the State portal issues it at the DET upload (`MIGRATED`), after which it is required and locked. SIDH verification later gives the PRN.

## 2 December 2026 — Academic session normalization and trade entry

- `academic_sessions` stores one official `session_year` and `session_code`; `academic_intakes` references it and is unique on `(academic_session_id, training_pattern)`.
- Admission session codes are resolved through the session master; `dgt_session`/`dgt_session_code` remain derived API aliases.
- CTS trade entry fields: syllabus qualification text, subject condition, minimum age, optional maximum age and internal entry codes.
- Migration: `upgrade-academic-sessions.php`, `upgrade-trade-entry-text.php`, `upgrade-course-year-intakes.php`.

## 1 December 2026 — Core setup, permissions and removals

- Administrator permission policy: operational grants only; Principal-only actions cannot be granted to an Administrator.
- Imported admission list (`admission_import_rows`, `/admissions/imports`) removed; migration backs up rows to JSON before dropping the table.
- Legacy `role_permissions` table removed from upgraded databases after grants are held per membership.
- Verified DGT master data entered for the development database (Electrician, Fitter, Mechanic Diesel, Data Entry Operator; 2025/2026 intakes).

## 30 November 2026 — Derived batch capacity

- Batch capacity is derived from the linked CTS trade unit strength; no batch-specific seat limit or seat-matrix evidence is used.
- Seat Availability filters by intake/trade and shows capacity, approved admissions, vacancies and pending applications.

## 21 November 2026 — Academic Intake and batch implementation

- Academic Intake master and history, batch/course-year creation, institute UI/API changes and admission calendar checks added.
- Trade units start `PENDING`; ITSU creation, batch creation/activation and admission require `AFFILIATED` status and an order number.

## Historical verification records

- Point-in-time test and audit reports (2–9 December 2026: academic session review, end-to-end audit, UI/UX audits, 4-year simulation report) were removed on 10 December 2026; they remain in git history.
- `docs/MASTER_BLUEPRINT.md` — dated verification notes (1 and 4 December 2026). These counts are historical; test scripts are recreated temporarily and are not kept in the repository.
