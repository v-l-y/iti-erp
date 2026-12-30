<?php
declare(strict_types=1);

// Never filled by any screen: the admission form keeps the issuing authority as text in caste_certificate_authority.
return static function (PDO $db): void {
    if ((int) $db->query('SELECT COUNT(*) FROM admissions WHERE bc_ebc_certificate_authority_id IS NOT NULL')->fetchColumn() > 0) {
        throw new RuntimeException('admissions.bc_ebc_certificate_authority_id holds data; nothing was removed.');
    }
    $db->exec('ALTER TABLE admissions DROP FOREIGN KEY fk_admission_cert_auth, DROP COLUMN bc_ebc_certificate_authority_id');
};
