# Authentication Blueprint - V1

## Scope and permission model

Each account has one global login identity and may have independent memberships in multiple institutes. A membership has one active role: `PRINCIPAL`, `ADMINISTRATOR`, or `STUDENT`. A student login (role `STUDENT`) is created by the Principal or an Administrator holding `student.accounts.manage`, only for an approved admission, and is linked through `students.user_id`. Every permission, including `institute.view` and `institute.manage`, is stored per institute membership in `user_institute_permissions`; role names do not grant access. A grant in one institute never gives access in another. A newly created Administrator has `must_change_password=TRUE`; authenticated requests are limited to password change and logout until the temporary password is replaced.

The initial trusted Principal invitation remains the bootstrap path because a new institute has no Administrator yet. On first institute setup, the Principal receives the complete permission catalog for that institute. For an existing institute, its **Principal** invites/replaces the Principal from the ERP and selects that membership's permissions. Only the Principal holds `users.manage`, which is a Principal-only permission; an Administrator cannot invite or replace a Principal, and no grant can give an Administrator that authority. The old Principal stays active until the invitation is accepted and the handover commits.

## Authentication tables

- `users`: username/email identity, password hash, activation state and one-time initial setup authorization.
- `roles`: fixed `PRINCIPAL`, `ADMINISTRATOR`, and `STUDENT` roles.
- `user_institute_roles`: institute memberships and role grant/revocation history.
- `user_institute_permissions`: per-membership permission grants and revocation history. The legacy `role_permissions` table is not part of the schema.
- `pending_principal_changes`: institute and old-membership reference for a pending Principal handover.
- `pending_principal_permissions`: selected permissions to apply atomically when the invitation is accepted.
- `auth_sessions`: hashed session token and expiry/revocation state.
- `password_reset_tokens`: hashed one-time invitation and password-reset tokens.
- `auth_login_attempts`: rate-limit history using a privacy-preserving identifier hash.
- `auth_audit_logs`: security event, actor, target, institute, outcome and the affected record (`record_type`, `record_id`).

`backend/database/schema.sql` is the DDL source. Permission codes are validated against the backend allowlist. Missing permission means deny.

## Key integrity rules

- ACTIVE accounts require a password hash and verified email. INVITED accounts have no password.
- Initial setup authorization is one-use and expires after 24 hours.
- Each user has at most one active role per institute; history remains after revocation.
- Each institute can have at most one active `ADMINISTRATOR` membership. A Principal must revoke all currently active Administrator memberships before creating a replacement; the backend serializes creation per institute to prevent simultaneous requests from creating two.
- A Principal invitation token is random, single-use, stored only as a hash, and expires after 24 hours.
- During replacement, password activation, old membership revocation, new Principal membership creation, and selected permission grants commit in one transaction. Failure leaves the old Principal active.
- Institute authorization requires an active session, active institute membership, and an explicit permission grant on that membership.
- A Principal creates Administrator accounts with a temporary password and can later update or revoke their institute-scoped permissions; the Principal can also update or revoke an active Student membership. The first successful Administrator login must be followed by a password change; the backend blocks all other authenticated routes until that change succeeds, then revokes the temporary-password session.
- A replacement Principal must receive `users.manage` as well as `institute.view`, so the new Principal can manage Administrator accounts after the handover.
- Cookie-authenticated mutations validate Origin and session-bound CSRF token. Session and reset tokens are never stored in plaintext.
- Forgot-password recovery is available from the login screen. An email or username request always receives the same response; for an active account with a registered email, the server queues a single-use 30-minute reset link through the outbox worker. The token is stored only as a hash, issuing or using a token invalidates prior unconsumed reset tokens, and the trusted CLI `issue-password-reset.php` remains an operator fallback. Replacing a temporary password also invalidates any outstanding reset tokens and pending reset emails.

## Password and session policies

Invitation/reset passwords require at least 12 Unicode characters and at most 1024 UTF-8 bytes. Sessions use a 30-minute idle timeout and 12-hour absolute timeout. Password reset invalidates sessions by bumping `auth_version` and clears any pending temporary-password requirement.
