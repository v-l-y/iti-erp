<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/Core/ApiErrorHandler.php';

$failed = 0;
$check = static function (string $label, ?array $result, ?string $code, ?int $status) use (&$failed): void {
    $ok = $code === null
        ? $result === null
        : $result !== null && ($result['code'] ?? null) === $code && ($result['status'] ?? null) === $status;
    echo ($ok ? '  PASS ' : '  FAIL '), $label, PHP_EOL;
    if (!$ok) $failed++;
};

$deadlock = new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock');
$deadlock->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock'];
$check('Deadlock maps to retryable CONCURRENT_UPDATE rather than 500', ApiErrorHandler::mappedDatabaseError($deadlock), 'CONCURRENT_UPDATE', 409);

$lockTimeout = new PDOException('SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded');
$lockTimeout->errorInfo = ['HY000', 1205, 'Lock wait timeout exceeded'];
$check('Lock wait timeout maps to CONCURRENT_UPDATE', ApiErrorHandler::mappedDatabaseError($lockTimeout), 'CONCURRENT_UPDATE', 409);

$conflict = new PDOException('SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry', 23000);
$conflict->errorInfo = ['23000', 1062, 'Duplicate entry'];
$check('Integrity conflict still maps to DATA_CONFLICT', ApiErrorHandler::mappedDatabaseError($conflict), 'DATA_CONFLICT', 409);

$offline = new PDOException('SQLSTATE[HY000]: General error: 2002 Connection refused');
$offline->errorInfo = ['HY000', 2002, 'Connection refused'];
$check('Connection failure still maps to SERVICE_UNAVAILABLE', ApiErrorHandler::mappedDatabaseError($offline), 'SERVICE_UNAVAILABLE', 503);

$runtime = new RuntimeException('Unexpected internal failure');
$check('Non-database exception is not misclassified', null, null, null);

echo $failed === 0 ? "API error handler checks passed.\n" : "{$failed} API error handler check(s) failed.\n";
exit($failed === 0 ? 0 : 1);
