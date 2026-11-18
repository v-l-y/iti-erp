# ITI ERP Frontend

Minimal Vue 3 + Vite frontend scaffold. No feature-module screens, mocked sign-in, backend runtime, or automated tests are included.

## Local usage
Requires Node.js and npm.

```sh
cd frontend
npm install
npm run dev
```

Production build: `npm run build`.

## Architecture
- `src/router.js`: application routes and session-aware route boundary.
- `src/lib/api.js`: same-origin, cookie-aware GET transport.
- `src/lib/session.js`: session snapshot with institute and permission context.
- `src/components/AppShell.vue`: responsive layout.
- `src/views/`: foundation-only pages.

## Integration boundaries
The frontend currently expects a future `GET /api/me` that returns `user`, `institutes`, `active_institute`, `role`, and `permissions`. This is a **provisional frontend response contract**, not an implemented backend endpoint. Update it when the authentication API blueprint is approved. Authentication, CSRF, authorization and institute isolation must be enforced on the server. UI permission checks are only for presentation. Do not enable a mock authenticated state.

If frontend and backend are on separate origins, configure `VITE_API_BASE_URL` and server-side CORS/cookie policy deliberately. Avoid storing tokens in localStorage.

The project blueprint remains the authority for business workflows.
