<?php
declare(strict_types=1);

// The State Registration Number is issued when the institute uploads the admission to the state portal, so an
// application is saved without it and the number is recorded with the MIGRATED portal status. Makes
// admissions.state_registration_number nullable and requires it once the portal status is MIGRATED or SIDH_VERIFIED.
// Existing numbers are kept.
//   php backend/bin/upgrade-admission-srn-optional.php --database=<name> [--apply]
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
    $nullable = $db->query("SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='admissions' AND COLUMN_NAME='state_registration_number'")->fetchColumn() === 'YES';
    $check = (bool) $db->query("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='admissions' AND CONSTRAINT_NAME='chk_admission_portal_srn'")->fetchColumn();
    $statements = [];
    if (!$nullable) $statements[] = 'ALTER TABLE admissions MODIFY state_registration_number VARCHAR(30) NULL';
    if (!$check) $statements[] = "ALTER TABLE admissions ADD CONSTRAINT chk_admission_portal_srn CHECK (portal_status NOT IN ('MIGRATED','SIDH_VERIFIED') OR state_registration_number IS NOT NULL)";
    foreach ($statements as $sql) {
        echo $sql, ";\n";
        if ($apply) $db->exec($sql);
    }
    echo $statements === [] ? "Nothing to do.\n" : ($apply ? "Admission SRN upgrade complete.\n" : "Preview only; no changes made.\n");
} catch (Throwable $error) {
    fwrite(STDERR, 'Admission SRN upgrade: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
