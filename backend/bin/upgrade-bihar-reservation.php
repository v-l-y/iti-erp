<?php
declare(strict_types=1);

// Bihar reservation category and domicile (owner decision 5 December 2026). The SIDH category
// (General/OBC/SC/ST + EWS) stays as it is; the State's own reservation category (UR, EWS, BC, EBC,
// RCG, SC, ST; BCECEB ITICAT prospectus, section 5) and the Bihar permanent-resident answer are added
// beside it. Additive and re-runnable: existing trainees keep NULL until their application is edited.
//   php backend/bin/upgrade-bihar-reservation.php --database=<name> [--apply]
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

    $column = function (string $name) use ($db): bool {
        $q = $db->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'students' AND COLUMN_NAME = ?");
        $q->execute([$name]);
        return (bool) $q->fetchColumn();
    };
    $constraint = function (string $name) use ($db): bool {
        $q = $db->prepare("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'students' AND CONSTRAINT_NAME = ?");
        $q->execute([$name]);
        return (bool) $q->fetchColumn();
    };
    $admissionColumn = function (string $name) use ($db): ?array {
        $q = $db->prepare("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admissions' AND COLUMN_NAME = ?");
        $q->execute([$name]);
        $row = $q->fetch();
        return $row === false ? null : $row;
    };

    $statements = [];
    if (!$column('state_reservation_category')) {
        $statements[] = "ALTER TABLE students ADD COLUMN state_reservation_category ENUM('UR','EWS','BC','EBC','RCG','SC','ST') NULL AFTER economically_weaker_section";
    }
    if (!$column('bihar_domicile')) {
        $statements[] = 'ALTER TABLE students ADD COLUMN bihar_domicile BOOLEAN NULL AFTER state_reservation_category';
    }
    if (!$constraint('chk_student_state_category')) {
        $statements[] = "ALTER TABLE students ADD CONSTRAINT chk_student_state_category CHECK
        ((state_reservation_category IS NULL AND bihar_domicile IS NULL)
         OR (state_reservation_category IS NOT NULL AND bihar_domicile IS NOT NULL
             AND (state_reservation_category <> 'RCG' OR gender = 'FEMALE')
             AND ((state_reservation_category = 'SC') = (category = 'SC'))
             AND ((state_reservation_category = 'ST') = (category = 'ST'))
             AND (state_reservation_category <> 'EWS' OR (category = 'GENERAL' AND economically_weaker_section = TRUE))))";
    }
    // The admission writes the quota category and non-domicile flag on every create/resubmit. The old
    // upgrade-admission-quota.php was retired without being included in the surviving upgrade order, so
    // databases predating it can be missing these columns (or still carry that script's obsolete enum).
    $quotaEnum = "ENUM('UR','EWS','BC','EBC','RCG','SC','ST')";
    $quotaColumn = $admissionColumn('quota_type_applied');
    if ($quotaColumn === null) {
        $statements[] = "ALTER TABLE admissions ADD COLUMN quota_type_applied {$quotaEnum} NULL";
    } else {
        $quotaType = (string) $quotaColumn['COLUMN_TYPE'];
        if (!str_contains($quotaType, "'EWS'") || !str_contains($quotaType, "'RCG'") || str_contains($quotaType, "'MANAGEMENT'")) {
            // The retired script used a different set (UR/MANAGEMENT/DISTRICT/STATE). Those values have no
            // equivalent in the Bihar categories, so clear them explicitly instead of guessing a conversion.
            $statements[] = "UPDATE admissions SET quota_type_applied = NULL
                WHERE quota_type_applied IS NOT NULL AND quota_type_applied NOT IN ('UR','EWS','BC','EBC','RCG','SC','ST')";
            $statements[] = "ALTER TABLE admissions MODIFY COLUMN quota_type_applied {$quotaEnum} NULL";
        }
    }
    if ($admissionColumn('non_domicile_quota_flag') === null) {
        $statements[] = 'ALTER TABLE admissions ADD COLUMN non_domicile_quota_flag BOOLEAN NOT NULL DEFAULT FALSE';
    }

    if ($statements === []) {
        echo "Nothing to do: Bihar reservation columns, admission quota columns and check are present.\n";
        exit(0);
    }
    foreach ($statements as $sql) {
        echo $sql, ";\n";
        if ($apply) $db->exec($sql);
    }
    echo $apply ? "Applied. Existing trainees keep NULL reservation fields until their application is edited; obsolete quota values were cleared to NULL.\n"
        : "Preview only. Back up, then re-run with --apply --database={$database}.\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'Upgrade failed: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
