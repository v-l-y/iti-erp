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
