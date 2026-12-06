<?php
declare(strict_types=1);

/**
 * Server-issued, gap-free document numbers for fee records that exist only in the ERP
 * (payments, adjustments, waivers, refunds, reversals): PAY-000001, ADJ-000001, ...
 *
 * Numbering is per institute and per series. Call inside the transaction that inserts the record: the institute
 * row lock serialises numbering (the same lock nextApplicationNumber uses for admissions), and a rolled-back
 * transaction gives its number back, so the series has no gaps. Numbers typed by hand before this change do not
 * match the prefix pattern and are ignored.
 *
 * Receipt numbers are not issued here: they are copied from the institute's printed receipt books.
 */
final class DocumentNumber
{
    /** @var array<string, array{0: string, 1: string}> series prefix => [table, column] (fixed, never from a request) */
    private const SERIES = [
        'PAY' => ['fee_payments', 'payment_number'],
        'ADJ' => ['student_fee_charge_adjustments', 'adjustment_number'],
        'WVR' => ['fee_waivers', 'waiver_number'],
        'RFD' => ['fee_refunds', 'refund_number'],
        'REV' => ['fee_payment_reversals', 'reversal_number'],
    ];
    private const DIGITS = 6;

    public static function next(PDO $pdo, int $instituteId, string $series): string
    {
        if (!isset(self::SERIES[$series])) {
            throw new LogicException("Unknown document number series {$series}.");
        }
        if (!$pdo->inTransaction()) {
            throw new LogicException('Document numbers must be issued inside the inserting transaction.');
        }
        [$table, $column] = self::SERIES[$series];
        $pdo->prepare('SELECT id FROM institutes WHERE id = ? FOR UPDATE')->execute([$instituteId]);
        $prefix = $series . '-';
        // Only numbers of the exact issued shape count, so a hand-typed "PAY-2026/7" cannot derail the series.
        // FOR UPDATE makes this a locking read: it sees the latest committed rows, not the snapshot an earlier plain
        // SELECT in this transaction fixed before the institute lock was granted (REPEATABLE READ).
        $last = $pdo->prepare(
            "SELECT MAX(CAST(SUBSTRING({$column}, ?) AS UNSIGNED)) FROM {$table}
             WHERE institute_id = ? AND {$column} REGEXP ? FOR UPDATE"
        );
        $last->execute([strlen($prefix) + 1, $instituteId, '^' . $series . '-[0-9]+$']);
        return $prefix . str_pad((string) (((int) $last->fetchColumn()) + 1), self::DIGITS, '0', STR_PAD_LEFT);
    }
}
