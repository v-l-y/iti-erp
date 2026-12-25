<?php
declare(strict_types=1);

// What a waiver covers. Older waivers covered every unpaid charge of the account, which the defaults say.
return static function (PDO $db): void {
    $db->exec("ALTER TABLE fee_waivers
        ADD COLUMN fee_concession_id BIGINT UNSIGNED NULL AFTER amount,
        ADD COLUMN percent DECIMAL(5,2) NULL AFTER fee_concession_id,
        ADD COLUMN charge_scope ENUM('ALL','TRAINING') NOT NULL DEFAULT 'ALL' AFTER percent,
        ADD COLUMN course_year TINYINT UNSIGNED NULL AFTER charge_scope,
        ADD CONSTRAINT fk_waiver_concession FOREIGN KEY (institute_id, fee_concession_id) REFERENCES fee_concessions(institute_id, id) ON DELETE RESTRICT");
};
