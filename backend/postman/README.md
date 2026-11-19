# Postman: local ITI ERP API

1. In Postman, select **Import** and import `ITI-ERP-Local.postman_collection.json` and `ITI-ERP-Local.postman_environment.json`.
2. Select the **ITI ERP Local** environment. The API base URL is `http://127.0.0.1:8080`.
3. Run the **ITI ERP Local API** collection.

The collection checks the health response, invalid login handling, unauthenticated access to protected endpoints, and unknown-route handling. The login request intentionally uses a non-existent example email, so it should return `401 INVALID_CREDENTIALS`. The database currently has no active user; successful login, session, CSRF, and institute workflow checks need an active test Principal.

The local PHP API server must be running. From the repository root:

```powershell
php -S 127.0.0.1:8080 -t backend/public backend/public/router.php
```

## Isolated release workflow

Import `ITI-ERP-Release.postman_collection.json` into Postman. Use a fresh local test database on each run. It creates institutes, admissions, exam and certificate records, and financial transactions with fixed dummy identifiers.

Set `baseUrl` to the isolated API origin (without /api), and `origin` to its configured frontend origin. Invite three distinct test accounts with the trusted invitation CLI. Set `principalEmail`, `adminEmail`, `secondEmail` and the corresponding one-time `principalInvite`, `adminInvite`, `secondInvite` tokens in a private Postman environment. Supply a fresh `testPassword` that satisfies the password policy. Grant the Principal role the permissions listed by the role-permission CLI and leave Administrator without users.manage. Run the full collection in order with cookies enabled. It covers admission corrections, payment reversal, exam correction, certificate issuance, Administrator permission denial and reads across two institutes. The standalone collection checks refund rejection. Successful refunds require an existing credit balance.
