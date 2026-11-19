-- Non-destructive payment retry metadata upgrade.
-- Back up and confirm indexes before running; existing payments retain NULL metadata.
-- Legacy payments without a fingerprint deliberately keep conflict-on-retry behavior.
ALTER TABLE fee_payments
  ADD COLUMN request_fingerprint CHAR(64) NULL AFTER idempotency_key,
  ADD COLUMN posting_balance DECIMAL(12,2) NULL AFTER request_fingerprint;
