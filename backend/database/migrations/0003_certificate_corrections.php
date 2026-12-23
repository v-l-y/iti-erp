<?php
declare(strict_types=1);

// The Principal can correct an issued certificate's number or date; every change keeps its before and after values.
return static function (PDO $db): void {
    $db->exec('CREATE TABLE student_certificate_corrections (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            institute_id BIGINT UNSIGNED NOT NULL,
            student_certificate_id BIGINT UNSIGNED NOT NULL,
            before_snapshot JSON NOT NULL,
            after_snapshot JSON NOT NULL,
            reason VARCHAR(500) NOT NULL,
            corrected_by BIGINT UNSIGNED NOT NULL,
            corrected_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_certificate_correction (institute_id, student_certificate_id, corrected_at),
            CONSTRAINT fk_certificate_correction_certificate FOREIGN KEY (student_certificate_id)
                REFERENCES student_certificates(id) ON DELETE RESTRICT,
            CONSTRAINT fk_certificate_correction_user FOREIGN KEY (corrected_by)
                REFERENCES users(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
};
