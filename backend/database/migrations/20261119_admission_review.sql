-- Upgrade the previous schema after taking a backup.
ALTER TABLE admissions MODIFY admission_status
    ENUM('PENDING','CORRECTION_REQUIRED','APPROVED','REJECTED','WITHDRAWN','CANCELLED')
    NOT NULL DEFAULT 'PENDING';

CREATE TABLE IF NOT EXISTS admission_review_history (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    admission_id BIGINT UNSIGNED NOT NULL,
    from_status ENUM('PENDING','CORRECTION_REQUIRED','APPROVED','REJECTED','WITHDRAWN','CANCELLED') NULL,
    to_status ENUM('PENDING','CORRECTION_REQUIRED','APPROVED','REJECTED','WITHDRAWN','CANCELLED') NOT NULL,
    decision_note VARCHAR(500) NULL,
    actor_user_id BIGINT UNSIGNED NOT NULL,
    occurred_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    KEY idx_admission_review_history_time (admission_id, occurred_at, id),
    CONSTRAINT fk_admission_review_history_admission FOREIGN KEY (admission_id)
        REFERENCES admissions(id) ON DELETE RESTRICT,
    CONSTRAINT fk_admission_review_history_actor FOREIGN KEY (actor_user_id)
        REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
