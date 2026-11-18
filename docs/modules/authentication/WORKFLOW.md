# Authentication — Workflow (Foundation Design V1)

**Status:** Design and consolidated SQL definitions only. No database execution, migrations, services, endpoints, frontend, or tests.

## 1. Trusted Principal invitation and activation
1. The trusted platform provisioning authority (identity pending owner approval) records a new global `users` identity as INVITED, with `password_hash = NULL`, and explicitly grants one-time `first_institute_setup_authorized_at` only when justified.
2. Generate a cryptographically random token; store its digest in `password_reset_tokens` with `token_purpose = 'INVITATION'`, 24-hour expiry, and deliver to the provisioned mailbox. No public user can set role, status, or setup authorization fields.
3. Under one transaction, accept only the matching, unused, unexpired INVITATION token for the intended INVITED user; set verified email, hash the user-chosen password with Argon2id, change status to ACTIVE, consume/invalidate outstanding invitation tokens, and append an audit event.
4. Reject expired/used/mismatched tokens without mutation; prevent invitation replay and user enumeration. An invitation alone creates no institute membership.

## 2. First Principal institute creation — narrowly scoped bootstrap
1. An ACTIVE verified Principal candidate logs in and receives a secure authenticated session even if they do not yet have any institute membership.
2. Only the first-institute-creation operation may proceed without existing institute membership, and only when the trusted one-time authorization is present, unused, and still valid according to the approved policy. All other institute operations deny by default.
3. In one transaction, lock the candidate user row; verify `first_institute_setup_authorized_at IS NOT NULL` and `first_institute_setup_consumed_at IS NULL`, actor identity, status and eligibility. Create an institute, grant that same user an ACTIVE `PRINCIPAL` membership for the new institute, mark setup authorization consumed, and write audit evidence.
4. Any transaction error must roll back all four effects. Subsequent institute creation requires its own separately approved authority; this consumed flag is never reusable. Do not grant ownership of an existing institute by supplying an ID.
5. Protect from concurrent requests and double institute creation using a locked user row and a transactional consume. Explicitly check that bootstrap candidates lack an active PRINCIPAL membership unless a separate owner-approved rule applies.

## 3. Login and rate limit
1. Normalize email consistently, derive a keyed HMAC identifier hash (key stored outside database), and enforce rolling 15-minute limiter (proposed 5 failed attempts per identifier plus IP/network throttling).
2. Verify Argon2id hash safely; require status ACTIVE, email verified and non-NULL password_hash. Failed logins return a generic response regardless of account existence.
3. Create a fresh random opaque session token, persist only its digest in `auth_sessions`, save `users.auth_version`, set 30-minute idle expiry and 12-hour absolute expiry (proposed), and send `__Host-` Secure HttpOnly SameSite=Lax cookie on production HTTPS.
4. Record attempt and security audit with no credential/token secrets; never mark sessions for INVITED, DISABLED, SUSPENDED, or unverified users.

## 4. Authenticated requests and institute isolation
1. Match only the hashed server-side session token. Check revocation, idle/absolute expiry, auth_version equality and ACTIVE verified user.
2. Refresh idle expiry only within the absolute limit. Validate CSRF on state-changing cookie-authenticated requests; check Origin/Referer and a request-bound CSRF token.
3. For each protected institute action require explicit selected institute, ACTIVE institute, ACTIVE user_institute_roles mapping, enabled role and required server-side permission. Clients cannot dictate trusted role or tenant boundaries.
4. Filter all institute-owned records and foreign-key lookups by the server-resolved institute; deny cross-institute access before mutation. If memberships cover multiple institutes, explicit selection is required.
5. The only exception to an existing membership is the one-time first-institute bootstrap in section 2, which cannot access any existing institute's data.

## 5. Grant, revoke, deactivate
1. Check that actor has institute-specific grant/revoke authority and is not self-escalating or removing the last authorized Principal inappropriately.
2. In a transaction, grant an ACTIVE role membership or revoke an existing one. `REVOKED` requires revoked_at, revoked_source, revoked_reason and revoked_by only for ACTOR. SYSTEM has NULL revoked_by and a corresponding system audit record.
3. Reevaluate current membership each protected request, so revocation takes effect even with an otherwise valid cookie. Suspension, password changes and high-risk account changes increment `auth_version` to revoke all sessions.
4. No institute-scoped Administrator can grant themselves PRINCIPAL or gain access to another institute.

## 6. Logout and recovery
1. Logout marks the current session revoked and clears the cookie. Logout-all revokes all active sessions for the user.
2. Forgot-password always returns a generic acknowledgement. Issue only `token_purpose='PASSWORD_RESET'` to an eligible verified email, with proposed 30-minute TTL and anti-abuse throttling.
3. Under one transaction, validate unused, unexpired PASSWORD_RESET token (not INVITATION); consume it; save new Argon2id password hash; increment auth_version; invalidate remaining recovery grants and active sessions; append audit; require fresh login.
4. Never allow two simultaneous resets to consume the same grant successfully: lock token and user rows. Do not permit replays, expired tokens, or mismatched token purposes.

## 7. Audit, security and retention
- Audit event codes: INVITATION_ISSUED, INVITATION_ACCEPTED, LOGIN_SUCCESS, LOGIN_FAILED, LOGOUT, PASSWORD_RESET_REQUESTED, PASSWORD_RESET_COMPLETED, USER_SUSPENDED, USER_REACTIVATED, ROLE_GRANTED, ROLE_REVOKED, FIRST_INSTITUTE_AUTHORIZED, FIRST_INSTITUTE_CREATED, INSTITUTE_ACCESS_DENIED, SESSION_REVOKED.
- Application DB account may insert audit events but must not update/delete existing audit rows. Any scheduled retention purge uses separate restricted credentials and preserves legally mandated records.
- Proposed retention: login attempts 90 days, auth audit 365 days; production owner approves. Logs exclude plaintext passwords, raw tokens, reset links and unrelated student/fee data.
- Deny and audit: suspended account, inactive institute, revoked membership, unusable token, expired session, missing CSRF validation, role escalation or cross-institute request.

## Policy still needing owner sign-off
Trusted provisioning authority; multi-institute/multi-role policy; initial Principal verification procedure; proposed TTLs and retention. These are **design defaults, not running settings**.
