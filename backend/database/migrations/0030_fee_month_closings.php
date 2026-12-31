<?php
declare(strict_types=1);

// The Principal closes finished fee months; the latest row of an institute says up to which day.
return static function (PDO $db): void {
    $db->exec("CREATE TABLE fee_month_closings (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        institute_id BIGINT UNSIGNED NOT NULL,
        action ENUM('CLOSE','REOPEN') NOT NULL,
        closed_to DATE NULL,
        reason VARCHAR(500) NULL,
        changed_by BIGINT UNSIGNED NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_fee_month_closing_latest (institute_id, id),
        CONSTRAINT fk_fee_month_closing_institute FOREIGN KEY (institute_id) REFERENCES institutes(id) ON DELETE RESTRICT,
        CONSTRAINT fk_fee_month_closing_user FOREIGN KEY (changed_by) REFERENCES users(id) ON DELETE RESTRICT
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};
