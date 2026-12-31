<?php
declare(strict_types=1);

// The trainee signs the printed form; the ERP does not ask about the signature again (owner decision, 1 January 2027).
return static function (PDO $db): void {
    $db->exec('ALTER TABLE admissions DROP CONSTRAINT chk_admission_declaration, DROP COLUMN admission_undertaking,
        DROP COLUMN declared_by, DROP COLUMN declared_by_name, DROP COLUMN declared_on, DROP COLUMN declared_place');
};
