# Postman: local ITI ERP API

1. In Postman, select **Import** and import `ITI-ERP-Local.postman_collection.json` and `ITI-ERP-Local.postman_environment.json`.
2. Select the **ITI ERP Local** environment. The API base URL is `http://127.0.0.1:8080`.
3. Run the **ITI ERP Local API** collection.

The collection checks the health response, invalid login handling, unauthenticated access to protected endpoints, and unknown-route handling. The login request intentionally uses a non-existent example email, so it should return `401 INVALID_CREDENTIALS`. The database currently has no active user; successful login, session, CSRF, and institute workflow checks need an active test Principal.

The local PHP API server must be running. From the repository root:

```powershell
php -S 127.0.0.1:8080 -t backend/public
```

## Isolated release workflow

Import `ITI-ERP-Release.postman_collection.json` into Postman. Use a fresh local test database on each run. It creates institutes, admissions, exam and certificate records, and financial transactions with fixed dummy identifiers.

Prepare the shared records in the same fresh isolated test database before running the collection.

```powershell
php backend/bin/global-master.php trade create "QA Mechanic releaseqa" QAreleaseqa 12 20
php backend/bin/global-master.php shift create 1 "QA Shift"
php backend/bin/global-master.php year create 2026-2027 2026-08-01 2027-07-31
```

Set `baseUrl` to the isolated API origin (without /api), and `origin` to its configured frontend origin. Invite three distinct test accounts with the trusted invitation CLI. Set `principalEmail`, `adminEmail`, `secondEmail` and the corresponding one-time `principalInvite`, `adminInvite`, `secondInvite` tokens in a private Postman environment. Supply a fresh `testPassword` that satisfies the password policy. Grant the Principal role the permissions listed by the role-permission CLI and leave Administrator without users.manage. Run the full collection in order with cookies enabled. It covers admission corrections, payment reversal, exam correction, certificate issuance, Administrator permission denial and reads across two institutes. The standalone collection checks refund rejection. Successful refunds require an existing credit balance.


## Financial regressions added to the release collection

The release collection now checks that identical payment retries return the original payment ID/receipt, changed payloads reuse of an idempotency key return 409, duplicate waiver charge IDs return 422, and reversal execution atomically reopens a settled/closed account with a supplied next due date. The older explicit `reopen` step is replaced by a read-back assertion of the automatically reconciled account.

Run this only with a dedicated disposable **test** database after applying the fresh consolidated schema; do not point it at existing institute or production-like records. Postman results are not proven just because the collection exists. Capture local response codes and database balances for the release report.
