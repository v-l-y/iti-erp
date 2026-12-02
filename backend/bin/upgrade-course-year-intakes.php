<?php
declare(strict_types=1);

// Resumable local upgrade. Back up first; MariaDB DDL auto-commits.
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
    $hasColumn = (bool) $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='batch_course_years' AND COLUMN_NAME='academic_intake_id'")->fetchColumn();
    $hasForeignKey = (bool) $db->query("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='batch_course_years' AND COLUMN_NAME='academic_intake_id' AND REFERENCED_TABLE_NAME='academic_intakes' AND REFERENCED_COLUMN_NAME='id'")->fetchColumn();
    $run = static function (string $sql) use ($db, $apply): void {
        echo $sql, ";\n";
        if ($apply) $db->exec($sql);
    };
    if (!$hasColumn) $run('ALTER TABLE batch_course_years ADD COLUMN academic_intake_id BIGINT UNSIGNED NULL AFTER course_year');
    if (!$hasForeignKey) $run('ALTER TABLE batch_course_years ADD CONSTRAINT fk_course_year_intake FOREIGN KEY (academic_intake_id) REFERENCES academic_intakes(id) ON DELETE RESTRICT');
    foreach (['previous_academic_intake_id' => 'BIGINT UNSIGNED NULL', 'new_academic_intake_id' => 'BIGINT UNSIGNED NULL',
        'change_source' => "ENUM('MANUAL','AUTO_CREATE','AUTO_LINK','AUTO_DATES') NOT NULL DEFAULT 'MANUAL'"] as $column => $type) {
        $exists = $db->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='batch_course_year_date_history' AND COLUMN_NAME=?");
        $exists->execute([$column]);
        if (!$exists->fetchColumn()) $run("ALTER TABLE batch_course_year_date_history ADD COLUMN {$column} {$type}");
    }
    $nullable = $db->query("SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='batch_course_year_date_history' AND COLUMN_NAME='changed_by'")->fetchColumn();
    if ($nullable !== 'YES') $run('ALTER TABLE batch_course_year_date_history MODIFY changed_by BIGINT UNSIGNED NULL');
    foreach (['previous' => 'previous_academic_intake_id', 'new' => 'new_academic_intake_id'] as $kind => $column) {
        $name = 'fk_course_year_history_' . $kind . '_intake';
        $exists = $db->prepare('SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME=? AND CONSTRAINT_NAME=?');
        $exists->execute(['batch_course_year_date_history',$name]);
        if (!$exists->fetchColumn()) $run("ALTER TABLE batch_course_year_date_history ADD CONSTRAINT {$name} FOREIGN KEY ({$column}) REFERENCES academic_intakes(id) ON DELETE RESTRICT");
    }
    if ($apply) {
        $db->beginTransaction();
        try {
            $linked = CourseYearIntake::linkMissing($db);
            foreach ($db->query('SELECT id,institute_id FROM batches ORDER BY institute_id,id')->fetchAll(PDO::FETCH_ASSOC) as $batch) {
                CourseYearIntake::validateBatch($db,(int)$batch['institute_id'],(int)$batch['id']);
            }
            // Preserve all existing dates/statuses. Pending dates can be initialized on calendar activation.
            $db->commit();
            echo "Linked {$linked} existing course-year plans. Existing dates and statuses preserved.\n";
        } catch (Throwable $error) {
            if ($db->inTransaction()) $db->rollBack();
            throw $error;
        }
    } else {
        echo "Backfill: link First Year to original intake, Second Year to next session's matching pattern when available; otherwise NULL.\n";
    }
    echo $apply ? "Course-year intake upgrade complete.\n" : "Preview only; no changes made.\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'Course-year intake upgrade: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
