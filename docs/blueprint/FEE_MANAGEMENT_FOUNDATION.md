# Fee Management V1 — Foundation Workflow Blueprint

Status: FOUNDATION DESIGN ONLY (not production implementation)
Repository: v-l-y/iti-erp
Schema source: `backend/database/schema.sql`, section 06–23 (18 tables).

## Scope and boundaries
- This document governs ONLY Fee Management workflows. No unrelated modules, APIs, UI, migrations or tests are included.
- Fee structure applicability is the pair `(institute_id, cts_trade_id)` only. Never key fee structures by Academic Year, Session, Course Year or Batch Type.
- Enrollment may be used to establish the student fee account; the structure applicability must not be extended with enrollment dimensions.
- No fixed installment plan or installment schedule exists. Allow repeated PARTIAL payments and choose the following `next_due_date` manually or by policy.
- Every financial record belongs to one institute; all reads and writes must be institute-scoped. A user ID alone is not proof of permission.
- Schema actors/enrollments are placeholders pending integration with their respective foundation tables; do not invent missing parent tables here.

## Existing 18 foundation tables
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
15. `fee_refund_allocations` — refunded source credits.
16. `fee_payment_reversals` — approval-based reversal request/execution.
17. `cash_drawer_movements` — auditable opening/inflow/outflow/adjustments.
18. `student_fee_ledger_entries` — debit/credit entries, source-linked.

## Business workflows

### A. Fee configuration and activation
1. Authorized institute principal/administrator defines institute fee heads.
2. Draft one fee structure for a selected CTS trade and enter fee-head amounts.
3. Validate heads belong to the same institute, nonnegative amounts, correct version, and effective dates.
4. Activate structure after approval; there must be at most one ACTIVE structure per institute+trade.
5. On a revision, retain historical version and existing student-account bindings; activate a successor version only after retiring the old ACTIVE version. Do not rewrite posted historical charges.

### B. Student fee account and charges
1. On eligible enrollment, validate that its institute and CTS trade match the active structure; create exactly one fee account per institute+enrollment.
2. Pin the fee structure version, create itemized charges and the initial CHARGE ledger entries atomically.
3. Never silently reprice existing accounts when a fee structure is revised. Any authorized charge correction uses approved adjustment records and balancing ledger entries.

### C. Repeated partial payment with optional next due date
1. Check institute access and outstanding/eligible charge amounts; lock the affected fee account and charge allocation state.
2. For CASH, require the authorized collector's OPEN drawer; for noncash, do not attach a cash drawer.
3. Record the payment with a unique institute-level idempotency key, allocate it across charges without over-allocation, and post matching ledger entries within one transaction.
4. Issue one receipt for the payment; enforce unique receipt numbers and preserve snapshots after posting.
5. Recalculate due from the ledger and allocations; if outstanding > 0, set `next_due_date` manually or by policy and insert `fee_due_updates` history with reason/source. Repeat on each future partial payment.
6. If account is fully settled, clear the next due date with a SETTLEMENT due-update history record. Do not create an installment schedule.
7. Prevent duplicate posting when clients retry or multiple collectors act concurrently.

### D. Waiver and adjustment
1. Request a waiver or charge adjustment with a reason and supporting amount.
2. An authorized approver accepts or rejects. Enforce separation of duties where required by institute policy.
3. Allocate the approved waiver to eligible charges, prevent cumulative over-credit, and post the corresponding credit to the ledger atomically.
4. Record charge adjustments with appropriate debit/credit orientation and immutable history; never delete posted financial evidence.

### E. Payment reversal and receipts
1. Open a reversal request against an existing posted payment with reason and approver.
2. Execute no more than one successful reversal per payment, with an atomic ledger counter-entry and matching CASH drawer movement if the original was cash.
3. Mark original payment REVERSED and receipt VOID according to business policy; keep both original records for audit.
4. Recompute due and enter a REVERSAL due-update record where next_due_date changes. Forbid reversals that would invalidate downstream refunds or other reconciled allocations without an explicit compensating workflow.

### F. Refund
1. Request a refund only against provable refundable credits from the same student fee account.
2. Check source balances, previously refunded amounts and approvals; don't refund a credit twice.
3. Upon approval, mark refund PAID only after actual disbursement; post the debit ledger entry and a drawer outflow for CASH in one transaction.
4. Retain linked source allocations, approval/paid actors, timestamps and records.

### G. Cash drawer
1. Authorized collector opens one active drawer per institute/collector with a recorded opening amount.
2. Cash payment and cash refund/reversal create source-linked movements; noncash payment does not affect the drawer.
3. At closure, calculate expected cash = opening + cash inflows - cash outflows +/- adjustments.
4. Record actual count, difference, closing actor/time and investigate discrepancy. A CLOSED drawer cannot receive new movements.

## Integrity rules for future implementation
- Use DECIMAL for money; no floating-point arithmetic. Reject zero/negative financial amounts unless schema explicitly defines a zero-allowed field.
- Apply institute-scoped authorization and composite foreign keys consistently. Enforce student account, trade, charge, payment, allocation and drawer ownership.
- Sum of allocations cannot exceed payment/waiver/refund amount; charge-level credits cannot exceed available charges, and refunds cannot exceed refundable credit.
- Historical posted records are append-only in substance; compensate/reverse, never overwrite or delete posted transactions.
- Enforce posting state transitions, correct debit/credit signs, idempotency, locking and cross-table aggregate limits in transaction service logic; CHECK and FK alone cannot guarantee these.
- Validate transaction and cash-movement source links because polymorphic source_id cannot enforce a conventional FK to multiple tables.
- Some actor/enrollment FKs are deferred in the baseline schema; integration remains an explicit future task, not proof of completed referential integrity.
- Reports read the posted ledger as the accounting source of truth, not manually entered balance numbers.

## Current phase gate
**Included now:** existing schema definitions in `backend/database/schema.sql` plus this workflow blueprint.
**Not authorized now:** migrations, database execution, API/service implementation, frontend, automated/browser tests, unrelated schema modifications.
**Verification:** design documented and compared to existing table names; no live DB execution, runtime proof or production readiness claim.
