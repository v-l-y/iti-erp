# Fee Management — Workflow

1. Authorized institute operator defines fee heads and a CTS trade-specific fee structure and its items. Validate one institute scope and correct effective applicability.
2. After approved admission/enrollment, establish a student fee account; assess itemized student charges with immutable source references.
3. Authorized cashier opens a cash drawer session when accepting cash.
4. Record a payment, validate amount/method/references and allocate against eligible unpaid charges; support any positive partial amount within permitted limits.
5. Post payment and allocations atomically, write ledger entries, issue a uniquely numbered receipt, and record cash movement when cash is used.
6. If outstanding remains, set/update the **next due date manually or under approved policy** and preserve due-date change history. Do not create fixed installments.
7. Repeat valid payments until outstanding is zero; close drawer only after reconciling expected versus actual cash.
8. Waiver: request -> approval -> bounded allocation -> ledger posting and balance recalculation.
9. Refund: request -> verify refundable source -> approve/reject -> pay -> ledger and cash/bank records.
10. Reversal: request -> approve -> execute once -> compensating ledger and cash records; preserve original payment/receipt history.

## Failure handling
Any failed constraint, duplicate idempotency key, permission failure, mismatched institute or over-allocation must reject the whole transactional operation. Never delete posted history to conceal corrections.

**Status:** workflow proposal only; no payment service, migration, UI or tests in this phase.
