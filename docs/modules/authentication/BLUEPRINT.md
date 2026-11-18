# Authentication Foundation V1 — Design Only

Status: DDL REPRESENTED IN CONSOLIDATED SCHEMA (design only; not executed, migration-ready, or runtime implemented)
Scope: Multi-Institute ITI ERP authentication, sessions, account recovery, role-based institute access.
Source alignment: docs/MASTER_BLUEPRINT.md and backend/database/schema.sql (existing institutes table).
Out of scope: other business modules, UI, APIs, migrations, tests, implementation.

## Decisions and boundaries
- A user has one global login identity. Authorizations are explicitly scoped to an institute through user_institute_roles.
- V1 roles: PRINCIPAL and ADMINISTRATOR. Roles represent permissions within a given institute; never infer institute access from a role alone.
- An explicitly trusted platform provisioner (not public self-registration) creates and invites the first Principal. This is a proposed design policy, subject to owner confirmation of the actor/authority. No public signup can grant PRINCIPAL or first-institute setup rights.
- First-institute setup authorization is one-time and bound to the verified invited user; only a privileged provisioner may set it. Creating the first institute and creating that user's PRINCIPAL membership must be atomic.
- No authentication token, reset secret, or plaintext password is stored in the database. Store only password hashes and cryptographic token digests.
- Inactive users, inactive institutes, or revoked role mappings cannot obtain access. Existing sessions must be rejected if authorization changes.
- Business entities reference users by users.id; actor/institute ownership must still be validated in the relevant business workflow, not assumed from that FK.
- Dates are UTC in storage; use database/application consistent UTC semantics.
- Hard-delete of accounts/role history should be avoided when audit references exist.

## Logical schema (MySQL 8.0.16+; represented in backend/database/schema.sql, not executed)

### 1. users
- id BIGINT UNSIGNED PK auto-increment
- email VARCHAR(191) NOT NULL; canonicalize consistently and UNIQUE
- password_hash VARCHAR(255) NULL for INVITED accounts only; ACTIVE requires password_hash and verified email
- display_name VARCHAR(191) NOT NULL
- status ENUM('INVITED','ACTIVE','SUSPENDED','DISABLED') NOT NULL DEFAULT 'INVITED'
- email_verified_at DATETIME(6) NULL
- password_changed_at DATETIME(6) NULL
- last_login_at DATETIME(6) NULL
- auth_version BIGINT UNSIGNED NOT NULL DEFAULT 1 (increment to invalidate existing sessions)
- first_institute_setup_authorized_at DATETIME(6) NULL (trusted provisioner only)
- first_institute_setup_consumed_at DATETIME(6) NULL (set atomically on first institute creation)
- created_at, updated_at DATETIME(6) NOT NULL
- UNIQUE(email)
Rules: email is a login identifier, not a proof of authorization; no password plaintext, no publicly writable status/role fields. ACTIVE requires both password_hash and email_verified_at. Setup authorization alone never gives access to any existing institute.

### 2. roles
- id SMALLINT UNSIGNED PK
- code VARCHAR(40) NOT NULL UNIQUE; initial seeds PRINCIPAL and ADMINISTRATOR
- name VARCHAR(100) NOT NULL
- status ENUM('ACTIVE','INACTIVE') NOT NULL DEFAULT 'ACTIVE'
Rules: fixed, reviewed role catalog; role capabilities are a separate authorization-policy design, not user-controlled.

### 3. user_institute_roles
- id BIGINT UNSIGNED PK
- user_id BIGINT UNSIGNED NOT NULL -> users(id) RESTRICT
- institute_id BIGINT UNSIGNED NOT NULL -> institutes(id) RESTRICT
- role_id SMALLINT UNSIGNED NOT NULL -> roles(id) RESTRICT
- status ENUM('ACTIVE','REVOKED') NOT NULL DEFAULT 'ACTIVE'
- granted_by BIGINT UNSIGNED NULL -> users(id) RESTRICT (NULL only for formally audited bootstrap)
- granted_at DATETIME(6) NOT NULL
- revoked_by BIGINT UNSIGNED NULL -> users(id) RESTRICT (required for ACTOR revocation)
- revoked_source ENUM('ACTOR','SYSTEM') NULL
- revoked_reason VARCHAR(100) NULL
- revoked_at DATETIME(6) NULL
- created_at DATETIME(6) NOT NULL
- active_role_key SMALLINT UNSIGNED generated as CASE WHEN status='ACTIVE' THEN role_id ELSE NULL END
- UNIQUE(user_id,institute_id,active_role_key) for one active mapping per role (multiple historical revoked rows allowed)
- indexes (institute_id,status,role_id), (user_id,status)
Rules: grant and revoke are authorized, audited transitions. ACTIVE rows cannot contain revocation metadata; REVOKED rows require timestamp, source and reason. ACTOR requires revoked_by; SYSTEM requires NULL revoked_by and a matching audit event. Roles are never embedded in a long-lived session as final authority.

### 4. auth_sessions
- id BIGINT UNSIGNED PK
- user_id BIGINT UNSIGNED NOT NULL -> users(id) RESTRICT
- token_hash BINARY(32) NOT NULL UNIQUE (SHA-256 digest of a cryptographically random session token)
- auth_version BIGINT UNSIGNED NOT NULL (snapshot of users.auth_version)
- created_at DATETIME(6) NOT NULL
- last_seen_at DATETIME(6) NULL
- expires_at DATETIME(6) NOT NULL
- absolute_expires_at DATETIME(6) NOT NULL
- revoked_at DATETIME(6) NULL
- revoke_reason VARCHAR(50) NULL
- user_agent_summary VARCHAR(255) NULL
- ip_address VARBINARY(16) NULL (retention-limited)
- indexes (user_id,revoked_at,expires_at), (expires_at)
Rules: 30-minute idle expiry and 12-hour absolute expiry are proposed defaults. Opaque session IDs only in Secure, HttpOnly, SameSite=Lax cookies, host-only __Host- cookie in production HTTPS; rotate after login and sensitive credential changes; sliding idle expiry must not cross absolute expiry. For all mutating cookie-authenticated requests, validate CSRF (Origin/Referer and a bound CSRF token); reject if expired/revoked, user inactive, or auth_version mismatched. Server performs fresh institute membership and role checks on each protected action.

### 5. password_reset_tokens
- id BIGINT UNSIGNED PK
- user_id BIGINT UNSIGNED NOT NULL -> users(id) RESTRICT
- token_purpose ENUM('INVITATION','PASSWORD_RESET') NOT NULL (reuse one table, not one token across purposes)
- token_hash BINARY(32) NOT NULL UNIQUE
- created_at DATETIME(6) NOT NULL
- expires_at DATETIME(6) NOT NULL
- consumed_at DATETIME(6) NULL
- invalidated_at DATETIME(6) NULL
- indexes (user_id,expires_at)
Rules: cryptographically random and single-use, compare only digest; proposed lifetimes: INVITATION 24 hours, PASSWORD_RESET 30 minutes. Deliver invitation to provisioned address; password reset only to verified address. An INVITATION token can activate only the intended INVITED account, while PASSWORD_RESET is accepted only on an existing eligible account; never substitute either purpose. Transactionally consume the correct token, set initial Argon2id password and verified email for invitation, activate the account, invalidate outstanding tokens and sessions. Generic response for unknown accounts.

### 6. auth_login_attempts
- id BIGINT UNSIGNED PK
- normalized_identifier_hash BINARY(32) NOT NULL (keyed privacy-preserving digest; do not store submitted passwords)
- user_id BIGINT UNSIGNED NULL -> users(id) RESTRICT
- attempted_at DATETIME(6) NOT NULL
- outcome ENUM('SUCCESS','BAD_CREDENTIALS','ACCOUNT_BLOCKED','RATE_LIMITED') NOT NULL
- ip_address VARBINARY(16) NULL
- user_agent_summary VARCHAR(255) NULL
- indexes (normalized_identifier_hash,attempted_at), (ip_address,attempted_at)
Rules: proposed rate policy: up to 5 failed attempts per normalized identifier in a rolling 15 minutes, plus a separate network/IP limiter; return generic failures, avoid account enumeration. Use an HMAC-keyed identifier digest with key outside database. Retain login-attempt rows up to 90 days, subject to legal/operational review; cleanup securely.

### 7. auth_audit_logs
- id BIGINT UNSIGNED PK
- actor_user_id BIGINT UNSIGNED NULL -> users(id) RESTRICT
- target_user_id BIGINT UNSIGNED NULL -> users(id) RESTRICT
- institute_id BIGINT UNSIGNED NULL -> institutes(id) RESTRICT
- event_code VARCHAR(60) NOT NULL
- outcome ENUM('SUCCESS','DENIED','FAILURE') NOT NULL
- occurred_at DATETIME(6) NOT NULL
- ip_address VARBINARY(16) NULL
- correlation_id CHAR(36) NULL
- safe_metadata JSON NULL
- indexes (target_user_id,occurred_at), (institute_id,occurred_at), (event_code,occurred_at)
Rules: append-only through application permissions; record grant/revoke, invitation issue/use, principal setup authorization and consumption, login/logout, password recovery, account suspension, and denied cross-institute access. Proposed event codes: INVITATION_ISSUED, INVITATION_ACCEPTED, LOGIN_SUCCESS, LOGIN_FAILED, LOGOUT, PASSWORD_RESET_REQUESTED, PASSWORD_RESET_COMPLETED, USER_SUSPENDED, USER_REACTIVATED, ROLE_GRANTED, ROLE_REVOKED, FIRST_INSTITUTE_AUTHORIZED, FIRST_INSTITUTE_CREATED, INSTITUTE_ACCESS_DENIED, SESSION_REVOKED. Retain up to 365 days by default subject to legal/retention review; use restricted DB writer, no update/delete permissions for application role, retention cleanup via separate privileged job. No passwords, tokens, raw reset links, or unnecessary personal information in JSON.

## Workflow summary (detailed flow in WORKFLOW.md)

### A. Trusted initial provisioning
Trusted platform provisioner -> create INVITED user with NULL password_hash -> issue single-use INVITATION token -> user accepts and sets password and verified email -> ACTIVE user -> if pre-authorized, first-institute setup is allowed without existing institute membership only for the institute-creation action -> atomically create institute, grant creator PRINCIPAL membership, consume first-institute setup permission, and append security audit events. No public pathway to self-award PRINCIPAL, no broad tenant bypass and no second-institute creation using the consumed authorization. Exact identity of trusted provisioner remains an approval item.

### B. Login
Normalize email -> apply per-identifier/network rate limit -> lookup user and verify modern salted password hash (Argon2id preferred) with timing-safe handling -> reject non-ACTIVE/unverified account -> create fresh opaque server-side session -> set Secure+HttpOnly+SameSite cookie -> audit outcome. Never return account-existence details on failure.

### C. Authenticated request and institute selection
Validate cookie/token digest -> check session expiry/revocation/auth_version -> check ACTIVE user -> for protected institute actions require explicit institute context, ACTIVE institute and matching ACTIVE user_institute_roles mapping -> apply server-side role permission policy -> allow/deny. Institute IDs supplied by the client are untrusted, and all institute-owned data queries must enforce the resolved institute boundary.

### D. Logout and revocation
Logout -> revoke current session -> clear browser cookie. Logout-all, password change/reset, suspension and critical access revocation -> invalidate affected sessions (via revocation/auth_version checks). Auth decisions always re-check current institute role membership so role revocation takes effect without relying on stale cookies.

### E. Password reset
Accept identifier with generic response -> rate limit -> issue expiring one-time token for verified address -> verify digest, expiry, unused status -> transactionally consume token, store new Argon2id password hash, increment auth_version, invalidate sessions and outstanding tokens -> audit -> require fresh login.

### F. Role grant/revoke
Authorized actor + institute context -> validate role grant policy, actor's current active authority, target user, and target institute -> write mapping/history and audit within one transaction -> subsequent requests are evaluated against latest mapping. Protect against self-escalation and accidental removal of last authorized Principal as a separate policy gate.

## Acceptance criteria for design review (not executable tests)
- One global identity can be authorized for multiple institutes, each with independent roles.
- An account with no active mapping for Institute B cannot access Institute B even if assigned to Institute A.
- Session replay after logout, password reset, suspension, or role revocation cannot restore forbidden access.
- Principal/Administrator role privileges are not granted by public signup.
- Every credential and role transition is auditable without leaking secrets.
- Existing institute table and fee schema remain unchanged by this design document.

## Proposed defaults and owner-approval decisions before freeze
- Provisioning policy: a trusted platform operator invites first Principal and explicitly enables one-time first-institute creation. Confirm the responsible operator/authority.
- Multi-institute membership may be supported but only through an independently authorized membership for each institute. A single user may technically hold multiple roles at one institute; decide whether policy permits this and whether to restrict concurrent PRINCIPAL mappings.
- Proposed session idle/absolute limits: 30 minutes / 12 hours; invitation/reset token TTL: 24 hours / 30 minutes; login history/audit retention: 90 / 365 days. Confirm before freeze.
- Verified email is required for ACTIVE accounts and for login. Email is the primary login identifier.
- Define the production owner of the retention/cleanup job, audit access, and platform provisioning authority.

The seven authentication tables now exist as proposed DDL in backend/database/schema.sql. No migrations were applied, no credentials or seed data were inserted, and no API endpoints, UI, automated tests, or runtime authentication have been implemented. Database DDL does not by itself enforce authorization, CSRF, expiry refresh, or audit immutability.
