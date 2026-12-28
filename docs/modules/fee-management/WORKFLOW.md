# Fee Management — Workflow

**Status:** describes the current implemented institute fee workflows as of 26 December 2026. It is not a production-readiness claim. Exact request/response fields and edge-case wording are in `docs/API_CONTRACT.md`; dated changes are in `docs/CHANGELOG.md`. If this page disagrees with the code or those references, correct this page rather than guessing a new rule.

## Scope and boundaries

- This workflow covers fee configuration, student accounts and charges, payments and receipts, due dates, cash drawers, concessions, waivers, charge adjustments, refunds, payment reversals, leaver-fee removal, reminders and fee reporting.
- Every fee row is scoped by `institute_id`; permissions are checked server-side (`fees.view`, `fees.manage`, `fees.approve`, `fees.sensitive`, `messages.bulk` as applicable). An operation grant does not replace its view grant.
- Money is fixed-precision `DECIMAL`; PHP posting uses integer paise (`Money`). Posted financial evidence is retained; corrections are new audited records, never overwrites.
- No installment schedule exists. Partial payments are expected and each payment requires the server-authoritative locked outstanding/allocation checks.

## A. Fee setup and structure lifecycle

1. Trusted operator maintains `global_fee_heads` and `global_fees` per trade category and session. The institute UI reads the global fee; it cannot edit it.
2. The Principal (`fees.sensitive`) maintains institute fee heads: code, name, description, basis (`TRAINING`, `EVERY_YEAR`, `FIRST_YEAR`) and status. An inactive head cannot be used in a new or edited draft; a head basis used by a session structure cannot change. Institute copies of global heads are read-only.
3. Staff (`fees.manage`) creates a fee-structure draft for one of the institute's CTS trades and an academic session. The server copies the global fee rows for that trade category/session. A session without a global fee is refused; an inactive head, duplicate head, global head passed with another amount or a retired whole-course draft is refused.
4. A draft can be updated (scope immutable) and deleted. Activation (`fees.approve` / Principal) validates the copied global fee is still current and all heads active, then makes that session's latest structure `ACTIVE`; earlier activated versions become `INACTIVE` history but remain usable for their own session. Legacy whole-course structures use their effective dates.
5. An activated future structure can be withdrawn to `DRAFT` only by Principal with step-up and only while no funded account uses it. A concurrent account opening locks the structure row first, so either opening wins and withdrawal refuses (`FEE_STRUCTURE_IN_USE`) or withdrawal wins and opening refuses (`FEE_STRUCTURE_NOT_APPLICABLE`/not eligible).
6. Activated structures and already-opened accounts are never repriced by later global-fee or head changes.
7. Admission/account opening selects the activated structure for the batch's session; a session before the trade's first session structure keeps the older whole-course rule, and a later session without a structure gets none rather than an old rate.

## B. Opening an account and posting charges

1. Normal opening: an admission is approved (creating a `PROVISIONAL` enrollment) or an active enrollment exists. The fee account can open automatically in the admission-approval transaction when an applicable structure exists; otherwise staff/Principal can open it later from Fees using the same rule. Provisional is open for fees; PRN is not a prerequisite.
2. Recovery opening: a `PROVISIONAL`/`ACTIVE` account is normal; an ended enrollment can receive an account only through the Principal-only (`fees.sensitive`) recovery path with a reason. The account stays tied to the enrollment.
3. Opening locks the structure row, inserts exactly one `student_fee_accounts` row (one per enrollment) and itemized charges, plus CHARGE ledger rows, in one transaction. The structure version is pinned; uncharged/old structures never overwrite posted charges.
4. Session-structure charging posts each item for every course year of the trade. Training is charged for every year, prorated to the rupee for a course shorter than 12 months; `FIRST_YEAR` heads are posted once; other heads are posted each applicable year. Whole-course structures post their lines once.
5. Opening requests the highest applicable institute concession for the trainee's recorded group, if any. The concession remains a pending waiver until approved; it is not an automatic discount.
6. A changed enrollment status never closes or refunds the fee account automatically.

## C. Payments, receipts and due dates

1. Staff with `fees.manage` records a payment with method, amount, allocations, optional payment date, optional next due date/reason and institute-scoped idempotency key.
2. Server validates: idempotency key/payload, positive amount, permitted method/reference, India payment date not in future and not before `min(account opened date, admission date)`, allocation sum equals amount and no charge is overallocated. A same key with same fingerprint returns the original result; same key with different payload is `PAYMENT_CONFLICT`.
3. Cash needs the collector's OPEN drawer with enough cash capacity; non-cash never attaches a drawer. The account row and charge rows are locked before balances are read.
4. The transaction writes `fee_payments`, `fee_payment_allocations`, one receipt with server-issued sequential number (`RCT/{MIS}/{Indian FY}/{sequence}`), matching ledger credit and any cash movement, then updates `posting_balance` and `agreed_due_date` and any due-update history. Failure rolls back the whole posting.
5. Due date can be set at first payment. Moving an existing due date is Principal-only (`fees.sensitive`); a clerk must leave it unchanged or is refused `DUE_DATE_CHANGE_FORBIDDEN`. When all currently due fees are cleared and only a future course year remains, an earlier due date moves to that year's start; a reversal can restore the prior date.
6. A settled account has zero ledger balance and no due date. Closing an OPEN account requires zero balance, no next due date, and no pending waiver, adjustment (including a leaver request) or extra charge; reopening is Principal-only (`fees.sensitive`) with a reason. A normally settled account reopens without a due date; a legacy closed account with outstanding debit needs a valid due date.
7. Reversal of a payment changes the original to `REVERSED`, voids its receipt per policy and adds compensating ledger/due/cash records; it never deletes history.

## D. Concessions, waivers and adjustments

1. The Principal (`fees.sensitive`) creates/updates concessions by group, percentage, coverage (`TRAINING`/`ALL`), optional course year and status. Changes affect only new requests; the same concession may not be granted twice to one account.
2. Staff (`fees.manage`) requests a waiver by one of amount, percent or `fee_concession_id`, with reason, charge scope and optional course year. Request-time validation reserves earlier pending requests in id order so cumulative pending waivers cannot exceed unpaid covered fee. Request creates a PENDING `fee_waivers` row and changes no ledger balance.
3. Principal (`fees.approve`, step-up) approves or rejects. Approval locks the account then the waiver, re-splits the amount over currently unpaid covered charges proportionally (with whole-rupee rounding), passes earlier still-PENDING requests as reservations so approval order cannot steal their fee, posts ledger credits and allocation rows atomically, and rejects the approval if fee was paid away. Request year spill follows the implemented `waiverSplit` rule. Rejection requires a reason.
4. A charge adjustment is requested by `fees.manage` for one charge (DEBIT or CREDIT) with reason; Principal (`fees.approve`, step-up) approves/rejects. Credit is capped at the assessed charge liability before payments; any prior payment above corrected liability becomes refundable credit. Account is locked before adjustment row; due date reconciliation is in the same transaction.
5. Pending waivers, adjustments and extra charges are visible in registers/dashboard; an account with any pending request of these kinds cannot close. Responding requests record approver, timestamp and reason.
6. **Extra charges (outside the fee structure):** staff (`fees.manage`) request a one-off charge for an OPEN account by active additional `fee_head_id`, amount, description and reason (`EXT/...` number, `fee_extra_charges`). It changes no balance until the Principal (`fees.approve`, step-up) approves it: approval locks the account, checks the head is still active and additional, posts a `student_fee_charges` row (using the account's structure with no source item) plus its CHARGE ledger entry, and reconciles the due date like other debits. Rejection keeps the request with its reason. Pending extra charges appear in the register and dashboard and block closing the account (`EXTRA_CHARGE_PENDING`). Approved extra charges behave like other charges for payments, adjustments, waivers, refunds and the statement.

## E. Refunds

1. Staff (`fees.manage`) requests refund against verified net refundable credit, method and reason. Server checks ledger net less already paid refunds/reversals and checks the account under lock.
2. Principal (`fees.approve`, step-up) approves or rejects a pending refund; approval alone does not pay it. A pending or approved but unpaid refund may be cancelled with reason by Principal.
3. To mark PAID, Principal supplies a transaction/reference number where required (UPI/BANK_TRANSFER; CASH uses drawer). Server locks account/refund, rechecks credit, requires collector's OPEN drawer with capacity for cash, posts a ledger debit and links the payout to charges in `fee_refund_allocations`, and creates the cash outflow movement if cash. Paid refunds are never deleted; later payment reversal may make amounts due again.
4. Amounts and references must reconcile; insufficient/credit changed returns 409 and no ledger change.

## F. Payment reversals

1. Staff (`fees.manage`) opens a reversal request for a POSTED payment with reason. Principal (`fees.approve`, step-up) approves/rejects; executing an approved reversal also requires Principal and step-up.
2. Only one executed reversal per payment (`uq_single_executed_reversal`). Execution marks the original `REVERSED`, voids receipt as implemented, writes compensating ledger and charge-allocation effects, handles cash drawer outflow (if original cash) through an open drawer, and records a due-update if due date changes.
3. If outstanding balance would remain with no due date, supply one; otherwise `NEXT_DUE_DATE_REQUIRED`. Reversal can reopen a closed account atomically. A prior paid refund does not block reversal: the resulting debit balance belongs to the account.
4. Pending or approved-but-not-executed reversal may be cancelled by Principal with reason.

## G. Cash drawers

1. Collector opens a drawer with opening balance; a collector has one active drawer. Principal may close another collector's drawer with a note; difference requires note and expected closing = opening + inflows − outflows ± adjustments.
2. Cash payments/refunds/reversal payouts create source-linked movements with tenant checks. Cash outflow cannot exceed drawer balance (`CASH_DRAWER_INSUFFICIENT`). Void/reversal records refer to original drawer where relevant.
3. Principal may post manual cash adjustment on any open drawer of institute with reason; movements record actor. CLOSED drawer refuses new movements.

## H. Leaver-fee removal

1. Only a trainee whose enrollment is `WITHDRAWN` or `CANCELLED` is eligible. Eligible charges are unpaid assessed charges for a later course year (Year 2+) whose training had not started in India on the leaving date; Year 1 is not removed by this workflow. If none, `NO_FEE_TO_REMOVE`; a non-leaver gets `TRAINEE_NOT_LEFT`.
2. Principal (`fees.approve`, step-up) direct call with reason removes eligible amounts, credits ledger per charge, rejects waiting waivers for the account, and reconciles due date (`next_due_date` if balance remains and none exists). Prior payments for removed charges become available credit for normal refund workflow.
3. Staff (`fees.manage`) can create one pending adjustment request (`not_started_fee=1`); balance does not change and a second request gets `FEE_REMOVAL_ALREADY_REQUESTED`. Principal decision through `fee-adjustments/{id}/decision` recomputes eligible amounts at that moment, splits per charge and posts ledger; direct Principal action also settles waiting request. Nothing is removed automatically.

## I. Fee reminders

1. `GET /fee-reminders` needs `fees.view` + `fees.manage` and returns each owing account's state by channel plus who owes now. `POST /fee-reminders/send` needs `fees.manage`, CSRF, configured channel; session/trade bulk also `messages.bulk`.
2. "Due now" balance = ledger balance less later-course-year unpaid fee not yet started. Statement/account/Fee Report still show full course fee and split later-year fee.
3. A last posted payment with stored `agreed_due_date` ahead yields `DUE_LATER`, unless current due date was moved to today/past. A due change after a past payment does not hide the reminder. Legacy rows with no `agreed_due_date` use the due-history rule. The payment snapshot is written in the same posting transaction; migration 0024 adds it.
4. At most one reminder per channel/account/India day: PENDING/SENDING -> WAITING, SENT -> SENT_TODAY, UNCLEAR -> UNCLEAR, FAILED -> FAILED (retryable same day). Send re-reads under institute/account lock, re-evaluates after payment, queues expiring `email_outbox` rows with channel; workers send asynchronously. Missing channel config returns 422 and queues nothing.
5. `backend/bin/send-email-outbox.php` sends queued reminders and account emails; scheduling cron every minute is an operator requirement. A worker failure never turns an unclear provider response into success or duplicates send.

## J. Reports and audit

- Account statement includes charges, payments, receipts, ledger entries, due-date updates and approved corrections. Fee Report/dashboard derive from ledger and registered data; no unsupported manual balance fields.
- Every sensitive action logs actor, target, institute, timestamp and outcome. Fee reports/history require proper domain grants; audit report hides fee domains without fee permission.
- Admission date editing validates both fee structure equality and fee-date invariants: if the new date would make a recorded payment or the current next due date earlier than `min(openedOn, newAdmissionDate)`, save is refused with `ADMISSION_DATE_FEE_DATES_MISMATCH`, leaving admission/fee rows unchanged.

## K. Verification and concurrency expectations

- Regression suites: API end-to-end, permission policy, session-fee DB tests, fee-reminder DB tests, admission-review DB tests, schema parity, full Playwright UI, and academic concurrency tests. Full verification evidence and known gaps are in `QUALITY_REVIEW_2026-12-26.md`.
- Posting paths lock the fee account before child rows; due-date/waiver/refund/reversal flows lock in documented order and use transactions. Direct out-of-band database edits can bypass application-level cross-row invariants and are not a supported workflow.
- Migrations 0024 and 0025-0027 must be rehearsed against a backup of a real legacy copy before applying to production; do not import `schema.sql` over populated data.
