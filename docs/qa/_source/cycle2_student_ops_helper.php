<?php
declare(strict_types=1);

/**
 * Loopback-only QA control helper for cycle2_student_ops_probe.mjs.
 *
 * The Windows sandbox blocks Node child_process (EPERM), so the Node probe cannot start PHP CLIs
 * or query MySQL directly. This tiny helper is started by cycle2_student_ops_run.ps1 and exposes
 * just enough for the probe to run DB assertions, PHP CLI tests and the real outbox worker.
 *
 * It is test tooling only and is never loaded by the application.
 */

require_once __DIR__ . '/../../../backend/src/Core/bootstrap.php';
header('Content-Type: application/json');

try {
    $body = json_decode((string) file_get_contents('php://input'), true) ?: [];
    $action = (string) ($body['action'] ?? 'ping');
    $root = dirname(__DIR__, 3);
    $dbName = ApiConfig::get('DB_NAME');
    if (!is_string($dbName) || !preg_match('/^iti_erp_test(?:_[a-z0-9]+)?$/', $dbName)) {
        throw new RuntimeException('Refusing non-QA database for helper: ' . $dbName);
    }

    if ($action === 'apply_fixture_sql') {
        // Tiny fixture-writer endpoint for the two action-level fixtures (not a general API proxy).
        $pdo = Database::connection();
        $name = (string) ($body['name'] ?? '');
        if ($name === 'expire_invitation') {
            $pdo->prepare("UPDATE password_reset_tokens SET created_at = UTC_TIMESTAMP(6) - INTERVAL 2 HOUR, expires_at = UTC_TIMESTAMP(6) - INTERVAL 1 HOUR WHERE user_id = ? AND token_purpose = 'INVITATION' AND consumed_at IS NULL AND invalidated_at IS NULL")->execute([(int) $body['user_id']]);
            echo json_encode(['ok' => true, 'updated' => 1]);
            exit;
        }
        throw new InvalidArgumentException('Unknown fixture: ' . $name);
    }

    if ($action === 'decrypt_outbox') {
        $pdo = Database::connection();
        $stmt = $pdo->prepare("SELECT id, kind, recipient_email, recipient_name, token, expires_at FROM email_outbox WHERE id = ? AND status = 'PENDING'");
        $stmt->execute([(int) ($body['id'] ?? 0)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new RuntimeException('No PENDING outbox row with that id.');
        echo json_encode(['ok' => true, 'row' => $row, 'token' => $row['token'] ? OutboxTokens::decrypt($row['token']) : null]);
        exit;
    }

    if ($action === 'ping') {
        $pdo = Database::connection();
        echo json_encode(['ok' => true, 'database' => $pdo->query('SELECT DATABASE()')->fetchColumn(), 'php' => PHP_VERSION]);
        exit;
    }

    if ($action === 'db') {
        $pdo = Database::connection();
        $sql = (string) ($body['sql'] ?? '');
        // QA helper: only this probe's own statements are sent here. Refuse obvious multi-statements.
        if ($sql === '' || str_contains($sql, ';')) {
            throw new InvalidArgumentException('Provide one SQL statement without a semicolon.');
        }
        $params = is_array($body['params'] ?? null) ? $body['params'] : [];
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $mode = (string) ($body['mode'] ?? 'rows');
        if ($mode === 'exec') {
            echo json_encode(['ok' => true, 'rowCount' => $stmt->rowCount(), 'lastInsertId' => $pdo->lastInsertId()]);
        } elseif ($mode === 'value') {
            echo json_encode(['ok' => true, 'value' => $stmt->fetchColumn()]);
        } else {
            echo json_encode(['ok' => true, 'rows' => $stmt->fetchAll(PDO::FETCH_ASSOC)], JSON_INVALID_UTF8_SUBSTITUTE);
        }
        exit;
    }

    if ($action === 'exec') {
        $script = (string) ($body['script'] ?? '');
        $absolute = realpath($root . DIRECTORY_SEPARATOR . $script);
        if ($absolute === false || !str_starts_with($absolute, $root)) {
            throw new InvalidArgumentException('Script must be a repository file.');
        }
        $args = array_map('strval', is_array($body['args'] ?? null) ? $body['args'] : []);
        $env = getenv();
        foreach ((array) ($body['env'] ?? []) as $key => $value) {
            if ($value === null) {
                unset($env[$key]);
            } else {
                $env[$key] = (string) $value;
            }
        }
        $env['APP_ENV'] = $env['APP_ENV'] ?? 'testing';
        $env['DB_NAME'] = $env['DB_NAME'] ?? $dbName;
        $command = array_merge([PHP_BINARY, $absolute], $args);
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $started = microtime(true);
        $process = proc_open($command, $descriptors, $pipes, $root, $env);
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start CLI process.');
        }
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        echo json_encode([
            'ok' => true,
            'exit' => $exit,
            'stdout' => $stdout,
            'stderr' => $stderr,
            'ms' => (int) round((microtime(true) - $started) * 1000),
            'args' => $args,
        ], JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    throw new InvalidArgumentException('Unknown helper action: ' . $action);
} catch (Throwable $error) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => $error->getMessage()], JSON_INVALID_UTF8_SUBSTITUTE);
}
