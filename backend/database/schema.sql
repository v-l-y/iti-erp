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
-- 06-12. INSTITUTE, ADMISSION AND EXAM RECORDS
-- One batch belongs to one institute, ITSU and common Academic Year.
-- Supplementary is an exam session type; it is not a result status.
-- CTS exam results and e-NTCs are recorded from official DGT systems.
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
    UNIQUE KEY uq_batch_academic_year (institute_id, id, academic_year_id),
    KEY idx_batch_itsu_year (institute_id, itsu_register_id, academic_year_id),
    CONSTRAINT fk_batch_itsu FOREIGN KEY (institute_id, itsu_register_id)
        REFERENCES itsu_register(institute_id, id) ON DELETE RESTRICT,
    CONSTRAINT fk_batch_academic_year FOREIGN KEY (academic_year_id)
        REFERENCES academic_years(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per batch course year. Course Year 2 may remain PLANNED without dates
-- until its applicable Academic Year/training period is available.
CREATE TABLE batch_course_years (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    batch_id BIGINT UNSIGNED NOT NULL,
    batch_academic_year_id BIGINT UNSIGNED NOT NULL,
    course_year TINYINT UNSIGNED NOT NULL,
    academic_year_id BIGINT UNSIGNED NOT NULL,
    status ENUM('PLANNED','CONFIRMED','COMPLETED') NOT NULL DEFAULT 'PLANNED',
    training_start_on DATE NULL,
    expected_completion_on DATE NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_batch_course_year (institute_id, batch_id, course_year),
    UNIQUE KEY uq_batch_course_year_academic (institute_id, batch_id, course_year, academic_year_id),
    KEY idx_batch_course_year_academic (academic_year_id),
    CONSTRAINT fk_batch_course_year_batch FOREIGN KEY (institute_id, batch_id)
        REFERENCES batches(institute_id, id) ON DELETE RESTRICT,
    CONSTRAINT fk_batch_course_year_original_academic FOREIGN KEY
        (institute_id, batch_id, batch_academic_year_id)
        REFERENCES batches(institute_id, id, academic_year_id) ON DELETE RESTRICT,
    CONSTRAINT fk_batch_course_year_academic FOREIGN KEY (academic_year_id)
        REFERENCES academic_years(id) ON DELETE RESTRICT,
    CONSTRAINT chk_batch_course_year_number CHECK (course_year BETWEEN 1 AND 2),
    CONSTRAINT chk_batch_course_year_one_matches_admission CHECK (
        course_year <> 1 OR academic_year_id = batch_academic_year_id
    ),
    CONSTRAINT chk_batch_course_year_dates CHECK (
        (training_start_on IS NULL AND expected_completion_on IS NULL)
        OR (training_start_on IS NOT NULL AND expected_completion_on IS NOT NULL
            AND expected_completion_on > training_start_on)
    ),
    CONSTRAINT chk_batch_course_year_confirmed_dates CHECK (
        status = 'PLANNED' OR
        (training_start_on IS NOT NULL AND expected_completion_on IS NOT NULL)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE students (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    student_number VARCHAR(50) NOT NULL,
    full_name VARCHAR(191) NOT NULL,
    apaar_id VARCHAR(24) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_student_number (institute_id, student_number),
    UNIQUE KEY uq_student_apaar_id (apaar_id),
    UNIQUE KEY uq_student_tenant (institute_id, id),
    CONSTRAINT fk_student_institute FOREIGN KEY (institute_id)
        REFERENCES institutes(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE admissions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    student_id BIGINT UNSIGNED NOT NULL,
    batch_id BIGINT UNSIGNED NOT NULL,
    academic_year_id BIGINT UNSIGNED NOT NULL,
    admission_number VARCHAR(60) NOT NULL,
    admitted_on DATE NOT NULL,
    status ENUM('ACTIVE','WITHDRAWN','COMPLETED','CANCELLED') NOT NULL DEFAULT 'ACTIVE',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_admission_number (institute_id, admission_number),
    UNIQUE KEY uq_admission_tenant (institute_id, id),
    UNIQUE KEY uq_admission_batch (institute_id, id, batch_id),
    KEY idx_admission_student (institute_id, student_id),
    KEY idx_admission_batch (institute_id, batch_id),
    CONSTRAINT fk_admission_student FOREIGN KEY (institute_id, student_id)
        REFERENCES students(institute_id, id) ON DELETE RESTRICT,
    CONSTRAINT fk_admission_batch_year FOREIGN KEY (institute_id, batch_id, academic_year_id)
        REFERENCES batches(institute_id, id, academic_year_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE exam_sessions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    academic_year_id BIGINT UNSIGNED NOT NULL,
    exam_code VARCHAR(60) NOT NULL,
    exam_type ENUM('MAINS','SUPPLEMENTARY','LEFTOVER') NOT NULL,
    exam_year SMALLINT UNSIGNED NOT NULL,
    status ENUM('PLANNED','CONDUCTED','RESULT_DECLARED','CLOSED') NOT NULL DEFAULT 'PLANNED',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_exam_session_code (exam_code),
    UNIQUE KEY uq_exam_session_year (id, academic_year_id),
    KEY idx_exam_session_year_type (academic_year_id, exam_type, exam_year),
    CONSTRAINT fk_exam_session_academic_year FOREIGN KEY (academic_year_id)
        REFERENCES academic_years(id) ON DELETE RESTRICT,
    CONSTRAINT chk_exam_year CHECK (exam_year >= 2000)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The application must require a prior FAIL for re-attempts and require the
-- new exam session to be SUPPLEMENTARY; the FK below preserves same-student,
-- same-course-year and same-component history.
CREATE TABLE student_exam_results (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    admission_id BIGINT UNSIGNED NOT NULL,
    batch_id BIGINT UNSIGNED NOT NULL,
    course_year TINYINT UNSIGNED NOT NULL,
    academic_year_id BIGINT UNSIGNED NOT NULL,
    exam_session_id BIGINT UNSIGNED NOT NULL,
    re_attempt_of_result_id BIGINT UNSIGNED NULL,
    component_code VARCHAR(40) NOT NULL DEFAULT 'OVERALL',
    result_status ENUM('PENDING','PASS','FAIL','ABSENT','PROMOTED_WITH_BACK') NOT NULL,
    result_declared_at DATETIME NULL,
    recorded_by BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_student_exam_component
        (institute_id, admission_id, exam_session_id, course_year, component_code),
    UNIQUE KEY uq_student_exam_retry_ref
        (id, institute_id, admission_id, course_year, component_code),
    KEY idx_student_exam_history (institute_id, admission_id, course_year, exam_session_id),
    CONSTRAINT fk_exam_result_admission_batch FOREIGN KEY (institute_id, admission_id, batch_id)
        REFERENCES admissions(institute_id, id, batch_id) ON DELETE RESTRICT,
    CONSTRAINT fk_exam_result_course_year FOREIGN KEY
        (institute_id, batch_id, course_year, academic_year_id)
        REFERENCES batch_course_years(institute_id, batch_id, course_year, academic_year_id)
        ON DELETE RESTRICT,
    CONSTRAINT fk_exam_result_exam_year FOREIGN KEY (exam_session_id, academic_year_id)
        REFERENCES exam_sessions(id, academic_year_id) ON DELETE RESTRICT,
    CONSTRAINT fk_exam_result_retry FOREIGN KEY
        (re_attempt_of_result_id, institute_id, admission_id, course_year, component_code)
        REFERENCES student_exam_results(id, institute_id, admission_id, course_year, component_code)
        ON DELETE RESTRICT,
    CONSTRAINT chk_exam_result_course_year CHECK (course_year BETWEEN 1 AND 2),
    CONSTRAINT chk_exam_result_not_self_retry CHECK
        (re_attempt_of_result_id IS NULL OR re_attempt_of_result_id <> id),
    CONSTRAINT chk_exam_result_declared CHECK
        ((result_status = 'PENDING' AND result_declared_at IS NULL)
         OR (result_status <> 'PENDING' AND result_declared_at IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Presence of an ISSUED row means a certificate was recorded as issued.
-- The issuing workflow must verify official pass/completion eligibility first.
CREATE TABLE student_certificates (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    admission_id BIGINT UNSIGNED NOT NULL,
    certificate_type VARCHAR(40) NOT NULL,
    certificate_number VARCHAR(100) NOT NULL,
    issued_at DATETIME NOT NULL,
    verification_reference VARCHAR(191) NULL,
    status ENUM('ISSUED','REVOKED') NOT NULL DEFAULT 'ISSUED',
    revoked_at DATETIME NULL,
    recorded_by BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_certificate_number (institute_id, certificate_number),
    KEY idx_certificate_admission (institute_id, admission_id, certificate_type, issued_at),
    CONSTRAINT fk_certificate_admission FOREIGN KEY (institute_id, admission_id)
        REFERENCES admissions(institute_id, id) ON DELETE RESTRICT,
    CONSTRAINT chk_certificate_revocation CHECK
        ((status = 'ISSUED' AND revoked_at IS NULL)
         OR (status = 'REVOKED' AND revoked_at IS NOT NULL))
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
            AND revoked_by IS NOT NULL AND revoked_reason IS NOT NULL)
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

-- References from academic records to authenticated users are declared after users exists.
ALTER TABLE student_exam_results
    ADD CONSTRAINT fk_exam_result_recorded_by FOREIGN KEY (recorded_by)
        REFERENCES users(id) ON DELETE RESTRICT;

ALTER TABLE student_certificates
    ADD CONSTRAINT fk_certificate_recorded_by FOREIGN KEY (recorded_by)
        REFERENCES users(id) ON DELETE RESTRICT;
