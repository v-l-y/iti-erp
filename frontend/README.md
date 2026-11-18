# ITI ERP frontend

Vue 3 + Vue Router + Vite UI. Current screens are interactive **client-side drafts**, not operational ERP records.

## Running locally
```sh
cd frontend
npm install
npm run dev
```
Production build: `npm run build`.

## Preview without a backend
Open `http://127.0.0.1:5173/ui`. This is a separate public, non-authenticated **design preview** with no real data and no persistence. The real `/app` routes remain protected by session checks.

## Clean structure
- `src/views/`: one Vue view per ERP module, containing its own UI form definition.
- `src/components/RecordDraft.vue`: one shared draft form, validation, section selector and local preview.
- `src/components/AppShell.vue`: sidebar and page layout.
- `src/navigation.js`: one navigation menu definition.
- `src/lib/fields.js`: small field-definition helpers; `api.js` and `session.js` remain separate.
- `src/router.js`: preview and protected routes. No duplicate module registry.

## Screens
- `/login`: login, reset and invitation presentation (submit disabled until backend exists)
- `/app`: workspace overview
- `/app/authentication`: users, institute memberships and global role-permission drafts
- `/app/institute`: institute profile draft
- `/app/trade-units`: trade unit draft
- `/app/itsu`: institute/trade-unit/shift mapping draft
- `/app/batches`: batch and course-year planning drafts (proposed schema exists; API persistence is not implemented)
- `/app/fees`: fee heads, structures, items, accounts, payments, receipts, waivers, refunds, reversals and cash drawers

## Important limits
Protected `/app` pages require the **future** `GET /api/me` endpoint. That endpoint is not implemented in this repository. Without the backend the app redirects to `/login`; there is deliberately no fake authenticated session. Forms validate required fields in the browser and show an in-memory review summary; they never save or issue network mutations. No actual payments, refunds, role grants, user invites or institute modifications are performed.

The provisional `/api/me` response contract expects `user`, `institutes`, `active_institute`, `role` and `permissions`. Backend authorization, tenant isolation, server validation, session cookies and CSRF protection remain mandatory. Never rely on frontend permission checks for security.

This is a UI-first stage; real dropdown data, record lists, CRUD actions, accessibility and live user journeys require further integration and verification.
