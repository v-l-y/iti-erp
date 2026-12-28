<?php
declare(strict_types=1);

/**
 * Server-issued, gap-free document numbers for records that exist only in the ERP:
 * payments (PAY/{MIS}/{000001}), adjustments, waivers, refunds, reversals, extra charges, admissions (APP/{MIS}/...)
 * and fee receipts (RCT/{MIS}/...). The full MIS code is the institute's globally unique, read-only code,
 * so a number never collides with another institute's number in this multi-institute database.
 *
 * Numbering is per institute and per series. Call inside the transaction that inserts the record: the institute
 * row lock serialises numbering, and a rolled-back transaction gives its number back, so the series has no gaps.
 * Numbers typed by hand or issued in the older short shapes (PAY-000001, APP/{MIS4}/..., RCT/{MIS4}/...) are
 * read only to continue their serial; new numbers always use the full MIS code.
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
        'EXT' => ['fee_extra_charges', 'extra_charge_number'],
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
        $misCode = self::lockMisCode($pdo, $instituteId, $series);
        $prefix = $series . '/' . $misCode . '/';
        $legacyPrefix = $series . '-';
        // Only numbers of the exact issued shapes count, so a hand-typed "PAY-2026/7" cannot derail the series.
        $serial = max(
            self::lastSerial($pdo, $table, $column, $instituteId, $prefix, '[0-9]+'),
            self::lastSerial($pdo, $table, $column, $instituteId, $legacyPrefix, '[0-9]+')
        );
        return self::firstFree($pdo, $table, $column, $instituteId, $prefix, $serial, self::DIGITS);
    }

    /**
     * Application numbers: APP/{full MIS code}/{session year}/{5-digit serial}. A year that already has old
     * APP/{last 4 of MIS code}/{year}/... or APP/{year}/... numbers continues from the highest serial of every
     * shape for this institute, so old registers never collide or restart.
     */
    public static function nextApplicationNumber(PDO $pdo, int $instituteId, int $sessionYear): string
    {
        if (!$pdo->inTransaction()) {
            throw new LogicException('Application numbers must be issued inside the inserting transaction.');
        }
        $misCode = self::lockMisCode($pdo, $instituteId, 'application');
        $mis4 = substr($misCode, -4);
        $year = (string) $sessionYear;
        $prefix = "APP/{$misCode}/{$year}/";

        $serial = self::lastSerial($pdo, 'admissions', 'application_number', $instituteId, $prefix, '[0-9]{5,}');
        $serial = max(
            $serial,
            self::lastSerial($pdo, 'admissions', 'application_number', $instituteId, "APP/{$mis4}/{$year}/", '[0-9]{5,}'),
            self::lastSerial($pdo, 'admissions', 'application_number', $instituteId, "APP/{$year}/", '[0-9]{5,}')
        );
        return self::firstFree($pdo, 'admissions', 'application_number', $instituteId, $prefix, $serial, 5);
    }

    /**
     * Receipt numbers: RCT/{full MIS code}/{Indian FY}/{6-digit serial}. The serial restarts each financial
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

        $misCode = self::lockMisCode($pdo, $instituteId, 'receipt');
        $mis4 = substr($misCode, -4);
        $prefix = "RCT/{$misCode}/{$fy}/";

        $serial = max(
            self::lastSerial($pdo, 'fee_receipts', 'receipt_number', $instituteId, $prefix, '[0-9]{6,}'),
            self::lastSerial($pdo, 'fee_receipts', 'receipt_number', $instituteId, "RCT/{$mis4}/{$fy}/", '[0-9]{6,}')
        );
        return self::firstFree($pdo, 'fee_receipts', 'receipt_number', $instituteId, $prefix, $serial, 6);
    }

    /** Lock the institute row and read its globally unique, read-only MIS code. */
    private static function lockMisCode(PDO $pdo, int $instituteId, string $purpose): string
    {
        $lock = $pdo->prepare('SELECT mis_code FROM institutes WHERE id = ? FOR UPDATE');
        $lock->execute([$instituteId]);
        $misCode = $lock->fetchColumn();
        if (!is_string($misCode) || $misCode === '') {
            throw new LogicException("Institute {$instituteId} has no MIS code for {$purpose} numbering.");
        }
        return $misCode;
    }

    /**
     * The first number after the given serial that no record has yet. The serial comes from the transaction's snapshot
     * (REPEATABLE READ), which can miss numbers committed just before the institute lock was granted. The locking read
     * of each candidate sees them, and locks that one number instead of every record of the institute.
     */
    private static function firstFree(
        PDO $pdo,
        string $table,
        string $column,
        int $instituteId,
        string $prefix,
        int $lastSerial,
        int $digits
    ): string {
        $taken = $pdo->prepare("SELECT 1 FROM {$table} WHERE institute_id = ? AND {$column} = ? FOR UPDATE");
        do {
            $number = $prefix . str_pad((string) ++$lastSerial, $digits, '0', STR_PAD_LEFT);
            $taken->execute([$instituteId, $number]);
        } while ($taken->fetchColumn() !== false);
        return $number;
    }

    /**
     * Highest serial after the given exact prefix among this institute's rows. A plain read: locking all these rows
     * deadlocks with the payments, results and decisions being saved for other trainees at the same moment.
     */
    private static function lastSerial(
        PDO $pdo,
        string $table,
        string $column,
        int $instituteId,
        string $prefix,
        string $serialPattern
    ): int {
        $statement = $pdo->prepare(
            "SELECT MAX(CAST(SUBSTRING({$column}, ?) AS UNSIGNED)) FROM {$table}
             WHERE institute_id = ? AND {$column} REGEXP ?"
        );
        $statement->execute([
            strlen($prefix) + 1,
            $instituteId,
            '^' . preg_quote($prefix, '/') . $serialPattern . '$',
        ]);
        return (int) $statement->fetchColumn();
    }
}
