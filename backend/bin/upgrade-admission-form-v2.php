<?php
declare(strict_types=1);

// Admission form update (owner's field list, 9 December 2026): admission source with the ITICAT counselling
// details, Hindi name, guardian, personal details, non-Aadhaar answer, alternate mobile, post office and police
// station in the address, caste/EWS/residential certificate details, PwD percentage and UDID, other quota,
// bank details for DBT, medical fitness, hostel, anti-ragging undertaking and place of declaration.
// Additive and re-runnable: existing records keep NULL until their application is edited.
//   php backend/bin/upgrade-admission-form-v2.php --database=<name> [--apply]
if (PHP_SAPI !== 'cli') exit(2);
require_once __DIR__ . '/../src/Core/bootstrap.php';

const STUDENT_COLUMNS = [
    'full_name_hindi' => 'VARCHAR(150) NULL AFTER full_name',
    'guardian_name' => 'VARCHAR(99) NULL AFTER mother_name',
    'marital_status' => "ENUM('UNMARRIED','MARRIED','WIDOWED','DIVORCED') NULL AFTER guardian_name",
    'blood_group' => "ENUM('A+','A-','B+','B-','AB+','AB-','O+','O-') NULL AFTER marital_status",
    'nationality' => 'VARCHAR(50) NULL AFTER blood_group',
    'religion' => "ENUM('HINDU','MUSLIM','CHRISTIAN','SIKH','BUDDHIST','JAIN','OTHER') NULL AFTER nationality",
    'aadhaar_not_available' => 'BOOLEAN NULL AFTER uid_last4',
    'alternate_mobile' => 'CHAR(10) NULL AFTER mobile_number',
    'perm_post_office' => 'VARCHAR(100) NULL AFTER perm_village_city',
    'perm_police_station' => 'VARCHAR(100) NULL AFTER perm_post_office',
    'corr_post_office' => 'VARCHAR(100) NULL AFTER corr_village_city',
    'corr_police_station' => 'VARCHAR(100) NULL AFTER corr_post_office',
    'pwd_percentage' => 'TINYINT UNSIGNED NULL AFTER pwd_category',
    'udid_number' => 'VARCHAR(30) NULL AFTER pwd_percentage',
    'bank_account_holder' => 'VARCHAR(99) NULL AFTER apaar_consent',
    'bank_name' => 'VARCHAR(100) NULL AFTER bank_account_holder',
    'bank_ifsc' => 'CHAR(11) NULL AFTER bank_name',
    'bank_account_number' => 'VARCHAR(18) NULL AFTER bank_ifsc',
];
const ADMISSION_COLUMNS = [
    'admission_source' => "ENUM('ITICAT_COUNSELLING','SPOT_MOPUP','MANAGEMENT') NULL AFTER trainee_type",
    'iticat_roll_number' => 'VARCHAR(30) NULL AFTER admission_source',
    'iticat_rank' => 'INT UNSIGNED NULL AFTER iticat_roll_number',
    'iticat_registration_number' => 'VARCHAR(30) NULL AFTER iticat_rank',
    'allotment_letter_number' => 'VARCHAR(50) NULL AFTER iticat_registration_number',
    'allotment_round' => "ENUM('ROUND_1','ROUND_2','ROUND_3','MOP_UP','SPOT') NULL AFTER allotment_letter_number",
    'ews_certificate_number' => 'VARCHAR(50) NULL',
    'residential_certificate_number' => 'VARCHAR(50) NULL AFTER ews_certificate_number',
    'other_quota' => "ENUM('NONE','EX_SERVICEMAN_WARD','FREEDOM_FIGHTER_WARD','SPORTS','OTHER') NULL AFTER residential_certificate_number",
    'other_quota_detail' => 'VARCHAR(150) NULL AFTER other_quota',
    'medical_fitness_certified' => 'BOOLEAN NULL AFTER other_quota_detail',
    'hostel_required' => 'BOOLEAN NULL AFTER medical_fitness_certified',
    'anti_ragging_undertaking' => 'BOOLEAN NOT NULL DEFAULT FALSE AFTER admission_undertaking',
    'declared_place' => 'VARCHAR(100) NULL AFTER declared_on',
    // Added at the end because upgrade-certificate-authority.php (step 29) supplies the bc_ebc_* columns
    // on databases that did not have them yet; relying on that column here broke the documented order.
    'caste_certificate_authority' => 'VARCHAR(150) NULL AFTER declared_place',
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

    $has = function (string $table, string $name) use ($db): bool {
        $q = $db->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
        $q->execute([$table, $name]);
        return (bool) $q->fetchColumn();
    };
    $statements = [];
    // Columns are added in order, so an AFTER target added earlier in the same run exists by then.
    foreach (['students' => STUDENT_COLUMNS, 'admissions' => ADMISSION_COLUMNS] as $table => $columns) {
        foreach ($columns as $name => $definition) {
            if (!$has($table, $name)) $statements[] = "ALTER TABLE {$table} ADD COLUMN {$name} {$definition}";
        }
    }
    if ($statements === []) {
        echo "Nothing to do: admission form v2 columns are present.\n";
        exit(0);
    }
    foreach ($statements as $sql) {
        echo $sql, ";\n";
        if ($apply) $db->exec($sql);
    }
    echo $apply ? "Applied. Existing records keep NULL until their application is edited.\n"
        : "Preview only. Back up, then re-run with --apply --database={$database}.\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'Upgrade failed: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
