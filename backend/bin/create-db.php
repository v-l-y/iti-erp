<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(2);
}

require_once __DIR__ . '/../src/Core/ApiConfig.php';

$host = ApiConfig::get('DB_HOST', '127.0.0.1');
$port = ApiConfig::get('DB_PORT', '3306');
$database = ApiConfig::get('DB_NAME', 'iti_erp');
$user = ApiConfig::get('DB_USER', 'root');
$password = ApiConfig::get('DB_PASSWORD', '');

// Parse CLI arguments
$args = $argv;
array_shift($args);
foreach ($args as $arg) {
    if (str_starts_with($arg, '--database=')) {
        $database = substr($arg, 11);
    }
}

if (preg_match('/\A[A-Za-z0-9_]+\z/', $database) !== 1) {
    fwrite(STDERR, "Set a valid DB_NAME in backend/.env or use --database=<name> (letters, numbers, and underscores only).\n");
    exit(2);
}

try {
    $pdo = new PDO(
        "mysql:host={$host};port={$port};charset=utf8mb4",
        $user,
        $password,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );

    $exists = $pdo->prepare(
        'SELECT 1 FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?'
    );
    $exists->execute([$database]);

    if ($exists->fetchColumn() !== false) {
        echo "Database {$database} already exists; no changes made.\n";
        exit(0);
    }

    $pdo->exec('CREATE DATABASE `' . $database . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    echo "Database {$database} created successfully.\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'Database creation failed: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
