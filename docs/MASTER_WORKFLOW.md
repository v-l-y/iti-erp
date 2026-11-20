# ITI ERP - Master Workflow

This describes the intended end-to-end workflow. Implementation status and prerequisites are listed separately below; route details are in the backend README.

1. Trusted provisioner invites and verifies a Principal candidate. After authenticated login, the one-time first-institute setup permission may allow that candidate to create their initial institute without existing institute membership; creating the institute, granting PRINCIPAL membership, and consuming permission are atomic. All other institute actions require active institute-scoped membership and an explicit permission grant for the active role.
2. Establish institute, shifts, CTS trade units and ITSU registrations using authorized core master data. Inactive CTS trades cannot be used for new ITSU mappings or batches; inactive shifts cannot be used for new ITSU mappings or batches. Inactive trade units cannot be used for new ITSU mappings or batches, and inactive ITSU registrations cannot be used for new batches. Existing records remain available for their historical workflows.
3. Select common Academic Year and ITSU, then create a batch. The server operator maintains shared Academic Years, CTS trades and shifts through the PHP CLI. Move a planned batch to active or cancel it; an active batch can be completed or cancelled. Record its Course Year plan and institute training dates; keep future Course Year 2 planned with blank dates until known. Bind original admission academic year and batch permanently.
4. Capture and review trainee admission information under that institute; approve or reject explicitly. On approval, create enrollment without cross-institute data leakage.
5. Attach the student's fee account to the approved admission/enrollment and the institute/trade-specific fee structure; assess charges.
6. Record each exam attempt against the approved enrollment and Course Year. Keep main and supplementary attempts as separate records; preserve prior outcomes.
7. Record paper/subject results for each attempt. A failed paper remains identifiable for supplementary examination; overall attempt status follows the recorded result.
8. Record CTS final certificate status separately from exam outcomes. Mark it ISSUED only with a non-blank certificate number, issue date and issuing user; otherwise retain NOT_ISSUED.
9. Accept payments, including partial payments; issue receipts, update next due dates manually or under a declared policy, and maintain an auditable ledger.
10. Process waivers, refunds and reversals through authorized review and accounting paths; cash movements require an appropriate cash drawer session.
11. Mark an enrollment COMPLETED only when the latest result for every required Course Year is PASS. Record WITHDRAWN or CANCELLED with a reason; ended enrollments cannot be changed back to ACTIVE.
12. Authorized staff may read only their institute data; institute administrators manage delegated access and preserve an audit trail of sensitive actions.
13. Never infer successful admission, payment or refund from a draft or unapproved record. Any failure must not leave partial committed financial allocations.

## Role boundaries
- Regulatory administration, where applicable, manages global reference publications and Principal account status, not institute creation on behalf of a Principal.
- Principal: institute ownership/administration within institute boundary.
- Administrator: institute-scoped delegated operation.
- Other roles have only explicitly assigned permissions.

## Implementation status and remaining prerequisite
Eight Authentication tables are present as proposed DDL in `schema.sql`; PHP runtime routes cover invitation activation, login/session, `/api/me`, CSRF/logout, atomic first-institute setup, core masters, academic records, course-year plans and date history, admission/enrollment status, exam/certificate and fee workflows. Principal-only Administrator membership changes and audited exam-result corrections are implemented. Exam corrections are limited to the latest attempt on an active enrollment before certificate issue. The consolidated schema remains proposed DDL and must be applied before runtime operations can use a database. See module documents for the detailed rules.

