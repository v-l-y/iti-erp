# Authentication Workflow — V1

**Status:** invitation activation, login/session, institute authorization reads, logout and first-institute setup have PHP runtime support. A Principal with an explicit `users.manage` grant can add an activated account as Administrator or revoke another Administrator membership. Principal role transfer, general account administration and email delivery remain outside the current API.

## 1. Principal invitation and activation
Trusted provisioner creates INVITED user with no password, records a one-time first-institute authorization, and issues a random single-use INVITATION token (24-hour expiry; hash stored in existing `password_reset_tokens`). Invitee verifies mailbox, sets an Argon2id password of at least 12 Unicode characters (maximum 1024 UTF-8 bytes), and becomes ACTIVE in one transaction. Invalid, expired or replayed tokens fail without mutation. Public signup must never assign PRINCIPAL.

## 2. First institute setup
Authenticated ACTIVE/verified invitee may create an initial institute **only** if `first_institute_setup_authorized_at` is non-NULL, not future-dated, within the previous 24 hours, and `first_institute_setup_consumed_at` is NULL. Under a user-row lock and one transaction: validate authorization and absence of an active Principal membership; create new institute; grant the creator PRINCIPAL on that institute; mark consumed; write audit. Any failure rolls back all changes. No existing-institute data access or second creation can use this exception.

## 3. Login and session
Normalize email; rate-limit identifier and source; verify password, ACTIVE state and email verification. Reject generically on failures. On success, issue fresh opaque session token (hash stored) and secure cookie. Check idle/absolute expiries and `auth_version` every request; use CSRF protection for cookie-authenticated mutations. Suggested expiry: 30-minute idle / 12-hour absolute.

## 4. Institute authorization
After session validation, select an institute explicitly if the user belongs to more than one. Resolve a fresh ACTIVE membership for that institute and a single enabled role (PRINCIPAL or ADMINISTRATOR); check a matching `role_permissions(role_id, permission_code)` grant (default deny), ACTIVE institute, and institute ownership for every target and related record. Deny unlisted institutes and revoked roles. Only initial institute bootstrap bypasses the membership prerequisite, for that one action alone.

## 5. Role change, logout and recovery
A trusted security administrator maintains the approved global role-permission grants; every change is audited. Permissions apply only through an ACTIVE institute membership; missing grants always deny and no client can set them. A Principal with `users.manage` can grant Administrator membership to an activated account or revoke another Administrator membership with a reason. The API blocks self-revocation and Principal membership changes; Principal role transfer remains a trusted provisioning operation. Membership changes take effect on subsequent protected requests.

Logout revokes current session and clears cookie; logout-all and password change/reset invalidate affected sessions. Password recovery uses only unused PASSWORD_RESET-purpose tokens (30-minute expiry); atomically consume token, save new password hash, bump auth_version, invalidate outstanding grants/sessions, and log the event. Never reveal whether an email exists.

## 6. Audit and cleanup
Record security events in the minimal `auth_audit_logs` fields: code, outcome, timestamp, actor, target, institute and optional IP. Do not store passwords, token strings, reset URLs or sensitive free-form metadata. Proposed retention is 90 days for login attempts and 365 days for audit records; cleanup uses separately approved privileged access.

**Exceptions:** expired invitation, missing bootstrap authorization, concurrent bootstrap request, expired/revoked session, inactive user/institute, revoked role, wrong institute, replayed reset token and failed CSRF all deny without data mutation. Policy defaults still await owner sign-off; the DDL is proposed and has not been applied to a database.
