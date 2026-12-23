<?php
declare(strict_types=1);

// Encrypts the stored bank account numbers, checks that each one can be read back, then drops the clear column.
// Needs the same encryption keys in .env as the API. Back up first; delete backups with clear numbers when they expire.
return static function (PDO $db): void {
    $db->beginTransaction();
    try {
        $rows = $db->query('SELECT id, bank_account_number FROM students WHERE bank_account_number IS NOT NULL FOR UPDATE')->fetchAll(PDO::FETCH_ASSOC);
        $save = $db->prepare('UPDATE students SET bank_account_cipher = ?, bank_account_last4 = ? WHERE id = ?');
        $read = $db->prepare('SELECT bank_account_cipher FROM students WHERE id = ?');
        foreach ($rows as $row) {
            $protected = BankAccountVault::protect($row['bank_account_number']);
            $save->execute([$protected['bank_account_cipher'], $protected['bank_account_last4'], $row['id']]);
            $read->execute([$row['id']]);
            if (BankAccountVault::reveal((string) $read->fetchColumn()) !== $row['bank_account_number']) {
                throw new RuntimeException("Bank account of student {$row['id']} could not be read back; nothing was changed.");
            }
        }
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
    $db->exec('ALTER TABLE students DROP COLUMN bank_account_number');
};
