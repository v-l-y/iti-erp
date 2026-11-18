# ITI ERP — Master Workflow

This is a **design workflow**, not a statement of implemented screens/APIs.

1. Trusted provisioner invites and verifies a Principal candidate. After authenticated login, the one-time first-institute setup permission may allow that candidate to create their initial institute without existing institute membership; creating the institute, granting PRINCIPAL membership, and consuming permission are atomic. All other institute actions require active institute-scoped membership and an explicit permission grant for the active role.
2. Establish institute, shifts, CTS trade units and ITSU registrations using authorized core master data.
3. Select common Academic Year, the relevant ITSU and applicable training calendar; create a batch. Bind original admission academic year and batch permanently.
4. Capture and review trainee admission information under that institute; approve or reject explicitly. On approval, create enrollment without cross-institute data leakage.
5. Attach the student's fee account to the approved admission/enrollment and the institute/trade-specific fee structure; assess charges.
6. Record each exam attempt against the approved enrollment and Course Year. Keep main and supplementary attempts as separate records; preserve prior outcomes.
7. Record paper/subject results for each attempt. A failed paper remains identifiable for supplementary examination; overall attempt status follows the recorded result.
8. Record CTS final certificate status separately from exam outcomes. Mark it ISSUED only with a non-blank certificate number, issue date and issuing user; otherwise retain NOT_ISSUED.
9. Accept payments, including partial payments; issue receipts, update next due dates manually or under a declared policy, and maintain an auditable ledger.
10. Process waivers, refunds and reversals through authorized review and accounting paths; cash movements require an appropriate cash drawer session.
11. Authorized staff may read only their institute data; institute administrators manage delegated access and preserve an audit trail of sensitive actions.
12. Never infer successful admission, payment or refund from a draft or unapproved record. Any failure must not leave partial committed financial allocations.

## Role boundaries
- Regulatory administration, where applicable, manages global reference publications and Principal account status, not institute creation on behalf of a Principal.
- Principal: institute ownership/administration within institute boundary.
- Administrator: institute-scoped delegated operation.
- Other roles have only explicitly assigned permissions.

## Design prerequisites still open
Eight Authentication tables are present as proposed DDL in `schema.sql`; an initial PHP runtime now covers invitation activation, login/session, `/api/me`, CSRF/logout, atomic first-institute setup, CTS trade/shift reads and permission-gated writes, and institute-scoped trade-unit/ITSU endpoints. Academic Year/Batch, admission/enrollment, exam/certificate and main fee workflows now have API routes; calendar linkage, role-permission grants, correction flows and listed edge cases remain open. Proposed academic-year, batch, student, admission and base enrollment tables are present. DGT calendar history, complete enrollment transitions and API integration remain open. See module documents for proposed controls, decision points and unresolved schema dependencies.
