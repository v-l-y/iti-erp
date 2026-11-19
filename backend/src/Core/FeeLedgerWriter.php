<?php
declare(strict_types=1);

final class FeeLedgerWriter
{
    public function __construct(private readonly PDO $db)
    {
    }

    public function post(int $instituteId, int $accountId, string $type, string $sourceType, int $sourceId, int $debit, int $credit, int $actor): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO student_fee_ledger_entries
             (institute_id, student_fee_account_id, entry_type, source_type, source_id, debit_amount, credit_amount, posted_at, posted_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), ?)'
        );
        $stmt->execute([$instituteId, $accountId, $type, $sourceType, $sourceId, Money::formatCents($debit), Money::formatCents($credit), $actor]);
    }
}
