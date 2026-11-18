-- MULTI-INSTITUTE ITI ERP
-- MySQL 8.0.16+
-- Create tables in dependency order.

-- ========================================
-- 01. CTS TRADES (GLOBAL)
-- ========================================

CREATE TABLE cts_trades (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,

    trade_name VARCHAR(200) NOT NULL,
    dgt_trade_code VARCHAR(50) NOT NULL,
    trade_code VARCHAR(50) NULL,

    duration_months SMALLINT UNSIGNED NOT NULL,
    unit_strength SMALLINT UNSIGNED NOT NULL,

    status ENUM('ACTIVE', 'INACTIVE')
        NOT NULL DEFAULT 'ACTIVE',

    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    UNIQUE KEY uq_cts_dgt_code (dgt_trade_code),
    UNIQUE KEY uq_cts_trade_code (trade_code),

    CONSTRAINT chk_cts_duration
        CHECK (duration_months > 0),

    CONSTRAINT chk_cts_strength
        CHECK (unit_strength > 0)

) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;


-- ========================================
-- 02. SHIFTS (GLOBAL)
-- ========================================

CREATE TABLE shifts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,

    shift_number SMALLINT UNSIGNED NOT NULL,
    shift_name VARCHAR(100) NOT NULL,

    status ENUM('ACTIVE', 'INACTIVE')
        NOT NULL DEFAULT 'ACTIVE',

    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    UNIQUE KEY uq_shift_number (shift_number),

    CONSTRAINT chk_shift_number
        CHECK (shift_number > 0)

) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;


-- ========================================
-- 03. INSTITUTES
-- ========================================

CREATE TABLE institutes (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,

    official_name VARCHAR(200) NOT NULL,
    mis_code VARCHAR(30) NOT NULL,

    institute_type ENUM('PRIVATE')
        NOT NULL DEFAULT 'PRIVATE',

    complete_address TEXT NOT NULL,
    village_city VARCHAR(150) NOT NULL,
    block_locality VARCHAR(150) NULL,
    district VARCHAR(100) NOT NULL,

    state VARCHAR(100) NOT NULL DEFAULT 'Bihar',
    pin_code CHAR(6) NOT NULL,

    latitude DECIMAL(10,8) NOT NULL,
    longitude DECIMAL(11,8) NOT NULL,

    is_msti_unserved_block BOOLEAN NOT NULL DEFAULT FALSE,

    contact_number VARCHAR(15) NULL,
    email VARCHAR(191) NULL,

    status ENUM('ACTIVE', 'INACTIVE')
        NOT NULL DEFAULT 'ACTIVE',

    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    UNIQUE KEY uq_institute_mis_code (mis_code),

    CONSTRAINT chk_institute_pin
        CHECK (pin_code REGEXP '^[0-9]{6}$'),

    CONSTRAINT chk_institute_latitude
        CHECK (latitude BETWEEN -90 AND 90),

    CONSTRAINT chk_institute_longitude
        CHECK (longitude BETWEEN -180 AND 180)

) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;


-- ========================================
-- 04. TRADE UNITS (INSTITUTE-WISE)
-- ========================================

CREATE TABLE trade_units (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,

    institute_id BIGINT UNSIGNED NOT NULL,
    cts_trade_id BIGINT UNSIGNED NOT NULL,

    unit_number SMALLINT UNSIGNED NOT NULL,

    affiliation_order_number VARCHAR(100) NULL,

    affiliation_status ENUM(
        'PENDING',
        'AFFILIATED',
        'SUSPENDED',
        'DEAFFILIATED'
    ) NOT NULL DEFAULT 'PENDING',

    status ENUM('ACTIVE', 'INACTIVE')
        NOT NULL DEFAULT 'ACTIVE',

    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    CONSTRAINT fk_trade_units_institute
        FOREIGN KEY (institute_id)
        REFERENCES institutes(id)
        ON DELETE RESTRICT,

    CONSTRAINT fk_trade_units_trade
        FOREIGN KEY (cts_trade_id)
        REFERENCES cts_trades(id)
        ON DELETE RESTRICT,

    UNIQUE KEY uq_trade_unit
        (institute_id, cts_trade_id, unit_number),

    UNIQUE KEY uq_trade_unit_tenant
        (institute_id, id),

    CONSTRAINT chk_trade_unit_number
        CHECK (unit_number > 0)

) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;


-- ========================================
-- 05. ITSU REGISTER
-- ========================================

CREATE TABLE itsu_register (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,

    institute_id BIGINT UNSIGNED NOT NULL,
    trade_unit_id BIGINT UNSIGNED NOT NULL,
    shift_id BIGINT UNSIGNED NOT NULL,

    status ENUM('ACTIVE', 'INACTIVE')
        NOT NULL DEFAULT 'ACTIVE',

    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    CONSTRAINT fk_itsu_institute
        FOREIGN KEY (institute_id)
        REFERENCES institutes(id)
        ON DELETE RESTRICT,

    CONSTRAINT fk_itsu_trade_unit
        FOREIGN KEY (institute_id, trade_unit_id)
        REFERENCES trade_units(institute_id, id)
        ON DELETE RESTRICT,

    CONSTRAINT fk_itsu_shift
        FOREIGN KEY (shift_id)
        REFERENCES shifts(id)
        ON DELETE RESTRICT,

    UNIQUE KEY uq_itsu_mapping
        (institute_id, trade_unit_id, shift_id),

    UNIQUE KEY uq_itsu_tenant
        (institute_id, id)

) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;

-- =======================================================
-- 06-23. FEE MANAGEMENT V1.0 (18 TABLES) — FOUNDATION
-- Fee Structure applies to Institute + CTS Trade ONLY.
-- No fee_structure_applicabilities, academic year, session,
-- course year or batch type dimensions in fee structures.
-- This is the initial schema blueprint, NOT a migration.
-- Enrollments and users are not yet in the baseline: actor
-- and enrollment IDs are held pending FK integration.
-- Financial posting and immutability require application
-- transactions, locking, RBAC and audit enforcement.
-- =======================================================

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
    UNIQUE KEY uq_fee_structure_trade_tenant (institute_id, id, cts_trade_id),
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
    UNIQUE KEY uq_fee_structure_item_source (institute_id, id, fee_structure_id, fee_head_id),
    KEY idx_fee_item_structure_tenant (institute_id, fee_structure_id),
    KEY idx_fee_item_head_tenant (institute_id, fee_head_id),
    CONSTRAINT fk_fee_item_structure FOREIGN KEY (institute_id, fee_structure_id)
        REFERENCES fee_structures(institute_id, id) ON DELETE RESTRICT,
    CONSTRAINT fk_fee_item_head FOREIGN KEY (institute_id, fee_head_id)
        REFERENCES fee_heads(institute_id, id) ON DELETE RESTRICT,
    CONSTRAINT chk_fee_item_amount CHECK (amount >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE student_fee_accounts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    enrollment_id BIGINT UNSIGNED NOT NULL,
    fee_structure_id BIGINT UNSIGNED NOT NULL,
    account_status ENUM('OPEN','SETTLED','CLOSED') NOT NULL DEFAULT 'OPEN',
    next_due_date DATE NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_student_fee_enrollment (institute_id, enrollment_id),
    UNIQUE KEY uq_student_fee_accounts_tenant (institute_id, id),
    UNIQUE KEY uq_fee_account_structure (institute_id, id, fee_structure_id),
    CONSTRAINT fk_fee_account_institute FOREIGN KEY (institute_id) REFERENCES institutes(id) ON DELETE RESTRICT,
    CONSTRAINT fk_fee_account_structure FOREIGN KEY (institute_id, fee_structure_id) REFERENCES fee_structures(institute_id, id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE student_fee_charges (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    student_fee_account_id BIGINT UNSIGNED NOT NULL,
    fee_head_id BIGINT UNSIGNED NOT NULL,
    source_structure_item_id BIGINT UNSIGNED NULL,
    fee_structure_id BIGINT UNSIGNED NOT NULL,
    description VARCHAR(255) NULL,
    amount DECIMAL(12,2) NOT NULL,
    charged_at DATETIME NOT NULL,
    created_by BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_student_fee_charges_tenant (institute_id, id),
    UNIQUE KEY uq_fee_charge_account_tenant (institute_id, id, student_fee_account_id),
    CONSTRAINT fk_fee_charge_account FOREIGN KEY (institute_id, student_fee_account_id, fee_structure_id) REFERENCES student_fee_accounts(institute_id, id, fee_structure_id) ON DELETE RESTRICT,
    CONSTRAINT fk_fee_charge_head FOREIGN KEY (institute_id, fee_head_id) REFERENCES fee_heads(institute_id, id) ON DELETE RESTRICT,
    CONSTRAINT fk_fee_charge_source_item FOREIGN KEY (institute_id, source_structure_item_id, fee_structure_id, fee_head_id) REFERENCES fee_structure_items(institute_id, id, fee_structure_id, fee_head_id) ON DELETE RESTRICT,
    CONSTRAINT chk_fee_charge_amount CHECK (amount > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE student_fee_charge_adjustments (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    student_fee_account_id BIGINT UNSIGNED NOT NULL,
    student_fee_charge_id BIGINT UNSIGNED NOT NULL,
    adjustment_number VARCHAR(60) NOT NULL,
    adjustment_type ENUM('DEBIT','CREDIT') NOT NULL,
    amount DECIMAL(12,2) NOT NULL,
    reason TEXT NOT NULL,
    status ENUM('PENDING','APPROVED','REJECTED') NOT NULL DEFAULT 'PENDING',
    requested_by BIGINT UNSIGNED NOT NULL,
    approved_by BIGINT UNSIGNED NULL,
    approved_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_fee_adjustment_number (institute_id, adjustment_number),
    CONSTRAINT fk_fee_adjustment_account FOREIGN KEY (institute_id, student_fee_account_id) REFERENCES student_fee_accounts(institute_id, id) ON DELETE RESTRICT,
    CONSTRAINT fk_fee_adjustment_charge FOREIGN KEY (institute_id, student_fee_charge_id, student_fee_account_id) REFERENCES student_fee_charges(institute_id, id, student_fee_account_id) ON DELETE RESTRICT,
    CONSTRAINT chk_fee_adjustment_approval CHECK (status <> 'APPROVED' OR (approved_by IS NOT NULL AND approved_at IS NOT NULL)),
    CONSTRAINT chk_fee_adjustment_amount CHECK (amount > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE cash_drawer_sessions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    opened_by BIGINT UNSIGNED NOT NULL,
    opened_at DATETIME NOT NULL,
    opening_balance DECIMAL(12,2) NOT NULL,
    closed_by BIGINT UNSIGNED NULL,
    closed_at DATETIME NULL,
    expected_closing_balance DECIMAL(12,2) NULL,
    actual_closing_balance DECIMAL(12,2) NULL,
    difference_amount DECIMAL(12,2) NULL,
    closing_note TEXT NULL,
    status ENUM('OPEN','CLOSED') NOT NULL DEFAULT 'OPEN',
    active_collector_id BIGINT UNSIGNED GENERATED ALWAYS AS (CASE WHEN status = 'OPEN' THEN opened_by ELSE NULL END) STORED,
    UNIQUE KEY uq_cash_drawer_sessions_tenant (institute_id, id),
    UNIQUE KEY uq_open_drawer_collector (institute_id, active_collector_id),
    CONSTRAINT fk_cash_drawer_institute FOREIGN KEY (institute_id) REFERENCES institutes(id) ON DELETE RESTRICT,
    CONSTRAINT chk_cash_opening CHECK (opening_balance >= 0),
    CONSTRAINT chk_cash_drawer_close CHECK ((status = 'OPEN' AND closed_at IS NULL AND closed_by IS NULL AND actual_closing_balance IS NULL) OR (status = 'CLOSED' AND closed_at IS NOT NULL AND closed_by IS NOT NULL AND expected_closing_balance IS NOT NULL AND actual_closing_balance IS NOT NULL AND difference_amount = actual_closing_balance - expected_closing_balance))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE fee_payments (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    student_fee_account_id BIGINT UNSIGNED NOT NULL,
    payment_number VARCHAR(60) NOT NULL,
    idempotency_key VARCHAR(100) NOT NULL,
    amount DECIMAL(12,2) NOT NULL,
    payment_method ENUM('CASH','UPI','BANK_TRANSFER','CARD','CHEQUE','OTHER') NOT NULL,
    reference_number VARCHAR(100) NULL,
    payment_date DATETIME NOT NULL,
    status ENUM('POSTED','REVERSED') NOT NULL DEFAULT 'POSTED',
    collected_by BIGINT UNSIGNED NOT NULL,
    cash_drawer_session_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_payment_number (institute_id, payment_number),
    UNIQUE KEY uq_payment_idempotency (institute_id, idempotency_key),
    UNIQUE KEY uq_fee_payments_tenant (institute_id, id),
    UNIQUE KEY uq_fee_payment_account_tenant (institute_id, id, student_fee_account_id),
    CONSTRAINT fk_payment_account FOREIGN KEY (institute_id, student_fee_account_id) REFERENCES student_fee_accounts(institute_id, id) ON DELETE RESTRICT,
    CONSTRAINT fk_payment_drawer FOREIGN KEY (institute_id, cash_drawer_session_id) REFERENCES cash_drawer_sessions(institute_id, id) ON DELETE RESTRICT,
    CONSTRAINT chk_payment_amount CHECK (amount > 0),
    CONSTRAINT chk_cash_payment_drawer CHECK ((payment_method = 'CASH' AND cash_drawer_session_id IS NOT NULL) OR (payment_method <> 'CASH' AND cash_drawer_session_id IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE fee_payment_allocations (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    fee_payment_id BIGINT UNSIGNED NOT NULL,
    student_fee_charge_id BIGINT UNSIGNED NOT NULL,
    student_fee_account_id BIGINT UNSIGNED NOT NULL,
    allocated_amount DECIMAL(12,2) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_payment_charge (fee_payment_id, student_fee_charge_id),
    CONSTRAINT fk_alloc_payment FOREIGN KEY (institute_id, fee_payment_id, student_fee_account_id) REFERENCES fee_payments(institute_id, id, student_fee_account_id) ON DELETE RESTRICT,
    CONSTRAINT fk_alloc_charge FOREIGN KEY (institute_id, student_fee_charge_id, student_fee_account_id) REFERENCES student_fee_charges(institute_id, id, student_fee_account_id) ON DELETE RESTRICT,
    CONSTRAINT chk_payment_allocation CHECK (allocated_amount > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE fee_due_updates (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    student_fee_account_id BIGINT UNSIGNED NOT NULL,
    payment_id BIGINT UNSIGNED NULL,
    previous_due_date DATE NULL,
    next_due_date DATE NULL,
    change_source ENUM('PAYMENT','MANUAL','POLICY','SETTLEMENT','REVERSAL') NOT NULL,
    reason VARCHAR(500) NULL,
    updated_by BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_due_account FOREIGN KEY (institute_id, student_fee_account_id) REFERENCES student_fee_accounts(institute_id, id) ON DELETE RESTRICT,
    CONSTRAINT fk_due_payment FOREIGN KEY (institute_id, payment_id) REFERENCES fee_payments(institute_id, id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE fee_receipts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    payment_id BIGINT UNSIGNED NOT NULL,
    receipt_number VARCHAR(60) NOT NULL,
    issued_at DATETIME NOT NULL,
    issued_by BIGINT UNSIGNED NOT NULL,
    status ENUM('ISSUED','VOID') NOT NULL DEFAULT 'ISSUED',
    voided_at DATETIME NULL,
    void_reason VARCHAR(500) NULL,
    UNIQUE KEY uq_receipt_number (institute_id, receipt_number),
    UNIQUE KEY uq_receipt_payment (payment_id),
    CONSTRAINT fk_receipt_payment FOREIGN KEY (institute_id, payment_id) REFERENCES fee_payments(institute_id, id) ON DELETE RESTRICT,
    CONSTRAINT chk_receipt_void CHECK ((status = 'ISSUED' AND voided_at IS NULL) OR (status = 'VOID' AND voided_at IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE fee_waivers (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    student_fee_account_id BIGINT UNSIGNED NOT NULL,
    waiver_number VARCHAR(60) NOT NULL,
    amount DECIMAL(12,2) NOT NULL,
    reason TEXT NOT NULL,
    status ENUM('PENDING','APPROVED','REJECTED','CANCELLED') NOT NULL DEFAULT 'PENDING',
    requested_by BIGINT UNSIGNED NOT NULL,
    approved_by BIGINT UNSIGNED NULL,
    approved_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_waiver_number (institute_id, waiver_number),
    UNIQUE KEY uq_fee_waivers_tenant (institute_id, id),
    UNIQUE KEY uq_fee_waiver_account_tenant (institute_id, id, student_fee_account_id),
    CONSTRAINT fk_waiver_account FOREIGN KEY (institute_id, student_fee_account_id) REFERENCES student_fee_accounts(institute_id, id) ON DELETE RESTRICT,
    CONSTRAINT chk_waiver_approval CHECK (status <> 'APPROVED' OR (approved_by IS NOT NULL AND approved_at IS NOT NULL)),
    CONSTRAINT chk_waiver_amount CHECK (amount > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE fee_waiver_allocations (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    fee_waiver_id BIGINT UNSIGNED NOT NULL,
    student_fee_charge_id BIGINT UNSIGNED NOT NULL,
    student_fee_account_id BIGINT UNSIGNED NOT NULL,
    allocated_amount DECIMAL(12,2) NOT NULL,
    UNIQUE KEY uq_waiver_charge (fee_waiver_id, student_fee_charge_id),
    CONSTRAINT fk_waiver_alloc_waiver FOREIGN KEY (institute_id, fee_waiver_id, student_fee_account_id) REFERENCES fee_waivers(institute_id, id, student_fee_account_id) ON DELETE RESTRICT,
    CONSTRAINT fk_waiver_alloc_charge FOREIGN KEY (institute_id, student_fee_charge_id, student_fee_account_id) REFERENCES student_fee_charges(institute_id, id, student_fee_account_id) ON DELETE RESTRICT,
    CONSTRAINT chk_waiver_alloc CHECK (allocated_amount > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE fee_refunds (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    student_fee_account_id BIGINT UNSIGNED NOT NULL,
    refund_number VARCHAR(60) NOT NULL,
    amount DECIMAL(12,2) NOT NULL,
    refund_method ENUM('CASH','UPI','BANK_TRANSFER','OTHER') NOT NULL,
    reference_number VARCHAR(100) NULL,
    reason TEXT NOT NULL,
    status ENUM('PENDING','APPROVED','REJECTED','PAID','CANCELLED') NOT NULL DEFAULT 'PENDING',
    requested_by BIGINT UNSIGNED NOT NULL,
    approved_by BIGINT UNSIGNED NULL,
    paid_by BIGINT UNSIGNED NULL,
    approved_at DATETIME NULL,
    refunded_at DATETIME NULL,
    cash_drawer_session_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_refund_number (institute_id, refund_number),
    UNIQUE KEY uq_fee_refunds_tenant (institute_id, id),
    UNIQUE KEY uq_fee_refund_account_tenant (institute_id, id, student_fee_account_id),
    CONSTRAINT fk_refund_account FOREIGN KEY (institute_id, student_fee_account_id) REFERENCES student_fee_accounts(institute_id, id) ON DELETE RESTRICT,
    CONSTRAINT fk_refund_drawer FOREIGN KEY (institute_id, cash_drawer_session_id) REFERENCES cash_drawer_sessions(institute_id, id) ON DELETE RESTRICT,
    CONSTRAINT chk_refund_amount CHECK (amount > 0),
    CONSTRAINT chk_refund_paid_fields CHECK ((status <> 'PAID') OR (approved_by IS NOT NULL AND approved_at IS NOT NULL AND paid_by IS NOT NULL AND refunded_at IS NOT NULL)),
    CONSTRAINT chk_refund_cash_drawer CHECK ((refund_method = 'CASH' AND (status <> 'PAID' OR cash_drawer_session_id IS NOT NULL)) OR (refund_method <> 'CASH' AND cash_drawer_session_id IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE fee_refund_allocations (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    fee_refund_id BIGINT UNSIGNED NOT NULL,
    student_fee_account_id BIGINT UNSIGNED NOT NULL,
    source_type ENUM('PAYMENT_CREDIT','CHARGE_CREDIT') NOT NULL,
    source_id BIGINT UNSIGNED NOT NULL,
    allocated_amount DECIMAL(12,2) NOT NULL,
    CONSTRAINT fk_refund_alloc_refund FOREIGN KEY (institute_id, fee_refund_id, student_fee_account_id) REFERENCES fee_refunds(institute_id, id, student_fee_account_id) ON DELETE RESTRICT,
    UNIQUE KEY uq_refund_source (fee_refund_id, source_type, source_id),
    CONSTRAINT chk_refund_alloc CHECK (allocated_amount > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE fee_payment_reversals (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    original_payment_id BIGINT UNSIGNED NOT NULL,
    reversal_number VARCHAR(60) NOT NULL,
    reason TEXT NOT NULL,
    status ENUM('PENDING','APPROVED','REJECTED','EXECUTED') NOT NULL DEFAULT 'PENDING',
    requested_by BIGINT UNSIGNED NOT NULL,
    approved_by BIGINT UNSIGNED NULL,
    reversed_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    executed_payment_id BIGINT UNSIGNED GENERATED ALWAYS AS (CASE WHEN status = 'EXECUTED' THEN original_payment_id ELSE NULL END) STORED,
    UNIQUE KEY uq_reversal_number (institute_id, reversal_number),
    UNIQUE KEY uq_single_executed_reversal (institute_id, executed_payment_id),
    CONSTRAINT fk_reversal_payment FOREIGN KEY (institute_id, original_payment_id) REFERENCES fee_payments(institute_id, id) ON DELETE RESTRICT,
    CONSTRAINT chk_reversal_approval CHECK (status <> 'EXECUTED' OR approved_by IS NOT NULL),
    CONSTRAINT chk_reversal_execution CHECK ((status = 'EXECUTED' AND reversed_at IS NOT NULL) OR (status <> 'EXECUTED' AND reversed_at IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE cash_drawer_movements (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    cash_drawer_session_id BIGINT UNSIGNED NOT NULL,
    movement_type ENUM('OPENING','PAYMENT_IN','REFUND_OUT','PAYMENT_REVERSAL_OUT','ADJUSTMENT_IN','ADJUSTMENT_OUT') NOT NULL,
    source_type VARCHAR(40) NOT NULL,
    source_id BIGINT UNSIGNED NULL,
    amount DECIMAL(12,2) NOT NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_cash_movement_drawer FOREIGN KEY (institute_id, cash_drawer_session_id) REFERENCES cash_drawer_sessions(institute_id, id) ON DELETE RESTRICT,
    CONSTRAINT chk_cash_movement_amount CHECK (amount > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE student_fee_ledger_entries (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    student_fee_account_id BIGINT UNSIGNED NOT NULL,
    entry_type ENUM('CHARGE','PAYMENT','WAIVER','REFUND','REVERSAL','ADJUSTMENT') NOT NULL,
    source_type VARCHAR(40) NOT NULL,
    source_id BIGINT UNSIGNED NOT NULL,
    debit_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    credit_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    posted_at DATETIME NOT NULL,
    posted_by BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_ledger_account FOREIGN KEY (institute_id, student_fee_account_id) REFERENCES student_fee_accounts(institute_id, id) ON DELETE RESTRICT,
    UNIQUE KEY uq_ledger_source (institute_id, entry_type, source_type, source_id),
    CONSTRAINT chk_ledger_one_side CHECK ((debit_amount > 0 AND credit_amount = 0) OR (credit_amount > 0 AND debit_amount = 0))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- FINANCIAL INTEGRITY CONTRACT (FOUNDATION)
-- The following rules require serialized application transactions/locking once
-- authenticated services are implemented; DDL CHECK cannot aggregate rows:
-- 1. Lock student_fee_accounts row; payment/waiver allocations must not exceed
--    the amount of the parent or the remaining charge balance.
-- 2. Enforce cross-institute, same-account, same-fee-structure references.
--    Composite FKs above cover charge source, allocation and waiver ownership.
-- 3. Before a refund, lock account and verified source credit; sum all
--    pending/approved/paid refund reservations and prevent over-refunding.
-- 4. Post receipt, ledger, drawer movement and due-date history atomically.
--    A correction/reversal must atomically compensate every financial effect.
-- 5. Restrict activated fee structure/item editing and posted ledger changes;
--    never accept UPDATE/DELETE from API except controlled status transitions.
-- 6. Lock cash_drawer_sessions row before payment/refund/movement posting;
--    reject when status <> 'OPEN'. No backdating into CLOSED sessions.
-- 7. Validate issued receipts correspond to posted payments, and enforce
--    actor authentication/authorization once users table exists.
-- 8. Polymorphic source_type/source_id fields demand source allowlisting,
--    existence checks and account ownership checks at posting time.
-- 9. idempotency_key must be generated once per client operation and guarded
--    with unique tenant key; retry returns prior outcome, not a new charge.
-- 10. Do not execute this schema against an existing populated database.


-- =======================================================
-- FOUNDATION DATABASE GUARDS
-- MySQL CLI imports require DELIMITER for compound triggers.
-- These guards complement (not replace) atomic PHP domain posting.
-- =======================================================
DELIMITER $$

-- Any version that was ever activated is immutable except the controlled
-- ACTIVE -> INACTIVE transition; other business fields cannot change.
CREATE TRIGGER trg_fee_structure_bu
BEFORE UPDATE ON fee_structures FOR EACH ROW
BEGIN
    IF OLD.activated_at IS NOT NULL THEN
        IF NOT (OLD.status = 'ACTIVE' AND NEW.status = 'INACTIVE'
            AND OLD.id <=> NEW.id
            AND OLD.institute_id <=> NEW.institute_id
            AND OLD.cts_trade_id <=> NEW.cts_trade_id
            AND OLD.structure_code <=> NEW.structure_code
            AND OLD.structure_name <=> NEW.structure_name
            AND OLD.version_no <=> NEW.version_no
            AND OLD.effective_from <=> NEW.effective_from
            AND OLD.effective_to <=> NEW.effective_to
            AND OLD.created_by <=> NEW.created_by
            AND OLD.activated_by <=> NEW.activated_by
            AND OLD.activated_at <=> NEW.activated_at
        ) THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Activated fee structure is immutable';
        END IF;
    ELSEIF NEW.status = 'ACTIVE' THEN
        IF NOT EXISTS (
            SELECT 1 FROM fee_structure_items
            WHERE fee_structure_id = NEW.id
            GROUP BY fee_structure_id
            HAVING COUNT(*) > 0 AND SUM(amount) > 0
        ) THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Fee structure requires positive items';
        END IF;
    END IF;
END$$

CREATE TRIGGER trg_fee_structure_bd
BEFORE DELETE ON fee_structures FOR EACH ROW
BEGIN
    IF OLD.activated_at IS NOT NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Activated fee structure cannot be deleted';
    END IF;
END$$

CREATE TRIGGER trg_fee_item_bi
BEFORE INSERT ON fee_structure_items FOR EACH ROW
BEGIN
    IF EXISTS (SELECT 1 FROM fee_structures
               WHERE id = NEW.fee_structure_id AND status <> 'DRAFT') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Only DRAFT fee structure items can be changed';
    END IF;
END$$

CREATE TRIGGER trg_fee_item_bu
BEFORE UPDATE ON fee_structure_items FOR EACH ROW
BEGIN
    IF EXISTS (SELECT 1 FROM fee_structures
               WHERE id = OLD.fee_structure_id AND (status <> 'DRAFT' OR activated_at IS NOT NULL))
       OR EXISTS (SELECT 1 FROM fee_structures
                  WHERE id = NEW.fee_structure_id AND (status <> 'DRAFT' OR activated_at IS NOT NULL)) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Activated fee items are immutable';
    END IF;
END$$

CREATE TRIGGER trg_fee_item_bd
BEFORE DELETE ON fee_structure_items FOR EACH ROW
BEGIN
    IF EXISTS (SELECT 1 FROM fee_structures
               WHERE id = OLD.fee_structure_id AND (status <> 'DRAFT' OR activated_at IS NOT NULL)) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Activated fee items cannot be deleted';
    END IF;
END$$

-- A posted ledger entry can never be overwritten or deleted.
CREATE TRIGGER trg_fee_ledger_bu
BEFORE UPDATE ON student_fee_ledger_entries FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Fee ledger entries are append-only';
END$$

CREATE TRIGGER trg_fee_ledger_bd
BEFORE DELETE ON student_fee_ledger_entries FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Fee ledger entries cannot be deleted';
END$$

-- Closing cash drawer freezes monetary movements and session financial data.
CREATE TRIGGER trg_cash_drawer_bu
BEFORE UPDATE ON cash_drawer_sessions FOR EACH ROW
BEGIN
    IF OLD.status = 'CLOSED' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Closed cash drawer cannot be modified';
    END IF;
    IF NEW.status = 'OPEN' AND (
       NOT (OLD.opened_by <=> NEW.opened_by) OR
       NOT (OLD.opened_at <=> NEW.opened_at) OR
       NOT (OLD.opening_balance <=> NEW.opening_balance) OR
       NOT (OLD.institute_id <=> NEW.institute_id)
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cash drawer opening data is immutable';
    END IF;
END$$

CREATE TRIGGER trg_cash_movement_bi
BEFORE INSERT ON cash_drawer_movements FOR EACH ROW
BEGIN
    IF NOT EXISTS (SELECT 1 FROM cash_drawer_sessions
                   WHERE id = NEW.cash_drawer_session_id
                     AND institute_id = NEW.institute_id AND status = 'OPEN') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cash movement requires an OPEN drawer';
    END IF;
END$$

CREATE TRIGGER trg_cash_movement_bu
BEFORE UPDATE ON cash_drawer_movements FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cash movements are append-only';
END$$

CREATE TRIGGER trg_cash_movement_bd
BEFORE DELETE ON cash_drawer_movements FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cash movements cannot be deleted';
END$$

DELIMITER ;
