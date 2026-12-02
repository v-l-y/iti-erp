<?php
declare(strict_types=1);

// Local, resumable upgrade. MariaDB DDL auto-commits: take a database backup before --apply.
// Example: --session=2026:82026 --database=iti_erp_test [--apply]
if (PHP_SAPI !== 'cli') exit(2);
require_once __DIR__ . '/../src/Core/bootstrap.php';

try {
    $apply = false;
    $target = null;
    $mapping = [];
    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '--apply') $apply = true;
        elseif (preg_match('/^--database=([A-Za-z0-9_]+)$/D', $arg, $m)) $target = $m[1];
        elseif (preg_match('/^--session=([1-9][0-9]{3}):([A-Za-z0-9_-]{1,20})$/D', $arg, $m)) {
            if (isset($mapping[$m[1]]) && $mapping[$m[1]] !== $m[2]) throw new RuntimeException('Conflicting year/code mapping.');
            $mapping[$m[1]] = $m[2];
        } else throw new InvalidArgumentException('Use --session=<year>:<official-code>, --database=<local-db> and optionally --apply.');
    }
    if (!in_array(ApiConfig::get('DB_HOST'), ['127.0.0.1', 'localhost', '::1'], true)) throw new RuntimeException('This upgrade supports local databases only.');
    $db = Database::connection();
    $database = $db->query('SELECT DATABASE()')->fetchColumn();
    echo "Target: {$database}; mode: ", $apply ? 'APPLY' : 'PREVIEW', PHP_EOL;
    if ($apply && $target !== $database) throw new RuntimeException('Apply requires --database matching the configured database. Back up first.');
    $hasColumn = static function (string $table, string $column) use ($db): bool {
        $q = $db->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?');
        $q->execute([$table, $column]);
        return (bool) $q->fetchColumn();
    };
    $hasMaster = (bool) $db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='academic_sessions'")->fetchColumn();
    $existing = $hasMaster ? $db->query('SELECT session_year, session_code FROM academic_sessions')->fetchAll() : [];
    foreach ($existing as $row) {
        $year = $row['session_year'];
        if (isset($mapping[$year]) && $mapping[$year] !== $row['session_code']) throw new RuntimeException("Master conflicts with supplied code for {$year}.");
        $mapping[$year] = $row['session_code'];
    }
    if (count(array_unique(array_values($mapping))) !== count($mapping)) throw new RuntimeException('Session codes must be unique across years.');
    $legacyYear = $hasColumn('academic_intakes', 'dgt_session');
    $legacyCode = $hasColumn('admissions', 'dgt_session_code');
    if ($legacyYear) {
        foreach ($db->query('SELECT DISTINCT dgt_session FROM academic_intakes')->fetchAll(PDO::FETCH_COLUMN) as $year) {
            if (!isset($mapping[$year])) throw new RuntimeException("Supply a verified --session={$year}:<code>; no code will be guessed.");
        }
    }
    if ($legacyCode) {
        $sql = $legacyYear
            ? 'SELECT a.id, ai.dgt_session AS session_year, a.dgt_session_code FROM admissions a JOIN batches b ON b.id=a.batch_id AND b.institute_id=a.institute_id JOIN academic_intakes ai ON ai.id=b.academic_intake_id'
            : 'SELECT a.id, acs.session_year, a.dgt_session_code FROM admissions a JOIN batches b ON b.id=a.batch_id AND b.institute_id=a.institute_id JOIN academic_intakes ai ON ai.id=b.academic_intake_id JOIN academic_sessions acs ON acs.id=ai.academic_session_id';
        foreach ($db->query($sql) as $row) {
            if (($mapping[$row['session_year']] ?? null) !== $row['dgt_session_code']) throw new RuntimeException("Admission {$row['id']} code conflicts with its session; resolve explicitly before upgrading.");
        }
    }
    // Check partial migrations before issuing any DDL or dropping legacy data.
    if ($legacyYear && $hasColumn('academic_intakes', 'academic_session_id') && $hasMaster) {
        $bad = $db->query('SELECT COUNT(*) FROM academic_intakes ai LEFT JOIN academic_sessions acs ON acs.id=ai.academic_session_id WHERE ai.academic_session_id IS NOT NULL AND (acs.id IS NULL OR acs.session_year<>ai.dgt_session)')->fetchColumn();
        if ($bad) throw new RuntimeException('Existing intake session links conflict with legacy years.');
    }
    $run = static function (string $sql) use ($db, $apply): void {
        echo $sql, ";\n";
        if ($apply) $db->exec($sql);
    };
    if (!$hasMaster) {
        $run('CREATE TABLE academic_sessions (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, session_year SMALLINT UNSIGNED NOT NULL, session_code VARCHAR(20) NOT NULL, UNIQUE KEY uq_academic_session_year (session_year), UNIQUE KEY uq_academic_session_code (session_code)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }
    foreach ($mapping as $year => $code) {
        if (array_filter($existing, static fn(array $row): bool => (int) $row['session_year'] === (int) $year)) continue;
        echo "Create master {$year} / {$code}\n";
        if ($apply) $db->prepare('INSERT INTO academic_sessions (session_year, session_code) VALUES (?, ?)')->execute([$year, $code]);
    }
    if (!$hasColumn('academic_intakes', 'academic_session_id')) $run('ALTER TABLE academic_intakes ADD COLUMN academic_session_id BIGINT UNSIGNED NULL AFTER id');
    if ($legacyYear) $run('UPDATE academic_intakes ai JOIN academic_sessions acs ON acs.session_year=ai.dgt_session SET ai.academic_session_id=acs.id WHERE ai.academic_session_id IS NULL');
    if ($apply || !$legacyYear) {
        if ($db->query('SELECT COUNT(*) FROM academic_intakes ai LEFT JOIN academic_sessions acs ON acs.id=ai.academic_session_id WHERE acs.id IS NULL')->fetchColumn()) throw new RuntimeException('Unmapped intake; legacy columns retained.');
    }
    $nullable = $db->query("SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='academic_intakes' AND COLUMN_NAME='academic_session_id'")->fetchColumn();
    if ($nullable !== 'NO') $run('ALTER TABLE academic_intakes MODIFY academic_session_id BIGINT UNSIGNED NOT NULL');
    $q = $db->prepare("SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='academic_intakes' AND CONSTRAINT_NAME='fk_academic_intake_session'");
    $q->execute();
    if (!$q->fetchColumn()) $run('ALTER TABLE academic_intakes ADD CONSTRAINT fk_academic_intake_session FOREIGN KEY (academic_session_id) REFERENCES academic_sessions(id) ON DELETE RESTRICT');
    $index = $db->query("SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='academic_intakes' AND INDEX_NAME='uq_academic_intake_session_pattern'")->fetchColumn();
    if ($index !== 'academic_session_id,training_pattern') {
        if ($index) $run('ALTER TABLE academic_intakes DROP INDEX uq_academic_intake_session_pattern');
        $run('ALTER TABLE academic_intakes ADD UNIQUE KEY uq_academic_intake_session_pattern (academic_session_id, training_pattern)');
    }
    if ($legacyCode) $run('ALTER TABLE admissions DROP COLUMN dgt_session_code');
    if ($legacyYear) $run('ALTER TABLE academic_intakes DROP COLUMN dgt_session');
    echo $apply ? "Academic Session upgrade complete.\n" : "Preview only; no changes made. Back up before applying.\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'Academic Session upgrade: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
