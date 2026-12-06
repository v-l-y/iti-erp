# ITI ERP frontend

Vue 3 + Vue Router + Vite interface for the multi-institute ERP.

## Run locally

```sh
cd frontend
npm install
npm run dev
```

Vite proxies `/api` to `http://127.0.0.1:8080` by default, so **leave `VITE_API_BASE_URL` unset for normal local development**. Set it only when the API is on a different origin (for example a separately hosted API); the backend `APP_ORIGIN` must then exactly match the Vite origin. See `../backend/README.md` for database setup and API startup, `../DEPLOYMENT.md` for production builds, and `../docs/README.md` for the documentation index.

## Workspaces

- `/ui` is a public, non-authenticated preview. Forms validate local drafts and never submit them.
- `/app` requires the backend session. It supports login, invitation activation, reset-token use, logout and institute selection.
- Connected record flows: first-institute setup, CTS trades, trade units, shifts, ITSU registrations, Academic Intakes, batches, institute Course Year plans and training-date history, admission applications/decisions, enrollment completion/withdrawal/cancellation, exam attempts with subject results and reasoned corrections, certificate creation/issue, fee heads/structures, account opening, payments, adjustment requests/decisions, waiver requests/allocations, refunds, reversals and cash drawers.
- The access screen reads live accounts, memberships and effective permissions. A Principal with `users.manage` can create Administrators, edit their institute-scoped permissions, revoke their memberships, and invite or replace the Principal. Only the Principal holds `users.manage` (Principal-only), so an Administrator cannot perform these steps. The first Principal invitation remains a trusted CLI operation. For forgotten passwords, users contact the ERP developer to receive a one-time reset token, then enter it in the reset form.

The frontend sends cookie credentials and obtains a session-bound CSRF token for mutations. The backend remains responsible for permissions, validation and tenant isolation. Never treat frontend state as authorization.

