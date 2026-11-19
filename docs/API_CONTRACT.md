# Backend API Contract

This document describes the shared HTTP behavior implemented by the PHP API. Route-specific request fields and business rules remain in the backend module handlers and their module blueprints. This is an implementation guide, not a new business scope.

## Request lifecycle

```text
HTTP request -> public/index.php -> ApiKernel -> ApiRouter -> ApiMiddleware
             -> Controller -> module handler -> PDO -> JSON response
```

- `backend/routes/api.php` maps URL paths to controllers; controllers dispatch to module handlers.
- Request paths are taken from the URL path, without the query string. IDs in institute paths must be positive decimal integers.
- API request bodies are expected to be JSON objects. An empty body is treated as an empty object; malformed JSON, JSON scalars and JSON lists are rejected before module dispatch. Request bodies are limited to 1 MB and module payloads pass shared structure validation before route-specific field and business rules.
- Responses use JSON with `Content-Type: application/json; charset=utf-8` and `Cache-Control: no-store`.
- The API uses PDO with exception mode, associative fetches and native prepared statements.
- The backend is the authority for validation, permissions and institute boundaries. Frontend state is not authorization.

## Authentication and mutation protection

- Login, invitation activation, password reset and health are unauthenticated routes. Other registered routes require a valid session unless the route explicitly opts out.
- The browser session is held in an HttpOnly, SameSite=Lax cookie. Production uses a Secure `__Host-` cookie; local development uses `APP_ENV=development`.
- Cookie-authenticated mutations require an allowed `Origin` and the session-bound `X-CSRF-Token` header. CORS credentials are enabled only for the configured `APP_ORIGIN`.
- `OPTIONS` preflight is handled by middleware. Only configured frontend origin is accepted.
- Institute operations must resolve active membership and the required explicit role permission in the module handler. A valid login alone does not grant institute access.

## Validation and failures

Validate input at the server boundary before writing. Module rules must check required values, allowed states, ranges, IDs and institute ownership. Cross-row rules and multi-record updates belong in a transaction; database constraints remain a second integrity layer. Error responses have this shape:

```json
{
  "error": {
    "code": "INVALID_JSON",
    "message": "Request body must be a JSON object."
  },
  "request_id": "request-correlation-id"
}
```

Shared error codes currently used by the kernel/helpers:

| HTTP status | Code | Meaning |
|---|---|---|
| 400 | `INVALID_JSON` | Body is malformed JSON or is not a JSON object |
| 405 | `METHOD_NOT_ALLOWED` | The matched route does not accept the requested HTTP method; an `Allow` header lists accepted methods |
| 401 | `UNAUTHENTICATED` | A protected request has no valid session |
| 403 | `ORIGIN_DENIED` | Origin is not configured/allowed |
| 403 | `CSRF_FAILED` | CSRF token is missing or invalid |
| 404 | `NOT_FOUND` | No route or handler matched the request |
| 409 | `DATA_CONFLICT` | A database constraint conflicts with existing data |
| 413 | `PAYLOAD_TOO_LARGE` | Request body exceeds 1 MB |
| 422 | `VALIDATION_FAILED` | Request shape or route-specific field rules failed |
| 429 | `LOGIN_RATE_LIMITED` | Login attempt limit was reached |
| 500 | `INTERNAL_ERROR` | An unexpected error prevented the request from completing |
| 503 | `SERVICE_UNAVAILABLE` | The database service is temporarily unavailable |

Module handlers may return additional domain-specific codes and HTTP statuses. Use a stable error code for client behavior; messages are for display and must not expose SQL, secrets, token values or stack traces. Validation failures should identify actionable user input without echoing sensitive values. Do not turn unexpected database/runtime exceptions into success responses.

## Local setup pointers

See [Backend README](../backend/README.md) for environment variables, database preparation, local server commands, route inventory and trusted CLI operations. The DDL must be reviewed and applied separately; the API does not create or migrate tables automatically.
