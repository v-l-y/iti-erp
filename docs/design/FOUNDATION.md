# Project foundation

## Delivered

PHP 8.3 PSR-4 API shell; fail-closed minimal router; public health route; PDO connection factory; Vue 3/Vite frontend shell; local environment examples; migration directory.

## Not yet delivered

Authentication, sessions, CSRF, roles, institute authorization, domain APIs, fee ledger, admission handling, migration runner, automated testing and deployment are not implemented. Frontend is a foundation status screen, **not** a functioning ERP.

## Implementation gates

1. Add approved source-of-truth requirements to `docs/blueprint/`; review before domain schema/business logic changes.
2. Build password hashing, session lifecycle, session revocation and CSRF protection for mutations.
3. Deny all protected operations by default; enforce Principal/Administrator permissions and institute access *on the server*.
4. Maintain isolation across institutes, including references and related record lookups.
5. Record fee changes in auditable, immutable ledger events and protect payments against duplicate submission.
6. Implement forward-only migration runner with an execution ledger before applying new migrations.

## Development commands

`cd backend && composer install && composer lint`; `cd frontend && npm install && npm run build`. Start both development servers for manual development. Automated testing infrastructure will be introduced after the ERP implementation is complete, per project direction.

## Fee module foundation added

Fee Management now has initial transactional PHP domain services (Money, FeeAccountService, FeePostingService) without routes. These are not deployable financial APIs. Authentication, users, enrollments, principal/administrator policy and financial scenario/concurrency testing are still pending, and the no-tests-until-project-completion direction remains respected.
