<?php
declare(strict_types=1);

// Removes the retired "Imported admission list" feature from an existing database.
// The only import-only schema object is the admission_import_rows table. Admissions, students,
// enrollments and fees never reference it, so dropping it leaves every admission (including any
// created from an imported row) unchanged.
//
//   php backend/bin/upgrade-remove-admission-import.php                     preview only
//   php backend/bin/upgrade-remove-admission-import.php --apply <backup-dir>
//
// --apply first writes every row to <backup-dir>/<database>.admission_import_rows.json (outside git),
// verifies the file, and only then drops the table.
if (PHP_SAPI !== 'cli') exit(2);
require __DIR__ . '/../src/Core/bootstrap.php';

try {
    $db = Database::connection();
    $database = (string) $db->query('SELECT DATABASE()')->fetchColumn();
    echo "Target database: {$database}" . PHP_EOL;
    $exists = (int) $db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'admission_import_rows'")->fetchColumn();
    if ($exists === 0) {
        echo "admission_import_rows is not present; nothing to do." . PHP_EOL;
        exit(0);
    }
    $rows = (int) $db->query('SELECT COUNT(*) FROM admission_import_rows')->fetchColumn();
    $linked = (int) $db->query('SELECT COUNT(*) FROM admission_import_rows WHERE admission_id IS NOT NULL')->fetchColumn();
    echo "admission_import_rows: {$rows} row(s), {$linked} linked to an admission (those admissions are kept)." . PHP_EOL;

    if (($argv[1] ?? '') !== '--apply') {
        echo "Preview only. Run with --apply <backup-dir> to back up the rows and drop the table." . PHP_EOL;
        exit(0);
    }
    $dir = $argv[2] ?? '';
    if ($dir === '' || !is_dir($dir) || !is_writable($dir)) {
        fwrite(STDERR, "Give an existing, writable backup directory outside the repository." . PHP_EOL);
        exit(1);
    }
    $data = $db->query('SELECT * FROM admission_import_rows ORDER BY id')->fetchAll();
    $file = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . $database . '.admission_import_rows.json';
    $json = json_encode(['database' => $database, 'table' => 'admission_import_rows', 'exported_at' => gmdate('c'), 'rows' => $data],
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    if (file_put_contents($file, $json) === false) {
        fwrite(STDERR, "Could not write {$file}; nothing was dropped." . PHP_EOL);
        exit(1);
    }
    $check = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
    if (count($check['rows']) !== $rows) {
        fwrite(STDERR, "Backup row count does not match; nothing was dropped." . PHP_EOL);
        exit(1);
    }
    echo "Backed up {$rows} row(s) to {$file}" . PHP_EOL;
    $db->exec('DROP TABLE admission_import_rows');
    echo "Dropped admission_import_rows. Admissions, students, enrollments and fees are unchanged." . PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
