# Authentication — Blueprint

## Purpose and scope
Design institute-safe sign-in, session lifecycle and role-based authorization. **Documentation only**; do not implement endpoints, migrations or UI in this phase.

## Core rules
- Global principal accounts may be provisioned by an authorized regulatory administrator. Principal creates/registers the institute; regulatory administrator does not create or assign an institute for the Principal.
- Distinguish a user identity from its institute membership(s) and granted role(s). Institute context must be explicit and verified on every institute-scoped operation.
- Principal, Administrator and relevant staff roles are permission-gated. Never trust role or institute_id supplied by the browser.
- Password hashes use an approved adaptive password-hashing algorithm; plaintext credentials are never stored.
- Sessions/tokens are revocable, time-limited and stored securely. Avoid persisting raw bearer tokens. Deactivation and password reset revoke relevant live sessions.
- Account recovery must use short-lived, single-use secrets, non-enumerating responses and rate limiting. Sensitive account actions are audited.
- No cross-institute access due to shared users, guessed IDs, stale sessions or privilege changes.

## Planned schema entities (NOT in schema.sql yet)
- `users`: identity, verified identifiers, password hash, status, timestamps.
- `roles` / `permissions` and role-permission mapping: named capabilities and controlled grants.
- `institute_user_memberships`: user, institute, role, status and timestamps with tenant-aware uniqueness.
- `auth_sessions`: user, hashed opaque token reference, issued/last-seen/expiry/revocation data.
- `password_reset_tokens`: single-use hashed recovery secret, expiry and consumption state.
- `auth_audit_events`: actor, subject, institute where relevant, action, result and timestamp.

Entity names and fields above are **proposals** pending master schema review. Do not claim they exist in current DDL. Confirm whether a single membership may hold multiple roles before freezing unique constraints.

## Required integrity checks before schema freeze
Unique login identifiers; unique valid institute membership; FK-referenced users and institutes; restricted deletion of audit records; session expiry/revocation indexes; no unscoped staff permission; no conflicting owner/Principal authority.

## Out of scope
Password delivery/integration, email provider, active API routes, screens, automated tests and deployment setup.
