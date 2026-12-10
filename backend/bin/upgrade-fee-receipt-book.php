<?php
declare(strict_types=1);

// Adds fee_receipts.receipt_book_number, an optional cross-reference to the institute's printed receipt book.
// The ERP-issued receipt_number stays authoritative. Additive; existing receipts keep NULL.
//   php backend/bin/upgrade-fee-receipt-book.php --database=<name> [--apply]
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
    $exists = (bool) $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fee_receipts' AND COLUMN_NAME='receipt_book_number'")->fetchColumn();
    if (!$exists) {
        $sql = 'ALTER TABLE fee_receipts ADD COLUMN receipt_book_number VARCHAR(60) NULL AFTER receipt_number';
        echo $sql, ";\n";
        if ($apply) $db->exec($sql);
    }
    echo $exists ? "Nothing to do.\n" : ($apply ? "Fee receipt book upgrade complete.\n" : "Preview only; no changes made.\n");
} catch (Throwable $error) {
    fwrite(STDERR, 'Fee receipt book upgrade: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
