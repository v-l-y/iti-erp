# Fee Management V1 — Workflow Blueprint

Status: Current institute fee workflows are implemented against the consolidated schema. This is not a production-readiness claim.
Schema source: `backend/database/schema.sql`, Fee Management section (17 tables).

## Scope and boundaries
- This document governs Fee Management workflows. Runtime routes and frontend forms cover fee configuration, accounts, payments, adjustments, waivers, refunds, reversals, cash drawers and read registers.
- Fee structure applicability is the pair `(institute_id, cts_trade_id)` only. Never key fee structures by Academic Year, Session, Course Year or Batch Type.
- Enrollment may be used to establish the student fee account; the structure applicability must not be extended with enrollment dimensions.
- No fixed installment plan or installment schedule exists. Allow repeated PARTIAL payments and choose the following `next_due_date` manually or by policy.
- Every financial record belongs to one institute; all reads and writes must be institute-scoped. A user ID alone is not proof of permission.
- Enrollment is linked by FK to Admission, and fee actor IDs are linked to `users` after that table is defined. Approval and institute-role authorization remain workflow/API checks.

## Existing 17 fee tables
1. `fee_heads` — institute fee categories.
2. `fee_structures` — versioned institute+CTS trade fee structure.
3. `fee_structure_items` — amounts per fee head.
4. `student_fee_accounts` — one account per institute enrollment, pinned fee structure, next due date.
5. `student_fee_charges` — assessed charges.
6. `student_fee_charge_adjustments` — reviewed corrections to charges.
7. `cash_drawer_sessions` — opening/closing and reconciliation.
8. `fee_payments` — payments and payment method, idempotency.
9. `fee_payment_allocations` — distribute payment to charges.
10. `fee_due_updates` — complete history of next-due-date decisions.
11. `fee_receipts` — immutable issued/void receipt records.
12. `fee_waivers` — approval-based concessions.
13. `fee_waiver_allocations` — waived amounts by charge.
14. `fee_refunds` — approval and execution of refunds.
15. `fee_payment_reversals` — approval-based reversal request/execution.
16. `cash_drawer_movements` — auditable opening/inflow/outflow/adjustments.
17. `student_fee_ledger_entries` — debit/credit entries, source-linked.

## Business workflows

### A. Fee configuration and activation
1. The Principal (`fees.sensitive`, Principal-only) defines institute fee heads. An Administrator cannot create fee heads. The Principal can edit a fee head's code, name, description and `ACTIVE`/`INACTIVE` status. An inactive head cannot be used in new or edited drafts; activation refuses a draft that uses one (`FEE_STRUCTURE_HEAD_INACTIVE`). An already activated structure keeps posting the head even if it is deactivated later.
2. Draft one fee structure for a selected CTS trade and enter fee-head amounts. A draft (`fees.manage`) can be edited or deleted until it is activated; the CTS trade cannot be changed after saving.
3. Validate heads belong to the same institute and are ACTIVE, nonnegative amounts, correct version, and effective dates.
4. Activate structure after approval; there must be at most one ACTIVE structure per institute+trade. **A future `effective_from` may be activated now** — no cron or scheduler is needed: the admission-date rule applies it from its effective date, while earlier admission dates keep the earlier structure. Only a draft whose `effective_to` has already passed is refused (`FEE_STRUCTURE_NOT_EFFECTIVE`).
5. An ACTIVE structure whose `effective_to` has passed is retired to INACTIVE when the fee-structure register is next read or on the next activation. An ACTIVE structure whose start date is still ahead (`not_yet_effective`) can be withdrawn back to DRAFT by the Principal while no fee account uses it; it then stops being scheduled.
6. On a revision, retain historical version and existing student-account bindings; activate a successor version only after retiring the old ACTIVE version. Do not rewrite posted historical charges.

### B. Student fee account and charges
1. The Principal assigns the fee by hand; approval does not. On an institute-approved enrollment in `PROVISIONAL` or `ACTIVE` state, validate that its institute and CTS trade match a structure **in force on the trainee's admission date** (current or since superseded: the latest `effective_from` on or before that date, then the higher version); create exactly one fee account per institute+enrollment. Provisional is open for fee purposes, not a recovery/ended account; SIDH verification/PRN is not a prerequisite for opening or posting its account.
2. Pin that fee structure version, create itemized charges and the initial CHARGE ledger entries atomically. The pinned structure is the charge snapshot: every non-zero item is posted, even if its fee head was deactivated after activation (an inactive head only cannot be used in new structures). Effective dates are checked against the India (Asia/Kolkata) date. A late account opening never applies a newer rate.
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

### H. Fee reminder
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
**Included now:** existing schema definitions in `backend/database/schema.sql`, this workflow blueprint, institute-scoped API operations, and connected protected frontend flows. Account history includes charges, payments, receipts, ledger entries and due-date changes. Manual cash adjustments require a reason, retained in institute cash movement history.
**Verified locally:** Fresh schema installation passed on a disposable database. The focused fee schema upgrade passed on a simulated older fee schema, then passed a rerun and read-only preflight. No production database was modified.
**Not verified:** Historical dated migration files and Postman collections are absent from this worktree. Fee posting and adjustment transactions have not been exercised through authenticated API/browser journeys. Same-key payment retry, changed-payload rejection, charge eligibility, ledger/receipt/drawer reconciliation still need an authenticated disposable-database run.
**Verification:** Frontend production build and PHP syntax checks pass. These checks do not establish transaction correctness or production readiness.
