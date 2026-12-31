<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/Core/bootstrap.php';
require_once __DIR__ . '/../src/Modules/Fees/FeeBooks.php';

/**
 * Corrects payment dates from the institute's printed receipt book. Run only from a trusted server terminal.
 *
 *   php backend/bin/receipt-dates.php --database=<name> --institute=<MIS code> --file=<csv> [--apply]
 *
 * Each line of the file is "receipt book number,YYYY-MM-DD". The payment, its ledger entry and its receipt move to that day
 * (India) and keep their time of day, as for a payment entered with an earlier date. Numbers, amounts, balances and due
 * dates stay. If one line does not fit, nothing is saved. Without --apply it is only shown.
 */
if (PHP_SAPI !== 'cli') {
    exit(2);
}
$options = getopt('', ['database:', 'institute:', 'file:', 'apply']);
$pdo = Database::connection();
$database = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
if (($options['database'] ?? '') !== $database || !isset($options['institute'], $options['file']) || !is_file($options['file'])) {
    echo "Usage: php backend/bin/receipt-dates.php --database=<name> --institute=<MIS code> --file=<csv> [--apply]\n";
    exit(1);
}
$apply = isset($options['apply']);
echo "Target: {$database}; mode: " . ($apply ? 'APPLY' : 'PREVIEW') . PHP_EOL;
$pdo->beginTransaction();
try {
    $principal = $pdo->prepare("SELECT m.institute_id, m.user_id FROM user_institute_roles m JOIN roles r ON r.id = m.role_id JOIN users u ON u.id = m.user_id
         JOIN institutes i ON i.id = m.institute_id WHERE i.mis_code = ? AND m.status = 'ACTIVE' AND r.code = 'PRINCIPAL' AND u.status = 'ACTIVE'");
    $principal->execute([$options['institute']]);
    $principal = $principal->fetchAll();
    if (count($principal) !== 1) throw new RuntimeException('The institute needs exactly one active Principal, in whose name the change is recorded.');
    ['institute_id' => $instituteId, 'user_id' => $actor] = $principal[0];
    $balances = static fn(): array => $pdo->query('SELECT a.id, a.next_due_date, (SELECT SUM(l.debit_amount - l.credit_amount) FROM student_fee_ledger_entries l
         WHERE l.student_fee_account_id = a.id) AS balance FROM student_fee_accounts a ORDER BY a.id FOR UPDATE')->fetchAll();
    $before = $balances();
    $receipt = $pdo->prepare("SELECT r.id, r.payment_id, r.receipt_number, r.status, p.payment_date, DATE(p.payment_date + INTERVAL 330 MINUTE) AS paid_on, s.full_name,
             LEAST(d.admitted_on, DATE(a.created_at + INTERVAL 330 MINUTE)) AS earliest
         FROM fee_receipts r JOIN fee_payments p ON p.id = r.payment_id JOIN student_fee_accounts a ON a.id = r.student_fee_account_id
         JOIN enrollments e ON e.id = a.enrollment_id JOIN admissions d ON d.id = e.admission_id JOIN students s ON s.id = d.student_id
         WHERE r.institute_id = ? AND r.receipt_book_number = ? FOR UPDATE");
    $audit = new AuditLogger($pdo);
    $today = DateValue::todayIst();
    $closedTo = FeeBooks::closedTo($pdo, (int) $instituteId, true);
    $problems = $seen = [];
    $changed = 0;
    foreach (file($options['file'], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        [$book, $date] = array_map('trim', explode(',', $line . ','));
        $receipt->execute([$instituteId, $book]);
        $rows = $receipt->fetchAll();
        $row = $rows[0] ?? null;
        $problem = match (true) {
            $book === '' || !DateValue::isValid($date) => 'the line needs a receipt book number and a date',
            isset($seen[$book]) => 'the number is in the file twice',
            count($rows) !== 1 => count($rows) . ' receipts have this number',
            $row['status'] !== 'ISSUED' => 'the receipt is void',
            $date > $today => 'the date is in the future',
            $closedTo !== null && min($date, $row['paid_on']) <= $closedTo => "the fee months up to {$closedTo} are closed",
            $date < $row['earliest'] => "{$row['full_name']}, {$row['receipt_number']}: {$date} is before the admission ({$row['earliest']})",
            default => null,
        };
        $seen[$book] = true;
        if ($problem !== null) {
            $problems[] = $problem;
            echo "  Book {$book}: NOT POSSIBLE, {$problem}" . PHP_EOL;
            continue;
        }
        echo "  Book {$book}: {$row['receipt_number']} {$row['full_name']} {$row['paid_on']}" . ($row['paid_on'] === $date ? ' stays' : " -> {$date}") . PHP_EOL;
        if ($row['paid_on'] === $date) continue;
        $india = new DateTimeZone('Asia/Kolkata');
        $time = (new DateTimeImmutable($row['payment_date'], new DateTimeZone('UTC')))->setTimezone($india)->format('H:i:s');
        $at = (new DateTimeImmutable("{$date} {$time}", $india))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $pdo->prepare('UPDATE fee_payments SET payment_date = ? WHERE id = ? AND institute_id = ?')->execute([$at, $row['payment_id'], $instituteId]);
        $pdo->prepare('UPDATE fee_receipts SET issued_at = ? WHERE id = ? AND institute_id = ?')->execute([$at, $row['id'], $instituteId]);
        $entry = $pdo->prepare("UPDATE student_fee_ledger_entries SET posted_at = ? WHERE institute_id = ? AND entry_type = 'PAYMENT' AND source_type = 'PAYMENT' AND source_id = ?");
        $entry->execute([$at, $instituteId, $row['payment_id']]);
        if ($entry->rowCount() !== 1) throw new RuntimeException("{$row['receipt_number']}: the payment does not have one ledger entry.");
        $audit->record((int) $actor, null, (int) $instituteId, 'FEE_PAYMENT_DATE_CORRECTED', 'SUCCESS', 'fee_payment', (int) $row['payment_id']);
        $changed++;
    }
    if ($balances() !== $before) throw new RuntimeException('A balance or due date would change.');
    echo "Dates changed: {$changed}. Not possible: " . count($problems) . '. Balances and due dates of all ' . count($before) . ' accounts are the same.' . PHP_EOL;
    if ($apply && $problems) throw new RuntimeException('Some lines do not fit.');
    if ($apply) $pdo->commit(); else $pdo->rollBack();
    echo $apply ? "Saved.\n" : "Preview only; nothing was saved.\n";
} catch (Throwable $error) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    echo 'Stopped, nothing was saved: ' . $error->getMessage() . PHP_EOL;
    exit(1);
}
