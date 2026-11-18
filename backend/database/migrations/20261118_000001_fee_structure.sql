-- MULTI-INSTITUTE ITI ERP — Fee Structure V1.0
-- Frozen identity: institute + CTS trade ONLY.
-- No Academic Year, Session, Course Year, Batch Type or applicability table.
-- MySQL 8.0.16+. Forward-only; do not auto-execute.
-- Depends on baseline tables: institutes, cts_trades.

CREATE TABLE fee_heads (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    head_code VARCHAR(40) NOT NULL,
    head_name VARCHAR(150) NOT NULL,
    description VARCHAR(500) NULL,
    status ENUM('ACTIVE', 'INACTIVE') NOT NULL DEFAULT 'ACTIVE',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    UNIQUE KEY uq_fee_head_code (institute_id, head_code),
    UNIQUE KEY uq_fee_head_tenant (institute_id, id),
    CONSTRAINT fk_fee_head_institute FOREIGN KEY (institute_id)
        REFERENCES institutes(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


CREATE TABLE fee_structures (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    cts_trade_id BIGINT UNSIGNED NOT NULL,
    structure_code VARCHAR(50) NOT NULL,
    structure_name VARCHAR(150) NOT NULL,
    version_no SMALLINT UNSIGNED NOT NULL,
    effective_from DATE NOT NULL,
    effective_to DATE NULL,
    status ENUM('DRAFT', 'ACTIVE', 'INACTIVE') NOT NULL DEFAULT 'DRAFT',
    -- Only ACTIVE rows participate in the uniqueness constraint.
    -- NULLs for DRAFT/INACTIVE permit multiple historical versions.
    active_trade_id BIGINT UNSIGNED GENERATED ALWAYS AS
        (CASE WHEN status = 'ACTIVE' THEN cts_trade_id ELSE NULL END) STORED,
    -- User FK deferred until the users table is defined in the ERP baseline.
    created_by BIGINT UNSIGNED NULL,
    activated_by BIGINT UNSIGNED NULL,
    activated_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    UNIQUE KEY uq_fee_structure_version (institute_id, structure_code, version_no),
    UNIQUE KEY uq_fee_structure_trade_version (institute_id, cts_trade_id, version_no),
    UNIQUE KEY uq_fee_structure_active_trade (institute_id, active_trade_id),
    UNIQUE KEY uq_fee_structure_tenant (institute_id, id),
    KEY idx_fee_structure_trade_status (institute_id, cts_trade_id, status),
    CONSTRAINT fk_fee_structure_institute FOREIGN KEY (institute_id)
        REFERENCES institutes(id) ON DELETE RESTRICT,
    CONSTRAINT fk_fee_structure_trade FOREIGN KEY (cts_trade_id)
        REFERENCES cts_trades(id) ON DELETE RESTRICT,
    CONSTRAINT chk_fee_structure_version CHECK (version_no > 0),
    CONSTRAINT chk_fee_structure_dates CHECK
        (effective_to IS NULL OR effective_to >= effective_from),
    CONSTRAINT chk_fee_structure_activation CHECK
        (status <> 'ACTIVE' OR (activated_by IS NOT NULL AND activated_at IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


CREATE TABLE fee_structure_items (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    fee_structure_id BIGINT UNSIGNED NOT NULL,
    fee_head_id BIGINT UNSIGNED NOT NULL,
    amount DECIMAL(12,2) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,

    UNIQUE KEY uq_fee_structure_head (fee_structure_id, fee_head_id),
    KEY idx_fee_item_structure_tenant (institute_id, fee_structure_id),
    KEY idx_fee_item_head_tenant (institute_id, fee_head_id),
    CONSTRAINT fk_fee_item_structure FOREIGN KEY (institute_id, fee_structure_id)
        REFERENCES fee_structures(institute_id, id) ON DELETE RESTRICT,
    CONSTRAINT fk_fee_item_head FOREIGN KEY (institute_id, fee_head_id)
        REFERENCES fee_heads(institute_id, id) ON DELETE RESTRICT,
    CONSTRAINT chk_fee_item_amount CHECK (amount >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
