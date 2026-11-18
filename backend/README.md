# Backend API

The PHP 8.2+ API uses PDO and the existing MySQL schema in `database/schema.sql`. It adds no package dependencies and does not apply schema changes automatically.

## Start locally

1. Create the database and apply `database/schema.sql`.
2. Export the settings in `.env.example` in the shell that starts PHP. Set different random values for `AUTH_HMAC_KEY` and `CSRF_SECRET`, each at least 32 characters long.
3. From the repository root, start the API:

   ```sh
   php -S 127.0.0.1:8080 -t backend/public backend/public/router.php
   ```

4. Set frontend `VITE_API_BASE_URL=http://127.0.0.1:8080`.

For local HTTP, set `APP_ENV=development`. Production uses the host-only `__Host-iti_session` Secure cookie and must run behind HTTPS. Set `APP_ORIGIN` to the exact frontend origin.

## Implemented endpoints

| Method | Path | Purpose |
|---|---|---|
| GET | `/api/health` | Process health |
| POST | `/api/auth/activate` | Consume an invitation token and activate the invited account |
| POST | `/api/auth/login` | Verify an active account and issue an opaque session cookie |
| GET | `/api/auth/csrf` | Return the authenticated session's CSRF token |
| GET | `/api/me` | Return user, institute memberships, selected institute role and permissions |
| POST | `/api/institutes/initial` | Atomically create the authorized Principal's first institute and membership |
| POST | `/api/auth/logout` | Revoke the current session |
| GET | `/api/master/cts-trades?institute_id=<id>` | Read active global CTS trades in the authorized institute context |
| GET | `/api/master/shifts?institute_id=<id>` | Read active global shifts in the authorized institute context |
| GET/POST | `/api/institutes/<id>/trade-units` | List or create institute CTS trade units |
| GET/POST | `/api/institutes/<id>/itsu` | List or create institute ITSU registrations |

Core reads require an active institute membership and the `institute.view` grant; core writes require `institute.manage`. Missing grants deny access. Permission grants are not provisioned yet. When a user belongs to multiple institutes, pass `?institute_id=<id>` to `/api/me` to resolve the selected institute. Every future institute endpoint must independently validate active membership, institute status and explicit role permission; UI selection is not authorization.

## Trusted Principal invitation

Run `php backend/bin/invite-principal.php <email> <display-name>` from a trusted server shell. The command provisions the invited user, one-time setup authorization and invitation token, and ensures the fixed Principal and Administrator role rows exist. It prints the raw invitation token once for delivery through a trusted channel; no email service is configured. The database stores only the token hash.

## Current boundary

Authentication and Principal onboarding are the first runtime slice. Password recovery, persistent institute selection, academic-year/batch, admission, fees and examination APIs are not implemented. No schema migration or business fixture data is included.
