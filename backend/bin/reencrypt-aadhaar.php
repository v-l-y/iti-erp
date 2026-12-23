<?php
declare(strict_types=1);

// Moves stored Aadhaar and bank account numbers to the dedicated AADHAAR_ENCRYPTION_KEY (ciphertext version v2).
//
// Run after setting AADHAAR_ENCRYPTION_KEY in backend/.env and before changing or removing AUTH_HMAC_KEY:
//   php backend/bin/reencrypt-aadhaar.php            preview: verify every row decrypts, change nothing
//   php backend/bin/reencrypt-aadhaar.php --apply    rewrite legacy rows in batches
//
// Safe to run more than once: rows already at version v2 are skipped. Run the preview again afterwards and
// expect legacy_found = 0 for students, bank_accounts and bulk_items before you rotate AUTH_HMAC_KEY.
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(2);
}

require_once __DIR__ . '/../src/Core/bootstrap.php';

const REENCRYPT_BATCH = 200;

try {
    if (!AadhaarVault::hasDedicatedKey()) {
        throw new RuntimeException('Set AADHAAR_ENCRYPTION_KEY (at least 32 characters) in backend/.env before running this tool.');
    }
    $apply = in_array('--apply', $argv, true);
    $db = Database::connection();
    $summary = [
        'mode' => $apply ? 'apply' : 'preview',
        'students' => ['legacy_found' => 0, 'converted' => 0, 'already_current' => 0],
        'bank_accounts' => ['legacy_found' => 0, 'converted' => 0, 'already_current' => 0],
        'bulk_items' => ['legacy_found' => 0, 'converted' => 0, 'already_current' => 0],
        'errors' => [],
    ];

    // 1. students: uid_cipher / uid_hash / uid_last4. Legacy ciphertext has no "v2:" prefix.
    $lastId = 0;
    while (true) {
        if ($apply) {
            $db->beginTransaction();
        }
        try {
            $select = $db->prepare(
                "SELECT id, uid_cipher, uid_hash FROM students
                 WHERE id > ? AND uid_cipher IS NOT NULL AND uid_cipher NOT LIKE 'v2:%'
                 ORDER BY id LIMIT " . REENCRYPT_BATCH . ($apply ? ' FOR UPDATE' : '')
            );
            $select->execute([$lastId]);
            $rows = $select->fetchAll();
            if ($rows === []) {
                if ($apply) $db->commit();
                break;
            }
            $update = $apply
                ? $db->prepare('UPDATE students SET uid_cipher = ?, uid_hash = ?, uid_last4 = ? WHERE id = ? AND uid_cipher = ?')
                : null;
            foreach ($rows as $row) {
                $lastId = (int) $row['id'];
                $summary['students']['legacy_found']++;
                try {
                    $plain = AadhaarVault::reveal((string) $row['uid_cipher']);
                    $protected = AadhaarVault::protect($plain);
                } catch (Throwable $error) {
                    $summary['errors'][] = "student {$row['id']}: " . $error->getMessage();
                    continue;
                }
                if ($update !== null) {
                    $update->execute([
                        $protected['uid_cipher'], $protected['uid_hash'], $protected['uid_last4'],
                        $row['id'], $row['uid_cipher'],
                    ]);
                    if ($update->rowCount() === 1) $summary['students']['converted']++;
                }
            }
            if ($apply) $db->commit();
        } catch (Throwable $error) {
            if ($apply && $db->inTransaction()) $db->rollBack();
            if ($error instanceof PDOException && (string) $error->getCode() === '23000') {
                $summary['errors'][] = 'student batch after id ' . $lastId . ': a converted Aadhaar hash already exists on another trainee in the same institute. Resolve the duplicate, then run again.';
                break;
            }
            throw $error;
        }
    }
    $summary['students']['already_current'] = (int) $db->query(
        "SELECT COUNT(*) FROM students WHERE uid_cipher LIKE 'v2:%'"
    )->fetchColumn();

    // 2. students.bank_account_cipher, one row at a time: each update applies only while the row is unchanged.
    $legacyBank = $db->query(
        "SELECT id, bank_account_cipher FROM students WHERE bank_account_cipher IS NOT NULL AND bank_account_cipher NOT LIKE 'v2:%' ORDER BY id"
    )->fetchAll();
    $updateBank = $db->prepare('UPDATE students SET bank_account_cipher = ?, bank_account_last4 = ? WHERE id = ? AND bank_account_cipher = ?');
    foreach ($legacyBank as $row) {
        $summary['bank_accounts']['legacy_found']++;
        try {
            $protected = BankAccountVault::protect(BankAccountVault::reveal((string) $row['bank_account_cipher']));
        } catch (Throwable $error) {
            $summary['errors'][] = "bank account of student {$row['id']}: " . $error->getMessage();
            continue;
        }
        if ($apply) {
            $updateBank->execute([$protected['bank_account_cipher'], $protected['bank_account_last4'], $row['id'], $row['bank_account_cipher']]);
            $summary['bank_accounts']['converted'] += $updateBank->rowCount();
        }
    }
    $summary['bank_accounts']['already_current'] = (int) $db->query(
        "SELECT COUNT(*) FROM students WHERE bank_account_cipher LIKE 'v2:%'"
    )->fetchColumn();

    // 3. bulk_operation_items.input_data: CSV imports hold the encrypted Aadhaar in a JSON column until processed.
    $lastId = 0;
    while (true) {
        if ($apply) {
            $db->beginTransaction();
        }
        try {
            $select = $db->prepare(
                "SELECT id, input_data FROM bulk_operation_items
                 WHERE id > ? AND JSON_EXTRACT(input_data, '$.uid_cipher') IS NOT NULL
                   AND JSON_UNQUOTE(JSON_EXTRACT(input_data, '$.uid_cipher')) NOT LIKE 'v2:%'
                 ORDER BY id LIMIT " . REENCRYPT_BATCH . ($apply ? ' FOR UPDATE' : '')
            );
            $select->execute([$lastId]);
            $rows = $select->fetchAll();
            if ($rows === []) {
                if ($apply) $db->commit();
                break;
            }
            $update = $apply
                ? $db->prepare("UPDATE bulk_operation_items SET input_data = JSON_SET(input_data, '$.uid_cipher', ?) WHERE id = ?")
                : null;
            foreach ($rows as $row) {
                $lastId = (int) $row['id'];
                $summary['bulk_items']['legacy_found']++;
                $stored = json_decode((string) $row['input_data'], true);
                $cipher = is_array($stored) ? ($stored['uid_cipher'] ?? null) : null;
                if (!is_string($cipher) || $cipher === '') continue;
                try {
                    $protected = AadhaarVault::protect(AadhaarVault::reveal($cipher));
                } catch (Throwable $error) {
                    $summary['errors'][] = "bulk item {$row['id']}: " . $error->getMessage();
                    continue;
                }
                if ($update !== null) {
                    $update->execute([$protected['uid_cipher'], $row['id']]);
                    if ($update->rowCount() === 1) $summary['bulk_items']['converted']++;
                }
            }
            if ($apply) $db->commit();
        } catch (Throwable $error) {
            if ($apply && $db->inTransaction()) $db->rollBack();
            throw $error;
        }
    }
    $summary['bulk_items']['already_current'] = (int) $db->query(
        "SELECT COUNT(*) FROM bulk_operation_items WHERE JSON_UNQUOTE(JSON_EXTRACT(input_data, '$.uid_cipher')) LIKE 'v2:%'"
    )->fetchColumn();

    echo json_encode($summary, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), PHP_EOL;
    if ($summary['errors'] !== []) {
        fwrite(STDERR, count($summary['errors']) . " row(s) could not be converted; see the report above.\n");
        exit(1);
    }
    if (!$apply && $summary['students']['legacy_found'] + $summary['bank_accounts']['legacy_found'] + $summary['bulk_items']['legacy_found'] > 0) {
        echo "Preview only. Run again with --apply to convert.\n";
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'Aadhaar re-encryption: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
