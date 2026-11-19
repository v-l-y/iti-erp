# Fee Management — Blueprint

## Authority and current DDL
The following **17 fee tables currently exist** in `backend/database/schema.sql`:
`fee_heads`, `fee_structures`, `fee_structure_items`, `student_fee_accounts`, `student_fee_charges`, `student_fee_charge_adjustments`, `cash_drawer_sessions`, `fee_payments`, `fee_payment_allocations`, `fee_due_updates`, `fee_receipts`, `fee_waivers`, `fee_waiver_allocations`, `fee_refunds`, `fee_payment_reversals`, `cash_drawer_movements`, `student_fee_ledger_entries`.

Fee Management V1 is **17 tables**. The earlier 18-table draft is superseded by the current workflow: `fee_refund_allocations` is intentionally omitted because V1 checks refunds against verified net refundable account credit and records the refund in the ledger. No separate refund-allocation table is needed for this workflow. This is proposed schema DDL, not evidence of migrated database tables or production readiness. Initial transactional Fee API paths now exist.

## Approved business policy
- Fee structure applies by **institute and CTS trade only**. No Academic Year, Session, Course Year or Batch Type in fee-structure applicability.
- A student fee account can separately retain academic context for accounting/reporting; that does not alter structure applicability.
- **Partial payments are allowed. No fixed installment schedule.** After a partial payment, next due date is set manually or by an approved policy, repeated until outstanding is zero.
- Fees have heads and structure items; posted student charges, adjustments, allocations and ledger postings preserve a financial audit trail.
- Receipt numbers are traceable and institute-scoped. Money values use fixed-precision DECIMAL rather than floating point.
- Waivers, refunds and reversals must be authorized, bounded by valid available amounts and reflected in the ledger.
- Cash operations require drawer open/close and balanced movements where appropriate.
- Manual cash drawer adjustments require a reason retained with the institute movement history.
- Tenant-aware FK and authorization must prevent cross-institute charges, allocations, receipts or refunds.

## Financial invariants requiring transactional enforcement
- Payments may not allocate more than available payment amount or unpaid charge.
- Waiver/refund allocations may not exceed their approved amounts or allowed source balance.
- A payment reversal cannot execute twice.
- Ledger postings and source state transitions must be atomic and idempotent.
- Outstanding balance must reconcile: posted charges and adjustments minus eligible applied payments/waivers plus applicable refund/reversal effects, under the approved ledger convention.
- DDL constraints alone do **not** guarantee all cross-row sum and authorization invariants; these remain design requirements for a future implementation.

## External dependencies
Admission now defines an enrollment row linked to its admission, and `student_fee_accounts` has a tenant-scoped enrollment FK. The workflow/API must still require an approved admission and matching active fee structure before account creation.
