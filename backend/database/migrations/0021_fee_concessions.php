<?php
declare(strict_types=1);

// The institute's own fee concessions (DGT and Bihar fix none for private ITIs): a percent for a group of trainees.
return static function (PDO $db): void {
    $db->exec("CREATE TABLE fee_concessions (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        institute_id BIGINT UNSIGNED NOT NULL,
        concession_name VARCHAR(100) NOT NULL,
        applies_to ENUM('CHOSEN','FEMALE','SC_ST','BC_EBC','EWS','PWD') NOT NULL,
        percent DECIMAL(5,2) NOT NULL,
        charge_scope ENUM('ALL','TRAINING') NOT NULL DEFAULT 'TRAINING',
        course_year TINYINT UNSIGNED NULL,
        status ENUM('ACTIVE','INACTIVE') NOT NULL DEFAULT 'ACTIVE',
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_fee_concession_name (institute_id, concession_name),
        UNIQUE KEY uq_fee_concession_tenant (institute_id, id),
        CONSTRAINT fk_fee_concession_institute FOREIGN KEY (institute_id) REFERENCES institutes(id) ON DELETE RESTRICT,
        CONSTRAINT chk_fee_concession_percent CHECK (percent > 0 AND percent <= 100),
        CONSTRAINT chk_fee_concession_year CHECK (course_year IS NULL OR course_year IN (1, 2))
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};
