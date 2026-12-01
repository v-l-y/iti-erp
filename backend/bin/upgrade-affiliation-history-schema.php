<?php
declare(strict_types=1);
// Adds trade_unit_affiliation_history to an existing database using the definition in schema.sql.
// Preview by default; run with --apply after a verified backup. Existing trade units are unchanged.
if (PHP_SAPI !== 'cli') exit(2);
require __DIR__ . '/../src/Core/bootstrap.php';
try {
    $db = Database::connection();
    echo 'Target database: ' . $db->query('SELECT DATABASE()')->fetchColumn() . PHP_EOL;
    $schema = (string) file_get_contents(__DIR__ . '/../database/schema.sql');
    if (!preg_match('/CREATE TABLE trade_unit_affiliation_history \(.*?\) ENGINE=InnoDB.*?;/s', $schema, $match)) {
        throw new RuntimeException('Affiliation history definition missing from schema.sql.');
    }
    if (($argv[1] ?? '') !== '--apply') { echo "Preview: add trade_unit_affiliation_history only. Run with --apply after backup.\n"; exit(0); }
    $db->exec(str_replace('CREATE TABLE trade_unit_affiliation_history', 'CREATE TABLE IF NOT EXISTS trade_unit_affiliation_history', $match[0]));
    echo "Affiliation history table ready; existing trade units unchanged. Earlier changes have no history rows.\n";
} catch (Throwable $error) { fwrite(STDERR, $error->getMessage() . PHP_EOL); exit(1); }
