# Local environment setup

PHP 8.3+, Composer, Node.js 20.19+ or 22.12+, npm. Start the API from `backend/` with `composer install` then `composer serve`, and frontend from `frontend/` with `npm install` then `npm run dev`. Use local `.env` copies of `.env.example`; never commit credentials.

For development, open `http://127.0.0.1:8000/api/health` and view the frontend API connection indicator. `composer lint` checks PHP syntax and `npm run build` compiles the frontend. No test runner or smoke test files are included at this stage. Database is not required for the public health endpoint. Do not import `schema.sql` into an existing DB without explicit review. PHP's built-in server is for development only.
