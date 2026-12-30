# Fee Management — Blueprint

## Authority and current DDL
The following **18 fee tables are defined** in `backend/database/schema.sql`:
`fee_heads`, `fee_structures`, `fee_structure_items`, `student_fee_accounts`, `student_fee_charges`, `student_fee_charge_adjustments`, `cash_drawer_sessions`, `fee_payments`, `fee_payment_allocations`, `fee_due_updates`, `fee_receipts`, `fee_waivers`, `fee_waiver_allocations`, `fee_refunds`, `fee_refund_allocations`, `fee_payment_reversals`, `cash_drawer_movements`, `student_fee_ledger_entries`.

A refund is checked against verified net refundable account credit and recorded in the ledger; `fee_refund_allocations` records which charges the paid refund went back to, so each charge's remaining amount stays equal to the ledger balance. The schema defines these tables; that does not prove every database is upgraded or that production readiness has been established.

## Approved business policy
- Fee structure applies by **institute and CTS trade only**. No Academic Year, Session, Course Year or Batch Type in fee-structure applicability.
- A student fee account can separately retain academic context for accounting/reporting; that does not alter structure applicability.
- **Partial payments are allowed. No fixed installment schedule.** After a partial payment, next due date is set manually or by an approved policy, repeated until outstanding is zero.
- Fees have heads and structure items; posted student charges, adjustments, allocations and ledger postings preserve a financial audit trail.
- Receipt numbers are traceable and institute-scoped. Money values use fixed-precision DECIMAL rather than floating point.
- Waivers, refunds and reversals must be authorized, bounded by valid available amounts and reflected in the ledger. A waiver covers the whole fee or only the training fee, for the whole course or one year (never one chosen head), and is split over every unpaid head it covers in proportion; it never exceeds the account's ledger balance (less pending waivers). Rejecting any fee request (adjustment, waiver, refund, reversal) requires the Principal's reason, kept on the request.
- Cash operations require drawer open/close and balanced movements where appropriate.
- Manual cash drawer adjustments require a reason retained with the institute movement history.
- Tenant-aware FK and authorization must prevent cross-institute charges, allocations, receipts or refunds.

## Financial checks implemented in the API
- Payments cannot allocate more than the payment amount or a charge's outstanding balance.
- A waiver request, together with the account's other pending waivers, cannot exceed the unpaid fee of all heads; on approval the server splits it over the unpaid heads. A credit charge adjustment is bounded by the assessed charge liability before payments; if payments exceed the corrected liability, the difference becomes refundable account credit. Refund requests and payouts are bounded by available account credit.
- A posted payment can be reversed only once.
- Related source-state changes, allocations and ledger postings are committed in transactions; payment requests also use institute-scoped idempotency keys.
- Account balances and due dates are recalculated from ledger entries and retained due-date history.
- DDL alone does not enforce every cross-row total or permission. The protected API enforces the current workflow checks; direct database edits can bypass them.

## External dependencies
Admission defines an enrollment row linked to its admission, and `student_fee_accounts` has a tenant-scoped enrollment FK. The API requires an institute-approved provisional or confirmed active enrollment and a fee structure of the same institute and CTS trade that was **in force on the trainee's admission date** (current or since superseded) before account creation. A provisional enrollment is open, not an ended/recovery account. It does not require the structure to still be the currently active version.
