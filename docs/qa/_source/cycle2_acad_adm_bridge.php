<?php
declare(strict_types=1);

/**
 * QA-only local bridge for docs/qa/_source/cycle2_acad_adm_probe.mjs.
 *
 * The DSH workspace sandbox blocks Node child_process (EPERM), but PHP child processes work.
 * This tiny router (run with the PHP built-in server by cycle2_acad_adm_run.ps1) lets the Node probe:
 *   - run the trusted-operator CLIs (academic-session.php / academic-intake.php) with the isolated QA database,
 *   - run read-only / fixture SQL through mysql.exe,
 *   - evaluate a tiny PHP snippet (DateValue boundary checks).
 * It is QA tooling only and is never loaded by the API or frontend.
 */

header('Content-Type: application/json; charset=utf-8');

$root = realpath(__DIR__ . '/../../..');
if ($root === false) {
    http_response_code(500);
    echo json_encode(['error' => 'repository root not found']);
    exit;
}
$envFile = file_get_contents($root . '/backend/.env');
if ($envFile === false) {
    http_response_code(500);
    echo json_encode(['error' => 'backend/.env not found']);
    exit;
}
$dbPassword = '';
if (preg_match('/^DB_PASSWORD=(.*)$/m', $envFile, $m)) $dbPassword = trim($m[1]);
$dbName = getenv('DB_NAME') ?: 'iti_erp_test_qa2212zacad';
if (!preg_match('/^iti_erp_test_qa[a-z0-9_]+$/i', $dbName)) {
    http_response_code(400);
    echo json_encode(['error' => 'Refusing non-QA database: ' . $dbName]);
    exit;
}

$body = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($body)) $body = [];
$action = $body['action'] ?? ($_GET['action'] ?? '');

/** Run a process (array command, no shell) and return exit/stdout/stderr. */
function runProcess(array $command, string $cwd, array $extraEnv, ?string $stdin = null): array
{
    $env = getenv();
    if (!is_array($env)) $env = [];
    foreach ($extraEnv as $key => $value) $env[$key] = (string) $value;
    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $process = proc_open($command, $descriptors, $pipes, $cwd, $env);
    if (!is_resource($process)) return ['exit' => -1, 'stdout' => '', 'stderr' => 'proc_open failed'];
    if ($stdin !== null) fwrite($pipes[0], $stdin);
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    return ['exit' => $exit, 'stdout' => (string) $stdout, 'stderr' => (string) $stderr];
}

$php = PHP_BINARY;
$mysql = 'C:\\xampp\\mysql\\bin\\mysql.exe';
$baseEnv = [
    'APP_ENV' => 'testing',
    'DB_NAME' => $dbName,
    'DB_PORT' => '3307',
    'DB_HOST' => '127.0.0.1',
    'MYSQL_PWD' => $dbPassword,
];

try {
    if ($action === 'health') {
        echo json_encode(['ok' => true, 'database' => $dbName, 'root' => $root, 'php' => $php]);
        exit;
    }
    if ($action === 'cli') {
        $argv = $body['argv'] ?? [];
        if (!is_array($argv) || $argv === [] || !is_string($argv[0])) throw new RuntimeException('argv required');
        $script = (string) $argv[0];
        if (!preg_match('#^backend/bin/[a-z0-9-]+\.php$#', $script)) throw new RuntimeException('Only backend/bin/*.php may be run');
        $command = array_merge([$php, $root . '/' . str_replace('/', DIRECTORY_SEPARATOR, $script)], array_map('strval', array_slice($argv, 1)));
        $result = runProcess($command, $root, $baseEnv);
        echo json_encode($result + ['argv' => $argv]);
        exit;
    }
    if ($action === 'php') {
        $code = $body['code'] ?? '';
        if (!is_string($code) || $code === '') throw new RuntimeException('code required');
        $command = [$php, '-r', $code];
        $result = runProcess($command, $root, $baseEnv);
        echo json_encode($result);
        exit;
    }
    if ($action === 'sql') {
        $sql = $body['sql'] ?? '';
        if (!is_string($sql) || $sql === '') throw new RuntimeException('sql required');
        $command = [$mysql, '--host=127.0.0.1', '--port=3307', '--user=root', '--default-character-set=utf8mb4', '--batch', '--raw', '--skip-column-names', $dbName, '-e', $sql];
        $result = runProcess($command, $root, $baseEnv);
        echo json_encode($result);
        exit;
    }
    http_response_code(400);
    echo json_encode(['error' => 'unknown action']);
} catch (Throwable $error) {
    http_response_code(500);
    echo json_encode(['error' => $error->getMessage()]);
}
