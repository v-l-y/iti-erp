<?php
declare(strict_types=1);

// CTS trade entry rules as syllabus text (resumable). Back up first; MariaDB DDL auto-commits.
// Moves the 8TH/10TH and ANY/SCIENCE_MATHEMATICS codes to entry_qualification_level / entry_subject_rule (the
// admission check keeps using them), turns entry_qualification / entry_subjects into syllabus text and adds the
// optional maximum_age_years. Minimum ages and codes are preserved. The text cannot be derived from a code, so it is
// left empty and each trade must get its syllabus wording with "global-master.php trade entry" before admissions.
// Example: php backend/bin/upgrade-trade-entry-text.php --database=iti_erp_test [--apply]
if (PHP_SAPI !== 'cli') exit(2);
require_once __DIR__ . '/../src/Core/bootstrap.php';

try {
    $apply = false;
    $target = null;
    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '--apply') $apply = true;
        elseif (preg_match('/^--database=([A-Za-z0-9_]+)$/D', $arg, $m)) $target = $m[1];
        else throw new InvalidArgumentException('Use --database=<local-db> [--apply].');
    }
    if (!in_array(ApiConfig::get('DB_HOST'), ['127.0.0.1', 'localhost', '::1'], true)) {
        throw new RuntimeException('This upgrade supports local databases only.');
    }
    $db = Database::connection();
    $database = $db->query('SELECT DATABASE()')->fetchColumn();
    echo "Target: {$database}; mode: ", $apply ? 'APPLY' : 'PREVIEW', PHP_EOL;
    if ($apply && $target !== $database) throw new RuntimeException('Apply requires --database matching the configured database. Back up first.');

    $type = static function (string $column) use ($db): ?string {
        $q = $db->prepare("SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='cts_trades' AND COLUMN_NAME=?");
        $q->execute([$column]);
        $value = $q->fetchColumn();
        return $value === false ? null : (string) $value;
    };
    $run = static function (string $sql) use ($db, $apply): void {
        echo $sql, ";\n";
        if ($apply) $db->exec($sql);
    };

    if ($type('entry_qualification_level') === null) {
        $run("ALTER TABLE cts_trades ADD COLUMN entry_qualification_level ENUM('8TH','10TH') NULL");
    }
    if ($type('entry_subject_rule') === null) {
        $run("ALTER TABLE cts_trades ADD COLUMN entry_subject_rule ENUM('ANY','SCIENCE_MATHEMATICS') NULL");
    }
    if ($type('entry_qualification') === 'enum' || $type('entry_subjects') === 'enum') {
        // Copy the codes before the text conversion; rows already copied keep their values.
        $run('UPDATE cts_trades SET entry_qualification_level = entry_qualification WHERE entry_qualification_level IS NULL');
        $run('UPDATE cts_trades SET entry_subject_rule = entry_subjects WHERE entry_subject_rule IS NULL');
        $run('ALTER TABLE cts_trades MODIFY entry_qualification VARCHAR(255) NULL, MODIFY entry_subjects VARCHAR(255) NULL');
        // The old codes are not syllabus wording; clear them so the trade waits for its recorded text.
        $run("UPDATE cts_trades SET entry_qualification = NULL WHERE entry_qualification IN ('8TH','10TH')");
        $run("UPDATE cts_trades SET entry_subjects = NULL WHERE entry_subjects IN ('ANY','SCIENCE_MATHEMATICS')");
    }
    if ($type('maximum_age_years') === null) {
        $run('ALTER TABLE cts_trades ADD COLUMN maximum_age_years TINYINT UNSIGNED NULL AFTER minimum_age_years');
    }
    $check = $db->query("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='cts_trades' AND CONSTRAINT_NAME='chk_cts_maximum_age'")->fetchColumn();
    if (!$check) {
        $run('ALTER TABLE cts_trades ADD CONSTRAINT chk_cts_maximum_age CHECK (maximum_age_years IS NULL OR (maximum_age_years BETWEEN 14 AND 99 AND (minimum_age_years IS NULL OR maximum_age_years >= minimum_age_years)))');
    }

    if ($apply || $type('entry_qualification_level') !== null) {
        $pending = $db->query("SELECT id, trade_name FROM cts_trades WHERE entry_qualification IS NULL OR entry_qualification IN ('8TH','10TH') ORDER BY id")->fetchAll();
        foreach ($pending as $row) {
            echo "Trade {$row['id']} ({$row['trade_name']}): record its syllabus text with global-master.php trade entry.\n";
        }
    }
    echo $apply ? "Trade entry upgrade complete; codes and minimum ages preserved.\n" : "Preview only; no changes made. Back up before applying.\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'Trade entry upgrade: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
