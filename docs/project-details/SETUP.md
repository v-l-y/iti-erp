# Local environment setup

PHP 8.3+, Composer, Node.js 20.19+ or 22.12+, npm. Start the API from `backend/` with `composer install` then `composer serve`, and frontend from `frontend/` with `npm install` then `npm run dev`. Use local `.env` copies of `.env.example`; never commit credentials.

Verify `http://127.0.0.1:8000/api/health` and frontend API connection indicator. Run `composer test`, `composer lint`, and `npm run build`. Database is not required for the public health endpoint. Do not import `schema.sql` into an existing DB without explicit review. PHP's built-in server is for development only.
