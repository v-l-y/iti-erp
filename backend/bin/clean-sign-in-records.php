<?php
declare(strict_types=1);

// Deletes sign-in bookkeeping that no rule reads any more: failed and successful sign-in attempts, password reset
// attempts and ended sessions older than 180 days. The audit log is never touched: it is the permanent record.
//   php backend/bin/clean-sign-in-records.php            preview: count the rows, change nothing
//   php backend/bin/clean-sign-in-records.php --apply    delete them in batches
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(2);
}
require_once __DIR__ . '/../src/Core/bootstrap.php';

// The longest look-back in the code is 90 days (AuthApi: an address the account has signed in from before).
const KEEP_DAYS = 180;
const DELETE_BATCH = 5000;

$cutoff = 'UTC_TIMESTAMP(6) - INTERVAL ' . KEEP_DAYS . ' DAY';
$old = [
    'auth_login_attempts' => "attempted_at < {$cutoff}",
    'auth_password_reset_attempts' => "attempted_at < {$cutoff}",
    'auth_sessions' => "absolute_expires_at < {$cutoff}",
];

try {
    $db = Database::connection();
    $apply = in_array('--apply', $argv, true);
    $summary = ['mode' => $apply ? 'apply' : 'preview', 'older_than_days' => KEEP_DAYS];
    foreach ($old as $table => $where) {
        if (!$apply) {
            $summary[$table] = (int) $db->query("SELECT COUNT(*) FROM {$table} WHERE {$where}")->fetchColumn();
            continue;
        }
        $summary[$table] = 0;
        do {
            $deleted = (int) $db->exec("DELETE FROM {$table} WHERE {$where} LIMIT " . DELETE_BATCH);
            $summary[$table] += $deleted;
        } while ($deleted === DELETE_BATCH);
    }
    fwrite(STDOUT, json_encode($summary, JSON_THROW_ON_ERROR) . "\n");
} catch (Throwable $error) {
    fwrite(STDERR, 'clean-sign-in-records: ' . $error->getMessage() . "\n");
    exit(1);
}
