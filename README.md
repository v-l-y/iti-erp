# Multi-Institute ITI ERP

Bihar private ITI ERP foundation. The repository contains a MySQL baseline schema, a PHP API scaffold and a Vue 3 frontend shell. Business modules and authentication are **not yet implemented**.

## Development

Backend: `cd backend && composer install && composer serve` (http://127.0.0.1:8000/api/health).

Frontend: `cd frontend && npm install && npm run dev` (Vite dev URL). Copy `.env.example` into `.env` in each directory for local configuration.

Development checks: `composer lint` (PHP syntax) and `npm run build` (frontend compilation). Automated test infrastructure is intentionally deferred until project implementation is complete.

The existing `backend/database/schema.sql` is preserved and **must never be automatically applied against an existing database**. See `docs/design/FOUNDATION.md`.
