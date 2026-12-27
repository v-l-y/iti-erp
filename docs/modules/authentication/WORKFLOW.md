# Authentication Workflow - V1

## 1. Initial Principal and institute setup

A trusted operator issues the first Principal invitation. The invitee sets a password, activates the account, signs in and creates the first institute under the one-time setup authorization. In the same institute-creation transaction, the system creates the Principal membership and grants the full permission catalog to that membership.

## 2. Principal invites or replaces an institute Principal

The **Principal** signs in and opens **Users & permissions** for their active institute. They enter the new Principal's email and username and select institute-scoped permissions, including required `institute.view` and `users.manage`. The backend requires the Principal's active membership and the Principal-only `users.manage` grant, creates the invited account and one-time token, and stores the pending handover and permission selection. The token is displayed once for secure delivery. The current Principal remains active while the invitation is pending or expired. An Administrator cannot perform this step because `PermissionPolicy` restricts `users.manage` to `PRINCIPAL_ONLY`.

When the invitee accepts the token and sets a password, one transaction activates the account, revokes the old Principal membership (if present), creates the new Principal membership, applies the selected permissions, consumes the token, and records audit events. If any step fails, the transaction rolls back and the old Principal remains active.

## 3. Authorization

One login form serves every role (Principal, Administrator, Student). Login accepts an email, username or 10-digit mobile number (a mobile resolves through the student record) plus password; `/api/student/login` remains an alias. The backend verifies account state, password, rate limit and session expiry. For every institute request, it checks an active institute membership and the permission code on that membership. Roles identify authority, but never grant permissions by themselves. Grants do not carry into another institute.

The `/api/me` response returns effective permissions for the selected institute. The frontend uses that response for display; the backend independently authorizes every protected operation.

## 4. Administrator account and permissions

A Principal opens **Users & permissions**, enters the Administrator's username, email and temporary password, and selects permissions for that institute. Only one Administrator can be active in an institute: if any are active, creation returns an error listing them and asks the Principal to deactivate all of them first. After revocation, the replacement account and active membership are created together. The Principal can edit permissions; removed grants are recorded as revoked. On first login, the Administrator must choose a permanent password; all other authenticated ERP routes remain blocked until the password changes. The password change increments `auth_version`, revokes the temporary session, and requires a normal sign-in.

Only the Principal can invite or replace the Principal of their own institute. The new Principal's selected permissions are applied when the invitation is accepted. The current Principal remains active until that handover succeeds. An Administrator cannot invite or replace a Principal.

## 5. Login, password recovery and audit

Sessions use an opaque random cookie whose hash is stored server-side. Cookie-authenticated mutations require the configured Origin and CSRF token. The login screen's **Forgot password?** flow accepts an account email or username and returns the same answer for every identifier. For an active account with registered email, the server queues a reset link through the outbox worker; the user opens it, enters the token and chooses a new password. Only the token hash is stored, reset tokens expire after 30 minutes, and issuing or using a token invalidates any previous unused token. A trusted operator can still issue a token with `issue-password-reset.php` when email cannot be delivered. Invitation and password-reset tokens are single-use and purpose-specific; invitations expire after 24 hours. Security events, membership transitions and permission assignment are recorded in `auth_audit_logs` without storing passwords or plaintext tokens.

When the additive authentication upgrade copies legacy role grants, it skips a membership/permission pair if any grant history already exists, including a revoked grant. This makes an interrupted rerun safe without reactivating an explicitly revoked permission. Existing grants are not removed by rerunning the upgrade.

**Verified locally:** The upgrade was run twice on a disposable fresh-schema database with two synthetic institute memberships. After revoking `institute.view` for one membership, the rerun preserved that revocation and retained the grant for the other institute. This does not verify login/session lifecycle, first-Principal setup, Principal handover, or API permission enforcement.
