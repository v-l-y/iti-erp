<?php
declare(strict_types=1);

// Allow the PwD category to be filled after admission (owner's instruction, 17 December 2026).
// The old check required pwd_category whenever has_disability was TRUE; the new check only keeps
// pwd_category away from a trainee marked as not disabled. The column already allows NULL.
//   php backend/bin/upgrade-pwd-category-optional.php --database=<name> [--apply]
if (PHP_SAPI !== 'cli') exit(2);
require_once __DIR__ . '/../src/Core/bootstrap.php';

try {
    $apply = false;
    $target = null;
    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '--apply') $apply = true;
        elseif (preg_match('/^--database=([A-Za-z0-9_]+)$/D', $arg, $m)) $target = $m[1];
        else throw new InvalidArgumentException('Use --database=<name> [--apply].');
    }
    if (!in_array(ApiConfig::get('DB_HOST'), ['127.0.0.1', 'localhost', '::1'], true)) {
        throw new RuntimeException('This upgrade supports local databases only.');
    }
    $db = Database::connection();
    $database = $db->query('SELECT DATABASE()')->fetchColumn();
    echo "Target: {$database}; mode: ", $apply ? 'APPLY' : 'PREVIEW', PHP_EOL;
    if ($apply && $target !== $database) throw new RuntimeException('Apply requires --database matching the configured database. Back up first.');

    $query = $db->prepare("SELECT CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'students' AND CONSTRAINT_NAME = 'chk_student_pwd_category'");
    $query->execute();
    $clause = $query->fetchColumn();
    $needsReplace = $clause !== false && preg_match('/pwd_category`?\s+is\s+not\s+null/i', (string) $clause) === 1;
    $newCheck = "ALTER TABLE students ADD CONSTRAINT chk_student_pwd_category CHECK
        ((has_disability = FALSE AND pwd_category IS NULL) OR has_disability = TRUE)";
    $statements = [];
    if ($needsReplace) {
        $statements[] = 'ALTER TABLE students DROP CONSTRAINT chk_student_pwd_category';
        $statements[] = $newCheck;
    } elseif ($clause === false) {
        $statements[] = $newCheck;
    }
    if ($statements === []) {
        echo "Nothing to do: PwD category can already be NULL when has_disability is TRUE.\n";
        exit(0);
    }
    foreach ($statements as $sql) {
        echo preg_replace('/\s+/', ' ', trim($sql)), ";\n";
        if ($apply) $db->exec($sql);
    }
    echo $apply ? "Applied. A trainee marked as disabled may now record the PwD category later.\n"
        : "Preview only. Back up, then re-run with --apply --database={$database}.\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'Upgrade failed: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
