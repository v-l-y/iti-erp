# Backend API

This is a small PHP 8.2+ API runtime using PDO and the existing MySQL schema in `database/schema.sql`. It adds no package dependencies and does not apply the schema automatically.

## Start locally

1. Create the database and apply `database/schema.sql` yourself.
2. Export the variables shown in `.env.example` in the shell that starts PHP. Use separate random values for `AUTH_HMAC_KEY` and `CSRF_SECRET`; both must be at least 32 characters.
3. Start the API from the repository root:

   ```sh
   php -S 127.0.0.1:8080 -t backend/public backend/public/router.php
   ```

4. Set the frontend `VITE_API_BASE_URL` to `http://127.0.0.1:8080`.

For local HTTP, set `APP_ENV=development`. Production uses the host-only `__Host-iti_session` Secure cookie and must run behind HTTPS. Set `APP_ORIGIN` to the exact frontend origin.

## Implemented endpoints

| Method | Path | Purpose |
|---|---|---|
| GET | `/api/health` | Process health |
| POST | `/api/auth/activate` | Consume an invitation token and activate the invited account |\n| POST | `/api/auth/login` | Verify an active account and issue an opaque session cookie |
| GET | `/api/auth/csrf` | Return the authenticated session's CSRF token |
| GET | `/api/me` | Return user, institute memberships, selected institute role and permissions |\n| POST | `/api/institutes/initial` | Atomically create the authorized Principal's first institute and membership |
| POST | `/api/auth/logout` | Revoke the current session |

When a user belongs to multiple institutes, pass `?institute_id=<id>` to `/api/me` to resolve the selected institute. Every future institute endpoint must independently validate the active membership, institute status and explicit role permission; a UI selection is not authorization.

## Current boundary

Authentication and Principal onboarding request handling are the first runtime slice. Run `php backend/bin/invite-principal.php <email> <display-name>` from a trusted server shell to provision the initial invitation. The command prints the one-time token for delivery through a trusted channel; no email service is configured. Invitations/activation, password recovery, institute setup, core master CRUD, admission, fees and examination APIs are not implemented yet. The DDL remains the schema source of truth; no migration, seed data, test suite or live database change is included.
