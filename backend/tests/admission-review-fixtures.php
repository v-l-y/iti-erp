<?php
declare(strict_types=1);

// Disposable-database fixtures for the admission review regression tests. Never run against a real database.
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(2);
}

require_once __DIR__ . '/../src/Core/bootstrap.php';

$databaseName = ApiConfig::get('DB_NAME');
$expectedDatabase = getenv('TEST_DB_NAME');
if (ApiConfig::get('APP_ENV') !== 'testing'
    || getenv('TEST_DB_DISPOSABLE') !== '1'
    || !is_string($databaseName)
    || !is_string($expectedDatabase)
    || $databaseName !== $expectedDatabase
    || preg_match('/\Aiti_erp_test(?:_[a-z0-9]+)?\z/i', $databaseName) !== 1) {
    fwrite(STDERR, "Admission review fixtures require APP_ENV=testing and the matching dedicated TEST_DB_NAME.\n");
    exit(2);
}

$action = $argv[1] ?? '';
$pdo = Database::connection();

try {
    if ($action === 'set-created-at') {
        $id = filter_var($argv[2] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $at = (string) ($argv[3] ?? '');
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $at, new DateTimeZone('UTC'));
        if ($id === false || $parsed === false || $parsed->format('Y-m-d H:i:s') !== $at) {
            throw new InvalidArgumentException('Use set-created-at <admission-id> <YYYY-MM-DD HH:MM:SS UTC>.');
        }
        $exists = $pdo->prepare('SELECT COUNT(*) FROM admissions WHERE id = ?');
        $exists->execute([$id]);
        if ((int) $exists->fetchColumn() !== 1) throw new RuntimeException('Admission was not found.');
        $update = $pdo->prepare('UPDATE admissions SET created_at = ? WHERE id = ?');
        $update->execute([$at, $id]);
        echo json_encode(['ok' => true, 'admission_id' => $id, 'created_at' => $at], JSON_THROW_ON_ERROR);
        exit(0);
    }
    throw new InvalidArgumentException("Unknown admission review fixture action: {$action}");
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
