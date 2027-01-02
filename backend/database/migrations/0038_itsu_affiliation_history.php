<?php
declare(strict_types=1);

return static function (PDO $db): void {
    $db->exec("CREATE TABLE itsu_affiliation_history (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        institute_id BIGINT UNSIGNED NOT NULL,
        itsu_register_id BIGINT UNSIGNED NOT NULL,
        previous_status ENUM('PENDING','AFFILIATED','SUSPENDED','DEAFFILIATED') NOT NULL,
        new_status ENUM('PENDING','AFFILIATED','SUSPENDED','DEAFFILIATED') NOT NULL,
        previous_order_number VARCHAR(100) NULL,
        new_order_number VARCHAR(100) NULL,
        previous_order_date DATE NULL,
        new_order_date DATE NULL,
        previous_session_year SMALLINT UNSIGNED NULL,
        new_session_year SMALLINT UNSIGNED NULL,
        reason VARCHAR(500) NOT NULL,
        changed_by BIGINT UNSIGNED NOT NULL,
        changed_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
        KEY idx_itsu_affiliation_history (institute_id, itsu_register_id, changed_at),
        CONSTRAINT fk_itsu_affiliation_history_itsu FOREIGN KEY (institute_id, itsu_register_id)
            REFERENCES itsu_register(institute_id, id) ON DELETE RESTRICT,
        CONSTRAINT fk_itsu_affiliation_history_user FOREIGN KEY (changed_by)
            REFERENCES users(id) ON DELETE RESTRICT
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};
