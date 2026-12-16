<?php
declare(strict_types=1);

// Admission document details and previous ITI / CTS training history (owner's instruction, 17 December 2026):
// EWS and residential certificate issue date and authority, medical certificate number / date / issuer,
// TC (character) certificate number / date / issuing school, and previous ITI / CTS training details.
// All columns are optional: existing admissions keep NULL until their application is edited.
// Additive and re-runnable.
//   php backend/bin/upgrade-admission-document-details.php --database=<name> [--apply]
if (PHP_SAPI !== 'cli') exit(2);
require_once __DIR__ . '/../src/Core/bootstrap.php';

const ADMISSION_DOCUMENT_COLUMNS = [
    'ews_certificate_issue_date' => 'DATE NULL AFTER ews_certificate_number',
    'ews_certificate_authority' => 'VARCHAR(150) NULL AFTER ews_certificate_issue_date',
    'residential_certificate_issue_date' => 'DATE NULL AFTER residential_certificate_number',
    'residential_certificate_authority' => 'VARCHAR(150) NULL AFTER residential_certificate_issue_date',
    'medical_certificate_number' => 'VARCHAR(50) NULL AFTER medical_fitness_certified',
    'medical_certificate_issue_date' => 'DATE NULL AFTER medical_certificate_number',
    'medical_certificate_issuer' => 'VARCHAR(150) NULL AFTER medical_certificate_issue_date',
    'tc_certificate_number' => 'VARCHAR(50) NULL AFTER medical_certificate_issuer',
    'tc_certificate_issue_date' => 'DATE NULL AFTER tc_certificate_number',
    'tc_certificate_issuing_school' => 'VARCHAR(150) NULL AFTER tc_certificate_issue_date',
    'previous_iti_training' => 'BOOLEAN NULL AFTER tc_certificate_issuing_school',
    'previous_iti_name' => 'VARCHAR(200) NULL AFTER previous_iti_training',
    'previous_iti_trade' => 'VARCHAR(150) NULL AFTER previous_iti_name',
    'previous_iti_session' => 'VARCHAR(50) NULL AFTER previous_iti_trade',
    'previous_iti_enrolment_number' => 'VARCHAR(50) NULL AFTER previous_iti_session',
];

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

    $has = function (string $name) use ($db): bool {
        $q = $db->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admissions' AND COLUMN_NAME = ?");
        $q->execute([$name]);
        return (bool) $q->fetchColumn();
    };
    $statements = [];
    foreach (ADMISSION_DOCUMENT_COLUMNS as $name => $definition) {
        if (!$has($name)) $statements[] = "ALTER TABLE admissions ADD COLUMN {$name} {$definition}";
    }
    if ($statements === []) {
        echo "Nothing to do: admission document detail and previous training columns are present.\n";
        exit(0);
    }
    foreach ($statements as $sql) {
        echo $sql, ";\n";
        if ($apply) $db->exec($sql);
    }
    echo $apply ? "Applied. Existing admissions keep NULL until their application is edited.\n"
        : "Preview only. Back up, then re-run with --apply --database={$database}.\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'Upgrade failed: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
