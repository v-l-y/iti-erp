# Fee Management — Blueprint

**Current implementation basis:** `backend/database/schema.sql` and the fee module APIs, 28 December 2026. This is a map of the current implemented rules, not a production-readiness claim. The detailed edge-case wording remains in `docs/API_CONTRACT.md` and dated entries in `docs/CHANGELOG.md`; if this page and those references disagree, fix this page.

## Data model

The schema defines **22 fee and global-fee tables**:

- Institute fee tables (20): `fee_heads`, `fee_structures`, `fee_structure_items`, `student_fee_accounts`, `student_fee_charges`, `student_fee_charge_adjustments`, `fee_extra_charges`, `cash_drawer_sessions`, `fee_payments`, `fee_payment_allocations`, `fee_due_updates`, `fee_receipts`, `fee_concessions`, `fee_waivers`, `fee_waiver_allocations`, `fee_refunds`, `fee_refund_allocations`, `fee_payment_reversals`, `cash_drawer_movements`, `student_fee_ledger_entries`.
- Shared global fee tables (2): `global_fee_heads`, `global_fees` — DGT-category yearly amounts for all institutes, maintained by the trusted `global-master.php fee` operator command and copied into an institute's session fee structure.

Money uses `DECIMAL(12,2)` in storage and integer-paise helpers (`Money`) in PHP; floating point is not used for posting or allocation. Each financial row is institute-scoped. Tenant-scoped composite foreign keys and unique keys protect account, charge, payment, allocation, receipt and refund relationships; cross-row totals remain enforced in the transactional posting code. The schema cannot by itself enforce every sum or permission rule.

`fee_payments.agreed_due_date` (migration 0024) records the account's due date immediately after that payment. Reminders use this snapshot; for older rows the due-date-history fallback remains until a new payment records it. `fee_refund_allocations` links every paid refund to the charges refunded, so remaining charge balances reconcile with the ledger after later reversals. `fee_extra_charges` (migration 0025) holds one-off extra-charge requests outside the fee structure and their decisions; migration 0026 adds `EXTRA_CHARGE` to `fee_due_updates.change_source`, and migration 0027 adds indexes for the pending register/dashboard count and the account-close pending check.

## Structure and applicability

- A fee structure is scoped by **institute, CTS trade and academic session**. The older whole-course structure format has no `session_year` and remains supported for legacy accounts; it is not used for new session structures.
- A session's structure copies the global DGT fee rows for the trade's category and that session. The institute may add its own fee heads/amounts with the structure. Global heads are read-only copies; a session without a global fee cannot get a session structure.
- Only the latest activated session structure is `ACTIVE`; earlier activated versions are `INACTIVE` history but still apply to their own session. Drafts do not price an account. A draft can be saved, updated and deleted; activation validates global-fee freshness and active heads. A future structure can be withdrawn back to draft while no account uses it.
- A batch's session chooses its structure (not the admission date). A session before the trade's first session structure keeps the older whole-course rule; a later session without its own structure gets no account rather than an old rate.
- Activation snapshots amounts into the structure items. Later global-fee or head changes do not rewrite an activated structure or its accounts.

## Account opening and charges

- Normal opening requires an institute-approved enrollment that is `PROVISIONAL` or `ACTIVE`, plus an applicable activated structure for the batch's trade and session. A provisional enrollment counts as open for fees; SIDH/PRN confirmation is not needed to charge.
- A Principal-only (`fees.sensitive`) recovery opening may create the account for an ended enrollment with a recorded `recovery_reason`; it uses the same applicable structure/date rules rather than a newer rate.
- Exactly one fee account exists per enrollment (`uq_student_fee_enrollment`). Opening inserts the account, itemized charges and matching CHARGE ledger entries in one transaction, and locks the selected fee structure so a concurrent withdrawal to DRAFT cannot produce a stale binding.
- For a session structure, each structure item is posted once per course year. Training is charged for every year, proportionally rounded to the rupee for a course shorter than a year; `FIRST_YEAR` additional heads are charged once; examination and other heads are charged in full each year they apply. A whole-course structure posts its items once.
- Fee heads have `head_code`, `head_name`, description, `charge_basis` (`TRAINING`, `EVERY_YEAR`, `FIRST_YEAR`) and `ACTIVE`/`INACTIVE` status. Institute copies of global heads cannot be edited; codes starting `DGT-` are reserved. A head basis cannot change once used by a session structure.

## Payments, due dates and receipts

- Partial payments are allowed; there is no installment schedule. Each payment has an institute-scoped idempotency key and request fingerprint. Repeating the same key/payload returns the original result; a changed payload under the same key is refused.
- The account is locked first; charge outstanding is recomputed from approved waivers/adjustments, posted payment allocations and paid refund allocations. Allocation totals must equal the payment amount and may not exceed the outstanding balance.
- `payment_date` is an India calendar date, defaults to today, cannot be in the future and cannot precede `min(account opened date, admission date)`. Cash payments need the collector's open drawer; non-cash methods do not.
- Each posted payment produces allocations, a ledger credit, a numbered receipt and (for cash) a cash-drawer movement in one transaction. Receipts snapshot amount, method, reference and account details and survive reversal as history.
- `next_due_date` is set manually or by policy. An existing due date can be moved only by `fees.sensitive` (Principal), not by an ordinary payment clerk. When a payment clears everything due now, an earlier due date moves to the start of the next unpaid course year; a later reversal restores the previous date. A reversed settlement can reopen a closed account.
- The posting transaction stores `posting_balance`, `agreed_due_date` and a `fee_due_updates` row whenever the due date changes.

## Concessions, waivers and charge adjustments

- The Principal (`fees.sensitive`) defines institute concessions by name, applies-to group (`CHOSEN`, `FEMALE`, `SC_ST`, `BC_EBC`, `EWS`, `PWD`), percentage, coverage (`TRAINING` or `ALL`), optional course year and status. Opening a new account requests the highest applicable concession for the trainee's recorded groups. The same concession cannot be given twice; a changed concession applies only to new requests.
- Staff with `fees.manage` request a waiver by amount, percentage or concession id, with a reason, charge scope (`ALL` default or `TRAINING`) and optional course year. A request cannot exceed the unpaid covered fee, net of earlier pending requests. The request records its terms without changing balances.
- Principal approval (`fees.approve`, step-up) locks the account and re-splits the waiver over still-unpaid covered charges in proportion to unpaid amounts (whole rupees where applicable). Earlier pending requests keep their request-time reservation, so approving requests in either order cannot consume an earlier request's fee first. Concession and approved year-specific terms may spill to the other year when the chosen year was paid before approval, as defined by `waiverSplit` in `FeePosting`.
- Approval/denial/rejection is recorded with actor, time and reason; pending waivers block closing the account. Credits are posted to the ledger atomically.
- A charge adjustment is requested against one charge with debit/credit direction and reason; Principal approval is required. A credit correction is bounded by the assessed charge liability before payments; payments above the corrected liability become refundable account credit. A debit or credit approval that leaves a balance supplies `next_due_date` when none exists; a fully settling correction clears it.

## Extra charges outside the fee structure

- Staff with `fees.manage` request a one-off extra charge for an `OPEN` fee account against an `ACTIVE` additional fee head of the institute (`global_fee_head_id` null), with an amount above zero, a description of up to 255 characters and a reason. The request gets an `EXT/...` number and stays `PENDING` in `fee_extra_charges`; it changes no balance, charge or due date. Global/pivot fee heads and closed accounts are refused.
- The Principal (`fees.approve`, step-up) decides each request once from the extra-charges register or dashboard count; `EXTRA_CHARGE_NOT_PENDING` is returned for a missing or already decided request.
- Approval locks the account, re-checks that the fee head is still an active additional head (`FEE_HEAD_UNAVAILABLE`), posts a normal `student_fee_charges` row using the account's structure with no source item and its CHARGE ledger entry, and reconciles the due date like other debits (`NEXT_DUE_DATE_REQUIRED` when a balance remains without a date; the history row uses `EXTRA_CHARGE`). Approved charges then behave like other charges for payments, adjustments, waivers, refunds and the statement.
- Rejection requires a reason and changes no balance; the request stays in the register as `REJECTED` with its reason. A pending extra charge blocks closing the account (`EXTRA_CHARGE_PENDING`).

## Refunds and payment reversals

- A refund request is bounded by verified net account credit after posted payments, paid refunds, reversals and any other commitments. Approval and payout are separate Principal-gated steps (`fees.approve`, step-up).
- Paying a refund posts a ledger debit, links paid amounts to charges through `fee_refund_allocations`, requires an open cash drawer for cash, and requires a transaction reference for UPI/bank-transfer refunds. Refunds may be cancelled before payment with a reason.
- A payment reversal is requested by staff with `fees.manage` and approved/executed by the Principal (`fees.approve`, step-up). One executed reversal per payment; a reversal posts a counter-entry, restores outstanding charge amounts, voids the receipt under policy, restores the due date and reverses cash movement when applicable. A prior paid refund does not block a later reversal; the ledger shows the amount due again.
- Every financial request keeps requester, approver, timestamps, reasons and immutable history; there is no permanent delete of posted financial evidence.

## Cash drawers

- A cash collector opens one active drawer per institute/collector with an opening balance. Cash payments and cash outflows create source-linked movements; non-cash entries do not affect cash.
- Expected cash is opening balance plus inflows minus outflows plus/minus adjustments. Closing requires actual count and reconciles the difference (with a note); closing another collector's drawer is Principal-only with a note. A closed drawer accepts no new movements. Manual adjustments need a reason and are recorded in movement history.
- Cash outflows cannot exceed the drawer balance (`CASH_DRAWER_INSUFFICIENT`).

## Leaver fee removal

- For a trainee whose enrollment is `WITHDRAWN` or `CANCELLED`, the Principal (`fees.approve`, step-up) may remove unpaid assessed fees of a **later course year (Year 2 onward)** whose training had not started in India on the leaving date. Year 1 is not removed by this workflow. The API refuses non-leavers and accounts with no eligible fee.
- A staff member with `fees.manage` can request the same removal; it creates a pending charge adjustment for the whole eligible amount and does not change the balance. The Principal approves or rejects it through the charge-adjustment workflow, with amounts recalculated at approval time; payment already made for removed charges becomes account credit for a normal refund, and waiting waivers are rejected. The direct Principal action also settles a waiting request.
- A settled amount can be removed only once; no automatic write-off occurs.

## Fee reminders and messages

- `GET /api/institutes/{id}/fee-reminders` is a protected fee read requiring both `fees.view` and `fees.manage`; `POST .../fee-reminders/send` requires `fees.manage`, CSRF, a configured channel, and for a whole session/trade also `messages.bulk`.
- Reminder eligibility uses the ledger balance **due now**: later-course-year charges not yet started are excluded from what is asked now and shown separately as `later_year_fee`. Account, statement and Fee Report still show the whole course fee.
- A last posted payment whose stored `agreed_due_date` is still ahead holds reminders (`DUE_LATER`), unless the Principal has since brought the current due date to today or earlier. If the due date was extended after a passed payment, reminders are still allowed. The snapshot prevents two same-second payments or same-second due-history rows from attributing the wrong date.
- For each channel (EMAIL, SMS, WHATSAPP), at most one queued/sent reminder is active per account per India day. A failed attempt may be retried the same day; waiting/sent/unclear states block duplicates. The final send re-reads the balance and eligibility under transaction locks before queuing `email_outbox` rows.
- Actual sending is asynchronous by `backend/bin/send-email-outbox.php` using the college's configured SMTP/mailbox and messaging accounts. Missing channel setup is refused with a validation error; account emails use the configured application mail settings.

## External dependencies and integration

- Admission creates the enrollment linked by institute and admission; institute approval may open the fee account automatically from the applicable structure. Admission date edits must keep the fee structure applicable and may not leave recorded payments or the next due date earlier than the allowed fee-date floor (`ADMISSION_DATE_FEE_DATES_MISMATCH`).
- Enrollment status changes never close/refund a fee account automatically. An account stays open for settlement/refund; normal close is allowed only at zero ledger balance, no next due date, and no pending waiver, charge adjustment (including a leaver fee-removal request) or extra charge.
- Global fees, academic sessions/intakes and trade masters are trusted CLI/operator data; the institute UI consumes them read-only where applicable.
