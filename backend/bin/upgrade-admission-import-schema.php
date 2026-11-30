<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
require __DIR__ . '/../src/Core/bootstrap.php';
require __DIR__ . '/../src/Modules/Academic/AdmissionImport.php';
try {
    $db = Database::connection();
    echo 'Target database: ' . $db->query('SELECT DATABASE()')->fetchColumn() . PHP_EOL;
    if (($argv[1] ?? '') !== '--apply') { echo "Preview: add admission_import_rows only. Run with --apply after backup.\n"; exit(0); }
    AdmissionImport::install($db);
    echo "Source-import table ready; existing admissions and enrollments unchanged.\n";
} catch (Throwable $error) { fwrite(STDERR, $error->getMessage() . PHP_EOL); exit(1); }
