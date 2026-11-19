-- Safe upgrade for installations whose fee_due_updates.change_source lacks WAIVER/ADJUSTMENT.
-- Inspect SHOW COLUMNS FROM fee_due_updates LIKE 'change_source' before applying.
-- Back up first; MySQL DDL implicitly commits. Do not run on fresh schema or twice.
ALTER TABLE fee_due_updates
  MODIFY COLUMN change_source ENUM('PAYMENT','MANUAL','POLICY','SETTLEMENT','REVERSAL','WAIVER','ADJUSTMENT') NOT NULL;
