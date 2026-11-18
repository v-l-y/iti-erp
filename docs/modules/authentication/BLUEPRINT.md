# Authentication Foundation V1 — Design Only

Status: DDL REPRESENTED IN CONSOLIDATED SCHEMA (design only; not executed, migration-ready, or runtime implemented)
Scope: Multi-Institute ITI ERP authentication, sessions, account recovery, role-based institute access.
Source alignment: docs/MASTER_BLUEPRINT.md and backend/database/schema.sql (existing institutes table).
Out of scope: other business modules, UI, APIs, migrations, tests, implementation.

## Decisions and boundaries
- A user has one global login identity. Authorizations are explicitly scoped to an institute through user_institute_roles.
- V1 roles: PRINCIPAL and ADMINISTRATOR. Roles represent permissions within a given institute; never infer institute access from a role alone.
- Principal account provisioning/first-institute bootstrap is an explicitly privileged, controlled process; self-registration must not automatically grant PRINCIPAL or institute ownership. The exact trusted provisioning authority is pending owner approval.
- No authentication token, reset secret, or plaintext password is stored in the database. Store only password hashes and cryptographic token digests.
- Inactive users, inactive institutes, or revoked role mappings cannot obtain access. Existing sessions must be rejected if authorization changes.
- Business entities reference users by users.id; actor/institute ownership must still be validated in the relevant business workflow, not assumed from that FK.
- Dates are UTC in storage; use database/application consistent UTC semantics.
- Hard-delete of accounts/role history should be avoided when audit references exist.

## Logical schema (MySQL 8.0.16+; represented in backend/database/schema.sql, not executed)

### 1. users
- id BIGINT UNSIGNED PK auto-increment
- email VARCHAR(191) NOT NULL; canonicalize consistently and UNIQUE
- password_hash VARCHAR(255) NOT NULL
- display_name VARCHAR(191) NOT NULL
- status ENUM('INVITED','ACTIVE','SUSPENDED','DISABLED') NOT NULL DEFAULT 'INVITED'
- email_verified_at DATETIME(6) NULL
- password_changed_at DATETIME(6) NULL
- last_login_at DATETIME(6) NULL
- auth_version BIGINT UNSIGNED NOT NULL DEFAULT 1 (increment to invalidate existing sessions)
- created_at, updated_at DATETIME(6) NOT NULL
- UNIQUE(email)
Rules: email is a login identifier, not a proof of authorization; no password plaintext, no publicly writable status/role fields.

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
- revoked_by BIGINT UNSIGNED NULL -> users(id) RESTRICT
- revoked_at DATETIME(6) NULL
- created_at DATETIME(6) NOT NULL
- active_role_key SMALLINT UNSIGNED generated as CASE WHEN status='ACTIVE' THEN role_id ELSE NULL END
- UNIQUE(user_id,institute_id,active_role_key) for one active mapping per role (multiple historical revoked rows allowed)
- indexes (institute_id,status,role_id), (user_id,status)
Rules: grant and revoke are authorized, audited transitions. Roles are never embedded in a long-lived session as final authority.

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
Rules: opaque session IDs only in Secure, HttpOnly, SameSite cookies; rotate after login and sensitive credential changes; sliding idle expiry must not cross absolute expiry. Reject if expired/revoked, user inactive, or auth_version mismatched.

### 5. password_reset_tokens
- id BIGINT UNSIGNED PK
- user_id BIGINT UNSIGNED NOT NULL -> users(id) RESTRICT
- token_hash BINARY(32) NOT NULL UNIQUE
- created_at DATETIME(6) NOT NULL
- expires_at DATETIME(6) NOT NULL
- consumed_at DATETIME(6) NULL
- invalidated_at DATETIME(6) NULL
- indexes (user_id,expires_at)
Rules: short-lived, single-use, cryptographically random; only deliver out-of-band to verified email, generic response for unknown accounts, invalidate other active reset grants on successful reset.

### 6. auth_login_attempts
- id BIGINT UNSIGNED PK
- normalized_identifier_hash BINARY(32) NOT NULL (keyed privacy-preserving digest; do not store submitted passwords)
- user_id BIGINT UNSIGNED NULL -> users(id) RESTRICT
- attempted_at DATETIME(6) NOT NULL
- outcome ENUM('SUCCESS','BAD_CREDENTIALS','ACCOUNT_BLOCKED','RATE_LIMITED') NOT NULL
- ip_address VARBINARY(16) NULL
- user_agent_summary VARCHAR(255) NULL
- indexes (normalized_identifier_hash,attempted_at), (ip_address,attempted_at)
Rules: apply rate limits per identifier and source/network; avoid revealing account existence; retention and access controls required.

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
Rules: append-only through application permissions; record grants/revocations, login/logout, password recovery, account suspension, and denied cross-institute access. No passwords, tokens, raw reset links, or unnecessary personal information in JSON.

## Workflow summary (detailed flow in WORKFLOW.md)

### A. Trusted initial provisioning
Authorized bootstrap actor -> create INVITED user -> verified invitation/initial password setup through short-lived one-time token -> ACTIVE user -> authorized role assignment to a confirmed institute. No public pathway to self-award PRINCIPAL. A Principal's ability to create a first institute is a separate controlled ownership/claim workflow pending explicit approval.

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

## Pending owner decisions before schema freeze
1. Who provisions the initial Principal: a trusted platform operator, controlled invitation, or another verified authority?
2. Can one Principal manage several institutes, and can one person hold both roles in the same institute?
3. Exact session idle and absolute timeouts, reset token lifetime, audit retention.
4. Whether users must have verified email before any initial login; email is assumed primary identifier in this draft.

The seven authentication tables now exist as proposed DDL in backend/database/schema.sql. No migrations were applied, no credentials or seed data were inserted, and no API endpoints, UI, automated tests, or runtime authentication have been implemented. Database DDL does not by itself enforce authorization, CSRF, expiry refresh, or audit immutability.
