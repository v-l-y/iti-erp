# ITI ERP Backend

PHP 8.3 API foundation with protected (not routed) Fee Management domain services.

## Financial foundation components

- \`src/Fee/Money.php\`: strict INR decimal to integer paise conversion.
- \`src/Fee/FeeAccountService.php\`: one-time trade fee charge snapshots, approved charge adjustments, reversal approvals, due date changes.
- \`src/Fee/FeePostingService.php\`: atomic, idempotent payment + receipt + ledger + cash posting; approved waiver and refund processing; full payment reversal; cash drawer closing.
- \`database/schema.sql\`: 18 frozen fee tables and 11 database triggers.

The domain services intentionally have NO routes. Each constructor demands an authorization callback. **Do not** wire these to HTTP until verified session authentication, CSRF, role permissions, institute ownership and enrollment-to-trade validation exist. A caller-supplied actor/institute ID is not proof of identity.

## Financial posting contracts

- Use one MySQL InnoDB transaction per command. Lock the student fee account first; lock linked payment/refund/waiver and cash drawer rows before posting.
- Decimal amounts are converted to integer paise; no float money operations.
- Posting a payment creates a receipt and immutable ledger event in the same transaction; cash uses an OPEN drawer and creates a movement.
- Duplicate payment idempotency keys return the existing receipt (but payload equality beyond amount/account remains an integration validation requirement).
- Per-charge payment/waiver allocations must not exceed the effective charge balance.
- Advance/unallocated credit is denied unless the trusted authorizer explicitly allows \`fee.payment.advance\`.
- Refund requests must exist with source allocations before approval; approval reserves available account/source credit, disbursement posts debit and cash movement as applicable.
- Reversals require independent approval; full reversal creates a debit compensation, voids receipt and cash outflow for cash payments.
- Reversal execution accepts a new due date when outstanding reopens.
- The drawer close operation reconciles opening balance + cash in - cash out with the counted amount.
- Finance updates and deletes are restricted by schema guards; source and state integrity are also enforced by the service.

## Not yet completed / mandatory before production

1. Create users, enrollments and institute-role authorization parent schema; add their foreign keys. Auth/session/RBAC/CSRF infrastructure is currently absent.
2. Integrate verified enrollment CTS trade validation before applying a structure; do not infer an enrollment's trade solely from a fee account's chosen structure.
3. Build authenticated request/approval creation endpoints, fee structure activation, drawer opening, reporting, and authorization-protected UI.
4. Ensure approved-but-not-executed refunds and reversals cannot conflict; review accounting edge cases around partially allocated payments and refunds before going live.
5. Run MySQL 8 schema/triggers in a disposable empty database, PHP lint, and actual transaction/concurrency tests when testing is authorized. No runtime validation has occurred in this repository.
6. Perform a security audit before exposing financial endpoints. The classes must not be treated as production-ready until these gates pass.

No migration was introduced, no database was reset and no payment route was exposed.
