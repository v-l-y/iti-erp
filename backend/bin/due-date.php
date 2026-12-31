<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/Core/bootstrap.php';
require_once __DIR__ . '/../src/Modules/Fees/FeeApi.php';

/**
 * Gives every open fee account of an institute that still has a balance the same next due date. Run only from a trusted
 * server terminal.
 *
 *   php backend/bin/due-date.php --database=<name> --institute=<MIS code> --date=<YYYY-MM-DD> [--apply]
 *
 * The same rules and the same history entry as "Change due date" on the Fees page. A paid account has no due date and stays
 * so. All in one transaction; without --apply it is only shown.
 */
if (PHP_SAPI !== 'cli') {
    exit(2);
}
$options = getopt('', ['database:', 'institute:', 'date:', 'apply']);
$pdo = Database::connection();
$database = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
$date = $options['date'] ?? '';
if (($options['database'] ?? '') !== $database || !isset($options['institute']) || !DateValue::isValid($date)) {
    echo "Usage: php backend/bin/due-date.php --database=<name> --institute=<MIS code> --date=<YYYY-MM-DD> [--apply]\n";
    exit(1);
}
$apply = isset($options['apply']);
echo "Target: {$database}; due date: {$date}; mode: " . ($apply ? 'APPLY' : 'PREVIEW') . PHP_EOL;
$pdo->beginTransaction();
try {
    $principal = $pdo->prepare("SELECT m.institute_id, m.user_id FROM user_institute_roles m JOIN roles r ON r.id = m.role_id JOIN users u ON u.id = m.user_id
         JOIN institutes i ON i.id = m.institute_id WHERE i.mis_code = ? AND m.status = 'ACTIVE' AND r.code = 'PRINCIPAL' AND u.status = 'ACTIVE'");
    $principal->execute([$options['institute']]);
    $principal = $principal->fetchAll();
    if (count($principal) !== 1) throw new RuntimeException('The institute needs exactly one active Principal, in whose name the change is recorded.');
    $instituteId = (int) $principal[0]['institute_id'];
    $actor = (int) $principal[0]['user_id'];
    $accounts = $pdo->prepare("SELECT a.id, a.next_due_date, d.application_number, s.full_name,
             (SELECT SUM(l.debit_amount - l.credit_amount) FROM student_fee_ledger_entries l WHERE l.student_fee_account_id = a.id) AS balance
         FROM student_fee_accounts a JOIN enrollments e ON e.id = a.enrollment_id JOIN admissions d ON d.id = e.admission_id JOIN students s ON s.id = d.student_id
         WHERE a.institute_id = ? AND a.account_status = 'OPEN' ORDER BY a.id FOR UPDATE");
    $accounts->execute([$instituteId]);
    $audit = new AuditLogger($pdo);
    $changed = 0;
    foreach ($accounts->fetchAll() as $account) {
        $label = "  {$account['application_number']} {$account['full_name']}: balance {$account['balance']}, ";
        if (Money::parseSignedCents((string) $account['balance']) <= 0) {
            echo "{$label}no due date needed" . PHP_EOL;
            continue;
        }
        if ($account['next_due_date'] === $date) {
            echo "{$label}{$date} stays" . PHP_EOL;
            continue;
        }
        FeePosting::assertDueDateAllowed($pdo, $instituteId, (int) $account['id'], $date, $account['next_due_date']);
        $pdo->prepare('UPDATE student_fee_accounts SET next_due_date = ? WHERE id = ? AND institute_id = ?')->execute([$date, $account['id'], $instituteId]);
        $pdo->prepare("INSERT INTO fee_due_updates (institute_id, student_fee_account_id, previous_due_date, next_due_date, change_source, reason, updated_by)
             VALUES (?, ?, ?, ?, 'MANUAL', 'Same due date for all trainees', ?)")->execute([$instituteId, $account['id'], $account['next_due_date'], $date, $actor]);
        $audit->record($actor, null, $instituteId, 'DUE_DATE_CHANGED', 'SUCCESS', 'fee_account', (int) $account['id']);
        $changed++;
        echo "{$label}" . ($account['next_due_date'] ?? 'none') . " -> {$date}" . PHP_EOL;
    }
    echo "Due dates changed: {$changed}." . PHP_EOL;
    if ($apply) $pdo->commit(); else $pdo->rollBack();
    echo $apply ? "Saved.\n" : "Preview only; nothing was saved.\n";
} catch (Throwable $error) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    echo 'Stopped, nothing was saved: ' . $error->getMessage() . PHP_EOL;
    exit(1);
}
