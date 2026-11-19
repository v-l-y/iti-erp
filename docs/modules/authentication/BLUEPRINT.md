# Authentication Blueprint — V1

**Status:** proposed DDL in `backend/database/schema.sql`; PHP implements invitation activation, login/session, CSRF, logout, `/api/me`, atomic first-institute setup, and Principal-controlled Administrator membership grant/revoke. Global permission grants and invitations remain trusted-shell operations. No database migration or execution was performed. Keep this runtime aligned with this blueprint and workflow.

## Scope and minimal architecture
A single global `users` identity logs in with verified email and Argon2id password; access to each ACTIVE institute depends on a current institute-specific role. V1 permits exactly **one active role per user per institute**: PRINCIPAL or ADMINISTRATOR. A user can belong to multiple institutes only through independent, authorized memberships. Existing role histories are retained; a minimal `role_permissions` table defines global role grants without introducing a separate permissions catalog or device tables.

The **eight authentication tables** are:
1. `users` — identity, password hash, verification, account state, auth_version, and one-time first-institute setup authorization.
2. `roles` — fixed role catalog (PRINCIPAL, ADMINISTRATOR).
3. `role_permissions` — approved `permission_code` grants per global role; UNIQUE(role_id, permission_code), missing grant means deny.
4. `user_institute_roles` — institute access, active role, and role grant/revoke history.
5. `auth_sessions` — opaque token digest, expiry, revocation and auth-version snapshot.
6. `password_reset_tokens` — single-use hashed tokens with explicit INVITATION or PASSWORD_RESET purpose.
7. `auth_login_attempts` — privacy-preserving failed-login/rate-limit history.
8. `auth_audit_logs` — security event, actor, target, institute, outcome, timestamp and optional IP.

`schema.sql` is the only DDL source. Details of fields, types, indexes and FKs must match it.

## Data integrity rules
- `users.password_hash` may be NULL for INVITED users. ACTIVE requires a non-NULL password hash **and** `email_verified_at`. Login requires ACTIVE user; the user status cannot be set by public clients.
- `users.auth_version` increments on password reset/change, suspension, and other global credential/security changes to revoke sessions.
- `first_institute_setup_authorized_at` and `first_institute_setup_consumed_at` stay as the minimum one-time bootstrap state; grant only through a trusted provisioner. **Authorization expires 24 hours after authorized_at**, enforced server-side; reject future-dated grants. On first-institute creation, lock the user and atomically create the institute, grant PRINCIPAL, mark consumed, and audit. This does not authorize access to any existing institute. No extra bootstrap table is required.
- `role_permissions`: only role_id and permission_code grants are stored. No separate permission master, user override, institute permission copy, or wildcard grant. Codes such as `institute.view`, `institute.manage`, `users.manage`, `fees.view` are validated against a reviewed application permission catalog; a missing grant denies access. Global grants never bypass institute membership or tenant checks. Only trusted maintainers can alter grants, and changes must be audited and take effect on the next protected request.
- `user_institute_roles`: `active_institute_id` is a generated value only when status=ACTIVE; UNIQUE(user_id,active_institute_id) guarantees one active role per user/institute while retaining multiple historical REVOKED rows. `role_id` must match an enabled role. An actor cannot escalate to PRINCIPAL without approved authority; forbid unauthorized removal of the last Principal.
- Revocation uses `revoked_at`, `revoked_by` (NULL for system events), and `revoked_reason`. The `auth_audit_logs` event distinguishes an automated revocation from an actor action. No separate `revoked_source` column. On ACTIVE rows, all revocation metadata must be NULL.
- Session token and recovery token are random, high entropy and stored **only as hashes**. Enforce idle and absolute expiries; do not rely on UI state. Session token cookies are Secure, HttpOnly, SameSite=Lax, host-only `__Host-` on production HTTPS. Validate Origin and a session-bound CSRF token on cookie-authenticated mutations.
- `password_reset_tokens.token_purpose` strictly separates invitation from reset; check purpose, expiry, account state and unused status in an atomic transaction. Never reuse a token across purposes.
- Login attempts use an HMAC identifier digest with key outside the database. No submitted password or raw recovery/session token is persisted.
- Audit is append-only for the application identity; store only the required event metadata, no arbitrary JSON or correlation ID. Log security-critical grant/revoke, invitation, reset, login and cross-institute denial events. Retention purge is a separate privileged operation.
- Institute actions require authenticated ACTIVE verified user, unexpired session, ACTIVE institute, ACTIVE membership and an explicitly granted permission in `role_permissions` for the enabled role. The first-institute creation exception is limited strictly to the one-time bootstrap action.

## Password rule
New passwords set during invitation activation or recovery must contain at least 12 Unicode characters and no more than 1024 UTF-8 bytes. The same server-side check applies to both flows; login accepts existing passwords unchanged.

## Proposed V1 policy defaults
| Policy | Default |
|---|---|
| Roles | PRINCIPAL, ADMINISTRATOR; one active role per institute |
| Initial Principal | Trusted provisioner sends invitation; Principal creates first institute under one-time authorization |
| First-institute authorization | 24 hours from trusted grant; one use |
| Login session | 30-minute idle, 12-hour absolute |
| Invitation token | 24 hours |
| Reset token | 30 minutes |
| Login throttling | 5 failed attempts per identifier / 15 minutes, plus source limiter |
| Login-attempt records | 90 days |
| Security audit records | 365 days |

These are proposed defaults, not deployed settings. Confirm the responsible trusted provisioner and retention policy before schema freeze.

## Boundaries
No database migrations, seed data, tests or unrelated module runtime are included in the initial API slice. Remaining authentication work includes general account administration, non-Principal role transfers, invitation delivery, permission provisioning and operational hardening. SQL constraints alone do not enforce all CSRF, token generation, atomic transitions or tenant access; those remain runtime requirements. See `WORKFLOW.md` for the operational sequence.
