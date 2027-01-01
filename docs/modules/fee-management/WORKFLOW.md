# Fee Management V1 — Workflow Blueprint

Status: Current institute fee workflows are implemented against the consolidated schema. This is not a production-readiness claim.
Schema source: `backend/database/schema.sql`, Fee Management section (22 tables).

## Scope and boundaries
- This document governs Fee Management workflows. Runtime routes and frontend forms cover fee configuration, accounts, payments, adjustments, waivers, refunds, reversals, cash drawers and read registers.
- The shared DGT global fee is keyed by `(trade_category, session_year)` and holds one year's normative amounts. An institute fee structure is keyed by `(institute_id, cts_trade_id, session_year)` and also holds one year's amounts, copied from the global fee plus the institute's active additional heads.
- The applicable structure is chosen by the original admission batch's academic session (`academic_intakes.academic_session_id -> academic_sessions.session_year`), not by the later fee-account-opening date. Older `session_year IS NULL` whole-course structures are history and a legacy fallback only.
- Enrollment and its batch establish the session for account opening, but the fee is not keyed by Course Year or Batch Type. Each course year of the selected session structure is posted as a separate charge line.
- No fixed installment plan or installment schedule exists. Allow repeated PARTIAL payments and choose the following `next_due_date` manually or by policy.
- Every financial record belongs to one institute; all reads and writes must be institute-scoped. A user ID alone is not proof of permission.
- Enrollment is linked by FK to Admission, and fee actor IDs are linked to `users` after that table is defined. Approval and institute-role authorization remain workflow/API checks.

## Existing 22 fee tables
1. `global_fee_heads` — DGT's shared head catalogue (Training, Practical, CBT).
2. `global_fees` — DGT's one-year amount for each trade category and academic session.
3. `fee_heads` — the institute's copy of global heads plus its own additional fee heads, with `TRAINING`, `EVERY_YEAR` or `FIRST_YEAR` basis.
4. `fee_structures` — versioned institute+CTS trade+academic-session structure. A NULL `session_year` is an older whole-course structure kept as history.
5. `fee_structure_items` — one-year amounts per fee head in a structure.
6. `student_fee_accounts` — one account per institute enrollment, pinned fee structure, next due date.
7. `student_fee_charges` — assessed charges, one line per fee head and course year.
8. `student_fee_charge_adjustments` — reviewed corrections to charges.
9. `cash_drawer_sessions` — opening/closing and reconciliation.
10. `fee_payments` — payments and payment method, idempotency.
11. `fee_payment_allocations` — distribute payment to charges.
12. `fee_due_updates` — complete history of next-due-date decisions.
13. `fee_receipts` — immutable issued/void receipt records.
14. `fee_concessions` — the institute's standing concessions for new-account waiver requests.
15. `fee_waivers` — approval-based waivers.
16. `fee_waiver_allocations` — waived amounts by charge.
17. `fee_refunds` — approval and execution of refunds.
18. `fee_refund_allocations` — paid refund amounts applied back to charges.
19. `fee_payment_reversals` — approval-based reversal request/execution.
20. `cash_drawer_movements` — auditable opening/inflow/outflow/adjustments.
21. `student_fee_ledger_entries` — debit/credit entries, source-linked.
22. `fee_month_closings` — closed accounting months and reopening history.

## Business workflows

### A. Fee configuration and activation
1. The Principal (`fees.sensitive`, Principal-only) defines institute fee heads. An Administrator cannot create fee heads. The Principal can edit a fee head's code, name, description and `ACTIVE`/`INACTIVE` status. An inactive head cannot be used in new or edited drafts; activation refuses a draft that uses one (`FEE_STRUCTURE_HEAD_INACTIVE`). An already activated structure keeps posting the head even if it is deactivated later.
2. The trusted operator first adds the DGT global fee for the selected trade category and academic session. Draft one institute fee structure for a selected active, affiliated CTS trade and that session. The global fee of that category/session is copied in and cannot be changed there; the institute may add its own active additional heads for one year of training. The draft (`fees.manage`) can be edited or deleted until activation; its trade and session cannot change after the first save (`FEE_STRUCTURE_SCOPE_IMMUTABLE`). Creation is refused if there is no global fee for that category/session.
3. Validate that each additional head belongs to the same institute, is ACTIVE and has a nonnegative amount above zero; reject duplicates. A draft with no item cannot activate. Version numbers continue per institute+trade across sessions; on update the copied global lines are refreshed for the fixed trade/session and the additional heads are replaced.
4. Activate with the Principal's `fees.approve` step-up. Activation verifies active heads and that the copied global amounts still equal the current global fee (`GLOBAL_FEE_CHANGED`), then retires the trade's previous ACTIVE rows (including older whole-course rows). Only the latest session normally shows ACTIVE; an earlier session's structure may still be activated for its own cohort and will show INACTIVE when a later session is active.
5. A structure's effective date is derived as `<session_year>-04-01`; there is no operator-entered effective date. An ACTIVE structure whose effective date is still ahead (`not_yet_effective`) can be withdrawn back to DRAFT by the Principal while no fee account uses it. Withdrawal makes the trade's latest previously activated structure ACTIVE again when there is one.
6. An activated structure is kept as history. Its fee items are the pinned amounts for accounts opened under it; a later global-fee change or fee-head deactivation never reprices those accounts or silently changes a posted charge. Use the approved adjustment/waiver/refund/reversal workflows for corrections.

### B. Student fee account and charges
1. The Principal, or an Administrator explicitly granted `fees.assign` by the Principal, assigns the fee by hand; approval does not. On an institute-approved enrollment in `PROVISIONAL` or `ACTIVE` state, resolve the original admission batch's trade and **academic session**. Use the latest activated version of that trade for that exact session (including a row shown INACTIVE because a later session is active). If no session structure exists up to that session, the legacy whole-course structure in force on the admission date is the fallback only when no earlier session structure exists; a later session without its own structure gets none. A supplied `fee_structure_id` must equal the resolved structure (`FEE_STRUCTURE_NOT_APPLICABLE` otherwise). Create exactly one fee account per institute+enrollment; provisional is open for fee purposes, and SIDH verification/PRN is not a prerequisite. This grant does not include recovery: opening after an enrollment ended requires the Principal's `fees.sensitive` and a reason (`FEE_ACCOUNT_RECOVERY_PRINCIPAL_ONLY` without it).
2. Pin that fee structure version, create itemized charges and initial CHARGE ledger entries atomically. The session structure's amounts are for one year and are posted for every course year of the enrollment's trade, Year 1 first. Every nonzero item is posted even if its fee head was later deactivated; `FIRST_YEAR` heads are skipped after Year 1. For a course shorter than a year, `TRAINING` is prorated by whole months and rounded to the rupee (six months is half the annual training amount); `EVERY_YEAR` examination heads are charged in full. For a 24-month trade, both years currently use the starting session's training rate; the DGT annual-escalation question is Open Decision 17.
3. Never silently reprice existing accounts when a fee structure is revised. Any authorized charge correction uses approved adjustment records and balancing ledger entries.
4. When an enrollment is WITHDRAWN or CANCELLED its fee account stays OPEN. The enrollment-status response returns the account id and balance, and staff settle outstanding dues or request a refund of any credit through workflows C-F here. Nothing is refunded or written off automatically. Fee dues never block exams or the NTC.

### C. Repeated partial payment with next due date
1. Check institute access and outstanding/eligible charge amounts; lock the affected fee account and charge allocation state.
2. For CASH, require the authorized collector's OPEN drawer; for noncash, do not attach a cash drawer.
3. Record the payment with a unique institute-level idempotency key, allocate it across charges without over-allocation, and post matching ledger entries within one transaction.
4. Issue one receipt for the payment; snapshot payment amount, method, reference and student fee account at issuance. The server issues the receipt number (`RCT/{MIS code}/{Indian financial year}/{000001}`, per institute, restarting each April, in the payment transaction so a rollback leaves no gap). The institute's printed receipt-book number may be recorded as an optional cross-reference (`receipt_book_number`, not unique). The payment number is issued by the server (`PAY/{MIS code}/{000001}`, per institute, in order and without gaps). Validate snapshot data against the POSTED payment in the same transaction and preserve it after reversal. When a back-dated `payment_date` is chosen, that date is the accounting, ledger and receipt date; the cash drawer movement's `created_at` records the actual posting time (pending owner confirmation if this behavior should change).
5. Recalculate due from the ledger and allocations; if outstanding > 0 and no date is recorded or it has passed, `next_due_date` is required; insert `fee_due_updates` history with reason/source. Repeat on each future partial payment.
6. If the ledger shows no outstanding balance, derive the account as settled, clear the next due date with a SETTLEMENT due-update history record, and do not create an installment schedule. Persist only the account lifecycle (`OPEN` or `CLOSED`); do not store `SETTLED` as a second balance state.
7. Prevent duplicate posting when clients retry or multiple collectors act concurrently.

The cashier screen creates one request key for each payment payload. A retry with the same values reuses that key; changing the payload starts a new attempt and receives a new key. The selected account's charge list shows only charges with a positive remaining amount after posted payments, approved waivers, and approved adjustments. The API still performs the authoritative locked allocation check.

### D. Waiver and adjustment
1. Staff with `fees.manage` request a waiver or charge adjustment with a reason and supporting amount. The server issues its number (`WVR/{MIS code}/{000001}`, `ADJ/{MIS code}/{000001}`).
2. The Principal (`fees.approve`) accepts or rejects. Enforce separation of duties where required by institute policy.
3. A waiver is asked for in rupees, by percent or by a concession of the institute. It covers the whole fee or only the training fee, for the whole course or one year; never one chosen fee head. The request is limited to the unpaid fee it covers, less the waivers already waiting. A batch waiver (Bulk Operations) is asked for in the same ways and has the same limits; every row is checked, and its rupees are shown, before anything is saved. On Principal approval the server splits it over every covered head that still has an unpaid amount, in proportion to that amount (leftover paise to the oldest heads), so a full waiver clears every head and a 50% waiver halves each. It prevents cumulative over-credit and posts the credit to the ledger atomically. An Administrator or the Principal may request; only the Principal approves, including a waiver the Principal requested.
4. Record charge adjustments with appropriate debit/credit orientation and immutable history; never delete posted financial evidence. A credit adjustment corrects the assessed charge and is capped at the remaining charge liability before payments; any prior payment above the corrected liability becomes refundable account credit. Approved adjustments and waivers lock the OPEN fee account and reconcile its next due date in the same transaction. A DEBIT approval, or a CREDIT approval that still leaves a balance, supplies `next_due_date` when the account has no due date (the approval form asks for it); a fully settling correction clears the due date.

### E. Payment reversal and receipts
1. Open a reversal request against an existing posted payment with reason and approver.
2. Execute no more than one successful reversal per payment, with an atomic ledger counter-entry and matching CASH drawer movement if the original was cash.
3. Mark original payment REVERSED and receipt VOID according to business policy; keep both original records for audit.
4. Recompute due and enter a REVERSAL due-update record where next_due_date changes. If an outstanding balance has no due date, require an explicit new due date. A reversal may reopen a previously closed settled account atomically. A refund already paid does not stop a later reversal (for example a bounced cheque): the ledger makes the amount due again from the trainee.
5. One reversal request at a time may be open for a payment. The Principal may cancel a pending or approved reversal that is not executed, with a reason.

### F. Refund
1. Request a refund only if the student fee account has verified net refundable credit, rather than merely having payments in history.
2. Under an account-level transaction lock, compute eligible credit from the posted ledger net of already paid refunds, reversals and any other non-refundable commitments; forbid negative available credit or duplicate payout.
3. After approval, mark refund PAID only when disbursed, and atomically record refund ledger debit and CASH drawer outflow when applicable.
4. The Principal may cancel a pending or approved refund that is not paid, with a reason.
5. Keep the account association, reason, actors, timestamps and historical refund record. No separate polymorphic refund-allocation table is needed for V1.

### G. Cash drawer
1. Authorized collector opens one active drawer per institute/collector with a recorded opening amount. Store opening cash only on the session, not a duplicate OPENING movement.
2. Cash payment and cash refund/reversal create source-linked movements; noncash payment does not affect the drawer.
3. At closure, calculate expected cash = opening + cash inflows - cash outflows +/- adjustments.
4. Require a reason for each manual cash adjustment and retain it in the movement history. The Principal may post it on any open drawer of the institute (for example after counting a cashier's drawer), and the movement records who posted it.
5. Cash paid back for a reversed payment or a refund leaves the open drawer of the person who pays it out; the movement register shows the drawer that took the original payment (`original_drawer_id`).
6. Cash cannot go out beyond what the drawer holds (`CASH_DRAWER_INSUFFICIENT`).
7. Record actual count, difference, closing actor/time and investigate discrepancy. A difference needs a note. The Principal may close another collector's open drawer, with a note. A CLOSED drawer cannot receive new movements.

### H. Fee structure screen and printed fee board
1. Every screen table and the printed board show the whole-course range **once above the table** as **Course session** (2026-2028 for a two-year trade admitted in 2026). The fee columns say only **First Year**, **Second Year** (or `6 months` for a six-month course), because the table is a training-year fee breakdown, not a list of academic-session masters. The stored key remains the session's start year and DGT session code 82026.
2. The screen table and print use the same `sessionTable()` calculation as the server for the supported courses: one-year heads in every year, `FIRST_YEAR` heads once, part-year training proration, full examination fees and whole-course total. The printed training note explains that the annual training rate is built from DGT's 2022 base with 5% escalation up to the starting academic session and that this structure applies that starting-session rate to every course year. It does not claim that DGT itself mandates the same training rate in the second year.
3. The print carries the institute name and MIS code, trade, category, duration, course session, fee lines with yearly totals and whole-course total, DGT fee source, office phone, date and Principal/Director signature line. It also states that examination fees are as DGT sets them from time to time.
4. A DRAFT board is marked **DRAFT**, an INACTIVE historical structure is marked **INACTIVE**, and an ACTIVE structure whose effective date is still ahead is marked **ACTIVE — NOT YET EFFECTIVE**. Only a current active structure prints with no state label. Staff must not display a draft, inactive or scheduled board as the current fee.

### I. Fee reminder
1. A person with `fees.manage` opens Fee reminder, chooses a session and a trade, checks the list and sends. A group email always needs both. Nothing is sent automatically.
2. Everyone in them with a ledger balance above zero gets the email, except a trainee whose last posted payment left a due date that is still ahead (set by that payment, or kept by it). A due date set without a payment, or extended after it by the Principal, does not stop the reminder. A date the Principal brought forward to today or earlier does not hold it back.
3. One trainee can be reminded alone: by email under the same rule, or by a WhatsApp or SMS message that opens ready to send in the staff member's own app and is not recorded.
4. At most one reminder by each way per fee account per India calendar day. The worker reads the balance again before sending and cancels the reminder if the fee was paid or a later date was agreed.
5. The email leaves from the college's own mailbox, which the Principal adds in Send message → Settings. Without it no email reminder is sent; the ERP's own address is never used instead.
6. Bulk SMS and WhatsApp follow the same rule, each once a day per account, from the college's own Fast2SMS account and WhatsApp Business number. A way that is not set up has its bulk button off. Bulk also needs `messages.bulk`. Every college message asks for a confirmation, and Message history shows whether it was sent. Sending from the staff member's own app always works and needs no setting.

## Month closing and collection register
1. The Collection Register lists what was received, reversed and refunded between two dates; each entry stays on its own day.
2. After the month's cash and bank entries are checked, the Principal closes the month. No payment can then be dated in it or before it. A cash drawer opened in the period must be counted and closed first.
3. Refunds, reversals and adjustments are recorded on the day they are made, so they stay possible. Only the last closing can be taken back, with a reason.

## Integrity rules for future implementation
- Use DECIMAL for money; no floating-point arithmetic. Reject zero/negative financial amounts unless schema explicitly defines a zero-allowed field.
- Apply institute-scoped authorization and composite foreign keys consistently. Enforce student account, trade, charge, payment, allocation and drawer ownership.
- Sum of payment/waiver allocations cannot exceed their source amount, charge-level credits cannot exceed eligible charges, and paid refunds cannot exceed verified refundable account credit.
- Historical posted records are append-only in substance; compensate/reverse, never overwrite or delete posted transactions.
- Enforce posting state transitions, correct debit/credit signs, idempotency, locking and cross-table aggregate limits in transaction service logic; CHECK and FK alone cannot guarantee these.
- Validate ledger and cash-movement source links because polymorphic source_id cannot enforce a conventional FK to multiple tables. Enforce exactly-once posting, source status and amount matching, and non-duplication in reports.
- Receipt snapshot fields must match the payment at issuance. Historical receipt snapshots are immutable; voiding does not erase or rewrite them.
- Actor FKs to `users` and the enrollment FK are present in the baseline. Approved-admission eligibility, actor institute membership, and financial transaction invariants still require service enforcement.
- Reports read the posted ledger as the accounting source of truth, not manually entered balance numbers.

## Lean-design decisions
- Keep payment and waiver allocations: they identify which specific charges were settled or waived.
- Remove the separate refund-allocation table: account-level verified credit is sufficient for V1 and avoids polymorphic unverified links.
- Retain due-date changes, charge adjustments, reversals, financial ledger and cash movements for distinct audit purposes.
- No additional approval table for ordinary payments, receipts or due-date updates. Retain approvals for waivers, charge adjustments, refunds and reversals.
- Do not invent a payer-name field: there is no authoritative payer source in the current fee schema.

## Current phase gate
**Included now:** the 22 fee tables in `backend/database/schema.sql`, institute-scoped API operations, and the connected protected frontend flows for global fees, institute session structures, accounts, payments, receipts, adjustments, waivers, refunds, reversals, cash drawers and month closing. Account history includes charges, payments, receipts, ledger entries and due-date changes. Manual cash adjustments require a reason retained in the movement history.
**Verified locally:** fresh schema installation and baseline-plus-migration parity passed on disposable databases. The API suite exercises fee account opening, annual/session charging, payments, waivers, refunds, reversals and the fee report. The pure client checks cover the course-session table and printed board totals/status/disclosures. Local migration 0036 was applied and verified on `iti_erp_local`; no production database was modified.
**Still to confirm:** the second-year training-rate escalation question (Open Decision 17) and live production infrastructure/backup checks. Local automated checks do not prove production readiness or replace a DGT/State clarification on fee escalation.
**Verification:** frontend production build and PHP syntax checks pass. Final local session display follow-up: fee-structure client checks and admission client checks pass; the backend/data model was not changed in that follow-up.
