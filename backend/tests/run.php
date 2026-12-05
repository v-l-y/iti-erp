<?php
declare(strict_types=1);

/**
 * ITI ERP API test suite: role permissions and the admission -> exam/certificate -> fee workflows, end to end over HTTP.
 *
 *   php backend/tests/run.php              run every *Test.php file
 *   php backend/tests/run.php Fee          run test files whose name contains "Fee"
 *
 * It needs a MySQL/MariaDB server and an account that may create and drop databases. The suite creates its own
 * database named iti_erp_test_<random>, loads backend/database/schema.sql, seeds it, runs the API with `php -S` against
 * it and drops it at the end. It never reads backend/.env and never touches any other database.
 *
 * Connection (environment variables): TEST_DB_HOST (127.0.0.1), TEST_DB_PORT (3306), TEST_DB_USER (root),
 * TEST_DB_PASSWORD (empty). Set KEEP_TEST_DB=1 to keep the database for inspection after a failure.
 */

require_once __DIR__ . '/lib/ApiClient.php';
require_once __DIR__ . '/lib/Fixture.php';
require_once __DIR__ . '/lib/TestContext.php';

$host = getenv('TEST_DB_HOST') ?: '127.0.0.1';
$port = getenv('TEST_DB_PORT') ?: '3306';
$user = getenv('TEST_DB_USER') ?: 'root';
$password = getenv('TEST_DB_PASSWORD') ?: '';
$database = 'iti_erp_test_' . bin2hex(random_bytes(4));
$filter = $argv[1] ?? '';

$admin = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$admin->exec("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$process = null;
$failures = 0;
$passed = 0;

try {
    $pdo = new PDO("mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4", $user, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $pdo->exec("SET time_zone = '+00:00'");
    $pdo->exec((string) file_get_contents(__DIR__ . '/../database/schema.sql'));
    $fixture = new Fixture($pdo);
    $fixture->seed();

    // The API under test: the real front controller, configured only through environment variables.
    $apiPort = findFreePort();
    $origin = 'http://erp.test';
    $env = array_merge(getenv(), [
        'APP_ENV' => 'development', 'APP_ORIGIN' => $origin,
        'DB_HOST' => $host, 'DB_PORT' => $port, 'DB_NAME' => $database, 'DB_USER' => $user, 'DB_PASSWORD' => $password,
        'AUTH_HMAC_KEY' => bin2hex(random_bytes(32)), 'CSRF_SECRET' => bin2hex(random_bytes(32)),
        // Several workers, so concurrency tests really run requests at the same time.
        'PHP_CLI_SERVER_WORKERS' => '6',
    ]);
    $public = realpath(__DIR__ . '/../public');
    $log = sys_get_temp_dir() . "/{$database}-server.log";
    $process = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$apiPort}", '-t', $public, $public . '/router.php'],
        [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, null, $env);
    $baseUrl = "http://127.0.0.1:{$apiPort}";
    waitForHealth($baseUrl);

    $context = new TestContext($pdo, $fixture, $baseUrl, $origin);
    $files = glob(__DIR__ . '/*Test.php');
    sort($files);
    foreach ($files as $file) {
        if ($filter !== '' && !str_contains(basename($file), $filter)) continue;
        /** @var array<string, Closure(TestContext): void> $tests */
        $tests = require $file;
        echo basename($file, '.php') . "\n";
        foreach ($tests as $name => $test) {
            try {
                $test($context);
                $passed++;
                echo "  \033[32mPASS\033[0m {$name}\n";
            } catch (Throwable $error) {
                $failures++;
                $where = $error instanceof AssertionFailed ? '' : ' (' . get_class($error) . ' at ' . basename($error->getFile()) . ':' . $error->getLine() . ')';
                echo "  \033[31mFAIL\033[0m {$name}\n       " . $error->getMessage() . $where . "\n";
            }
        }
    }
    echo "\n{$passed} passed, {$failures} failed.\n";
    if ($failures > 0) echo "API server log: {$log}\n";
} finally {
    if (is_resource($process)) {
        $status = proc_get_status($process);
        // php -S with workers runs child processes: stop the whole group.
        if ($status['running']) exec('pkill -TERM -P ' . (int) $status['pid'] . ' 2>/dev/null');
        proc_terminate($process);
        proc_close($process);
    }
    if (getenv('KEEP_TEST_DB') === '1') {
        echo "Kept test database {$database}.\n";
    } else {
        $admin->exec("DROP DATABASE IF EXISTS `{$database}`");
    }
}
exit($failures > 0 ? 1 : 0);

function findFreePort(): int
{
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $name = stream_socket_get_name($socket, false);
    fclose($socket);
    return (int) substr((string) $name, strrpos((string) $name, ':') + 1);
}

function waitForHealth(string $baseUrl): void
{
    for ($i = 0; $i < 50; $i++) {
        $handle = curl_init($baseUrl . '/api/health');
        curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 2, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*']);
        curl_exec($handle);
        if (curl_getinfo($handle, CURLINFO_RESPONSE_CODE) > 0) return;
        usleep(100_000);
    }
    throw new RuntimeException('The API test server did not start.');
}
