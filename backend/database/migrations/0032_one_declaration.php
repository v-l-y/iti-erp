<?php
declare(strict_types=1);

// The declaration repeated the admission undertaking. One signed paper is recorded: admission_undertaking.
return static function (PDO $db): void {
    $only = (int) $db->query('SELECT COUNT(*) FROM admissions WHERE declaration_accepted = 1 AND admission_undertaking = 0')->fetchColumn();
    if ($only > 0) {
        throw new RuntimeException("{$only} admissions have the declaration without the signed undertaking; record it first. Nothing was changed.");
    }
    $db->exec('ALTER TABLE admissions DROP CONSTRAINT chk_admission_declaration, DROP COLUMN declaration_accepted,
        ADD CONSTRAINT chk_admission_declaration CHECK ((declared_by IS NULL) = (declared_by_name IS NULL) AND (declared_on IS NULL) = (declared_by_name IS NULL))');
};
