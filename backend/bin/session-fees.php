<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/Core/bootstrap.php';
require_once __DIR__ . '/../src/Modules/Fees/FeeApi.php';

/**
 * Moves institutes from whole-course fee structures to DGT's fee per session. Run only from a trusted server terminal.
 *
 *   php backend/bin/session-fees.php --database=<name> [--sessions=2025,2026] [--apply]
 *
 * 1. Every affiliated trade of every active institute gets the DGT fee structure of each session, activated.
 * 2. A trainee of those sessions whose account still has the whole-course fee is raised to the DGT fee by a charge
 *    adjustment, with a waiver of the same amount, so no balance and no due date changes. The account then belongs to
 *    the session's structure; its fee lines, payments and receipts stay as they were posted.
 * 3. The whole-course structures that no account uses any more are deleted.
 *
 * Everything is one transaction: if one balance or due date would change, nothing is saved. Without --apply it is only
 * shown. A second run finds nothing to do.
 */
if (PHP_SAPI !== 'cli') {
    exit(2);
}
$options = getopt('', ['database:', 'sessions:', 'apply']);
$sessions = array_map('intval', explode(',', (string) ($options['sessions'] ?? '2025,2026')));
$pdo = Database::connection();
$database = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
if (($options['database'] ?? '') !== $database || min($sessions) < 2024) {
    fwrite(STDERR, "Usage: php backend/bin/session-fees.php --database=<name> [--sessions=2025,2026] [--apply]\nThe name must be the connected database. DGT session fees start with 2024.\n");
    exit(1);
}
sort($sessions);
$apply = isset($options['apply']);
echo "Target: {$database}; sessions: " . implode(', ', $sessions) . '; mode: ' . ($apply ? 'APPLY' : 'PREVIEW') . PHP_EOL;

$accounts = static fn(): array => $pdo->query('SELECT a.id, a.next_due_date, a.account_status,
        COALESCE((SELECT SUM(l.debit_amount - l.credit_amount) FROM student_fee_ledger_entries l WHERE l.student_fee_account_id = a.id AND l.institute_id = a.institute_id), 0) AS balance
     FROM student_fee_accounts a ORDER BY a.id FOR UPDATE')->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
$principals = $pdo->prepare("SELECT m.user_id FROM user_institute_roles m JOIN roles r ON r.id = m.role_id JOIN users u ON u.id = m.user_id
     WHERE m.institute_id = ? AND m.status = 'ACTIVE' AND r.code = 'PRINCIPAL' AND u.status = 'ACTIVE'");
$trades = $pdo->prepare("SELECT DISTINCT t.id, t.trade_name FROM trade_units u JOIN cts_trades t ON t.id = u.cts_trade_id
     WHERE u.institute_id = ? AND u.status = 'ACTIVE' AND u.affiliation_status = 'AFFILIATED' AND t.status = 'ACTIVE' ORDER BY t.trade_name");
$existing = $pdo->prepare('SELECT id FROM fee_structures WHERE institute_id = ? AND cts_trade_id = ? AND session_year = ? AND activated_at IS NOT NULL ORDER BY version_no DESC LIMIT 1');
$total = $pdo->prepare('SELECT SUM(amount) FROM fee_structure_items WHERE institute_id = ? AND fee_structure_id = ?');
$oldAccounts = $pdo->prepare('SELECT a.id, d.application_number, t.id AS trade_id, t.duration_months, y.session_year, a.account_status
     FROM student_fee_accounts a
     JOIN fee_structures f ON f.id = a.fee_structure_id AND f.institute_id = a.institute_id AND f.session_year IS NULL
     JOIN enrollments e ON e.id = a.enrollment_id AND e.institute_id = a.institute_id
     JOIN admissions d ON d.id = e.admission_id AND d.institute_id = e.institute_id
     JOIN batches b ON b.id = d.batch_id AND b.institute_id = d.institute_id
     JOIN itsu_register g ON g.id = b.itsu_register_id AND g.institute_id = b.institute_id
     JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
     JOIN cts_trades t ON t.id = u.cts_trade_id
     JOIN academic_intakes i ON i.id = b.academic_intake_id
     JOIN academic_sessions y ON y.id = i.academic_session_id
     WHERE a.institute_id = ? ORDER BY a.id');
$waiting = $pdo->prepare("SELECT (SELECT COUNT(*) FROM fee_waivers WHERE student_fee_account_id = ? AND status = 'PENDING')
     + (SELECT COUNT(*) FROM student_fee_charge_adjustments WHERE student_fee_account_id = ? AND status = 'PENDING')");
$charges = $pdo->prepare("SELECT c.id, c.amount
        + COALESCE((SELECT SUM(IF(d.adjustment_type = 'DEBIT', d.amount, -d.amount)) FROM student_fee_charge_adjustments d WHERE d.student_fee_charge_id = c.id AND d.status = 'APPROVED'), 0) AS charged,
        COALESCE((SELECT SUM(x.allocated_amount) FROM fee_payment_allocations x JOIN fee_payments p ON p.id = x.fee_payment_id AND p.status = 'POSTED' WHERE x.student_fee_charge_id = c.id), 0)
        + COALESCE((SELECT SUM(x.allocated_amount) FROM fee_waiver_allocations x JOIN fee_waivers w ON w.id = x.fee_waiver_id AND w.status = 'APPROVED' WHERE x.student_fee_charge_id = c.id), 0) AS settled
     FROM student_fee_charges c WHERE c.institute_id = ? AND c.student_fee_account_id = ? ORDER BY c.amount DESC, c.id");
$adjust = $pdo->prepare("INSERT INTO student_fee_charge_adjustments (institute_id, student_fee_account_id, student_fee_charge_id, adjustment_number, adjustment_type, amount, reason, status, requested_by, approved_by, approved_at)
     VALUES (?, ?, ?, ?, 'DEBIT', ?, ?, 'APPROVED', ?, ?, UTC_TIMESTAMP())");
$waive = $pdo->prepare("INSERT INTO fee_waivers (institute_id, student_fee_account_id, waiver_number, amount, reason, status, requested_by, approved_by, approved_at)
     VALUES (?, ?, ?, ?, ?, 'APPROVED', ?, ?, UTC_TIMESTAMP())");
$allocate = $pdo->prepare('INSERT INTO fee_waiver_allocations (institute_id, fee_waiver_id, student_fee_charge_id, student_fee_account_id, allocated_amount) VALUES (?, ?, ?, ?, ?)');
$wholeCourse = $pdo->prepare('SELECT f.id, f.structure_code, f.version_no, (SELECT COUNT(*) FROM student_fee_accounts a WHERE a.fee_structure_id = f.id) AS used
     FROM fee_structures f WHERE f.institute_id = ? AND f.session_year IS NULL ORDER BY f.id');
// An account and its charges name the same structure, so both change together; the check below proves they still agree.
$move = static function (int $instituteId, int $accountId, int $structureId) use ($pdo): void {
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    try {
        $pdo->prepare('UPDATE student_fee_charges SET fee_structure_id = ?, source_structure_item_id = NULL WHERE institute_id = ? AND student_fee_account_id = ?')
            ->execute([$structureId, $instituteId, $accountId]);
        $pdo->prepare('UPDATE student_fee_accounts SET fee_structure_id = ? WHERE institute_id = ? AND id = ?')->execute([$structureId, $instituteId, $accountId]);
    } finally {
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    }
};
$ledger = new FeeLedgerWriter($pdo);
$audit = new AuditLogger($pdo);

$pdo->beginTransaction();
try {
    $before = $accounts();
    $raised = 0;
    foreach ($pdo->query("SELECT id, official_name FROM institutes WHERE status = 'ACTIVE' ORDER BY id")->fetchAll() as $institute) {
        $instituteId = (int) $institute['id'];
        echo PHP_EOL . $institute['official_name'] . PHP_EOL;
        $principals->execute([$instituteId]);
        $actors = $principals->fetchAll(PDO::FETCH_COLUMN);
        if (count($actors) !== 1) throw new RuntimeException('This institute needs exactly one active Principal, in whose name the entries are made.');
        $actor = (int) $actors[0];
        $trades->execute([$instituteId]);
        $yearly = $structures = [];
        foreach ($trades->fetchAll() as $trade) {
            foreach ($sessions as $year) {
                $existing->execute([$instituteId, $trade['id'], $year]);
                $structureId = (int) $existing->fetchColumn();
                $note = 'already there';
                if (!$structureId) {
                    $structureId = FeeApi::addSessionStructure($pdo, $instituteId, (int) $trade['id'], $year, [], $actor)['id'];
                    FeeApi::activateSessionStructure($pdo, $instituteId, $structureId, $actor);
                    $audit->record($actor, null, $instituteId, 'FEE_STRUCTURE_ACTIVATED', 'SUCCESS', 'fee_structure', $structureId);
                    $note = 'added';
                }
                $total->execute([$instituteId, $structureId]);
                $structures[$trade['id']][$year] = $structureId;
                $yearly[$trade['id']][$year] = Money::parseCents((string) $total->fetchColumn());
                echo "  {$trade['trade_name']} {$year}: " . Money::formatCents($yearly[$trade['id']][$year]) . " a year, {$note}" . PHP_EOL;
            }
        }
        $oldAccounts->execute([$instituteId]);
        foreach ($oldAccounts->fetchAll() as $account) {
            $id = (int) $account['id'];
            $label = "  {$account['application_number']}: ";
            $year = (int) $account['session_year'];
            $months = (int) $account['duration_months'];
            if (!isset($yearly[$account['trade_id']][$year]) || $months < 12 || $months % 12) {
                echo "{$label}left as it is (session {$year}, {$months} months)" . PHP_EOL;
                continue;
            }
            $waiting->execute([$id, $id]);
            if ($account['account_status'] !== 'OPEN' || (int) $waiting->fetchColumn() > 0) {
                throw new RuntimeException("{$account['application_number']}: the account is closed or has a request waiting for approval. Settle it first.");
            }
            $charges->execute([$instituteId, $id]);
            $rows = $charges->fetchAll();
            $charged = array_sum(array_map(static fn(array $row): int => (int) Money::parseSignedCents((string) $row['charged']), $rows));
            $target = $yearly[$account['trade_id']][$year] * intdiv($months, 12);
            $raise = $target - $charged;
            if ($raise <= 0) {
                echo "{$label}fee " . Money::formatCents($charged) . ', nothing to raise' . PHP_EOL;
                $move($instituteId, $id, $structures[$account['trade_id']][$year]);
                continue;
            }
            // The largest charge is the training fee. It must not be overpaid, so the waiver fits on what was just added.
            $charge = $rows[0];
            if (Money::parseSignedCents((string) $charge['settled']) > Money::parseSignedCents((string) $charge['charged'])) {
                throw new RuntimeException("{$account['application_number']}: the training fee is overpaid. Settle it first.");
            }
            $amount = Money::formatCents($raise);
            $session = $year . '-' . ($year + 1);
            $adjust->execute([$instituteId, $id, $charge['id'], DocumentNumber::next($pdo, $instituteId, 'ADJ'), $amount,
                "DGT fee of session {$session}: course fee " . Money::formatCents($charged) . ' raised to ' . Money::formatCents($target) . '.', $actor, $actor]);
            $adjustmentId = (int) $pdo->lastInsertId();
            $ledger->post($instituteId, $id, 'ADJUSTMENT', 'ADJUSTMENT', $adjustmentId, $raise, 0, $actor);
            $audit->record($actor, null, $instituteId, 'FEE_ADJUSTMENT_APPROVED', 'SUCCESS', 'fee_adjustment', $adjustmentId);
            $waive->execute([$instituteId, $id, DocumentNumber::next($pdo, $instituteId, 'WVR'), $amount,
                "Rise to the DGT fee of session {$session} waived, so the balance stays the same.", $actor, $actor]);
            $waiverId = (int) $pdo->lastInsertId();
            $allocate->execute([$instituteId, $waiverId, $charge['id'], $id, $amount]);
            $ledger->post($instituteId, $id, 'WAIVER', 'WAIVER', $waiverId, 0, $raise, $actor);
            $audit->record($actor, null, $instituteId, 'FEE_WAIVER_APPROVED', 'SUCCESS', 'fee_waiver', $waiverId);
            $move($instituteId, $id, $structures[$account['trade_id']][$year]);
            $raised++;
            echo "{$label}fee " . Money::formatCents($charged) . ' to ' . Money::formatCents($target) . ", waiver {$amount}, balance {$before[$id]['balance']}" . PHP_EOL;
        }
        $wholeCourse->execute([$instituteId]);
        foreach ($wholeCourse->fetchAll() as $old) {
            $name = "  Old structure {$old['structure_code']} v{$old['version_no']}: ";
            if ((int) $old['used'] > 0) {
                echo "{$name}kept, {$old['used']} accounts use it" . PHP_EOL;
                continue;
            }
            $pdo->prepare('DELETE FROM fee_structure_items WHERE institute_id = ? AND fee_structure_id = ?')->execute([$instituteId, $old['id']]);
            $pdo->prepare('DELETE FROM fee_structures WHERE institute_id = ? AND id = ?')->execute([$instituteId, $old['id']]);
            $audit->record($actor, null, $instituteId, 'FEE_STRUCTURE_DELETED', 'SUCCESS', 'fee_structure', (int) $old['id']);
            echo "{$name}deleted" . PHP_EOL;
        }
    }
    $broken = $pdo->query('SELECT (SELECT COUNT(*) FROM student_fee_charges c JOIN student_fee_accounts a ON a.id = c.student_fee_account_id WHERE a.fee_structure_id <> c.fee_structure_id)
        + (SELECT COUNT(*) FROM student_fee_accounts a LEFT JOIN fee_structures f ON f.id = a.fee_structure_id AND f.institute_id = a.institute_id WHERE f.id IS NULL)')->fetchColumn();
    if ((int) $broken !== 0) throw new RuntimeException('An account and its fee structure would not agree. Nothing was saved.');
    if ($accounts() !== $before) throw new RuntimeException('A balance or due date would change. Nothing was saved.');
    echo PHP_EOL . "Trainees raised: {$raised}. Balances and due dates of all " . count($before) . ' accounts are the same; total balance '
        . Money::formatCents(array_sum(array_map(static fn(array $row): int => (int) Money::parseSignedCents((string) $row['balance']), $before))) . '.' . PHP_EOL;
    if ($apply) {
        $pdo->commit();
        echo 'Saved.' . PHP_EOL;
    } else {
        $pdo->rollBack();
        echo 'Preview only; nothing was saved.' . PHP_EOL;
    }
} catch (Throwable $error) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    fwrite(STDERR, 'Stopped, nothing was saved: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
