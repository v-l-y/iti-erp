<?php
declare(strict_types=1);

// Fee integrity upgrade:
//   - adds fee_refund_allocations (paid refunds allocated to charges so charge remaining always
//     reconciles to the ledger balance),
//   - adds the fee_refunds tenant key needed by the allocation foreign key,
//   - adds the fee_payments (institute_id, payment_method, reference_number) lookup index,
//   - backfills PAID refunds that have no allocation yet, oldest charge/negative remaining first.
// Additive and idempotent; safe to preview and re-run.
//   php backend/bin/upgrade-fee-integrity.php --database=<name> [--apply]
if (PHP_SAPI !== 'cli') exit(2);
require_once __DIR__ . '/../src/Core/bootstrap.php';

try {
    $apply = false;
    $target = null;
    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '--apply') $apply = true;
        elseif (preg_match('/^--database=([A-Za-z0-9_]+)$/D', $arg, $m)) $target = $m[1];
        else throw new InvalidArgumentException('Use --database=<name> [--apply].');
    }
    if (!in_array(ApiConfig::get('DB_HOST'), ['127.0.0.1', 'localhost', '::1'], true)) {
        throw new RuntimeException('This upgrade supports local databases only.');
    }
    $db = Database::connection();
    $database = $db->query('SELECT DATABASE()')->fetchColumn();
    echo "Target: {$database}; mode: ", $apply ? 'APPLY' : 'PREVIEW', PHP_EOL;
    if ($apply && $target !== $database) throw new RuntimeException('Apply requires --database matching the configured database. Back up first.');

    $tableExists = static function (string $table) use ($db): bool {
        $stmt = $db->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
        $stmt->execute([$table]);
        return (bool) $stmt->fetchColumn();
    };
    $indexColumns = static function (string $table, string $name) use ($db): array {
        $stmt = $db->prepare(
            'SELECT COLUMN_NAME FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? ORDER BY SEQ_IN_INDEX'
        );
        $stmt->execute([$table, $name]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    };
    $hasAnyIndexOn = static function (string $table, array $columns) use ($db): bool {
        $stmt = $db->prepare(
            'SELECT INDEX_NAME, COLUMN_NAME FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY INDEX_NAME, SEQ_IN_INDEX'
        );
        $stmt->execute([$table]);
        $byIndex = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $byIndex[$row['INDEX_NAME']][] = $row['COLUMN_NAME'];
        foreach ($byIndex as $indexed) {
            if ($indexed === $columns) return true;
        }
        return false;
    };

    $statements = [];
    if (!$hasAnyIndexOn('fee_refunds', ['institute_id', 'id', 'student_fee_account_id'])) {
        $statements[] = 'ALTER TABLE fee_refunds ADD UNIQUE KEY uq_fee_refunds_account_tenant (institute_id, id, student_fee_account_id)';
    }
    if (!$tableExists('fee_refund_allocations')) {
        $statements[] = "CREATE TABLE fee_refund_allocations (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    fee_refund_id BIGINT UNSIGNED NOT NULL,
    student_fee_charge_id BIGINT UNSIGNED NOT NULL,
    student_fee_account_id BIGINT UNSIGNED NOT NULL,
    allocated_amount DECIMAL(12,2) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_refund_allocation (fee_refund_id, student_fee_charge_id),
    KEY idx_refund_alloc_refund (institute_id, fee_refund_id, student_fee_account_id),
    KEY idx_refund_alloc_charge (institute_id, student_fee_charge_id, student_fee_account_id),
    KEY idx_refund_alloc_account (institute_id, student_fee_account_id),
    CONSTRAINT fk_refund_alloc_refund FOREIGN KEY (institute_id, fee_refund_id, student_fee_account_id) REFERENCES fee_refunds(institute_id, id, student_fee_account_id) ON DELETE RESTRICT,
    CONSTRAINT fk_refund_alloc_charge FOREIGN KEY (institute_id, student_fee_charge_id, student_fee_account_id) REFERENCES student_fee_charges(institute_id, id, student_fee_account_id) ON DELETE RESTRICT,
    CONSTRAINT fk_refund_alloc_account FOREIGN KEY (institute_id, student_fee_account_id) REFERENCES student_fee_accounts(institute_id, id) ON DELETE RESTRICT,
    CONSTRAINT chk_refund_allocation CHECK (allocated_amount > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
    }
    if (!$hasAnyIndexOn('fee_payments', ['institute_id', 'payment_method', 'reference_number'])) {
        $statements[] = 'ALTER TABLE fee_payments ADD KEY idx_fee_payment_reference (institute_id, payment_method, reference_number)';
    }

    // Count paid refunds with no allocation row yet (all PAID refunds when the table does not exist).
    $unallocated = $tableExists('fee_refund_allocations')
        ? (int) $db->query(
            "SELECT COUNT(*) FROM fee_refunds r WHERE r.status = 'PAID'
               AND NOT EXISTS (SELECT 1 FROM fee_refund_allocations a WHERE a.fee_refund_id = r.id)"
        )->fetchColumn()
        : (int) $db->query("SELECT COUNT(*) FROM fee_refunds WHERE status = 'PAID'")->fetchColumn();

    foreach ($statements as $sql) echo $sql, ";\n";
    echo "Backfill: {$unallocated} paid refund(s) need charge allocation rows.\n";
    if ($statements === [] && $unallocated === 0) {
        echo "Nothing to do.\n";
    } elseif (!$apply) {
        echo "Preview only; no changes made.\n";
    } else {
        foreach ($statements as $sql) $db->exec($sql);

        if ($unallocated > 0) {
            $refunds = $db->query(
                "SELECT r.id, r.institute_id, r.student_fee_account_id, r.amount
                 FROM fee_refunds r
                 WHERE r.status = 'PAID'
                   AND NOT EXISTS (SELECT 1 FROM fee_refund_allocations a WHERE a.fee_refund_id = r.id)
                 ORDER BY r.institute_id, r.student_fee_account_id, r.refunded_at, r.id"
            )->fetchAll(PDO::FETCH_ASSOC);
            $lockAccount = $db->prepare('SELECT id FROM student_fee_accounts WHERE id = ? AND institute_id = ? FOR UPDATE');
            $loadCharges = $db->prepare(
                "SELECT c.id, c.amount,
                    COALESCE((SELECT SUM(pa.allocated_amount) FROM fee_payment_allocations pa JOIN fee_payments p
                        ON p.id = pa.fee_payment_id AND p.institute_id = pa.institute_id AND p.status = 'POSTED'
                        WHERE pa.institute_id = c.institute_id AND pa.student_fee_charge_id = c.id), 0) AS paid,
                    COALESCE((SELECT SUM(wa.allocated_amount) FROM fee_waiver_allocations wa JOIN fee_waivers w
                        ON w.id = wa.fee_waiver_id AND w.institute_id = wa.institute_id AND w.status = 'APPROVED'
                        WHERE wa.institute_id = c.institute_id AND wa.student_fee_charge_id = c.id), 0) AS waived,
                    COALESCE((SELECT SUM(CASE WHEN ad.adjustment_type = 'DEBIT' THEN ad.amount ELSE -ad.amount END)
                        FROM student_fee_charge_adjustments ad
                        WHERE ad.institute_id = c.institute_id AND ad.student_fee_charge_id = c.id
                          AND ad.status = 'APPROVED'), 0) AS adjusted,
                    COALESCE((SELECT SUM(ra.allocated_amount) FROM fee_refund_allocations ra JOIN fee_refunds rf
                        ON rf.id = ra.fee_refund_id AND rf.institute_id = ra.institute_id AND rf.status = 'PAID'
                        WHERE ra.institute_id = c.institute_id AND ra.student_fee_charge_id = c.id), 0) AS refunded
                 FROM student_fee_charges c
                 WHERE c.institute_id = ? AND c.student_fee_account_id = ?
                 ORDER BY c.charged_at, c.id FOR UPDATE"
            );
            $insert = $db->prepare(
                'INSERT INTO fee_refund_allocations
                 (institute_id, fee_refund_id, student_fee_charge_id, student_fee_account_id, allocated_amount)
                 VALUES (?, ?, ?, ?, ?)'
            );
            $db->beginTransaction();
            try {
                foreach ($refunds as $refund) {
                    $refundId = (int) $refund['id'];
                    $instituteId = (int) $refund['institute_id'];
                    $accountId = (int) $refund['student_fee_account_id'];
                    $amountCents = Money::parseCents((string) $refund['amount']);
                    if ($amountCents === false || $amountCents < 1) {
                        throw new RuntimeException("Paid refund {$refundId} has an invalid amount.");
                    }
                    $lockAccount->execute([$accountId, $instituteId]);
                    if (!$lockAccount->fetchColumn()) {
                        throw new RuntimeException("Fee account {$accountId} for paid refund {$refundId} is missing.");
                    }
                    $loadCharges->execute([$instituteId, $accountId]);
                    $charges = $loadCharges->fetchAll(PDO::FETCH_ASSOC);
                    if ($charges === []) {
                        throw new RuntimeException("Paid refund {$refundId} has no charge to allocate against (account {$accountId}).");
                    }
                    $rows = [];
                    $left = $amountCents;
                    foreach ($charges as $charge) {
                        if ($left <= 0) break;
                        $remaining = Money::parseCents((string) $charge['amount'])
                            - Money::parseCents((string) $charge['paid'])
                            - Money::parseCents((string) $charge['waived'])
                            + Money::parseSignedCents((string) $charge['adjusted'])
                            + Money::parseCents((string) $charge['refunded']);
                        if ($remaining < 0) {
                            $take = min($left, -$remaining);
                            $chargeId = (int) $charge['id'];
                            $rows[$chargeId] = ($rows[$chargeId] ?? 0) + $take;
                            $left -= $take;
                        }
                    }
                    if ($left > 0) {
                        $chargeId = (int) $charges[0]['id'];
                        $rows[$chargeId] = ($rows[$chargeId] ?? 0) + $left;
                    }
                    foreach ($rows as $chargeId => $cents) {
                        $insert->execute([$instituteId, $refundId, $chargeId, $accountId, Money::formatCents($cents)]);
                    }
                }
                $db->commit();
            } catch (Throwable $error) {
                if ($db->inTransaction()) $db->rollBack();
                throw $error;
            }
        }
        echo "Fee integrity upgrade complete.\n";
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'Fee integrity upgrade: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
