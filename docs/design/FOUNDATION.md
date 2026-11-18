# Project foundation

## Delivered

PHP 8.3 PSR-4 API shell; fail-closed minimal router; public health route; PDO connection factory; Vue 3/Vite frontend shell; local environment examples; migration directory and smoke test.

## Not yet delivered

Authentication, sessions, CSRF, roles, institute authorization, domain APIs, fee ledger, admission handling, migrations runner, database integration tests and deployment are not implemented. Frontend is a foundation status screen, **not** a functioning ERP.

## Implementation gates

1. Add approved source-of-truth requirements to `docs/blueprint/`; review before domain schema/business logic changes.
2. Build password hashing, session lifecycle, session revocation and CSRF protection for mutations.
3. Deny all protected operations by default; enforce Principal/Administrator permissions and institute access *on the server*.
4. Test with at least two institute fixtures and cross-institute denial, including referenced IDs.
5. Record fee changes in auditable, immutable ledger events and protect payments against duplicate submission.
6. Implement forward-only migration runner with ledger and tests before applying new migrations.

## Check

`cd backend && composer install && composer test && composer lint`; `cd frontend && npm install && npm run build`. Run both dev servers and check `/api/health` responds 200 and arbitrary `/api/private` responds 404. No local commands were executed by this GitHub commit.
