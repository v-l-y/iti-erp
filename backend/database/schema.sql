-- MULTI-INSTITUTE ITI ERP
-- MySQL 8.0.16+
-- Create tables in dependency order.

-- ========================================
-- CTS TRADES (GLOBAL)
-- ========================================

CREATE TABLE cts_trades (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,

    -- SIDH identifies a trade by its name in the SIDH Trade Master (DGT CTS calendar 2026, Annexure-II row 13);
    -- keep trade_name spelled as in that master. No separate numeric SIDH trade code is published.
    trade_name VARCHAR(200) NOT NULL,
    -- "Trade Code" from the trade's DGT CTS curriculum (e.g. DGT/1001).
    dgt_trade_code VARCHAR(50) NOT NULL,
    -- Optional digits-only short code used to prefix batch codes (e.g. 1001 from DGT/1001). Not an official SIDH code.
    trade_code VARCHAR(50) NULL,

    duration_months SMALLINT UNSIGNED NOT NULL,
    unit_strength SMALLINT UNSIGNED NOT NULL,
    -- "Trade Type" of the DGT CTS trade list; the fee structure is set for this category.
    trade_category ENUM('ENGINEERING','NON_ENGINEERING') NULL,
    -- DGT curriculum "Entry Qualification" and "Minimum Age" for this trade, recorded with
    -- global-master.php trade entry. Admissions are refused until the required values are present.
    -- entry_qualification: the syllabus wording (required); entry_subjects: the syllabus subject
    -- condition, NULL when there is none; maximum_age_years: NULL means no upper age limit.
    entry_qualification VARCHAR(255) NULL,
    entry_subjects VARCHAR(255) NULL,
    minimum_age_years TINYINT UNSIGNED NULL,
    maximum_age_years TINYINT UNSIGNED NULL,
    -- Internal codes for the automatic eligibility check (not shown on screen).
    entry_qualification_level ENUM('8TH','10TH','12TH') NULL,
    entry_subject_rule ENUM('ANY','SCIENCE_MATHEMATICS') NULL,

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
        CHECK (unit_strength > 0),

    CONSTRAINT chk_cts_minimum_age
        CHECK (minimum_age_years IS NULL OR minimum_age_years BETWEEN 14 AND 25),

    CONSTRAINT chk_cts_maximum_age
        CHECK (maximum_age_years IS NULL OR (maximum_age_years BETWEEN 14 AND 99
            AND (minimum_age_years IS NULL OR maximum_age_years >= minimum_age_years)))

) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;


-- ========================================
-- SHIFTS (GLOBAL)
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
-- INSTITUTES
-- ========================================

CREATE TABLE institutes (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,

    official_name VARCHAR(200) NOT NULL,
    mis_code VARCHAR(30) NOT NULL,

    -- Structured address fields are authoritative; render full address from these values.
    address_line VARCHAR(255) NOT NULL,
    village_city VARCHAR(150) NOT NULL,
    block_locality VARCHAR(150) NULL,
    district VARCHAR(100) NOT NULL,

    pin_code CHAR(6) NOT NULL,

    contact_number VARCHAR(15) NULL,
    email VARCHAR(191) NULL,
    -- The college's own wording for fee reminders; NULL uses ReminderMessageApi::DEFAULT_MESSAGE.
    fee_reminder_message VARCHAR(1000) NULL,

    status ENUM('ACTIVE', 'INACTIVE')
        NOT NULL DEFAULT 'ACTIVE',

    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    UNIQUE KEY uq_institute_mis_code (mis_code),

    CONSTRAINT chk_institute_pin
        CHECK (pin_code REGEXP '^[0-9]{6}$')

) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;


-- =======================================================
-- AUTHENTICATION AND ACCESS CONTROL (10 TABLES)
-- Global user identity; institute-scoped access via memberships.
-- No migrations, credentials, or seed data executed by this file.
-- The application's transaction/authentication layer MUST enforce
-- session revocation, password hashing, CSRF and tenant isolation.
-- =======================================================

CREATE TABLE users (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(50) NOT NULL,
    email VARCHAR(191) NOT NULL,
    -- Invited identities have no password until secure activation.
    password_hash VARCHAR(255) NULL,
    status ENUM('INVITED','ACTIVE','SUSPENDED','DISABLED') NOT NULL DEFAULT 'INVITED',
    must_change_password BOOLEAN NOT NULL DEFAULT FALSE,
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
    UNIQUE KEY uq_auth_user_username (username),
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

-- The three fixed roles. A fresh install needs STUDENT before a Principal can create student logins.
INSERT INTO roles (code, name, status) VALUES
    ('PRINCIPAL', 'Principal', 'ACTIVE'),
    ('ADMINISTRATOR', 'Administrator', 'ACTIVE'),
    ('STUDENT', 'Student', 'ACTIVE')
ON DUPLICATE KEY UPDATE code = VALUES(code);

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

-- Institute-scoped permissions assigned to a specific membership by its Principal.
CREATE TABLE user_institute_permissions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    membership_id BIGINT UNSIGNED NOT NULL,
    permission_code VARCHAR(100) NOT NULL,
    granted_by BIGINT UNSIGNED NULL,
    granted_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    revoked_by BIGINT UNSIGNED NULL,
    revoked_at DATETIME(6) NULL,
    active_permission_code VARCHAR(100) GENERATED ALWAYS AS
        (CASE WHEN revoked_at IS NULL THEN permission_code ELSE NULL END) STORED,
    UNIQUE KEY uq_membership_active_permission (membership_id, active_permission_code),
    KEY idx_membership_permission_active (membership_id, revoked_at, permission_code),
    CONSTRAINT fk_membership_permission_membership FOREIGN KEY (membership_id)
        REFERENCES user_institute_roles(id) ON DELETE RESTRICT,
    CONSTRAINT fk_membership_permission_granter FOREIGN KEY (granted_by)
        REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_membership_permission_revoker FOREIGN KEY (revoked_by)
        REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT chk_membership_permission_revoke CHECK (
        (revoked_at IS NULL AND revoked_by IS NULL)
        OR revoked_at IS NOT NULL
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

-- Links a Principal replacement invitation to the institute and current membership.
-- The role switch happens only when that invitation is accepted successfully.
CREATE TABLE pending_principal_changes (
    token_id BIGINT UNSIGNED PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    current_membership_id BIGINT UNSIGNED NULL,
    new_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    CONSTRAINT fk_pending_principal_token FOREIGN KEY (token_id)
        REFERENCES password_reset_tokens(id) ON DELETE RESTRICT,
    CONSTRAINT fk_pending_principal_institute FOREIGN KEY (institute_id)
        REFERENCES institutes(id) ON DELETE RESTRICT,
    CONSTRAINT fk_pending_principal_membership FOREIGN KEY (current_membership_id)
        REFERENCES user_institute_roles(id) ON DELETE RESTRICT,
    CONSTRAINT fk_pending_principal_user FOREIGN KEY (new_user_id)
        REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE pending_principal_permissions (
    token_id BIGINT UNSIGNED NOT NULL,
    permission_code VARCHAR(100) NOT NULL,
    granted_by BIGINT UNSIGNED NULL,
    PRIMARY KEY (token_id, permission_code),
    CONSTRAINT fk_pending_principal_permission_change FOREIGN KEY (token_id)
        REFERENCES pending_principal_changes(token_id) ON DELETE RESTRICT,
    CONSTRAINT fk_pending_principal_permission_granter FOREIGN KEY (granted_by)
        REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE auth_login_attempts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    normalized_identifier_hash BINARY(32) NOT NULL,
    user_id BIGINT UNSIGNED NULL,
    institute_id BIGINT UNSIGNED NULL,
    attempted_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    outcome ENUM('SUCCESS','BAD_CREDENTIALS','ACCOUNT_BLOCKED','RATE_LIMITED') NOT NULL,
    ip_address VARBINARY(16) NULL,
    user_agent_summary VARCHAR(255) NULL,
    KEY idx_auth_login_identifier_time (normalized_identifier_hash, attempted_at),
    KEY idx_auth_login_ip_time (ip_address, attempted_at),
    KEY idx_auth_login_institute_time (institute_id, attempted_at),
    KEY idx_auth_login_user_time (user_id, attempted_at),
    CONSTRAINT fk_auth_login_institute FOREIGN KEY (institute_id) REFERENCES institutes(id) ON DELETE RESTRICT,
    CONSTRAINT fk_auth_login_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE auth_password_reset_attempts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    normalized_identifier_hash BINARY(32) NOT NULL,
    ip_address VARBINARY(16) NULL,
    attempted_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    KEY idx_auth_pwreset_hash_time (normalized_identifier_hash, attempted_at),
    KEY idx_auth_pwreset_ip_time (ip_address, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE email_outbox (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    kind VARCHAR(32) NOT NULL,
    -- NULL for a fee reminder: it goes to a fee account, and the trainee may have no login.
    user_id BIGINT UNSIGNED NULL,
    institute_id BIGINT UNSIGNED NULL,
    student_fee_account_id BIGINT UNSIGNED NULL,
    -- An SMS or WhatsApp reminder has a mobile number in place of an email.
    recipient_email VARCHAR(254) NULL,
    recipient_mobile CHAR(10) NULL,
    recipient_name VARCHAR(150) NULL,
    institute_name VARCHAR(200) NULL,
    -- A notice or other message (CUSTOM_*): its title and full text. SMS and WhatsApp send the approved template
    -- with its filled blanks, a JSON list.
    message_title VARCHAR(100) NULL,
    message_text TEXT NULL,
    template_id VARCHAR(512) NULL,
    template_language VARCHAR(10) NULL,
    template_values TEXT NULL,
    token VARCHAR(256) NULL,
    -- SENDING: handed to the college's mail, SMS or WhatsApp service now. UNCLEAR: no clear answer came, so it may have arrived.
    status ENUM('PENDING','SENDING','SENT','UNCLEAR','FAILED','CANCELLED') NOT NULL DEFAULT 'PENDING',
    attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    available_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    expires_at DATETIME(6) NULL,
    last_error VARCHAR(500) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    sent_at DATETIME(6) NULL,
    -- Who pressed Send, for a college message.
    queued_by BIGINT UNSIGNED NULL,
    KEY idx_email_outbox_status (status, available_at, id),
    KEY idx_email_outbox_user_kind (user_id, kind, status),
    KEY idx_email_outbox_fee_account (institute_id, student_fee_account_id, kind, created_at),
    CONSTRAINT fk_email_outbox_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The college's own mailbox, from which its fee reminders are sent. The password is encrypted (SenderVault).
CREATE TABLE institute_mailboxes (
    institute_id BIGINT UNSIGNED PRIMARY KEY,
    email_address VARCHAR(191) NOT NULL,
    smtp_host VARCHAR(191) NOT NULL,
    smtp_encryption ENUM('ssl','tls') NOT NULL,
    password_cipher VARCHAR(1200) NOT NULL,
    updated_by BIGINT UNSIGNED NOT NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_institute_mailbox_institute FOREIGN KEY (institute_id) REFERENCES institutes(id) ON DELETE RESTRICT,
    CONSTRAINT fk_institute_mailbox_user FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The college's SMS (Fast2SMS) and WhatsApp (Meta Cloud API) accounts for bulk fee reminders. sender_id is the DLT
-- sender ID or the WhatsApp phone number ID; the key is encrypted (SenderVault).
CREATE TABLE institute_message_senders (
    institute_id BIGINT UNSIGNED NOT NULL,
    channel ENUM('SMS','WHATSAPP') NOT NULL,
    sender_id VARCHAR(30) NOT NULL,
    template_id VARCHAR(512) NOT NULL,
    template_language VARCHAR(10) NULL,
    secret_cipher VARCHAR(2000) NOT NULL,
    updated_by BIGINT UNSIGNED NOT NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (institute_id, channel),
    CONSTRAINT fk_message_sender_institute FOREIGN KEY (institute_id) REFERENCES institutes(id) ON DELETE RESTRICT,
    CONSTRAINT fk_message_sender_user FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The college's saved messages other than fee reminders, such as a notice or an invitation. Email needs only the text;
-- SMS also needs its DLT-approved message ID, WhatsApp its Meta-approved template.
CREATE TABLE institute_message_types (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    title VARCHAR(60) NOT NULL,
    message VARCHAR(1000) NOT NULL,
    sms_template_id VARCHAR(30) NULL,
    whatsapp_template VARCHAR(512) NULL,
    whatsapp_language VARCHAR(10) NULL,
    updated_by BIGINT UNSIGNED NOT NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_message_type_title (institute_id, title),
    CONSTRAINT fk_message_type_institute FOREIGN KEY (institute_id) REFERENCES institutes(id) ON DELETE RESTRICT,
    CONSTRAINT fk_message_type_user FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE auth_audit_logs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    actor_user_id BIGINT UNSIGNED NULL,
    target_user_id BIGINT UNSIGNED NULL,
    institute_id BIGINT UNSIGNED NULL,
    event_code VARCHAR(60) NOT NULL,
    -- The record the event is about, e.g. fee_payment 12. No foreign key: the type decides the table.
    record_type VARCHAR(40) NULL,
    record_id BIGINT UNSIGNED NULL,
    outcome ENUM('SUCCESS','DENIED','FAILURE') NOT NULL,
    occurred_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    ip_address VARBINARY(16) NULL,
    KEY idx_auth_audit_record (institute_id, record_type, record_id),
    KEY idx_auth_audit_target_time (target_user_id, occurred_at),
    KEY idx_auth_audit_institute_time (institute_id, occurred_at),
    KEY idx_auth_audit_event_time (event_code, occurred_at),
    CONSTRAINT fk_auth_audit_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_auth_audit_target FOREIGN KEY (target_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_auth_audit_institute FOREIGN KEY (institute_id) REFERENCES institutes(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;



-- ========================================
-- TRADE UNITS AND ITSU (INSTITUTE-WISE)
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
        CHECK (unit_number BETWEEN 1 AND 40)

) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;

-- Every affiliation status/order change keeps the previous and new values with a reason.
CREATE TABLE trade_unit_affiliation_history (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    trade_unit_id BIGINT UNSIGNED NOT NULL,
    previous_status ENUM('PENDING','AFFILIATED','SUSPENDED','DEAFFILIATED') NOT NULL,
    new_status ENUM('PENDING','AFFILIATED','SUSPENDED','DEAFFILIATED') NOT NULL,
    previous_order_number VARCHAR(100) NULL,
    new_order_number VARCHAR(100) NULL,
    reason VARCHAR(500) NOT NULL,
    changed_by BIGINT UNSIGNED NOT NULL,
    changed_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    KEY idx_affiliation_history_unit (institute_id, trade_unit_id, changed_at),
    CONSTRAINT fk_affiliation_history_unit FOREIGN KEY (institute_id, trade_unit_id)
        REFERENCES trade_units(institute_id, id) ON DELETE RESTRICT,
    CONSTRAINT fk_affiliation_history_user FOREIGN KEY (changed_by)
        REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;


-- ========================================
-- ITSU REGISTER
-- ========================================

CREATE TABLE itsu_register (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,

    institute_id BIGINT UNSIGNED NOT NULL,
    trade_unit_id BIGINT UNSIGNED NOT NULL,
    shift_id BIGINT UNSIGNED NOT NULL,
    is_dst_affiliated BOOLEAN NOT NULL,

    status ENUM('ACTIVE', 'INACTIVE')
        NOT NULL DEFAULT 'ACTIVE',

    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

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
-- =======================================================
-- ACADEMIC INTAKE, BATCH, ADMISSION AND ENROLLMENT
-- DGT upload data is stored here or resolved through the linked batch.
-- PRN is recorded only after trainee verification.
-- =======================================================

-- Shared official academic session and SIDH session code; never infer a code from a year.
CREATE TABLE academic_sessions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    session_year SMALLINT UNSIGNED NOT NULL,
    session_code VARCHAR(20) NOT NULL,
    UNIQUE KEY uq_academic_session_year (session_year),
    UNIQUE KEY uq_academic_session_code (session_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Shared DGT/State calendar references; these are not institute admissions.
-- One row per DGT session + training pattern. Dates reflect applicable orders.
-- For REGULAR 2-year trades, the calendar end is the relevant course-year end,
-- not necessarily completion of the entire two-year trade.
CREATE TABLE academic_intakes (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    academic_session_id BIGINT UNSIGNED NOT NULL,
    training_pattern ENUM('REGULAR','BATCH_I','BATCH_II') NOT NULL,
    admission_start_date DATE NULL,
    admission_end_date DATE NOT NULL,
    training_start_date DATE NOT NULL,
    training_period_end_date DATE NOT NULL,
    expected_aitt_period VARCHAR(80) NULL,
    status ENUM('PLANNED','ACTIVE','COMPLETED') NOT NULL DEFAULT 'PLANNED',
    source_order_reference VARCHAR(255) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_academic_intake_session_pattern (academic_session_id, training_pattern),
    CONSTRAINT fk_academic_intake_session FOREIGN KEY (academic_session_id)
        REFERENCES academic_sessions(id) ON DELETE RESTRICT,
    CONSTRAINT chk_intake_admission_dates CHECK
        (admission_start_date IS NULL OR admission_end_date >= admission_start_date),
    CONSTRAINT chk_intake_training_dates CHECK (training_period_end_date >= training_start_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Official admission/calendar revisions remain immutable audit entries.
-- changed_by can be NULL for trusted server-side CLI imports; the order reference
-- and change reason remain mandatory regardless of change origin.
CREATE TABLE academic_intake_date_history (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    academic_intake_id BIGINT UNSIGNED NOT NULL,
    previous_admission_start_date DATE NULL,
    previous_admission_end_date DATE NOT NULL,
    new_admission_start_date DATE NULL,
    new_admission_end_date DATE NOT NULL,
    previous_training_start_date DATE NOT NULL,
    previous_training_period_end_date DATE NOT NULL,
    new_training_start_date DATE NOT NULL,
    new_training_period_end_date DATE NOT NULL,
    previous_source_order_reference VARCHAR(255) NOT NULL,
    new_source_order_reference VARCHAR(255) NOT NULL,
    change_reason VARCHAR(255) NOT NULL,
    changed_by BIGINT UNSIGNED NULL,
    changed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_intake_date_history (academic_intake_id, changed_at),
    CONSTRAINT fk_intake_date_history_intake FOREIGN KEY (academic_intake_id)
        REFERENCES academic_intakes(id) ON DELETE RESTRICT,
    CONSTRAINT fk_intake_date_history_user FOREIGN KEY (changed_by)
        REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE batches (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    itsu_register_id BIGINT UNSIGNED NOT NULL,
    academic_intake_id BIGINT UNSIGNED NOT NULL,
    batch_code VARCHAR(50) NOT NULL,
    status ENUM('PLANNED','ACTIVE','COMPLETED','CANCELLED') NOT NULL DEFAULT 'PLANNED',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_batch_code (institute_id, batch_code),
    UNIQUE KEY uq_batch_tenant (institute_id, id),
    UNIQUE KEY uq_batch_itsu_intake (institute_id, itsu_register_id, academic_intake_id),
    CONSTRAINT fk_batch_itsu FOREIGN KEY (institute_id, itsu_register_id)
        REFERENCES itsu_register(institute_id, id) ON DELETE RESTRICT,
    CONSTRAINT fk_batch_academic_intake FOREIGN KEY (academic_intake_id)
        REFERENCES academic_intakes(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE batch_course_years (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    batch_id BIGINT UNSIGNED NOT NULL,
    course_year TINYINT UNSIGNED NOT NULL,
    academic_intake_id BIGINT UNSIGNED NULL,
    planning_status ENUM('PLANNED','CONFIRMED','COMPLETED') NOT NULL DEFAULT 'PLANNED',
    training_start_date DATE NULL,
    expected_end_date DATE NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_batch_course_year (batch_id, course_year),
    UNIQUE KEY uq_batch_course_year_tenant (institute_id, id),
    CONSTRAINT fk_course_year_intake FOREIGN KEY (academic_intake_id)
        REFERENCES academic_intakes(id) ON DELETE RESTRICT,
    CONSTRAINT fk_batch_course_year_batch FOREIGN KEY (institute_id, batch_id)
        REFERENCES batches(institute_id, id) ON DELETE RESTRICT,
    CONSTRAINT chk_batch_course_year CHECK (course_year IN (1, 2)),
    CONSTRAINT chk_batch_course_year_dates CHECK
        (training_start_date IS NULL OR expected_end_date IS NULL OR expected_end_date >= training_start_date),
    CONSTRAINT chk_batch_course_year_confirmed_dates CHECK
        (planning_status = 'PLANNED' OR (training_start_date IS NOT NULL AND expected_end_date IS NOT NULL)),
    CONSTRAINT chk_batch_course_year_date_pair CHECK
        ((training_start_date IS NULL AND expected_end_date IS NULL)
         OR (training_start_date IS NOT NULL AND expected_end_date IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE batch_course_year_date_history (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    batch_course_year_id BIGINT UNSIGNED NOT NULL,
    previous_academic_intake_id BIGINT UNSIGNED NULL,
    new_academic_intake_id BIGINT UNSIGNED NULL,
    previous_training_start_date DATE NULL,
    previous_expected_end_date DATE NULL,
    new_training_start_date DATE NULL,
    new_expected_end_date DATE NULL,
    previous_planning_status ENUM('PLANNED','CONFIRMED','COMPLETED') NOT NULL,
    new_planning_status ENUM('PLANNED','CONFIRMED','COMPLETED') NOT NULL,
    change_reason VARCHAR(255) NOT NULL,
    change_source ENUM('MANUAL','AUTO_CREATE','AUTO_LINK','AUTO_DATES') NOT NULL DEFAULT 'MANUAL',
    changed_by BIGINT UNSIGNED NULL,
    changed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_course_year_date_history (institute_id, batch_course_year_id, changed_at),
    CONSTRAINT fk_course_year_date_history_record FOREIGN KEY (institute_id, batch_course_year_id)
        REFERENCES batch_course_years(institute_id, id) ON DELETE RESTRICT,
    CONSTRAINT fk_course_year_date_history_user FOREIGN KEY (changed_by)
        REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_course_year_history_previous_intake FOREIGN KEY (previous_academic_intake_id)
        REFERENCES academic_intakes(id) ON DELETE RESTRICT,
    CONSTRAINT fk_course_year_history_new_intake FOREIGN KEY (new_academic_intake_id)
        REFERENCES academic_intakes(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE students (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    -- Optional link to the STUDENT login account (users.id). Set when the Principal creates a student user.
    user_id BIGINT UNSIGNED NULL,
    full_name VARCHAR(99) NOT NULL,
    -- Admission form v2 (owner's field list, 9 December 2026): name in Hindi as on the 10th certificate.
    full_name_hindi VARCHAR(150) NULL,
    mobile_number CHAR(10) NOT NULL,
    alternate_mobile CHAR(10) NULL,
    -- Aadhaar is never stored in clear (AadhaarVault): AES-256-GCM ciphertext, a keyed hash for duplicate checks,
    -- and the last four digits for masked display.
    uid_cipher VARCHAR(120) NULL,
    uid_hash CHAR(64) NULL,
    uid_last4 CHAR(4) NULL,
    -- TRUE when the trainee has no Aadhaar (SIDH non-Aadhaar verification route); NULL for older records.
    aadhaar_not_available BOOLEAN NULL,
    -- Gender, date of birth, mother, category, disability and EWS are NULL only for a trainee of an old admission
    -- upload (admissions.old_record) whose details are still awaited; the admission form requires them.
    gender ENUM('MALE','FEMALE','OTHERS') NULL,
    date_of_birth DATE NULL,
    father_guardian_name VARCHAR(99) NOT NULL,
    mother_name VARCHAR(99) NULL,
    guardian_name VARCHAR(99) NULL,
    marital_status ENUM('UNMARRIED','MARRIED','WIDOWED','DIVORCED') NULL,
    blood_group ENUM('A+','A-','B+','B-','AB+','AB-','O+','O-') NULL,
    nationality VARCHAR(50) NULL,
    religion ENUM('HINDU','MUSLIM','CHRISTIAN','SIKH','BUDDHIST','JAIN','OTHER') NULL,
    email VARCHAR(254) NULL,
    -- Final admission form baseline (owner decision 4 December 2026): permanent and correspondence address.
    perm_address_line VARCHAR(255) NULL,
    perm_village_city VARCHAR(150) NULL,
    perm_post_office VARCHAR(100) NULL,
    perm_police_station VARCHAR(100) NULL,
    perm_block_locality VARCHAR(150) NULL,
    perm_district VARCHAR(100) NULL,
    perm_state VARCHAR(100) NULL,
    perm_pin_code CHAR(6) NULL,
    corr_same_as_permanent BOOLEAN NULL,
    corr_address_line VARCHAR(255) NULL,
    corr_village_city VARCHAR(150) NULL,
    corr_post_office VARCHAR(100) NULL,
    corr_police_station VARCHAR(100) NULL,
    corr_block_locality VARCHAR(150) NULL,
    corr_district VARCHAR(100) NULL,
    corr_state VARCHAR(100) NULL,
    corr_pin_code CHAR(6) NULL,
    -- SIDH upload fields (DGT CTS calendar 2026, Annexure-II);
    -- row 10 allows General, Other Backward Class, Schedule Castes and Schedule Tribes.
    category ENUM('GENERAL','OBC','SC','ST') NULL,
    -- Optional on the form: left blank, the highest recorded qualification is saved (NULL when only an OTHER record exists).
    highest_qualification ENUM('8TH','10TH','12TH','DIPLOMA','GRADUATE_AND_ABOVE') NULL,
    has_disability BOOLEAN NULL,
    pwd_category ENUM('BLIND','DEAF','MOTOR_DISABILITY','MENTAL_DISABILITY') NULL,
    pwd_percentage TINYINT UNSIGNED NULL,
    udid_number VARCHAR(30) NULL,
    economically_weaker_section BOOLEAN NULL,
    -- Bihar reservation category and domicile (owner decision 5 December 2026), kept beside the SIDH category:
    -- BCECEB ITICAT prospectus section 5 (UR, SC, ST, EBC, BC, RCG, EWS) and the Bihar permanent-resident certificate.
    -- NULL only for trainees recorded before this field; required on every new or edited application.
    state_reservation_category ENUM('UR','EWS','BC','EBC','RCG','SC','ST') NULL,
    bihar_domicile BOOLEAN NULL,
    apaar_id CHAR(12) NULL,
    apaar_consent BOOLEAN NULL,
    -- Consent form signed by the parent or guardian of a trainee under 18 who gives an APAAR ID.
    apaar_consent_form_reference VARCHAR(100) NULL,
    apaar_consent_signed_at DATE NULL,
    apaar_consent_signed_by ENUM('FATHER','MOTHER','GUARDIAN') NULL,
    -- Bank account for scholarship / DBT (optional; all four together).
    bank_account_holder VARCHAR(99) NULL,
    bank_name VARCHAR(100) NULL,
    bank_ifsc CHAR(11) NULL,
    -- Encrypted (BankAccountVault); the last four digits are for display.
    bank_account_cipher VARCHAR(255) NULL,
    bank_account_last4 CHAR(4) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_student_mobile (mobile_number),
    UNIQUE KEY uq_student_uid (institute_id, uid_hash),
    UNIQUE KEY uq_student_email (email),
    UNIQUE KEY uq_student_apaar (institute_id, apaar_id),
    UNIQUE KEY uq_student_tenant (institute_id, id),
    UNIQUE KEY uq_student_user (user_id),
    CONSTRAINT fk_student_institute FOREIGN KEY (institute_id)
        REFERENCES institutes(id) ON DELETE RESTRICT,
    CONSTRAINT fk_student_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT chk_student_mobile CHECK
        (CHAR_LENGTH(mobile_number) = 10 AND mobile_number NOT REGEXP '[^0-9]'),
    CONSTRAINT chk_student_uid CHECK
        ((uid_cipher IS NULL AND uid_hash IS NULL AND uid_last4 IS NULL)
         OR (uid_cipher IS NOT NULL AND uid_hash IS NOT NULL AND CHAR_LENGTH(uid_hash) = 64
             AND uid_last4 IS NOT NULL AND uid_last4 REGEXP '^[0-9]{4}$')),
    CONSTRAINT chk_student_bank_account CHECK
        ((bank_account_cipher IS NULL AND bank_account_last4 IS NULL)
         OR (bank_account_cipher IS NOT NULL AND bank_account_last4 IS NOT NULL AND bank_account_last4 REGEXP '^[0-9]{4}$')),
    CONSTRAINT chk_student_apaar CHECK
        (apaar_id IS NULL OR (apaar_consent IS NOT NULL AND apaar_consent = TRUE
            AND CHAR_LENGTH(apaar_id) = 12 AND apaar_id NOT REGEXP '[^0-9]')),
    CONSTRAINT chk_student_pin CHECK
        ((perm_pin_code IS NULL OR perm_pin_code REGEXP '^[1-9][0-9]{5}$') AND (corr_pin_code IS NULL OR corr_pin_code REGEXP '^[1-9][0-9]{5}$')),
    CONSTRAINT chk_student_pwd_category CHECK
        ((has_disability = FALSE AND pwd_category IS NULL)
         OR has_disability = TRUE),
    CONSTRAINT chk_student_state_category CHECK
        ((state_reservation_category IS NULL AND bihar_domicile IS NULL)
         OR (state_reservation_category IS NOT NULL AND bihar_domicile IS NOT NULL
             AND (state_reservation_category <> 'RCG' OR gender = 'FEMALE')
             AND ((state_reservation_category = 'SC') = (category = 'SC'))
             AND ((state_reservation_category = 'ST') = (category = 'ST'))
             AND (state_reservation_category <> 'EWS' OR (category = 'GENERAL' AND economically_weaker_section = TRUE))))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Student-portal access log, kept separately from the staff audit trail.
CREATE TABLE student_portal_audit_logs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    student_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    event_code VARCHAR(60) NOT NULL,
    outcome ENUM('SUCCESS','DENIED','FAILURE') NOT NULL,
    occurred_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    ip_address VARBINARY(16) NULL,
    user_agent_summary VARCHAR(255) NULL,
    CONSTRAINT fk_student_portal_audit_institute FOREIGN KEY (institute_id) REFERENCES institutes(id) ON DELETE RESTRICT,
    CONSTRAINT fk_student_portal_audit_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE RESTRICT,
    CONSTRAINT fk_student_portal_audit_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    INDEX idx_student_portal_audit_student_time (student_id, occurred_at),
    INDEX idx_student_portal_audit_institute_time (institute_id, occurred_at),
    INDEX idx_student_portal_audit_event_time (event_code, occurred_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A trainee's qualification records, one per level (no duplicate qualification data). The percentage is derived
-- from the marks; the admission names the record used for the trade's entry qualification. Records are never
-- deleted: a record dropped in a correction is marked removed, and every change is kept in the history below.
CREATE TABLE student_qualifications (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    student_id BIGINT UNSIGNED NOT NULL,
    qualification_level ENUM('8TH','10TH','12TH','DIPLOMA','GRADUATE_AND_ABOVE','OTHER') NOT NULL,
    -- What an OTHER record is, as on the certificate.
    qualification_name VARCHAR(100) NULL,
    subject_basis ENUM('SCIENCE_MATHEMATICS','VOCATIONAL_SAME_SECTOR','EQUIVALENT','OTHER') NOT NULL,
    vocational_subject VARCHAR(150) NULL,
    vocational_sector VARCHAR(100) NULL,
    equivalence_basis VARCHAR(200) NULL,
    board_university VARCHAR(150) NOT NULL,
    -- School / college as on the marksheet; NULL only for records saved before the field was asked for.
    institution_name VARCHAR(150) NULL,
    -- The roll number or the certificate number is recorded, or both. roll_number_absent_reason is no longer asked
    -- for; it stays for records saved with it.
    roll_code VARCHAR(20) NULL,
    roll_number VARCHAR(50) NULL,
    certificate_number VARCHAR(50) NULL,
    roll_number_absent_reason VARCHAR(200) NULL,
    passing_year SMALLINT UNSIGNED NOT NULL,
    -- NULL = no result recorded with an older record. APPEARING = result awaited: approval needs the result.
    result_type ENUM('MARKS','CGPA','GRADE','APPEARING') NULL,
    grade VARCHAR(20) NULL,
    total_marks DECIMAL(7,2) NULL,
    obtained_marks DECIMAL(7,2) NULL,
    -- Result given as a CGPA out of 10 instead of marks.
    cgpa DECIMAL(4,2) NULL,
    -- Optional subject-wise marks as on the marksheet, canonical JSON text (subject, max_marks, obtained_marks).
    subject_marks TEXT NULL,
    -- Mathematics / Science passed, from the marksheet, for a Science-and-Mathematics record (NULL = not recorded;
    -- always NULL for other subject bases). A Science-and-Mathematics trade needs both TRUE on the eligibility record.
    mathematics_passed BOOLEAN NULL,
    science_passed BOOLEAN NULL,
    removed_at DATETIME NULL,
    removed_by BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_student_qualification_level (institute_id, student_id, qualification_level),
    UNIQUE KEY uq_student_qualification_tenant (institute_id, id, student_id),
    CONSTRAINT fk_student_qualification_student FOREIGN KEY (institute_id, student_id)
        REFERENCES students(institute_id, id) ON DELETE RESTRICT,
    CONSTRAINT chk_student_qualification_marks CHECK
        ((total_marks IS NULL AND obtained_marks IS NULL)
         OR (total_marks IS NOT NULL AND obtained_marks IS NOT NULL
             AND total_marks > 0 AND obtained_marks >= 0 AND obtained_marks <= total_marks)),
    CONSTRAINT chk_student_qualification_basis CHECK
        ((subject_basis = 'VOCATIONAL_SAME_SECTOR') = (vocational_subject IS NOT NULL AND vocational_sector IS NOT NULL)
         AND (subject_basis = 'EQUIVALENT') = (equivalence_basis IS NOT NULL)),
    CONSTRAINT chk_student_qualification_roll CHECK
        (roll_number IS NOT NULL OR certificate_number IS NOT NULL OR roll_number_absent_reason IS NOT NULL),
    CONSTRAINT chk_student_qualification_cgpa CHECK (cgpa IS NULL OR (cgpa > 0 AND cgpa <= 10 AND total_marks IS NULL)),
    CONSTRAINT chk_student_qualification_result CHECK
        (result_type IS NULL OR ((result_type = 'MARKS' OR total_marks IS NULL) AND (result_type = 'CGPA' OR cgpa IS NULL)
         AND (result_type = 'GRADE' OR grade IS NULL))),
    CONSTRAINT chk_student_qualification_name CHECK ((qualification_level = 'OTHER') = (qualification_name IS NOT NULL)),
    CONSTRAINT chk_student_qualification_subjects CHECK
        (subject_basis = 'SCIENCE_MATHEMATICS' OR (mathematics_passed IS NULL AND science_passed IS NULL)),
    CONSTRAINT chk_student_qualification_subject_marks CHECK
        (subject_marks IS NULL OR JSON_VALID(subject_marks))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE student_qualification_history (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    student_id BIGINT UNSIGNED NOT NULL,
    qualification_id BIGINT UNSIGNED NOT NULL,
    admission_id BIGINT UNSIGNED NULL,
    qualification_level ENUM('8TH','10TH','12TH','DIPLOMA','GRADUATE_AND_ABOVE','OTHER') NOT NULL,
    action ENUM('ADDED','CHANGED','REMOVED','RESTORED') NOT NULL,
    before_values JSON NULL,
    after_values JSON NULL,
    actor_user_id BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_qualification_history_student (institute_id, student_id),
    CONSTRAINT fk_qualification_history_record FOREIGN KEY (institute_id, qualification_id, student_id)
        REFERENCES student_qualifications(institute_id, id, student_id) ON DELETE RESTRICT,
    CONSTRAINT fk_qualification_history_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ========================================
-- CERTIFICATE ISSUING AUTHORITIES (INSTITUTE)
-- ========================================

CREATE TABLE certificate_issuing_authorities (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    category ENUM('BC','EBC','SC','ST','EWS') NOT NULL,
    authority_name VARCHAR(200) NOT NULL,
    authority_code VARCHAR(50) NULL,
    designation VARCHAR(100) NULL,
    district VARCHAR(100) NULL,
    state VARCHAR(100) NOT NULL DEFAULT 'Bihar',
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    valid_from DATE NOT NULL,
    valid_to DATE NULL,
    notes TEXT NULL,
    created_by BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_cert_auth_institute FOREIGN KEY (institute_id) REFERENCES institutes(id) ON DELETE RESTRICT,
    CONSTRAINT fk_cert_auth_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
    UNIQUE KEY uq_cert_auth_institute_category_name (institute_id, category, authority_name),
    INDEX idx_cert_auth_institute_category (institute_id, category, is_active),
    INDEX idx_cert_auth_validity (valid_from, valid_to)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ========================================
-- BULK OPERATIONS (INSTITUTE)
-- Queued batch work (admission CSV import, batch payment posting, waiver/refund requests) and its per-row results.
-- ========================================

CREATE TABLE bulk_operations (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    operation_type ENUM('ADMISSION_IMPORT','PAYMENT_POSTING','WAIVER_REQUEST','REFUND_REQUEST') NOT NULL,
    status ENUM('PENDING','PROCESSING','COMPLETED','FAILED','PARTIAL','CANCELLED') NOT NULL DEFAULT 'PENDING',
    source_filename VARCHAR(255) NULL,
    total_records INT UNSIGNED NOT NULL DEFAULT 0,
    processed_records INT UNSIGNED NOT NULL DEFAULT 0,
    successful_records INT UNSIGNED NOT NULL DEFAULT 0,
    failed_records INT UNSIGNED NOT NULL DEFAULT 0,
    error_summary TEXT NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    started_at DATETIME NULL,
    claim_token VARCHAR(64) NULL,
    completed_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_bulk_op_institute FOREIGN KEY (institute_id) REFERENCES institutes(id) ON DELETE RESTRICT,
    CONSTRAINT fk_bulk_op_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE RESTRICT,
    INDEX idx_bulk_op_institute_status (institute_id, status),
    INDEX idx_bulk_op_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE bulk_operation_items (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    bulk_operation_id BIGINT UNSIGNED NOT NULL,
    `row_number` INT UNSIGNED NOT NULL,
    input_data JSON NOT NULL,
    status ENUM('PENDING','PROCESSING','SUCCESS','FAILED','SKIPPED') NOT NULL DEFAULT 'PENDING',
    result_data JSON NULL,
    error_message TEXT NULL,
    created_record_id BIGINT UNSIGNED NULL,
    created_record_type VARCHAR(50) NULL,
    processed_at DATETIME NULL,
    claim_token VARCHAR(64) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_bulk_item_operation FOREIGN KEY (bulk_operation_id) REFERENCES bulk_operations(id) ON DELETE CASCADE,
    INDEX idx_bulk_item_operation (bulk_operation_id),
    INDEX idx_bulk_item_status (bulk_operation_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE admissions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    student_id BIGINT UNSIGNED NOT NULL,
    batch_id BIGINT UNSIGNED NOT NULL,
    application_number VARCHAR(60) NULL,
    state_registration_number VARCHAR(30) NULL,
    admitted_on DATE NOT NULL,
    trainee_type ENUM('PRIVATE','TRAINEE') NOT NULL,
    -- How the seat was obtained (owner's field list, 9 December 2026) and the BCECEB ITICAT counselling details.
    admission_source ENUM('ITICAT_COUNSELLING','SPOT_MOPUP','MANAGEMENT') NULL,
    iticat_roll_number VARCHAR(30) NULL,
    -- Set once an approved admission's enrollment is withdrawn or cancelled, releasing the roll for re-admission.
    iticat_roll_released BOOLEAN NOT NULL DEFAULT FALSE,
    iticat_rank INT UNSIGNED NULL,
    iticat_registration_number VARCHAR(30) NULL,
    allotment_letter_number VARCHAR(50) NULL,
    allotment_round ENUM('ROUND_1','ROUND_2','ROUND_3','MOP_UP','SPOT') NULL,
    is_dual_mode BOOLEAN NOT NULL,
    admission_status ENUM('PENDING','CORRECTION_REQUIRED','APPROVED','REJECTED','WITHDRAWN','CANCELLED')
        NOT NULL DEFAULT 'PENDING',
    -- One active ITICAT roll per institute; released by an ended enrollment or ended/rejected admission.
    iticat_active_roll VARCHAR(30) GENERATED ALWAYS AS (
        CASE WHEN admission_status IN ('PENDING','CORRECTION_REQUIRED','APPROVED')
                  AND iticat_roll_released = FALSE
                  AND iticat_roll_number IS NOT NULL AND TRIM(iticat_roll_number) <> ''
             THEN iticat_roll_number END
    ) STORED,
    verification_status ENUM('PENDING','VERIFIED','INELIGIBLE')
        NOT NULL DEFAULT 'PENDING',
    portal_status ENUM('NOT_TRACKED','SENT_BACK','DET_UPLOADED','SIDH_VERIFIED') NOT NULL DEFAULT 'NOT_TRACKED',
    -- Stage that returned a SENT_BACK record. UNKNOWN is only for rows that predate this column.
    portal_return_stage ENUM('DET','SIDH','UNKNOWN') NULL,
    portal_reference VARCHAR(191) NULL,
    portal_updated_at DATETIME NULL,
    portal_updated_by BIGINT UNSIGNED NULL,
    prn VARCHAR(30) NULL,
    eligibility_qualification_id BIGINT UNSIGNED NULL,
    -- The Principal's check of a same-sector vocational or equivalent qualification at approval.
    eligibility_verified_by BIGINT UNSIGNED NULL,
    eligibility_verified_on DATE NULL,
    admission_undertaking BOOLEAN NOT NULL DEFAULT FALSE,
    anti_ragging_undertaking BOOLEAN NOT NULL DEFAULT FALSE,
    declaration_accepted BOOLEAN NOT NULL DEFAULT FALSE,
    declared_by ENUM('APPLICANT','GUARDIAN') NULL,
    declared_by_name VARCHAR(99) NULL,
    declared_on DATE NULL,
    declared_place VARCHAR(100) NULL,
    decision_on DATE NULL,
    decision_note VARCHAR(500) NULL,
    bc_ebc_certificate_authority_id BIGINT UNSIGNED NULL,
    bc_ebc_certificate_number VARCHAR(100) NULL,
    bc_ebc_certificate_issue_date DATE NULL,
    -- Caste certificate (SC, ST, BC, EBC, RCG): number and issue date in the two columns above, issuing authority here.
    caste_certificate_authority VARCHAR(150) NULL,
    ews_certificate_number VARCHAR(50) NULL,
    ews_certificate_issue_date DATE NULL,
    ews_certificate_authority VARCHAR(150) NULL,
    residential_certificate_number VARCHAR(50) NULL,
    residential_certificate_issue_date DATE NULL,
    residential_certificate_authority VARCHAR(150) NULL,
    other_quota ENUM('NONE','EX_SERVICEMAN_WARD','FREEDOM_FIGHTER_WARD','SPORTS','OTHER') NULL,
    other_quota_detail VARCHAR(150) NULL,
    medical_fitness_certified BOOLEAN NULL,
    -- Certificate details are optional: they can be filled after the certificate is received.
    medical_certificate_number VARCHAR(50) NULL,
    medical_certificate_issue_date DATE NULL,
    medical_certificate_issuer VARCHAR(150) NULL,
    tc_certificate_number VARCHAR(50) NULL,
    tc_certificate_issue_date DATE NULL,
    tc_certificate_issuing_school VARCHAR(150) NULL,
    -- Previous ITI / CTS training declared by the trainee (not a current active admission).
    previous_iti_training BOOLEAN NULL,
    previous_iti_name VARCHAR(200) NULL,
    previous_iti_trade VARCHAR(150) NULL,
    previous_iti_session VARCHAR(50) NULL,
    previous_iti_enrolment_number VARCHAR(50) NULL,
    hostel_required BOOLEAN NULL,
    -- Bihar quota: the quota category applied for (UR/EWS/BC/EBC/RCG/SC/ST) and whether the
    -- non-domicile (all-India) sub-quota was selected. Filled at submission; used in seat allocation.
    quota_type_applied ENUM('UR','EWS','BC','EBC','RCG','SC','ST') NULL,
    non_domicile_quota_flag BOOLEAN NOT NULL DEFAULT FALSE,
    -- An earlier session's admission entered from the old admission file with the few details at hand.
    old_record BOOLEAN NOT NULL DEFAULT FALSE,
    created_by BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_admission_srn (state_registration_number),
    UNIQUE KEY uq_admission_application_number (institute_id, application_number),
    UNIQUE KEY uq_admission_prn (prn),
    UNIQUE KEY uq_admission_student (institute_id, id, student_id),
    UNIQUE KEY uq_admission_active_iticat_roll (institute_id, iticat_active_roll),
    KEY idx_admission_batch (institute_id, batch_id),
    KEY idx_admission_student (institute_id, student_id),
    CONSTRAINT fk_admission_student FOREIGN KEY (institute_id, student_id)
        REFERENCES students(institute_id, id) ON DELETE RESTRICT,
    CONSTRAINT fk_admission_batch FOREIGN KEY (institute_id, batch_id)
        REFERENCES batches(institute_id, id) ON DELETE RESTRICT,
    CONSTRAINT chk_admission_srn CHECK
        (CHAR_LENGTH(state_registration_number) > 0
         AND state_registration_number NOT REGEXP '[^A-Za-z0-9]'),
    CONSTRAINT fk_admission_eligibility_qualification FOREIGN KEY (institute_id, eligibility_qualification_id, student_id)
        REFERENCES student_qualifications(institute_id, id, student_id) ON DELETE RESTRICT,
    CONSTRAINT fk_admission_cert_auth FOREIGN KEY (bc_ebc_certificate_authority_id)
        REFERENCES certificate_issuing_authorities(id) ON DELETE SET NULL,
    CONSTRAINT chk_admission_declaration CHECK
        (declaration_accepted = FALSE OR (declared_by IS NOT NULL AND declared_by_name IS NOT NULL AND declared_on IS NOT NULL)),
    CONSTRAINT chk_admission_portal_srn CHECK
        (portal_status NOT IN ('DET_UPLOADED','SIDH_VERIFIED') OR state_registration_number IS NOT NULL),
    CONSTRAINT chk_admission_portal_return CHECK
        ((portal_status = 'SENT_BACK' AND portal_return_stage IS NOT NULL)
         OR (portal_status <> 'SENT_BACK' AND portal_return_stage IS NULL)),
    CONSTRAINT chk_admission_verified_prn CHECK
        (verification_status <> 'VERIFIED' OR prn IS NOT NULL),
    CONSTRAINT chk_admission_portal_approved CHECK
        (portal_status = 'NOT_TRACKED' OR admission_status = 'APPROVED'),
    CONSTRAINT chk_admission_portal_verified_state CHECK
        (portal_status <> 'SIDH_VERIFIED' OR (verification_status = 'VERIFIED' AND prn IS NOT NULL AND TRIM(prn) <> '')),
    CONSTRAINT chk_admission_decision_date CHECK
        ((admission_status = 'PENDING' AND decision_on IS NULL)
         OR (admission_status <> 'PENDING' AND decision_on IS NOT NULL)),
    CONSTRAINT chk_admission_eligibility_verified CHECK
        ((eligibility_verified_by IS NULL) = (eligibility_verified_on IS NULL)),
    CONSTRAINT fk_admission_eligibility_verified_by FOREIGN KEY (eligibility_verified_by) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_admission_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE admission_review_history (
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

CREATE TABLE admission_portal_history (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    admission_id BIGINT UNSIGNED NOT NULL,
    event_type ENUM('OBSERVED','RESET_FOR_RESUBMISSION') NOT NULL,
    portal_status ENUM('NOT_TRACKED','SENT_BACK','DET_UPLOADED','SIDH_VERIFIED') NOT NULL,
    return_stage ENUM('DET','SIDH','UNKNOWN') NULL,
    portal_reference VARCHAR(191) NULL,
    prn VARCHAR(30) NULL,
    recorded_by BIGINT UNSIGNED NULL,
    recorded_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    KEY idx_admission_portal_history_time (institute_id, admission_id, recorded_at, id),
    CONSTRAINT fk_admission_portal_history_admission FOREIGN KEY (institute_id, admission_id)
        REFERENCES admissions(institute_id, id) ON DELETE RESTRICT,
    CONSTRAINT fk_admission_portal_history_actor FOREIGN KEY (recorded_by)
        REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT chk_admission_portal_history_return CHECK
        ((portal_status = 'SENT_BACK' AND return_stage IS NOT NULL)
         OR (portal_status <> 'SENT_BACK' AND return_stage IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE sidh_sync_log (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    sync_type ENUM('FULL', 'SINGLE_SRN', 'TEST') NOT NULL,
    status ENUM('STARTED', 'COMPLETED', 'FAILED') NOT NULL DEFAULT 'STARTED',
    records_fetched INT UNSIGNED DEFAULT 0,
    records_updated INT UNSIGNED DEFAULT 0,
    records_skipped INT UNSIGNED DEFAULT 0,
    records_failed INT UNSIGNED DEFAULT 0,
    error_message TEXT NULL,
    started_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    completed_at DATETIME(6) NULL,
    CONSTRAINT fk_sidh_sync_log_institute FOREIGN KEY (institute_id) REFERENCES institutes(id) ON DELETE RESTRICT,
    INDEX idx_sidh_sync_log_institute_time (institute_id, started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ADMISSION ENROLLMENT
-- One enrollment per admission; one active enrollment per student record.
CREATE TABLE enrollments (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    admission_id BIGINT UNSIGNED NOT NULL,
    student_id BIGINT UNSIGNED NOT NULL,
    status ENUM('PROVISIONAL','ACTIVE','COMPLETED','WITHDRAWN','CANCELLED') NOT NULL DEFAULT 'PROVISIONAL',
    enrolled_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    -- ACTIVE/COMPLETED need confirmation; the application writes these when SIDH verification supplies a PRN.
    confirmed_at DATETIME NULL,
    confirmed_by BIGINT UNSIGNED NULL,
    ended_at DATETIME NULL,
    ended_by BIGINT UNSIGNED NULL,
    ended_reason VARCHAR(255) NULL,
    -- Withdrawn/cancelled while the intake's admissions were open: the batch seat is free (see SeatRule).
    seat_released BOOLEAN NOT NULL DEFAULT FALSE,
    created_by BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    active_student_id BIGINT UNSIGNED GENERATED ALWAYS AS
        (CASE WHEN status = 'ACTIVE' THEN student_id ELSE NULL END) STORED,
    live_student_id BIGINT UNSIGNED GENERATED ALWAYS AS
        (CASE WHEN status IN ('PROVISIONAL','ACTIVE') THEN student_id ELSE NULL END) STORED,
    UNIQUE KEY uq_enrollment_admission (institute_id, admission_id),
    UNIQUE KEY uq_enrollment_tenant (institute_id, id),
    UNIQUE KEY uq_enrollment_active_student (active_student_id),
    UNIQUE KEY uq_enrollment_live_student (live_student_id),
    CONSTRAINT fk_enrollment_admission FOREIGN KEY (institute_id, admission_id, student_id)
        REFERENCES admissions(institute_id, id, student_id) ON DELETE RESTRICT,
    CONSTRAINT chk_enrollment_end CHECK
        ((status IN ('PROVISIONAL','ACTIVE') AND ended_at IS NULL AND ended_by IS NULL AND ended_reason IS NULL)
         OR (status IN ('COMPLETED','WITHDRAWN','CANCELLED') AND ended_at IS NOT NULL AND ended_by IS NOT NULL AND ended_reason IS NOT NULL)),
    CONSTRAINT chk_enrollment_confirmation CHECK
        ((status <> 'PROVISIONAL' OR (confirmed_at IS NULL AND confirmed_by IS NULL))
         AND (status NOT IN ('ACTIVE','COMPLETED') OR confirmed_at IS NOT NULL)),
    CONSTRAINT fk_enrollment_confirmed_by FOREIGN KEY (confirmed_by) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_enrollment_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_enrollment_ended_by FOREIGN KEY (ended_by) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- EXAM RESULTS AND CERTIFICATE TRACKING (PROPOSED DESIGN)
-- Preserve every main/supplementary attempt; never overwrite earlier results.
CREATE TABLE student_exam_attempts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    enrollment_id BIGINT UNSIGNED NOT NULL,
    course_year TINYINT UNSIGNED NOT NULL,
    attempt_number SMALLINT UNSIGNED NOT NULL,
    attempt_type ENUM('MAIN','SUPPLEMENTARY') NOT NULL,
    result_status ENUM('PENDING','PASS','FAIL','ABSENT') NOT NULL DEFAULT 'PENDING',
    exam_date DATE NULL,
    result_declared_on DATE NULL,
    -- AITT eligibility (DGT order, July 2025 mains): attendance >= 80% unless relaxed by the Principal.
    attendance_percentage DECIMAL(5,2) NULL,
    attendance_relaxation_reason VARCHAR(255) NULL,
    remarks VARCHAR(500) NULL,
    recorded_by BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_exam_attempt_number
        (institute_id, enrollment_id, course_year, attempt_number),
    UNIQUE KEY uq_exam_attempt_tenant (institute_id, id),
    KEY idx_exam_attempt_result (institute_id, enrollment_id, course_year, result_status),
    CONSTRAINT fk_exam_attempt_enrollment FOREIGN KEY (institute_id, enrollment_id)
        REFERENCES enrollments(institute_id, id) ON DELETE RESTRICT,
    CONSTRAINT fk_exam_attempt_recorder FOREIGN KEY (recorded_by)
        REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT chk_exam_attempt_course_year CHECK (course_year IN (1, 2)),
    CONSTRAINT chk_exam_attempt_number CHECK (attempt_number >= 1),
    CONSTRAINT chk_exam_attempt_type_order CHECK
        ((attempt_number = 1 AND attempt_type = 'MAIN')
         OR (attempt_number > 1 AND attempt_type = 'SUPPLEMENTARY')),
    CONSTRAINT chk_exam_attempt_result_date CHECK
        ((result_status = 'PENDING' AND result_declared_on IS NULL)
         OR (result_status <> 'PENDING' AND result_declared_on IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE student_exam_subject_results (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    exam_attempt_id BIGINT UNSIGNED NOT NULL,
    subject_name VARCHAR(150) NOT NULL,
    maximum_marks DECIMAL(7,2) NULL,
    marks_obtained DECIMAL(7,2) NULL,
    result_status ENUM('PENDING','PASS','FAIL','ABSENT') NOT NULL DEFAULT 'PENDING',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_exam_attempt_subject (institute_id, exam_attempt_id, subject_name),
    KEY idx_exam_subject_status (institute_id, exam_attempt_id, result_status),
    CONSTRAINT fk_exam_subject_attempt FOREIGN KEY (institute_id, exam_attempt_id)
        REFERENCES student_exam_attempts(institute_id, id) ON DELETE RESTRICT,
    CONSTRAINT chk_exam_subject_marks CHECK
        ((maximum_marks IS NULL OR maximum_marks >= 0)
         AND (marks_obtained IS NULL OR marks_obtained >= 0)
         AND (maximum_marks IS NULL OR marks_obtained IS NULL OR marks_obtained <= maximum_marks)),
    CONSTRAINT chk_exam_subject_absent CHECK
        (result_status <> 'ABSENT' OR marks_obtained IS NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE student_exam_result_corrections (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    exam_attempt_id BIGINT UNSIGNED NOT NULL,
    before_snapshot JSON NOT NULL,
    after_snapshot JSON NOT NULL,
    reason VARCHAR(500) NOT NULL,
    corrected_by BIGINT UNSIGNED NOT NULL,
    corrected_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_exam_correction_attempt (institute_id, exam_attempt_id, corrected_at),
    CONSTRAINT fk_exam_correction_attempt FOREIGN KEY (institute_id, exam_attempt_id)
        REFERENCES student_exam_attempts(institute_id, id) ON DELETE RESTRICT,
    CONSTRAINT fk_exam_correction_user FOREIGN KEY (corrected_by)
        REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE student_certificates (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    enrollment_id BIGINT UNSIGNED NOT NULL,
    certificate_type ENUM('CTS_FINAL') NOT NULL DEFAULT 'CTS_FINAL',
    issue_status ENUM('NOT_ISSUED','ISSUED') NOT NULL DEFAULT 'NOT_ISSUED',
    certificate_number VARCHAR(100) NULL,
    issued_on DATE NULL,
    draft_certificate_number VARCHAR(100) NULL,
    draft_issued_on DATE NULL,
    remarks VARCHAR(500) NULL,
    recorded_by BIGINT UNSIGNED NOT NULL,
    issued_by BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_student_certificate (institute_id, enrollment_id, certificate_type),
    -- An issued certificate number (NTC) identifies one certificate across every institute.
    UNIQUE KEY uq_certificate_number (certificate_number),
    CONSTRAINT fk_certificate_enrollment FOREIGN KEY (institute_id, enrollment_id)
        REFERENCES enrollments(institute_id, id) ON DELETE RESTRICT,
    CONSTRAINT fk_certificate_recorder FOREIGN KEY (recorded_by)
        REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_certificate_issuer FOREIGN KEY (issued_by)
        REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT chk_certificate_issue_details CHECK
        ((issue_status = 'ISSUED' AND certificate_number IS NOT NULL
          AND TRIM(certificate_number) <> '' AND issued_on IS NOT NULL AND issued_by IS NOT NULL)
         OR (issue_status = 'NOT_ISSUED' AND certificate_number IS NULL
             AND issued_on IS NULL AND issued_by IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Every change to an issued certificate's number, date or remarks, with the values before and after it.
CREATE TABLE student_certificate_corrections (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    student_certificate_id BIGINT UNSIGNED NOT NULL,
    before_snapshot JSON NOT NULL,
    after_snapshot JSON NOT NULL,
    reason VARCHAR(500) NOT NULL,
    corrected_by BIGINT UNSIGNED NOT NULL,
    corrected_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_certificate_correction (institute_id, student_certificate_id, corrected_at),
    CONSTRAINT fk_certificate_correction_certificate FOREIGN KEY (student_certificate_id)
        REFERENCES student_certificates(id) ON DELETE RESTRICT,
    CONSTRAINT fk_certificate_correction_user FOREIGN KEY (corrected_by)
        REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- FEE MANAGEMENT V1.0 (17 TABLES)
-- Fee Structure applies to Institute + CTS Trade ONLY.
-- No fee_structure_applicabilities, academic year, session,
-- course year or batch type dimensions in fee structures.
-- This is the initial schema blueprint, NOT a migration.
-- Enrollment is represented by the preceding enrollments table.

-- Financial posting and immutability require application
-- transactions, locking, RBAC and audit enforcement.
-- =======================================================

-- The fee DGT sets for every private ITI, one year's amounts for each trade category and session (migration 0019 names
-- the orders). Managed with global-master.php.
CREATE TABLE global_fee_heads (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    head_code VARCHAR(40) NOT NULL,
    head_name VARCHAR(150) NOT NULL,
    charge_basis ENUM('TRAINING','EVERY_YEAR','FIRST_YEAR') NOT NULL,
    UNIQUE KEY uq_global_fee_head_code (head_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE global_fees (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    trade_category ENUM('ENGINEERING','NON_ENGINEERING') NOT NULL,
    session_year SMALLINT UNSIGNED NOT NULL,
    global_fee_head_id BIGINT UNSIGNED NOT NULL,
    amount DECIMAL(12,2) NOT NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_global_fee (trade_category, session_year, global_fee_head_id),
    CONSTRAINT fk_global_fee_head FOREIGN KEY (global_fee_head_id) REFERENCES global_fee_heads(id) ON DELETE RESTRICT,
    CONSTRAINT chk_global_fee_amount CHECK (amount > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO global_fee_heads (id, head_code, head_name, charge_basis) VALUES
    (1, 'DGT-TRAINING', 'Training fee', 'TRAINING'),
    (2, 'DGT-PRACTICAL', 'Practical exam fee', 'EVERY_YEAR'),
    (3, 'DGT-CBT', 'CBT exam fee (theory)', 'EVERY_YEAR');

INSERT INTO global_fees (trade_category, session_year, global_fee_head_id, amount) VALUES
    ('ENGINEERING', 2024, 1, 27300), ('ENGINEERING', 2024, 2, 200), ('ENGINEERING', 2024, 3, 213),
    ('ENGINEERING', 2025, 1, 28665), ('ENGINEERING', 2025, 2, 200), ('ENGINEERING', 2025, 3, 213),
    ('ENGINEERING', 2026, 1, 30098), ('ENGINEERING', 2026, 2, 200), ('ENGINEERING', 2026, 3, 213),
    ('NON_ENGINEERING', 2024, 1, 22260), ('NON_ENGINEERING', 2024, 2, 200), ('NON_ENGINEERING', 2024, 3, 213),
    ('NON_ENGINEERING', 2025, 1, 23373), ('NON_ENGINEERING', 2025, 2, 200), ('NON_ENGINEERING', 2025, 3, 213),
    ('NON_ENGINEERING', 2026, 1, 24542), ('NON_ENGINEERING', 2026, 2, 200), ('NON_ENGINEERING', 2026, 3, 213);

CREATE TABLE fee_heads (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    head_code VARCHAR(40) NOT NULL,
    head_name VARCHAR(150) NOT NULL,
    description VARCHAR(500) NULL,
    -- TRAINING: every year, with DGT's yearly increase, in part for a course shorter than a year. EVERY_YEAR: every year
    -- in full (examination fees). FIRST_YEAR: once, in the first year (admission fee).
    charge_basis ENUM('TRAINING','EVERY_YEAR','FIRST_YEAR') NOT NULL DEFAULT 'EVERY_YEAR',
    -- Set on the institute's copy of a global head; NULL on the institute's own additional heads.
    global_fee_head_id BIGINT UNSIGNED NULL,
    status ENUM('ACTIVE', 'INACTIVE') NOT NULL DEFAULT 'ACTIVE',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    UNIQUE KEY uq_fee_head_code (institute_id, head_code),
    UNIQUE KEY uq_fee_head_tenant (institute_id, id),
    UNIQUE KEY uq_fee_head_global (institute_id, global_fee_head_id),
    CONSTRAINT fk_fee_head_global FOREIGN KEY (global_fee_head_id)
        REFERENCES global_fee_heads(id) ON DELETE RESTRICT,
    CONSTRAINT fk_fee_head_institute FOREIGN KEY (institute_id)
        REFERENCES institutes(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


CREATE TABLE fee_structures (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    cts_trade_id BIGINT UNSIGNED NOT NULL,
    -- The session the structure is for, with amounts for one year of training. NULL on older structures, whose amounts
    -- are for the whole course; they are kept as history.
    session_year SMALLINT UNSIGNED NULL,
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
        (status <> 'ACTIVE' OR (activated_by IS NOT NULL AND activated_at IS NOT NULL)),
    CONSTRAINT fk_fee_structure_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_fee_structure_activated_by FOREIGN KEY (activated_by) REFERENCES users(id) ON DELETE RESTRICT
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
    account_status ENUM('OPEN','CLOSED') NOT NULL DEFAULT 'OPEN',
    next_due_date DATE NULL,
    -- Set only when the Principal opens the account after the enrollment ended (recovery); NULL otherwise.
    opening_reason VARCHAR(255) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_student_fee_enrollment (institute_id, enrollment_id),
    UNIQUE KEY uq_student_fee_accounts_tenant (institute_id, id),
    UNIQUE KEY uq_fee_account_structure (institute_id, id, fee_structure_id),
    CONSTRAINT fk_fee_account_enrollment FOREIGN KEY (institute_id, enrollment_id) REFERENCES enrollments(institute_id, id) ON DELETE RESTRICT,
    CONSTRAINT fk_fee_account_structure FOREIGN KEY (institute_id, fee_structure_id) REFERENCES fee_structures(institute_id, id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE email_outbox ADD CONSTRAINT fk_email_outbox_fee_account
    FOREIGN KEY (institute_id, student_fee_account_id) REFERENCES student_fee_accounts(institute_id, id) ON DELETE RESTRICT;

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
    UNIQUE KEY uq_fee_charge_account_tenant (institute_id, id, student_fee_account_id),
    CONSTRAINT fk_fee_charge_account FOREIGN KEY (institute_id, student_fee_account_id, fee_structure_id) REFERENCES student_fee_accounts(institute_id, id, fee_structure_id) ON DELETE RESTRICT,
    CONSTRAINT fk_fee_charge_head FOREIGN KEY (institute_id, fee_head_id) REFERENCES fee_heads(institute_id, id) ON DELETE RESTRICT,
    CONSTRAINT fk_fee_charge_source_item FOREIGN KEY (institute_id, source_structure_item_id, fee_structure_id, fee_head_id) REFERENCES fee_structure_items(institute_id, id, fee_structure_id, fee_head_id) ON DELETE RESTRICT,
    CONSTRAINT chk_fee_charge_amount CHECK (amount > 0),
    CONSTRAINT fk_fee_charge_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE student_fee_charge_adjustments (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    student_fee_account_id BIGINT UNSIGNED NOT NULL,
    student_fee_charge_id BIGINT UNSIGNED NOT NULL,
    adjustment_number VARCHAR(60) NOT NULL,
    adjustment_type ENUM('DEBIT','CREDIT') NOT NULL,
    amount DECIMAL(12,2) NOT NULL,
    not_started_fee TINYINT(1) NOT NULL DEFAULT 0,
    reason TEXT NOT NULL,
    decision_reason TEXT NULL,
    status ENUM('PENDING','APPROVED','REJECTED') NOT NULL DEFAULT 'PENDING',
    requested_by BIGINT UNSIGNED NOT NULL,
    approved_by BIGINT UNSIGNED NULL,
    approved_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_fee_adjustment_number (institute_id, adjustment_number),
    CONSTRAINT fk_fee_adjustment_account FOREIGN KEY (institute_id, student_fee_account_id) REFERENCES student_fee_accounts(institute_id, id) ON DELETE RESTRICT,
    CONSTRAINT fk_fee_adjustment_charge FOREIGN KEY (institute_id, student_fee_charge_id, student_fee_account_id) REFERENCES student_fee_charges(institute_id, id, student_fee_account_id) ON DELETE RESTRICT,
    CONSTRAINT chk_fee_adjustment_approval CHECK (status <> 'APPROVED' OR (approved_by IS NOT NULL AND approved_at IS NOT NULL)),
    CONSTRAINT chk_fee_adjustment_amount CHECK (amount > 0),
    CONSTRAINT fk_fee_adjustment_requested_by FOREIGN KEY (requested_by) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_fee_adjustment_approved_by FOREIGN KEY (approved_by) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A one-off charge for one fee account outside the fee structure. Staff request it; the Principal approves,
-- and approval posts a student_fee_charges row and its CHARGE ledger entry.
CREATE TABLE fee_extra_charges (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    student_fee_account_id BIGINT UNSIGNED NOT NULL,
    fee_head_id BIGINT UNSIGNED NOT NULL,
    student_fee_charge_id BIGINT UNSIGNED NULL,
    extra_charge_number VARCHAR(60) NOT NULL,
    description VARCHAR(255) NOT NULL,
    amount DECIMAL(12,2) NOT NULL,
    reason TEXT NOT NULL,
    decision_reason TEXT NULL,
    status ENUM('PENDING','APPROVED','REJECTED') NOT NULL DEFAULT 'PENDING',
    requested_by BIGINT UNSIGNED NOT NULL,
    approved_by BIGINT UNSIGNED NULL,
    approved_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_fee_extra_charge_number (institute_id, extra_charge_number),
    KEY idx_fee_extra_charge_account_status (institute_id, student_fee_account_id, status),
    KEY idx_fee_extra_charge_status_created (institute_id, status, created_at),
    CONSTRAINT fk_fee_extra_charge_account FOREIGN KEY (institute_id, student_fee_account_id) REFERENCES student_fee_accounts(institute_id, id) ON DELETE RESTRICT,
    CONSTRAINT fk_fee_extra_charge_head FOREIGN KEY (institute_id, fee_head_id) REFERENCES fee_heads(institute_id, id) ON DELETE RESTRICT,
    CONSTRAINT fk_fee_extra_charge_charge FOREIGN KEY (institute_id, student_fee_charge_id, student_fee_account_id) REFERENCES student_fee_charges(institute_id, id, student_fee_account_id) ON DELETE RESTRICT,
    CONSTRAINT chk_fee_extra_charge_amount CHECK (amount > 0),
    CONSTRAINT chk_fee_extra_charge_approval CHECK (status <> 'APPROVED' OR (approved_by IS NOT NULL AND approved_at IS NOT NULL)),
    CONSTRAINT fk_fee_extra_charge_requested_by FOREIGN KEY (requested_by) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_fee_extra_charge_approved_by FOREIGN KEY (approved_by) REFERENCES users(id) ON DELETE RESTRICT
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
    CONSTRAINT chk_cash_drawer_close CHECK ((status = 'OPEN' AND closed_at IS NULL AND closed_by IS NULL AND actual_closing_balance IS NULL) OR (status = 'CLOSED' AND closed_at IS NOT NULL AND closed_by IS NOT NULL AND expected_closing_balance IS NOT NULL AND actual_closing_balance IS NOT NULL AND difference_amount = actual_closing_balance - expected_closing_balance)),
    CONSTRAINT fk_cash_drawer_opened_by FOREIGN KEY (opened_by) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_cash_drawer_closed_by FOREIGN KEY (closed_by) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE fee_payments (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    student_fee_account_id BIGINT UNSIGNED NOT NULL,
    payment_number VARCHAR(60) NOT NULL,
    idempotency_key VARCHAR(100) NOT NULL,
    request_fingerprint CHAR(64) NULL,
    posting_balance DECIMAL(12,2) NULL,
    agreed_due_date DATE NULL,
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
    KEY idx_fee_payment_reference (institute_id, payment_method, reference_number),
    CONSTRAINT fk_payment_account FOREIGN KEY (institute_id, student_fee_account_id) REFERENCES student_fee_accounts(institute_id, id) ON DELETE RESTRICT,
    CONSTRAINT fk_payment_drawer FOREIGN KEY (institute_id, cash_drawer_session_id) REFERENCES cash_drawer_sessions(institute_id, id) ON DELETE RESTRICT,
    CONSTRAINT chk_payment_amount CHECK (amount > 0),
    CONSTRAINT chk_cash_payment_drawer CHECK ((payment_method = 'CASH' AND cash_drawer_session_id IS NOT NULL) OR (payment_method <> 'CASH' AND cash_drawer_session_id IS NULL)),
    CONSTRAINT fk_fee_payment_collected_by FOREIGN KEY (collected_by) REFERENCES users(id) ON DELETE RESTRICT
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
    change_source ENUM('PAYMENT','MANUAL','POLICY','SETTLEMENT','REVERSAL','WAIVER','ADJUSTMENT','EXTRA_CHARGE') NOT NULL,
    reason VARCHAR(500) NULL,
    updated_by BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_due_account FOREIGN KEY (institute_id, student_fee_account_id) REFERENCES student_fee_accounts(institute_id, id) ON DELETE RESTRICT,
    CONSTRAINT fk_due_payment FOREIGN KEY (institute_id, payment_id, student_fee_account_id) REFERENCES fee_payments(institute_id, id, student_fee_account_id) ON DELETE RESTRICT,
    CONSTRAINT fk_fee_due_updated_by FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE fee_receipts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    payment_id BIGINT UNSIGNED NOT NULL,
    student_fee_account_id BIGINT UNSIGNED NOT NULL,
    receipt_number VARCHAR(60) NOT NULL,
    -- Optional cross-reference to the institute's printed receipt book; the ERP number above is authoritative.
    receipt_book_number VARCHAR(60) NULL,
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
    CONSTRAINT chk_receipt_void CHECK ((status = 'ISSUED' AND voided_at IS NULL) OR (status = 'VOID' AND voided_at IS NOT NULL)),
    CONSTRAINT fk_fee_receipt_issued_by FOREIGN KEY (issued_by) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The institute's own fee concessions: a percent for a group of trainees. CHOSEN is given by the staff.
CREATE TABLE fee_concessions (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE fee_waivers (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    student_fee_account_id BIGINT UNSIGNED NOT NULL,
    waiver_number VARCHAR(60) NOT NULL,
    amount DECIMAL(12,2) NOT NULL,
    fee_concession_id BIGINT UNSIGNED NULL,
    percent DECIMAL(5,2) NULL,
    charge_scope ENUM('ALL','TRAINING') NOT NULL DEFAULT 'ALL',
    course_year TINYINT UNSIGNED NULL,
    reason TEXT NOT NULL,
    decision_reason TEXT NULL,
    status ENUM('PENDING','APPROVED','REJECTED','CANCELLED') NOT NULL DEFAULT 'PENDING',
    requested_by BIGINT UNSIGNED NOT NULL,
    approved_by BIGINT UNSIGNED NULL,
    approved_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_waiver_number (institute_id, waiver_number),
    UNIQUE KEY uq_fee_waiver_account_tenant (institute_id, id, student_fee_account_id),
    CONSTRAINT fk_waiver_account FOREIGN KEY (institute_id, student_fee_account_id) REFERENCES student_fee_accounts(institute_id, id) ON DELETE RESTRICT,
    CONSTRAINT fk_waiver_concession FOREIGN KEY (institute_id, fee_concession_id) REFERENCES fee_concessions(institute_id, id) ON DELETE RESTRICT,
    CONSTRAINT chk_waiver_approval CHECK (status <> 'APPROVED' OR (approved_by IS NOT NULL AND approved_at IS NOT NULL)),
    CONSTRAINT chk_waiver_amount CHECK (amount > 0),
    CONSTRAINT fk_fee_waiver_requested_by FOREIGN KEY (requested_by) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_fee_waiver_approved_by FOREIGN KEY (approved_by) REFERENCES users(id) ON DELETE RESTRICT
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
    cancelled_reason TEXT NULL,
    decision_reason TEXT NULL,
    status ENUM('PENDING','APPROVED','REJECTED','PAID','CANCELLED') NOT NULL DEFAULT 'PENDING',
    requested_by BIGINT UNSIGNED NOT NULL,
    approved_by BIGINT UNSIGNED NULL,
    paid_by BIGINT UNSIGNED NULL,
    approved_at DATETIME NULL,
    refunded_at DATETIME NULL,
    cancelled_by BIGINT UNSIGNED NULL,
    cancelled_at DATETIME NULL,
    cash_drawer_session_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_refund_number (institute_id, refund_number),
    UNIQUE KEY uq_fee_refunds_account_tenant (institute_id, id, student_fee_account_id),
    CONSTRAINT fk_refund_account FOREIGN KEY (institute_id, student_fee_account_id) REFERENCES student_fee_accounts(institute_id, id) ON DELETE RESTRICT,
    CONSTRAINT fk_refund_drawer FOREIGN KEY (institute_id, cash_drawer_session_id) REFERENCES cash_drawer_sessions(institute_id, id) ON DELETE RESTRICT,
    CONSTRAINT chk_refund_amount CHECK (amount > 0),
    CONSTRAINT chk_refund_paid_fields CHECK ((status <> 'PAID') OR (approved_by IS NOT NULL AND approved_at IS NOT NULL AND paid_by IS NOT NULL AND refunded_at IS NOT NULL)),
    CONSTRAINT chk_refund_cash_drawer CHECK ((refund_method = 'CASH' AND (status <> 'PAID' OR cash_drawer_session_id IS NOT NULL)) OR (refund_method <> 'CASH' AND cash_drawer_session_id IS NULL)),
    CONSTRAINT fk_fee_refund_requested_by FOREIGN KEY (requested_by) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_fee_refund_approved_by FOREIGN KEY (approved_by) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_fee_refund_paid_by FOREIGN KEY (paid_by) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_fee_refund_cancelled_by FOREIGN KEY (cancelled_by) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE fee_refund_allocations (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    fee_refund_id BIGINT UNSIGNED NOT NULL,
    student_fee_charge_id BIGINT UNSIGNED NOT NULL,
    student_fee_account_id BIGINT UNSIGNED NOT NULL,
    allocated_amount DECIMAL(12,2) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_refund_allocation (fee_refund_id, student_fee_charge_id),
    KEY idx_refund_alloc_refund (institute_id, fee_refund_id, student_fee_account_id),
    KEY idx_refund_alloc_charge (institute_id, student_fee_charge_id, student_fee_account_id),
    KEY idx_refund_alloc_account (institute_id, student_fee_account_id),
    CONSTRAINT fk_refund_alloc_refund FOREIGN KEY (institute_id, fee_refund_id, student_fee_account_id) REFERENCES fee_refunds(institute_id, id, student_fee_account_id) ON DELETE RESTRICT,
    CONSTRAINT fk_refund_alloc_charge FOREIGN KEY (institute_id, student_fee_charge_id, student_fee_account_id) REFERENCES student_fee_charges(institute_id, id, student_fee_account_id) ON DELETE RESTRICT,
    CONSTRAINT fk_refund_alloc_account FOREIGN KEY (institute_id, student_fee_account_id) REFERENCES student_fee_accounts(institute_id, id) ON DELETE RESTRICT,
    CONSTRAINT chk_refund_allocation CHECK (allocated_amount > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Refund source is the student fee account's verified net refundable credit.
-- A separate polymorphic source allocation table is unnecessary for V1.

CREATE TABLE fee_payment_reversals (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    original_payment_id BIGINT UNSIGNED NOT NULL,
    reversal_number VARCHAR(60) NOT NULL,
    reason TEXT NOT NULL,
    cancelled_reason TEXT NULL,
    decision_reason TEXT NULL,
    status ENUM('PENDING','APPROVED','REJECTED','EXECUTED','CANCELLED') NOT NULL DEFAULT 'PENDING',
    requested_by BIGINT UNSIGNED NOT NULL,
    approved_by BIGINT UNSIGNED NULL,
    reversed_at DATETIME NULL,
    cancelled_by BIGINT UNSIGNED NULL,
    cancelled_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    executed_payment_id BIGINT UNSIGNED GENERATED ALWAYS AS (CASE WHEN status = 'EXECUTED' THEN original_payment_id ELSE NULL END) STORED,
    UNIQUE KEY uq_reversal_number (institute_id, reversal_number),
    UNIQUE KEY uq_single_executed_reversal (institute_id, executed_payment_id),
    CONSTRAINT fk_reversal_payment FOREIGN KEY (institute_id, original_payment_id) REFERENCES fee_payments(institute_id, id) ON DELETE RESTRICT,
    CONSTRAINT chk_reversal_approval CHECK (status <> 'EXECUTED' OR approved_by IS NOT NULL),
    CONSTRAINT chk_reversal_execution CHECK ((status = 'EXECUTED' AND reversed_at IS NOT NULL) OR (status <> 'EXECUTED' AND reversed_at IS NULL)),
    CONSTRAINT fk_fee_reversal_requested_by FOREIGN KEY (requested_by) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_fee_reversal_approved_by FOREIGN KEY (approved_by) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_fee_reversal_cancelled_by FOREIGN KEY (cancelled_by) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE cash_drawer_movements (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    cash_drawer_session_id BIGINT UNSIGNED NOT NULL,
    movement_type ENUM('PAYMENT_IN','REFUND_OUT','PAYMENT_REVERSAL_OUT','ADJUSTMENT_IN','ADJUSTMENT_OUT') NOT NULL,
    source_type VARCHAR(40) NOT NULL,
    source_id BIGINT UNSIGNED NULL,
    amount DECIMAL(12,2) NOT NULL,
    reason VARCHAR(255) NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_cash_movement_drawer FOREIGN KEY (institute_id, cash_drawer_session_id) REFERENCES cash_drawer_sessions(institute_id, id) ON DELETE RESTRICT,
    -- Opening balance is recorded only in the drawer session, not duplicated here.
    CONSTRAINT chk_cash_movement_amount CHECK (amount > 0),
    CONSTRAINT fk_cash_movement_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE RESTRICT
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
    CONSTRAINT chk_ledger_one_side CHECK ((debit_amount > 0 AND credit_amount = 0) OR (credit_amount > 0 AND debit_amount = 0)),
    CONSTRAINT fk_fee_ledger_posted_by FOREIGN KEY (posted_by) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- =======================================================

-- Applied schema changes. Keep this table last: apply-schema.php writes to it, which proves that every
-- statement above ran.
CREATE TABLE schema_migrations (
    name VARCHAR(100) PRIMARY KEY,
    applied_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
