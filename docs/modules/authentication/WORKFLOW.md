# Authentication — Workflow

1. Authorized account provisioning creates an inactive/pending or active user according to policy; no raw password is stored.
2. User submits credentials; validate normalized login identifier, password, status, rate limit and any required verification.
3. On success, establish a secure server-verifiable session with expiry and rotating/revocable secret. Failed login yields a generic response and appropriate audit event.
4. Resolve current role and authorized institute membership server-side. Require a deliberate institute selection if the user belongs to multiple institutes.
5. Every protected operation checks active session, role permission, active membership and institute ownership of the target record. Deny if any check fails.
6. Logout revokes current session. Password reset/deactivation/privilege revocation invalidates affected sessions.
7. Recovery: request -> generic acknowledgment -> time-limited single-use verification -> change secret -> revoke sessions -> audit.
8. Expired, revoked or mismatched sessions never authorize requests; redirects or UI state are not authorization proof.

## Exceptional cases
Suspended account, role removed, institute deactivated, reset token reused, expired session or cross-institute ID: deny without mutation, log sensitive failure, and avoid account enumeration.

**Status:** workflow design only. Seven authentication tables are now defined in the consolidated schema.sql; the DDL has not been executed and runtime authentication is not implemented.
