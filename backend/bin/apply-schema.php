<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(2);
}

require_once __DIR__ . '/../src/Core/ApiConfig.php';
require_once __DIR__ . '/../src/Core/Migrations.php';

$host = ApiConfig::get('DB_HOST', '127.0.0.1');
$port = ApiConfig::get('DB_PORT', '3306');
$database = ApiConfig::get('DB_NAME', '');
$user = ApiConfig::get('DB_USER', 'root');
$password = ApiConfig::get('DB_PASSWORD', '');
$schemaStarted = false;
$nonInteractive = false;
// Tests only: the frozen baseline without later migrations, to check the upgrade path.
$baselineOnly = false;

// Parse CLI arguments
$args = $argv;
array_shift($args); // remove script name
foreach ($args as $arg) {
    if (str_starts_with($arg, '--database=')) {
        $database = substr($arg, 11);
    } elseif ($arg === '--yes' || $arg === '-y') {
        $nonInteractive = true;
    } elseif ($arg === '--baseline') {
        $baselineOnly = true;
    }
}

if ($database === '' || preg_match('/\A[A-Za-z0-9_]+\z/', $database) !== 1) {
    fwrite(STDERR, "Set a valid DB_NAME in backend/.env or use --database=<name> (letters, numbers, and underscores only).\n");
    exit(2);
}

$schemaPath = __DIR__ . '/../database/' . ($baselineOnly ? 'baseline.sql' : 'schema.sql');
$schema = file_get_contents($schemaPath);
if ($schema === false || trim($schema) === '') {
    fwrite(STDERR, "Could not read " . basename($schemaPath) . ".\n");
    exit(1);
}

try {
    $pdo = new PDO(
        "mysql:host={$host};port={$port};charset=utf8mb4",
        $user,
        $password,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::MYSQL_ATTR_MULTI_STATEMENTS => true,
        ]
    );

    $exists = $pdo->prepare(
        'SELECT 1 FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?'
    );
    $exists->execute([$database]);
    if ($exists->fetchColumn() === false) {
        fwrite(STDERR, "Database '{$database}' does not exist. Create it first with: php backend/bin/create-db.php\n");
        exit(2);
    }

    $pdo->exec('USE `' . $database . '`');

    $tableCount = (int) $pdo->query(
        'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()'
    )->fetchColumn();
    if ($tableCount > 0) {
        fwrite(STDERR, "Refusing to apply schema: database {$database} already contains {$tableCount} table(s) or view(s).\n");
        fwrite(STDERR, "This command is for a fresh, empty database only. Existing data was not changed.\n");
        exit(2);
    }

    if (!$nonInteractive) {
        echo "This will create all tables in {$database} from backend/database/" . basename($schemaPath) . ".\n";
        echo "Type APPLY {$database} to continue: ";
        $confirmation = trim(fgets(STDIN) ?: '');
        if ($confirmation !== "APPLY {$database}") {
            echo "Cancelled; no schema changes made.\n";
            exit(0);
        }
    } else {
        echo "Non-interactive mode: applying schema to {$database}...\n";
    }

    $schemaStarted = true;
    $pdo->exec($schema);
    if (!$baselineOnly) {
        (new Migrations($pdo))->recordFreshInstall();
    }
    echo "Schema applied successfully to {$database}.\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'Schema application failed: ' . $error->getMessage() . PHP_EOL);
    if (!$schemaStarted) {
        fwrite(STDERR, "The schema script did not begin successfully.\n");
    } else {
        fwrite(STDERR, "MySQL may have applied some DDL before the error; inspect the database before retrying.\n");
    }
    exit(1);
}
