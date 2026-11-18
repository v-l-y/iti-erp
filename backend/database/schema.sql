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
-- 06-09. ACADEMIC YEAR, BATCH AND ADMISSION
-- DGT upload fields are stored on the trainee/admission or resolved
-- through institute -> batch -> ITSU -> trade unit -> CTS trade.
-- PRN is generated only after trainee verification.
-- =======================================================

CREATE TABLE academic_years (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    year_code VARCHAR(9) NOT NULL,
    starts_on DATE NOT NULL,
    ends_on DATE NOT NULL,
    status ENUM('PLANNED','ACTIVE','COMPLETED') NOT NULL DEFAULT 'PLANNED',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_academic_year_code (year_code),
    CONSTRAINT chk_academic_year_dates CHECK (ends_on > starts_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE batches (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    itsu_register_id BIGINT UNSIGNED NOT NULL,
    academic_year_id BIGINT UNSIGNED NOT NULL,
    batch_code VARCHAR(50) NOT NULL,
    batch_type ENUM('REGULAR','BATCH_I','BATCH_II') NOT NULL DEFAULT 'REGULAR',
    status ENUM('PLANNED','ACTIVE','COMPLETED','CANCELLED') NOT NULL DEFAULT 'PLANNED',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_batch_code (institute_id, batch_code),
    UNIQUE KEY uq_batch_tenant (institute_id, id),
    KEY idx_batch_itsu_year (institute_id, itsu_register_id, academic_year_id),
    CONSTRAINT fk_batch_itsu FOREIGN KEY (institute_id, itsu_register_id)
        REFERENCES itsu_register(institute_id, id) ON DELETE RESTRICT,
    CONSTRAINT fk_batch_academic_year FOREIGN KEY (academic_year_id)
        REFERENCES academic_years(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE students (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    full_name VARCHAR(99) NOT NULL,
    mobile_number CHAR(10) NOT NULL,
    uid_number CHAR(12) NULL,
    gender ENUM('MALE','FEMALE','OTHERS') NOT NULL,
    date_of_birth DATE NOT NULL,
    father_guardian_name VARCHAR(99) NOT NULL,
    mother_name VARCHAR(99) NOT NULL,
    email VARCHAR(254) NOT NULL,
    category ENUM('GENERAL','OBC','SC','ST') NOT NULL,
    highest_qualification ENUM('8TH','10TH','12TH','DIPLOMA','GRADUATE_AND_ABOVE') NOT NULL,
    has_disability BOOLEAN NOT NULL,
    pwd_category ENUM('BLIND','DEAF','MOTOR_DISABILITY','MENTAL_DISABILITY') NULL,
    economically_weaker_section BOOLEAN NOT NULL,
    apaar_id CHAR(12) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_student_mobile (mobile_number),
    UNIQUE KEY uq_student_uid (uid_number),
    UNIQUE KEY uq_student_email (email),
    UNIQUE KEY uq_student_apaar (apaar_id),
    UNIQUE KEY uq_student_tenant (institute_id, id),
    CONSTRAINT fk_student_institute FOREIGN KEY (institute_id)
        REFERENCES institutes(id) ON DELETE RESTRICT,
    CONSTRAINT chk_student_mobile CHECK (mobile_number REGEXP '^[0-9]{10} (18 TABLES) — FOUNDATION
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
    student_fee_account_id BIGINT UNSIGNED NOT NULL,
    receipt_number VARCHAR(60) NOT NULL,
    -- Receipt-time snapshot, preserved even if payment is later reversed.
    received_amount DECIMAL(12,2) NOT NULL,
    payment_method ENUM('CASH','UPI','BANK_TRANSFER','CARD','CHEQUE','OTHER') NOT NULL,
    payment_reference VARCHAR(100) NULL,
    issued_at DATETIME NOT NULL,
    issued_by BIGINT UNSIGNED NOT NULL,
    status ENUM('ISSUED','VOID') NOT NULL DEFAULT 'ISSUED',
    voided_at DATETIME NULL,
    void_reason VARCHAR(500) NULL,
    UNIQUE KEY uq_receipt_number (institute_id, receipt_number),
    UNIQUE KEY uq_receipt_payment (payment_id),
    CONSTRAINT fk_receipt_payment FOREIGN KEY (institute_id, payment_id, student_fee_account_id) REFERENCES fee_payments(institute_id, id, student_fee_account_id) ON DELETE RESTRICT,
    CONSTRAINT chk_receipt_amount CHECK (received_amount > 0),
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

-- Refund source is the student fee account's verified net refundable credit.
-- A separate polymorphic source allocation table is unnecessary for V1.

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
    movement_type ENUM('PAYMENT_IN','REFUND_OUT','PAYMENT_REVERSAL_OUT','ADJUSTMENT_IN','ADJUSTMENT_OUT') NOT NULL,
    source_type VARCHAR(40) NOT NULL,
    source_id BIGINT UNSIGNED NULL,
    amount DECIMAL(12,2) NOT NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_cash_movement_drawer FOREIGN KEY (institute_id, cash_drawer_session_id) REFERENCES cash_drawer_sessions(institute_id, id) ON DELETE RESTRICT,
    -- Opening balance is recorded only in the drawer session, not duplicated here.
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


-- =======================================================
-- AUTHENTICATION V1 (8 TABLES) — DESIGN BASELINE ONLY
-- Global user identity; institute-scoped access via memberships.
-- No migrations, credentials, or seed data executed by this file.
-- The application's transaction/authentication layer MUST enforce
-- session revocation, password hashing, CSRF and tenant isolation.
-- =======================================================

CREATE TABLE users (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(191) NOT NULL,
    -- Invited identities have no password until secure activation.
    password_hash VARCHAR(255) NULL,
    display_name VARCHAR(191) NOT NULL,
    status ENUM('INVITED','ACTIVE','SUSPENDED','DISABLED') NOT NULL DEFAULT 'INVITED',
    email_verified_at DATETIME(6) NULL,
    password_changed_at DATETIME(6) NULL,
    last_login_at DATETIME(6) NULL,
    auth_version BIGINT UNSIGNED NOT NULL DEFAULT 1,
    -- Trusted one-time bootstrap; authorization expires after 24 hours.
    first_institute_setup_authorized_at DATETIME(6) NULL,
    first_institute_setup_consumed_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    UNIQUE KEY uq_auth_user_email (email),
    CONSTRAINT chk_auth_user_version CHECK (auth_version > 0),
    CONSTRAINT chk_auth_user_active_credentials CHECK (
        status <> 'ACTIVE' OR (password_hash IS NOT NULL AND email_verified_at IS NOT NULL)
    ),
    CONSTRAINT chk_auth_first_setup CHECK (
        first_institute_setup_consumed_at IS NULL OR
        (first_institute_setup_authorized_at IS NOT NULL AND
         first_institute_setup_consumed_at >= first_institute_setup_authorized_at)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE roles (
    id SMALLINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(40) NOT NULL,
    name VARCHAR(100) NOT NULL,
    status ENUM('ACTIVE','INACTIVE') NOT NULL DEFAULT 'ACTIVE',
    UNIQUE KEY uq_auth_role_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Global role-permission grants; institute access requires active membership.
-- Missing grant means DENY. Permission codes are predefined by application policy.
CREATE TABLE role_permissions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    role_id SMALLINT UNSIGNED NOT NULL,
    permission_code VARCHAR(100) NOT NULL,
    UNIQUE KEY uq_role_permission (role_id, permission_code),
    CONSTRAINT fk_role_permission_role FOREIGN KEY (role_id)
        REFERENCES roles(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE user_institute_roles (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    institute_id BIGINT UNSIGNED NOT NULL,
    role_id SMALLINT UNSIGNED NOT NULL,
    status ENUM('ACTIVE','REVOKED') NOT NULL DEFAULT 'ACTIVE',
    granted_by BIGINT UNSIGNED NULL,
    granted_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    revoked_by BIGINT UNSIGNED NULL,
    revoked_reason VARCHAR(100) NULL,
    revoked_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    -- One active role per user/institute; revoked history remains reusable.
    active_institute_id BIGINT UNSIGNED GENERATED ALWAYS AS
        (CASE WHEN status = 'ACTIVE' THEN institute_id ELSE NULL END) STORED,
    UNIQUE KEY uq_auth_active_membership (user_id, active_institute_id),
    KEY idx_auth_membership_institute (institute_id, status, role_id),
    KEY idx_auth_membership_user (user_id, status),
    CONSTRAINT fk_auth_membership_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_auth_membership_institute FOREIGN KEY (institute_id) REFERENCES institutes(id) ON DELETE RESTRICT,
    CONSTRAINT fk_auth_membership_role FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE RESTRICT,
    CONSTRAINT fk_auth_membership_granter FOREIGN KEY (granted_by) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_auth_membership_revoker FOREIGN KEY (revoked_by) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT chk_auth_membership_revoke CHECK (
        (status = 'ACTIVE' AND revoked_at IS NULL AND revoked_by IS NULL
         AND revoked_reason IS NULL)
        OR (status = 'REVOKED' AND revoked_at IS NOT NULL
            AND revoked_reason IS NOT NULL)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE auth_sessions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    token_hash BINARY(32) NOT NULL,
    auth_version BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    last_seen_at DATETIME(6) NULL,
    expires_at DATETIME(6) NOT NULL,
    absolute_expires_at DATETIME(6) NOT NULL,
    revoked_at DATETIME(6) NULL,
    revoke_reason VARCHAR(50) NULL,
    user_agent_summary VARCHAR(255) NULL,
    ip_address VARBINARY(16) NULL,
    UNIQUE KEY uq_auth_session_token_hash (token_hash),
    KEY idx_auth_session_user (user_id, revoked_at, expires_at),
    KEY idx_auth_session_expiry (expires_at),
    CONSTRAINT fk_auth_session_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT chk_auth_session_expiry CHECK (expires_at > created_at AND absolute_expires_at >= expires_at),
    CONSTRAINT chk_auth_session_version CHECK (auth_version > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE password_reset_tokens (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    -- Single-purpose tokens: invitation is not password recovery.
    token_purpose ENUM('INVITATION','PASSWORD_RESET') NOT NULL,
    token_hash BINARY(32) NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    expires_at DATETIME(6) NOT NULL,
    consumed_at DATETIME(6) NULL,
    invalidated_at DATETIME(6) NULL,
    UNIQUE KEY uq_auth_reset_token_hash (token_hash),
    KEY idx_auth_reset_user_expiry (user_id, token_purpose, expires_at),
    CONSTRAINT fk_auth_reset_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT chk_auth_reset_expiry CHECK (expires_at > created_at),
    CONSTRAINT chk_auth_reset_terminal CHECK (consumed_at IS NULL OR invalidated_at IS NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE auth_login_attempts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    normalized_identifier_hash BINARY(32) NOT NULL,
    user_id BIGINT UNSIGNED NULL,
    attempted_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    outcome ENUM('SUCCESS','BAD_CREDENTIALS','ACCOUNT_BLOCKED','RATE_LIMITED') NOT NULL,
    ip_address VARBINARY(16) NULL,
    user_agent_summary VARCHAR(255) NULL,
    KEY idx_auth_login_identifier_time (normalized_identifier_hash, attempted_at),
    KEY idx_auth_login_ip_time (ip_address, attempted_at),
    CONSTRAINT fk_auth_login_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE auth_audit_logs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    actor_user_id BIGINT UNSIGNED NULL,
    target_user_id BIGINT UNSIGNED NULL,
    institute_id BIGINT UNSIGNED NULL,
    event_code VARCHAR(60) NOT NULL,
    outcome ENUM('SUCCESS','DENIED','FAILURE') NOT NULL,
    occurred_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    ip_address VARBINARY(16) NULL,
    KEY idx_auth_audit_target_time (target_user_id, occurred_at),
    KEY idx_auth_audit_institute_time (institute_id, occurred_at),
    KEY idx_auth_audit_event_time (event_code, occurred_at),
    CONSTRAINT fk_auth_audit_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_auth_audit_target FOREIGN KEY (target_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_auth_audit_institute FOREIGN KEY (institute_id) REFERENCES institutes(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
),
    CONSTRAINT chk_student_uid CHECK
        (uid_number IS NULL OR uid_number REGEXP '^[1-9][0-9]{11} (18 TABLES) — FOUNDATION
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
    student_fee_account_id BIGINT UNSIGNED NOT NULL,
    receipt_number VARCHAR(60) NOT NULL,
    -- Receipt-time snapshot, preserved even if payment is later reversed.
    received_amount DECIMAL(12,2) NOT NULL,
    payment_method ENUM('CASH','UPI','BANK_TRANSFER','CARD','CHEQUE','OTHER') NOT NULL,
    payment_reference VARCHAR(100) NULL,
    issued_at DATETIME NOT NULL,
    issued_by BIGINT UNSIGNED NOT NULL,
    status ENUM('ISSUED','VOID') NOT NULL DEFAULT 'ISSUED',
    voided_at DATETIME NULL,
    void_reason VARCHAR(500) NULL,
    UNIQUE KEY uq_receipt_number (institute_id, receipt_number),
    UNIQUE KEY uq_receipt_payment (payment_id),
    CONSTRAINT fk_receipt_payment FOREIGN KEY (institute_id, payment_id, student_fee_account_id) REFERENCES fee_payments(institute_id, id, student_fee_account_id) ON DELETE RESTRICT,
    CONSTRAINT chk_receipt_amount CHECK (received_amount > 0),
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

-- Refund source is the student fee account's verified net refundable credit.
-- A separate polymorphic source allocation table is unnecessary for V1.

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
    movement_type ENUM('PAYMENT_IN','REFUND_OUT','PAYMENT_REVERSAL_OUT','ADJUSTMENT_IN','ADJUSTMENT_OUT') NOT NULL,
    source_type VARCHAR(40) NOT NULL,
    source_id BIGINT UNSIGNED NULL,
    amount DECIMAL(12,2) NOT NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_cash_movement_drawer FOREIGN KEY (institute_id, cash_drawer_session_id) REFERENCES cash_drawer_sessions(institute_id, id) ON DELETE RESTRICT,
    -- Opening balance is recorded only in the drawer session, not duplicated here.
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


-- =======================================================
-- AUTHENTICATION V1 (8 TABLES) — DESIGN BASELINE ONLY
-- Global user identity; institute-scoped access via memberships.
-- No migrations, credentials, or seed data executed by this file.
-- The application's transaction/authentication layer MUST enforce
-- session revocation, password hashing, CSRF and tenant isolation.
-- =======================================================

CREATE TABLE users (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(191) NOT NULL,
    -- Invited identities have no password until secure activation.
    password_hash VARCHAR(255) NULL,
    display_name VARCHAR(191) NOT NULL,
    status ENUM('INVITED','ACTIVE','SUSPENDED','DISABLED') NOT NULL DEFAULT 'INVITED',
    email_verified_at DATETIME(6) NULL,
    password_changed_at DATETIME(6) NULL,
    last_login_at DATETIME(6) NULL,
    auth_version BIGINT UNSIGNED NOT NULL DEFAULT 1,
    -- Trusted one-time bootstrap; authorization expires after 24 hours.
    first_institute_setup_authorized_at DATETIME(6) NULL,
    first_institute_setup_consumed_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    UNIQUE KEY uq_auth_user_email (email),
    CONSTRAINT chk_auth_user_version CHECK (auth_version > 0),
    CONSTRAINT chk_auth_user_active_credentials CHECK (
        status <> 'ACTIVE' OR (password_hash IS NOT NULL AND email_verified_at IS NOT NULL)
    ),
    CONSTRAINT chk_auth_first_setup CHECK (
        first_institute_setup_consumed_at IS NULL OR
        (first_institute_setup_authorized_at IS NOT NULL AND
         first_institute_setup_consumed_at >= first_institute_setup_authorized_at)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE roles (
    id SMALLINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(40) NOT NULL,
    name VARCHAR(100) NOT NULL,
    status ENUM('ACTIVE','INACTIVE') NOT NULL DEFAULT 'ACTIVE',
    UNIQUE KEY uq_auth_role_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Global role-permission grants; institute access requires active membership.
-- Missing grant means DENY. Permission codes are predefined by application policy.
CREATE TABLE role_permissions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    role_id SMALLINT UNSIGNED NOT NULL,
    permission_code VARCHAR(100) NOT NULL,
    UNIQUE KEY uq_role_permission (role_id, permission_code),
    CONSTRAINT fk_role_permission_role FOREIGN KEY (role_id)
        REFERENCES roles(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE user_institute_roles (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    institute_id BIGINT UNSIGNED NOT NULL,
    role_id SMALLINT UNSIGNED NOT NULL,
    status ENUM('ACTIVE','REVOKED') NOT NULL DEFAULT 'ACTIVE',
    granted_by BIGINT UNSIGNED NULL,
    granted_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    revoked_by BIGINT UNSIGNED NULL,
    revoked_reason VARCHAR(100) NULL,
    revoked_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    -- One active role per user/institute; revoked history remains reusable.
    active_institute_id BIGINT UNSIGNED GENERATED ALWAYS AS
        (CASE WHEN status = 'ACTIVE' THEN institute_id ELSE NULL END) STORED,
    UNIQUE KEY uq_auth_active_membership (user_id, active_institute_id),
    KEY idx_auth_membership_institute (institute_id, status, role_id),
    KEY idx_auth_membership_user (user_id, status),
    CONSTRAINT fk_auth_membership_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_auth_membership_institute FOREIGN KEY (institute_id) REFERENCES institutes(id) ON DELETE RESTRICT,
    CONSTRAINT fk_auth_membership_role FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE RESTRICT,
    CONSTRAINT fk_auth_membership_granter FOREIGN KEY (granted_by) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_auth_membership_revoker FOREIGN KEY (revoked_by) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT chk_auth_membership_revoke CHECK (
        (status = 'ACTIVE' AND revoked_at IS NULL AND revoked_by IS NULL
         AND revoked_reason IS NULL)
        OR (status = 'REVOKED' AND revoked_at IS NOT NULL
            AND revoked_reason IS NOT NULL)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE auth_sessions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    token_hash BINARY(32) NOT NULL,
    auth_version BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    last_seen_at DATETIME(6) NULL,
    expires_at DATETIME(6) NOT NULL,
    absolute_expires_at DATETIME(6) NOT NULL,
    revoked_at DATETIME(6) NULL,
    revoke_reason VARCHAR(50) NULL,
    user_agent_summary VARCHAR(255) NULL,
    ip_address VARBINARY(16) NULL,
    UNIQUE KEY uq_auth_session_token_hash (token_hash),
    KEY idx_auth_session_user (user_id, revoked_at, expires_at),
    KEY idx_auth_session_expiry (expires_at),
    CONSTRAINT fk_auth_session_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT chk_auth_session_expiry CHECK (expires_at > created_at AND absolute_expires_at >= expires_at),
    CONSTRAINT chk_auth_session_version CHECK (auth_version > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE password_reset_tokens (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    -- Single-purpose tokens: invitation is not password recovery.
    token_purpose ENUM('INVITATION','PASSWORD_RESET') NOT NULL,
    token_hash BINARY(32) NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    expires_at DATETIME(6) NOT NULL,
    consumed_at DATETIME(6) NULL,
    invalidated_at DATETIME(6) NULL,
    UNIQUE KEY uq_auth_reset_token_hash (token_hash),
    KEY idx_auth_reset_user_expiry (user_id, token_purpose, expires_at),
    CONSTRAINT fk_auth_reset_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT chk_auth_reset_expiry CHECK (expires_at > created_at),
    CONSTRAINT chk_auth_reset_terminal CHECK (consumed_at IS NULL OR invalidated_at IS NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE auth_login_attempts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    normalized_identifier_hash BINARY(32) NOT NULL,
    user_id BIGINT UNSIGNED NULL,
    attempted_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    outcome ENUM('SUCCESS','BAD_CREDENTIALS','ACCOUNT_BLOCKED','RATE_LIMITED') NOT NULL,
    ip_address VARBINARY(16) NULL,
    user_agent_summary VARCHAR(255) NULL,
    KEY idx_auth_login_identifier_time (normalized_identifier_hash, attempted_at),
    KEY idx_auth_login_ip_time (ip_address, attempted_at),
    CONSTRAINT fk_auth_login_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE auth_audit_logs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    actor_user_id BIGINT UNSIGNED NULL,
    target_user_id BIGINT UNSIGNED NULL,
    institute_id BIGINT UNSIGNED NULL,
    event_code VARCHAR(60) NOT NULL,
    outcome ENUM('SUCCESS','DENIED','FAILURE') NOT NULL,
    occurred_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    ip_address VARBINARY(16) NULL,
    KEY idx_auth_audit_target_time (target_user_id, occurred_at),
    KEY idx_auth_audit_institute_time (institute_id, occurred_at),
    KEY idx_auth_audit_event_time (event_code, occurred_at),
    CONSTRAINT fk_auth_audit_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_auth_audit_target FOREIGN KEY (target_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_auth_audit_institute FOREIGN KEY (institute_id) REFERENCES institutes(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
),
    CONSTRAINT chk_student_apaar CHECK
        (apaar_id IS NULL OR apaar_id REGEXP '^[0-9]{12} (18 TABLES) — FOUNDATION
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
    student_fee_account_id BIGINT UNSIGNED NOT NULL,
    receipt_number VARCHAR(60) NOT NULL,
    -- Receipt-time snapshot, preserved even if payment is later reversed.
    received_amount DECIMAL(12,2) NOT NULL,
    payment_method ENUM('CASH','UPI','BANK_TRANSFER','CARD','CHEQUE','OTHER') NOT NULL,
    payment_reference VARCHAR(100) NULL,
    issued_at DATETIME NOT NULL,
    issued_by BIGINT UNSIGNED NOT NULL,
    status ENUM('ISSUED','VOID') NOT NULL DEFAULT 'ISSUED',
    voided_at DATETIME NULL,
    void_reason VARCHAR(500) NULL,
    UNIQUE KEY uq_receipt_number (institute_id, receipt_number),
    UNIQUE KEY uq_receipt_payment (payment_id),
    CONSTRAINT fk_receipt_payment FOREIGN KEY (institute_id, payment_id, student_fee_account_id) REFERENCES fee_payments(institute_id, id, student_fee_account_id) ON DELETE RESTRICT,
    CONSTRAINT chk_receipt_amount CHECK (received_amount > 0),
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

-- Refund source is the student fee account's verified net refundable credit.
-- A separate polymorphic source allocation table is unnecessary for V1.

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
    movement_type ENUM('PAYMENT_IN','REFUND_OUT','PAYMENT_REVERSAL_OUT','ADJUSTMENT_IN','ADJUSTMENT_OUT') NOT NULL,
    source_type VARCHAR(40) NOT NULL,
    source_id BIGINT UNSIGNED NULL,
    amount DECIMAL(12,2) NOT NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_cash_movement_drawer FOREIGN KEY (institute_id, cash_drawer_session_id) REFERENCES cash_drawer_sessions(institute_id, id) ON DELETE RESTRICT,
    -- Opening balance is recorded only in the drawer session, not duplicated here.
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


-- =======================================================
-- AUTHENTICATION V1 (8 TABLES) — DESIGN BASELINE ONLY
-- Global user identity; institute-scoped access via memberships.
-- No migrations, credentials, or seed data executed by this file.
-- The application's transaction/authentication layer MUST enforce
-- session revocation, password hashing, CSRF and tenant isolation.
-- =======================================================

CREATE TABLE users (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(191) NOT NULL,
    -- Invited identities have no password until secure activation.
    password_hash VARCHAR(255) NULL,
    display_name VARCHAR(191) NOT NULL,
    status ENUM('INVITED','ACTIVE','SUSPENDED','DISABLED') NOT NULL DEFAULT 'INVITED',
    email_verified_at DATETIME(6) NULL,
    password_changed_at DATETIME(6) NULL,
    last_login_at DATETIME(6) NULL,
    auth_version BIGINT UNSIGNED NOT NULL DEFAULT 1,
    -- Trusted one-time bootstrap; authorization expires after 24 hours.
    first_institute_setup_authorized_at DATETIME(6) NULL,
    first_institute_setup_consumed_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    UNIQUE KEY uq_auth_user_email (email),
    CONSTRAINT chk_auth_user_version CHECK (auth_version > 0),
    CONSTRAINT chk_auth_user_active_credentials CHECK (
        status <> 'ACTIVE' OR (password_hash IS NOT NULL AND email_verified_at IS NOT NULL)
    ),
    CONSTRAINT chk_auth_first_setup CHECK (
        first_institute_setup_consumed_at IS NULL OR
        (first_institute_setup_authorized_at IS NOT NULL AND
         first_institute_setup_consumed_at >= first_institute_setup_authorized_at)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE roles (
    id SMALLINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(40) NOT NULL,
    name VARCHAR(100) NOT NULL,
    status ENUM('ACTIVE','INACTIVE') NOT NULL DEFAULT 'ACTIVE',
    UNIQUE KEY uq_auth_role_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Global role-permission grants; institute access requires active membership.
-- Missing grant means DENY. Permission codes are predefined by application policy.
CREATE TABLE role_permissions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    role_id SMALLINT UNSIGNED NOT NULL,
    permission_code VARCHAR(100) NOT NULL,
    UNIQUE KEY uq_role_permission (role_id, permission_code),
    CONSTRAINT fk_role_permission_role FOREIGN KEY (role_id)
        REFERENCES roles(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE user_institute_roles (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    institute_id BIGINT UNSIGNED NOT NULL,
    role_id SMALLINT UNSIGNED NOT NULL,
    status ENUM('ACTIVE','REVOKED') NOT NULL DEFAULT 'ACTIVE',
    granted_by BIGINT UNSIGNED NULL,
    granted_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    revoked_by BIGINT UNSIGNED NULL,
    revoked_reason VARCHAR(100) NULL,
    revoked_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    -- One active role per user/institute; revoked history remains reusable.
    active_institute_id BIGINT UNSIGNED GENERATED ALWAYS AS
        (CASE WHEN status = 'ACTIVE' THEN institute_id ELSE NULL END) STORED,
    UNIQUE KEY uq_auth_active_membership (user_id, active_institute_id),
    KEY idx_auth_membership_institute (institute_id, status, role_id),
    KEY idx_auth_membership_user (user_id, status),
    CONSTRAINT fk_auth_membership_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_auth_membership_institute FOREIGN KEY (institute_id) REFERENCES institutes(id) ON DELETE RESTRICT,
    CONSTRAINT fk_auth_membership_role FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE RESTRICT,
    CONSTRAINT fk_auth_membership_granter FOREIGN KEY (granted_by) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_auth_membership_revoker FOREIGN KEY (revoked_by) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT chk_auth_membership_revoke CHECK (
        (status = 'ACTIVE' AND revoked_at IS NULL AND revoked_by IS NULL
         AND revoked_reason IS NULL)
        OR (status = 'REVOKED' AND revoked_at IS NOT NULL
            AND revoked_reason IS NOT NULL)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE auth_sessions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    token_hash BINARY(32) NOT NULL,
    auth_version BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    last_seen_at DATETIME(6) NULL,
    expires_at DATETIME(6) NOT NULL,
    absolute_expires_at DATETIME(6) NOT NULL,
    revoked_at DATETIME(6) NULL,
    revoke_reason VARCHAR(50) NULL,
    user_agent_summary VARCHAR(255) NULL,
    ip_address VARBINARY(16) NULL,
    UNIQUE KEY uq_auth_session_token_hash (token_hash),
    KEY idx_auth_session_user (user_id, revoked_at, expires_at),
    KEY idx_auth_session_expiry (expires_at),
    CONSTRAINT fk_auth_session_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT chk_auth_session_expiry CHECK (expires_at > created_at AND absolute_expires_at >= expires_at),
    CONSTRAINT chk_auth_session_version CHECK (auth_version > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE password_reset_tokens (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    -- Single-purpose tokens: invitation is not password recovery.
    token_purpose ENUM('INVITATION','PASSWORD_RESET') NOT NULL,
    token_hash BINARY(32) NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    expires_at DATETIME(6) NOT NULL,
    consumed_at DATETIME(6) NULL,
    invalidated_at DATETIME(6) NULL,
    UNIQUE KEY uq_auth_reset_token_hash (token_hash),
    KEY idx_auth_reset_user_expiry (user_id, token_purpose, expires_at),
    CONSTRAINT fk_auth_reset_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT chk_auth_reset_expiry CHECK (expires_at > created_at),
    CONSTRAINT chk_auth_reset_terminal CHECK (consumed_at IS NULL OR invalidated_at IS NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE auth_login_attempts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    normalized_identifier_hash BINARY(32) NOT NULL,
    user_id BIGINT UNSIGNED NULL,
    attempted_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    outcome ENUM('SUCCESS','BAD_CREDENTIALS','ACCOUNT_BLOCKED','RATE_LIMITED') NOT NULL,
    ip_address VARBINARY(16) NULL,
    user_agent_summary VARCHAR(255) NULL,
    KEY idx_auth_login_identifier_time (normalized_identifier_hash, attempted_at),
    KEY idx_auth_login_ip_time (ip_address, attempted_at),
    CONSTRAINT fk_auth_login_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE auth_audit_logs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    actor_user_id BIGINT UNSIGNED NULL,
    target_user_id BIGINT UNSIGNED NULL,
    institute_id BIGINT UNSIGNED NULL,
    event_code VARCHAR(60) NOT NULL,
    outcome ENUM('SUCCESS','DENIED','FAILURE') NOT NULL,
    occurred_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    ip_address VARBINARY(16) NULL,
    KEY idx_auth_audit_target_time (target_user_id, occurred_at),
    KEY idx_auth_audit_institute_time (institute_id, occurred_at),
    KEY idx_auth_audit_event_time (event_code, occurred_at),
    CONSTRAINT fk_auth_audit_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_auth_audit_target FOREIGN KEY (target_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_auth_audit_institute FOREIGN KEY (institute_id) REFERENCES institutes(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
),
    CONSTRAINT chk_student_pwd_category CHECK
        ((has_disability = FALSE AND pwd_category IS NULL)
         OR (has_disability = TRUE AND pwd_category IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE admissions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    student_id BIGINT UNSIGNED NOT NULL,
    batch_id BIGINT UNSIGNED NOT NULL,
    state_registration_number VARCHAR(30) NOT NULL,
    dgt_session_code VARCHAR(15) NOT NULL,
    admitted_on DATE NOT NULL,
    trainee_type ENUM('PRIVATE','TRAINEE') NOT NULL,
    is_dual_mode BOOLEAN NOT NULL,
    admission_status ENUM('PENDING','APPROVED','REJECTED','WITHDRAWN','CANCELLED')
        NOT NULL DEFAULT 'PENDING',
    verification_status ENUM('PENDING','VERIFIED','INELIGIBLE')
        NOT NULL DEFAULT 'PENDING',
    prn VARCHAR(30) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_admission_srn (state_registration_number),
    UNIQUE KEY uq_admission_prn (prn),
    UNIQUE KEY uq_admission_tenant (institute_id, id),
    KEY idx_admission_batch (institute_id, batch_id),
    KEY idx_admission_student (institute_id, student_id),
    CONSTRAINT fk_admission_student FOREIGN KEY (institute_id, student_id)
        REFERENCES students(institute_id, id) ON DELETE RESTRICT,
    CONSTRAINT fk_admission_batch FOREIGN KEY (institute_id, batch_id)
        REFERENCES batches(institute_id, id) ON DELETE RESTRICT,
    CONSTRAINT chk_admission_srn CHECK
        (state_registration_number REGEXP '^[A-Za-z0-9]+ (18 TABLES) — FOUNDATION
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
    student_fee_account_id BIGINT UNSIGNED NOT NULL,
    receipt_number VARCHAR(60) NOT NULL,
    -- Receipt-time snapshot, preserved even if payment is later reversed.
    received_amount DECIMAL(12,2) NOT NULL,
    payment_method ENUM('CASH','UPI','BANK_TRANSFER','CARD','CHEQUE','OTHER') NOT NULL,
    payment_reference VARCHAR(100) NULL,
    issued_at DATETIME NOT NULL,
    issued_by BIGINT UNSIGNED NOT NULL,
    status ENUM('ISSUED','VOID') NOT NULL DEFAULT 'ISSUED',
    voided_at DATETIME NULL,
    void_reason VARCHAR(500) NULL,
    UNIQUE KEY uq_receipt_number (institute_id, receipt_number),
    UNIQUE KEY uq_receipt_payment (payment_id),
    CONSTRAINT fk_receipt_payment FOREIGN KEY (institute_id, payment_id, student_fee_account_id) REFERENCES fee_payments(institute_id, id, student_fee_account_id) ON DELETE RESTRICT,
    CONSTRAINT chk_receipt_amount CHECK (received_amount > 0),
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

-- Refund source is the student fee account's verified net refundable credit.
-- A separate polymorphic source allocation table is unnecessary for V1.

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
    movement_type ENUM('PAYMENT_IN','REFUND_OUT','PAYMENT_REVERSAL_OUT','ADJUSTMENT_IN','ADJUSTMENT_OUT') NOT NULL,
    source_type VARCHAR(40) NOT NULL,
    source_id BIGINT UNSIGNED NULL,
    amount DECIMAL(12,2) NOT NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_cash_movement_drawer FOREIGN KEY (institute_id, cash_drawer_session_id) REFERENCES cash_drawer_sessions(institute_id, id) ON DELETE RESTRICT,
    -- Opening balance is recorded only in the drawer session, not duplicated here.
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


-- =======================================================
-- AUTHENTICATION V1 (8 TABLES) — DESIGN BASELINE ONLY
-- Global user identity; institute-scoped access via memberships.
-- No migrations, credentials, or seed data executed by this file.
-- The application's transaction/authentication layer MUST enforce
-- session revocation, password hashing, CSRF and tenant isolation.
-- =======================================================

CREATE TABLE users (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(191) NOT NULL,
    -- Invited identities have no password until secure activation.
    password_hash VARCHAR(255) NULL,
    display_name VARCHAR(191) NOT NULL,
    status ENUM('INVITED','ACTIVE','SUSPENDED','DISABLED') NOT NULL DEFAULT 'INVITED',
    email_verified_at DATETIME(6) NULL,
    password_changed_at DATETIME(6) NULL,
    last_login_at DATETIME(6) NULL,
    auth_version BIGINT UNSIGNED NOT NULL DEFAULT 1,
    -- Trusted one-time bootstrap; authorization expires after 24 hours.
    first_institute_setup_authorized_at DATETIME(6) NULL,
    first_institute_setup_consumed_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    UNIQUE KEY uq_auth_user_email (email),
    CONSTRAINT chk_auth_user_version CHECK (auth_version > 0),
    CONSTRAINT chk_auth_user_active_credentials CHECK (
        status <> 'ACTIVE' OR (password_hash IS NOT NULL AND email_verified_at IS NOT NULL)
    ),
    CONSTRAINT chk_auth_first_setup CHECK (
        first_institute_setup_consumed_at IS NULL OR
        (first_institute_setup_authorized_at IS NOT NULL AND
         first_institute_setup_consumed_at >= first_institute_setup_authorized_at)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE roles (
    id SMALLINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(40) NOT NULL,
    name VARCHAR(100) NOT NULL,
    status ENUM('ACTIVE','INACTIVE') NOT NULL DEFAULT 'ACTIVE',
    UNIQUE KEY uq_auth_role_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Global role-permission grants; institute access requires active membership.
-- Missing grant means DENY. Permission codes are predefined by application policy.
CREATE TABLE role_permissions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    role_id SMALLINT UNSIGNED NOT NULL,
    permission_code VARCHAR(100) NOT NULL,
    UNIQUE KEY uq_role_permission (role_id, permission_code),
    CONSTRAINT fk_role_permission_role FOREIGN KEY (role_id)
        REFERENCES roles(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE user_institute_roles (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    institute_id BIGINT UNSIGNED NOT NULL,
    role_id SMALLINT UNSIGNED NOT NULL,
    status ENUM('ACTIVE','REVOKED') NOT NULL DEFAULT 'ACTIVE',
    granted_by BIGINT UNSIGNED NULL,
    granted_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    revoked_by BIGINT UNSIGNED NULL,
    revoked_reason VARCHAR(100) NULL,
    revoked_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    -- One active role per user/institute; revoked history remains reusable.
    active_institute_id BIGINT UNSIGNED GENERATED ALWAYS AS
        (CASE WHEN status = 'ACTIVE' THEN institute_id ELSE NULL END) STORED,
    UNIQUE KEY uq_auth_active_membership (user_id, active_institute_id),
    KEY idx_auth_membership_institute (institute_id, status, role_id),
    KEY idx_auth_membership_user (user_id, status),
    CONSTRAINT fk_auth_membership_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_auth_membership_institute FOREIGN KEY (institute_id) REFERENCES institutes(id) ON DELETE RESTRICT,
    CONSTRAINT fk_auth_membership_role FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE RESTRICT,
    CONSTRAINT fk_auth_membership_granter FOREIGN KEY (granted_by) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_auth_membership_revoker FOREIGN KEY (revoked_by) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT chk_auth_membership_revoke CHECK (
        (status = 'ACTIVE' AND revoked_at IS NULL AND revoked_by IS NULL
         AND revoked_reason IS NULL)
        OR (status = 'REVOKED' AND revoked_at IS NOT NULL
            AND revoked_reason IS NOT NULL)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE auth_sessions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    token_hash BINARY(32) NOT NULL,
    auth_version BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    last_seen_at DATETIME(6) NULL,
    expires_at DATETIME(6) NOT NULL,
    absolute_expires_at DATETIME(6) NOT NULL,
    revoked_at DATETIME(6) NULL,
    revoke_reason VARCHAR(50) NULL,
    user_agent_summary VARCHAR(255) NULL,
    ip_address VARBINARY(16) NULL,
    UNIQUE KEY uq_auth_session_token_hash (token_hash),
    KEY idx_auth_session_user (user_id, revoked_at, expires_at),
    KEY idx_auth_session_expiry (expires_at),
    CONSTRAINT fk_auth_session_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT chk_auth_session_expiry CHECK (expires_at > created_at AND absolute_expires_at >= expires_at),
    CONSTRAINT chk_auth_session_version CHECK (auth_version > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE password_reset_tokens (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    -- Single-purpose tokens: invitation is not password recovery.
    token_purpose ENUM('INVITATION','PASSWORD_RESET') NOT NULL,
    token_hash BINARY(32) NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    expires_at DATETIME(6) NOT NULL,
    consumed_at DATETIME(6) NULL,
    invalidated_at DATETIME(6) NULL,
    UNIQUE KEY uq_auth_reset_token_hash (token_hash),
    KEY idx_auth_reset_user_expiry (user_id, token_purpose, expires_at),
    CONSTRAINT fk_auth_reset_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT chk_auth_reset_expiry CHECK (expires_at > created_at),
    CONSTRAINT chk_auth_reset_terminal CHECK (consumed_at IS NULL OR invalidated_at IS NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE auth_login_attempts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    normalized_identifier_hash BINARY(32) NOT NULL,
    user_id BIGINT UNSIGNED NULL,
    attempted_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    outcome ENUM('SUCCESS','BAD_CREDENTIALS','ACCOUNT_BLOCKED','RATE_LIMITED') NOT NULL,
    ip_address VARBINARY(16) NULL,
    user_agent_summary VARCHAR(255) NULL,
    KEY idx_auth_login_identifier_time (normalized_identifier_hash, attempted_at),
    KEY idx_auth_login_ip_time (ip_address, attempted_at),
    CONSTRAINT fk_auth_login_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE auth_audit_logs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    actor_user_id BIGINT UNSIGNED NULL,
    target_user_id BIGINT UNSIGNED NULL,
    institute_id BIGINT UNSIGNED NULL,
    event_code VARCHAR(60) NOT NULL,
    outcome ENUM('SUCCESS','DENIED','FAILURE') NOT NULL,
    occurred_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    ip_address VARBINARY(16) NULL,
    KEY idx_auth_audit_target_time (target_user_id, occurred_at),
    KEY idx_auth_audit_institute_time (institute_id, occurred_at),
    KEY idx_auth_audit_event_time (event_code, occurred_at),
    CONSTRAINT fk_auth_audit_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_auth_audit_target FOREIGN KEY (target_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_auth_audit_institute FOREIGN KEY (institute_id) REFERENCES institutes(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
),
    CONSTRAINT chk_admission_verified_prn CHECK
        (verification_status <> 'VERIFIED' OR prn IS NOT NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =======================================================
-- 10-27. FEE MANAGEMENT V1.0 (18 TABLES) — FOUNDATION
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
    student_fee_account_id BIGINT UNSIGNED NOT NULL,
    receipt_number VARCHAR(60) NOT NULL,
    -- Receipt-time snapshot, preserved even if payment is later reversed.
    received_amount DECIMAL(12,2) NOT NULL,
    payment_method ENUM('CASH','UPI','BANK_TRANSFER','CARD','CHEQUE','OTHER') NOT NULL,
    payment_reference VARCHAR(100) NULL,
    issued_at DATETIME NOT NULL,
    issued_by BIGINT UNSIGNED NOT NULL,
    status ENUM('ISSUED','VOID') NOT NULL DEFAULT 'ISSUED',
    voided_at DATETIME NULL,
    void_reason VARCHAR(500) NULL,
    UNIQUE KEY uq_receipt_number (institute_id, receipt_number),
    UNIQUE KEY uq_receipt_payment (payment_id),
    CONSTRAINT fk_receipt_payment FOREIGN KEY (institute_id, payment_id, student_fee_account_id) REFERENCES fee_payments(institute_id, id, student_fee_account_id) ON DELETE RESTRICT,
    CONSTRAINT chk_receipt_amount CHECK (received_amount > 0),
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

-- Refund source is the student fee account's verified net refundable credit.
-- A separate polymorphic source allocation table is unnecessary for V1.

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
    movement_type ENUM('PAYMENT_IN','REFUND_OUT','PAYMENT_REVERSAL_OUT','ADJUSTMENT_IN','ADJUSTMENT_OUT') NOT NULL,
    source_type VARCHAR(40) NOT NULL,
    source_id BIGINT UNSIGNED NULL,
    amount DECIMAL(12,2) NOT NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_cash_movement_drawer FOREIGN KEY (institute_id, cash_drawer_session_id) REFERENCES cash_drawer_sessions(institute_id, id) ON DELETE RESTRICT,
    -- Opening balance is recorded only in the drawer session, not duplicated here.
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


-- =======================================================
-- AUTHENTICATION V1 (8 TABLES) — DESIGN BASELINE ONLY
-- Global user identity; institute-scoped access via memberships.
-- No migrations, credentials, or seed data executed by this file.
-- The application's transaction/authentication layer MUST enforce
-- session revocation, password hashing, CSRF and tenant isolation.
-- =======================================================

CREATE TABLE users (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(191) NOT NULL,
    -- Invited identities have no password until secure activation.
    password_hash VARCHAR(255) NULL,
    display_name VARCHAR(191) NOT NULL,
    status ENUM('INVITED','ACTIVE','SUSPENDED','DISABLED') NOT NULL DEFAULT 'INVITED',
    email_verified_at DATETIME(6) NULL,
    password_changed_at DATETIME(6) NULL,
    last_login_at DATETIME(6) NULL,
    auth_version BIGINT UNSIGNED NOT NULL DEFAULT 1,
    -- Trusted one-time bootstrap; authorization expires after 24 hours.
    first_institute_setup_authorized_at DATETIME(6) NULL,
    first_institute_setup_consumed_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    UNIQUE KEY uq_auth_user_email (email),
    CONSTRAINT chk_auth_user_version CHECK (auth_version > 0),
    CONSTRAINT chk_auth_user_active_credentials CHECK (
        status <> 'ACTIVE' OR (password_hash IS NOT NULL AND email_verified_at IS NOT NULL)
    ),
    CONSTRAINT chk_auth_first_setup CHECK (
        first_institute_setup_consumed_at IS NULL OR
        (first_institute_setup_authorized_at IS NOT NULL AND
         first_institute_setup_consumed_at >= first_institute_setup_authorized_at)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE roles (
    id SMALLINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(40) NOT NULL,
    name VARCHAR(100) NOT NULL,
    status ENUM('ACTIVE','INACTIVE') NOT NULL DEFAULT 'ACTIVE',
    UNIQUE KEY uq_auth_role_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Global role-permission grants; institute access requires active membership.
-- Missing grant means DENY. Permission codes are predefined by application policy.
CREATE TABLE role_permissions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    role_id SMALLINT UNSIGNED NOT NULL,
    permission_code VARCHAR(100) NOT NULL,
    UNIQUE KEY uq_role_permission (role_id, permission_code),
    CONSTRAINT fk_role_permission_role FOREIGN KEY (role_id)
        REFERENCES roles(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE user_institute_roles (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    institute_id BIGINT UNSIGNED NOT NULL,
    role_id SMALLINT UNSIGNED NOT NULL,
    status ENUM('ACTIVE','REVOKED') NOT NULL DEFAULT 'ACTIVE',
    granted_by BIGINT UNSIGNED NULL,
    granted_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    revoked_by BIGINT UNSIGNED NULL,
    revoked_reason VARCHAR(100) NULL,
    revoked_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    -- One active role per user/institute; revoked history remains reusable.
    active_institute_id BIGINT UNSIGNED GENERATED ALWAYS AS
        (CASE WHEN status = 'ACTIVE' THEN institute_id ELSE NULL END) STORED,
    UNIQUE KEY uq_auth_active_membership (user_id, active_institute_id),
    KEY idx_auth_membership_institute (institute_id, status, role_id),
    KEY idx_auth_membership_user (user_id, status),
    CONSTRAINT fk_auth_membership_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_auth_membership_institute FOREIGN KEY (institute_id) REFERENCES institutes(id) ON DELETE RESTRICT,
    CONSTRAINT fk_auth_membership_role FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE RESTRICT,
    CONSTRAINT fk_auth_membership_granter FOREIGN KEY (granted_by) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_auth_membership_revoker FOREIGN KEY (revoked_by) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT chk_auth_membership_revoke CHECK (
        (status = 'ACTIVE' AND revoked_at IS NULL AND revoked_by IS NULL
         AND revoked_reason IS NULL)
        OR (status = 'REVOKED' AND revoked_at IS NOT NULL
            AND revoked_reason IS NOT NULL)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE auth_sessions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    token_hash BINARY(32) NOT NULL,
    auth_version BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    last_seen_at DATETIME(6) NULL,
    expires_at DATETIME(6) NOT NULL,
    absolute_expires_at DATETIME(6) NOT NULL,
    revoked_at DATETIME(6) NULL,
    revoke_reason VARCHAR(50) NULL,
    user_agent_summary VARCHAR(255) NULL,
    ip_address VARBINARY(16) NULL,
    UNIQUE KEY uq_auth_session_token_hash (token_hash),
    KEY idx_auth_session_user (user_id, revoked_at, expires_at),
    KEY idx_auth_session_expiry (expires_at),
    CONSTRAINT fk_auth_session_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT chk_auth_session_expiry CHECK (expires_at > created_at AND absolute_expires_at >= expires_at),
    CONSTRAINT chk_auth_session_version CHECK (auth_version > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE password_reset_tokens (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    -- Single-purpose tokens: invitation is not password recovery.
    token_purpose ENUM('INVITATION','PASSWORD_RESET') NOT NULL,
    token_hash BINARY(32) NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    expires_at DATETIME(6) NOT NULL,
    consumed_at DATETIME(6) NULL,
    invalidated_at DATETIME(6) NULL,
    UNIQUE KEY uq_auth_reset_token_hash (token_hash),
    KEY idx_auth_reset_user_expiry (user_id, token_purpose, expires_at),
    CONSTRAINT fk_auth_reset_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT chk_auth_reset_expiry CHECK (expires_at > created_at),
    CONSTRAINT chk_auth_reset_terminal CHECK (consumed_at IS NULL OR invalidated_at IS NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE auth_login_attempts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    normalized_identifier_hash BINARY(32) NOT NULL,
    user_id BIGINT UNSIGNED NULL,
    attempted_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    outcome ENUM('SUCCESS','BAD_CREDENTIALS','ACCOUNT_BLOCKED','RATE_LIMITED') NOT NULL,
    ip_address VARBINARY(16) NULL,
    user_agent_summary VARCHAR(255) NULL,
    KEY idx_auth_login_identifier_time (normalized_identifier_hash, attempted_at),
    KEY idx_auth_login_ip_time (ip_address, attempted_at),
    CONSTRAINT fk_auth_login_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE auth_audit_logs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    actor_user_id BIGINT UNSIGNED NULL,
    target_user_id BIGINT UNSIGNED NULL,
    institute_id BIGINT UNSIGNED NULL,
    event_code VARCHAR(60) NOT NULL,
    outcome ENUM('SUCCESS','DENIED','FAILURE') NOT NULL,
    occurred_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    ip_address VARBINARY(16) NULL,
    KEY idx_auth_audit_target_time (target_user_id, occurred_at),
    KEY idx_auth_audit_institute_time (institute_id, occurred_at),
    KEY idx_auth_audit_event_time (event_code, occurred_at),
    CONSTRAINT fk_auth_audit_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_auth_audit_target FOREIGN KEY (target_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_auth_audit_institute FOREIGN KEY (institute_id) REFERENCES institutes(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
