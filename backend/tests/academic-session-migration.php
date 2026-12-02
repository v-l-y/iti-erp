<?php
declare(strict_types=1);

// Real MariaDB regression; creates a new isolated fixture DB and never resets an existing DB.
// DB_HOST must be loopback. Supply DB_PORT/DB_USER/DB_PASSWORD for the local test server.
require_once __DIR__ . '/../src/Core/bootstrap.php';
if (!in_array(ApiConfig::get('DB_HOST'), ['localhost', '127.0.0.1', '::1'], true)) throw new RuntimeException('Local database required.');
$db = new PDO('mysql:host=' . ApiConfig::get('DB_HOST') . ';port=' . ApiConfig::get('DB_PORT', '3306') . ';charset=utf8mb4', ApiConfig::get('DB_USER'), ApiConfig::get('DB_PASSWORD', ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$name = 'iti_erp_session_migration_' . bin2hex(random_bytes(4));
$db->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$db->exec("USE `$name`");
putenv("DB_NAME=$name");
$checks = 0;
function check(bool $ok, string $label): void {
    global $checks;
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    $checks++;
    echo "PASS: $label\n";
}
function upgrade(array $args, int $exit): string {
    $pipes = [];
    $process = proc_open([PHP_BINARY, __DIR__ . '/../bin/upgrade-academic-sessions.php', ...$args], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    check(proc_close($process) === $exit, 'upgrade exit ' . $exit . ' (' . implode(' ', $args) . ')');
    return $output;
}
$db->exec("CREATE TABLE academic_intakes (id BIGINT UNSIGNED PRIMARY KEY, dgt_session SMALLINT UNSIGNED NOT NULL, training_pattern ENUM('REGULAR','BATCH_I','BATCH_II') NOT NULL, admission_start_date DATE NULL, admission_end_date DATE NOT NULL, training_start_date DATE NOT NULL, training_period_end_date DATE NOT NULL, source_order_reference VARCHAR(255) NOT NULL, UNIQUE KEY uq_academic_intake_session_pattern(dgt_session,training_pattern)) ENGINE=InnoDB");
$db->exec("INSERT INTO academic_intakes VALUES (11,2025,'REGULAR',NULL,'2025-10-17','2025-09-01','2026-06-16','2025 order'),(21,2026,'REGULAR',NULL,'2026-10-15','2026-08-10','2027-05-29','Extension order'),(22,2026,'BATCH_I',NULL,'2026-08-08','2026-08-10','2026-12-19','Original order'),(23,2026,'BATCH_II',NULL,'2027-01-18','2027-01-25','2027-05-29','Original order')");
$db->exec('CREATE TABLE batches (id BIGINT UNSIGNED PRIMARY KEY, institute_id BIGINT UNSIGNED NOT NULL, academic_intake_id BIGINT UNSIGNED NOT NULL, FOREIGN KEY(academic_intake_id) REFERENCES academic_intakes(id)) ENGINE=InnoDB');
$db->exec('INSERT INTO batches VALUES (100,1,11),(200,1,21)');
$db->exec('CREATE TABLE admissions (id BIGINT UNSIGNED PRIMARY KEY, institute_id BIGINT UNSIGNED NOT NULL, batch_id BIGINT UNSIGNED NOT NULL, dgt_session_code VARCHAR(15) NOT NULL, FOREIGN KEY(batch_id) REFERENCES batches(id)) ENGINE=InnoDB');
$db->exec("INSERT INTO admissions VALUES(1,1,100,'82025'),(2,1,200,'82026')");
$db->exec('CREATE TABLE academic_intake_date_history (id BIGINT UNSIGNED PRIMARY KEY, academic_intake_id BIGINT UNSIGNED NOT NULL, old_date DATE NOT NULL, new_date DATE NOT NULL, change_reason VARCHAR(255) NOT NULL, FOREIGN KEY(academic_intake_id) REFERENCES academic_intakes(id)) ENGINE=InnoDB');
$db->exec("INSERT INTO academic_intake_date_history VALUES (1,21,'2026-08-08','2026-10-15','Extension')");
$snapshot = static fn(string $sql): string => json_encode($db->query($sql)->fetchAll(), JSON_THROW_ON_ERROR);
$intakeSql = 'SELECT id,training_pattern,admission_start_date,admission_end_date,training_start_date,training_period_end_date,source_order_reference FROM academic_intakes ORDER BY id';
$before = $snapshot($intakeSql);
$history = $snapshot('SELECT * FROM academic_intake_date_history');
$batches = $snapshot('SELECT * FROM batches');
$mapping = ['--session=2025:82025', '--session=2026:82026'];
upgrade([], 1);
check(!$db->query("SHOW TABLES LIKE 'academic_sessions'")->fetchColumn(), 'missing mapping refuses before mutation');
$db->exec("UPDATE admissions SET dgt_session_code='WRONG' WHERE id=2");
upgrade([...$mapping, '--apply', "--database=$name"], 1);
check(!$db->query("SHOW TABLES LIKE 'academic_sessions'")->fetchColumn(), 'conflicting admission code refuses before mutation');
$db->exec("UPDATE admissions SET dgt_session_code='82026' WHERE id=2");
upgrade($mapping, 0);
check(!$db->query("SHOW TABLES LIKE 'academic_sessions'")->fetchColumn(), 'preview makes no schema changes');
upgrade([...$mapping, '--apply', "--database=$name"], 0);
check($snapshot($intakeSql) === $before, 'intake IDs, dates, nullable opening and original references preserved');
check($snapshot('SELECT * FROM academic_intake_date_history') === $history, 'history preserved');
check($snapshot('SELECT * FROM batches') === $batches, 'batch IDs and intake links preserved');
check($snapshot('SELECT a.id,acs.session_code FROM admissions a JOIN batches b ON b.id=a.batch_id JOIN academic_intakes ai ON ai.id=b.academic_intake_id JOIN academic_sessions acs ON acs.id=ai.academic_session_id ORDER BY a.id') === '[{"id":1,"session_code":"82025"},{"id":2,"session_code":"82026"}]', 'existing admissions resolve the same session codes');
check(count($db->query('SELECT * FROM academic_sessions')->fetchAll()) === 2, 'three 2026 patterns share one session');
check(!$db->query("SHOW COLUMNS FROM admissions LIKE 'dgt_session_code'")->fetchColumn(), 'admission duplicate code removed');
check(!$db->query("SHOW COLUMNS FROM academic_intakes LIKE 'dgt_session'")->fetchColumn(), 'intake duplicate year removed');
upgrade(['--apply', "--database=$name"], 0);
check($snapshot($intakeSql) === $before && $snapshot('SELECT * FROM academic_intake_date_history') === $history, 'rerun preserves data');
foreach (["INSERT INTO academic_sessions(session_year,session_code) VALUES(2026,'OTHER')", "INSERT INTO academic_sessions(session_year,session_code) VALUES(2027,'82026')", 'UPDATE academic_intakes SET academic_session_id=999999 WHERE id=21', 'DELETE FROM academic_sessions WHERE session_year=2026'] as $sql) {
    try { $db->exec($sql); throw new RuntimeException('Constraint unexpectedly accepted ' . $sql); }
    catch (PDOException $error) { check($error->getCode() === '23000', 'unique/FK constraint enforced'); }
}
echo "Migration regression: $checks checks passed. Fixture retained: $name\n";
