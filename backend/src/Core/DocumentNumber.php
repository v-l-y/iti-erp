<?php
declare(strict_types=1);

/**
 * Server-issued, gap-free document numbers for records that exist only in the ERP: payments (PAY-000001),
 * adjustments, waivers, refunds, reversals, admissions (APP/...) and fee receipts (RCT/...).
 *
 * Numbering is per institute and per series. Call inside the transaction that inserts the record: the institute
 * row lock serialises numbering, and a rolled-back transaction gives its number back, so the series has no gaps.
 * Numbers typed by hand before this change do not match the issued pattern and are ignored.
 *
 * Receipt numbers used to be copied from the institute's printed receipt books. They are now issued here; the
 * printed book number can still be recorded beside them as an optional cross-reference.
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

    /**
     * Application numbers: APP/{last 4 of the MIS code}/{session year}/{5-digit serial}. A year that already has
     * old APP/{year}/numbers continues from the highest of either shape, so old registers never collide or restart.
     */
    public static function nextApplicationNumber(PDO $pdo, int $instituteId, int $sessionYear): string
    {
        if (!$pdo->inTransaction()) {
            throw new LogicException('Application numbers must be issued inside the inserting transaction.');
        }
        $lock = $pdo->prepare('SELECT mis_code FROM institutes WHERE id = ? FOR UPDATE');
        $lock->execute([$instituteId]);
        $misCode = $lock->fetchColumn();
        if (!is_string($misCode) || $misCode === '') {
            throw new LogicException("Institute {$instituteId} has no MIS code for application numbering.");
        }

        $mis4 = substr($misCode, -4);
        $year = (string) $sessionYear;
        $oldPrefix = "APP/{$year}/";
        $newPrefix = "APP/{$mis4}/{$year}/";

        // Locking reads, so the number never depends on the transaction's snapshot (REPEATABLE READ).
        $old = $pdo->prepare(
            'SELECT MAX(CAST(SUBSTRING(application_number, ?) AS UNSIGNED)) FROM admissions
             WHERE institute_id = ? AND application_number REGEXP ? FOR UPDATE'
        );
        $old->execute([strlen($oldPrefix) + 1, $instituteId, '^APP/' . preg_quote($year, '/') . '/[0-9]{5,}$']);
        $new = $pdo->prepare(
            'SELECT MAX(CAST(SUBSTRING(application_number, ?) AS UNSIGNED)) FROM admissions
             WHERE institute_id = ? AND application_number REGEXP ? FOR UPDATE'
        );
        $new->execute([
            strlen($newPrefix) + 1, $instituteId,
            '^APP/' . preg_quote($mis4, '/') . '/' . preg_quote($year, '/') . '/[0-9]{5,}$',
        ]);
        $serial = max((int) $old->fetchColumn(), (int) $new->fetchColumn()) + 1;
        return $newPrefix . str_pad((string) $serial, 5, '0', STR_PAD_LEFT);
    }

    /**
     * Receipt numbers: RCT/{last 4 of the MIS code}/{Indian FY}/{6-digit serial}. The serial restarts each financial
     * year (April–March) per institute. Call inside the payment transaction so a rollback returns the number.
     */
    public static function nextReceipt(PDO $pdo, int $instituteId, string $paymentDate): string
    {
        if (!$pdo->inTransaction()) {
            throw new LogicException('Receipt numbers must be issued inside the payment transaction.');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $paymentDate, new DateTimeZone('Asia/Kolkata'));
        if (!$date || $date->format('Y-m-d') !== $paymentDate) {
            throw new LogicException("Invalid payment date {$paymentDate} for receipt numbering.");
        }
        $year = (int) $date->format('Y');
        $startYear = (int) $date->format('n') >= 4 ? $year : $year - 1;
        $fy = $startYear . '-' . substr((string) ($startYear + 1), -2);

        $lock = $pdo->prepare('SELECT mis_code FROM institutes WHERE id = ? FOR UPDATE');
        $lock->execute([$instituteId]);
        $misCode = $lock->fetchColumn();
        if (!is_string($misCode) || $misCode === '') {
            throw new LogicException("Institute {$instituteId} has no MIS code for receipt numbering.");
        }
        $mis4 = substr($misCode, -4);
        $prefix = "RCT/{$mis4}/{$fy}/";

        // Locking read, so the number never depends on the transaction's snapshot (REPEATABLE READ).
        $last = $pdo->prepare(
            'SELECT MAX(CAST(SUBSTRING(receipt_number, ?) AS UNSIGNED)) FROM fee_receipts
             WHERE institute_id = ? AND receipt_number REGEXP ? FOR UPDATE'
        );
        $last->execute([
            strlen($prefix) + 1, $instituteId,
            '^RCT/' . preg_quote($mis4, '/') . '/' . preg_quote($fy, '/') . '/[0-9]{6,}$',
        ]);
        return $prefix . str_pad((string) (((int) $last->fetchColumn()) + 1), 6, '0', STR_PAD_LEFT);
    }
}
