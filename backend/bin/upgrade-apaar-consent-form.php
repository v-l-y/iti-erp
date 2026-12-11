<?php
declare(strict_types=1);

// The consent form signed by the parent or guardian of a trainee under 18 who gives an APAAR ID. Adds three empty
// columns to students; existing records are unchanged.
// Re-runnable; back up first.
//   php backend/bin/upgrade-apaar-consent-form.php --database=<name> [--apply]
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

    $columns = $db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'students'")->fetchAll(PDO::FETCH_COLUMN);
    $steps = [];
    foreach ([
        'apaar_consent_form_reference' => 'VARCHAR(100) NULL AFTER apaar_consent',
        'apaar_consent_signed_at' => 'DATE NULL AFTER apaar_consent_form_reference',
        'apaar_consent_signed_by' => "ENUM('FATHER','MOTHER','GUARDIAN') NULL AFTER apaar_consent_signed_at",
    ] as $name => $definition) {
        if (!in_array($name, $columns, true)) $steps[] = "ADD COLUMN {$name} {$definition}";
    }
    if ($steps === []) {
        echo "Nothing to do.\n";
        exit(0);
    }
    $steps = array_map(static fn(string $step): string => "ALTER TABLE students {$step}", $steps);
    foreach ($steps as $step) {
        echo $step, ";\n";
        if ($apply) $db->exec($step);
    }
    echo $apply ? "APAAR consent form upgrade complete.\n" : "Preview only; no changes made.\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'APAAR consent form upgrade: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
