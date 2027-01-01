<?php
declare(strict_types=1);

require_once __DIR__ . '/../Core/bootstrap.php';

final class DashboardApi extends ApiModule
{
    public function getDashboard(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'institute.view');
        $pdo = $this->db;
        $userId = (int) $session['user_id'];
        $canAdmissions = $this->instituteAuthorizer->allows($userId, $instituteId, 'admission.view');
        $canFees = $this->instituteAuthorizer->allows($userId, $instituteId, 'fees.view');
        $canExams = $this->instituteAuthorizer->allows($userId, $instituteId, 'examination.view');
        $canCertificates = $canExams || $this->instituteAuthorizer->allows($userId, $instituteId, 'certificate.issue');

        $enrollments = $students = $admissions = $batches = null;
        $recentAdmissionsData = [];
        $verificationWarnings = [];
        if ($canAdmissions) {
            // --- Enrollment Summary ---
            $enrollmentSummary = $pdo->prepare(
                "SELECT
                    COUNT(*) AS total_enrollments,
                    SUM(CASE WHEN e.status = 'PROVISIONAL' THEN 1 ELSE 0 END) AS provisional_enrollments,
                    SUM(CASE WHEN e.status = 'ACTIVE' THEN 1 ELSE 0 END) AS active_enrollments,
                    SUM(CASE WHEN e.status = 'COMPLETED' THEN 1 ELSE 0 END) AS completed_enrollments,
                    SUM(CASE WHEN e.status = 'WITHDRAWN' THEN 1 ELSE 0 END) AS withdrawn_enrollments,
                    SUM(CASE WHEN e.status = 'CANCELLED' THEN 1 ELSE 0 END) AS cancelled_enrollments
                 FROM enrollments e WHERE e.institute_id = ?"
            );
            $enrollmentSummary->execute([$instituteId]);
            $enrollments = $enrollmentSummary->fetch(PDO::FETCH_ASSOC);

            // --- Student Summary ---
            $studentSummary = $pdo->prepare(
                "SELECT COUNT(*) AS total_students FROM students WHERE institute_id = ?"
            );
            $studentSummary->execute([$instituteId]);
            $students = $studentSummary->fetch(PDO::FETCH_ASSOC);

            // --- Admission Summary ---
            $admissionSummary = $pdo->prepare(
                "SELECT
                    COUNT(*) AS total_admissions,
                    SUM(CASE WHEN a.admission_status = 'PENDING' THEN 1 ELSE 0 END) AS pending_admissions,
                    SUM(CASE WHEN a.admission_status = 'CORRECTION_REQUIRED' THEN 1 ELSE 0 END) AS correction_admissions,
                    SUM(CASE WHEN a.admission_status = 'APPROVED' THEN 1 ELSE 0 END) AS approved_admissions,
                    SUM(CASE WHEN a.admission_status = 'REJECTED' THEN 1 ELSE 0 END) AS rejected_admissions,
                    SUM(CASE WHEN a.admission_status = 'WITHDRAWN' THEN 1 ELSE 0 END) AS withdrawn_admissions,
                    SUM(CASE WHEN a.admission_status = 'CANCELLED' THEN 1 ELSE 0 END) AS cancelled_admissions,
                    SUM(CASE WHEN a.portal_status = 'NOT_TRACKED' THEN 1 ELSE 0 END) AS portal_not_tracked,
                    SUM(CASE WHEN a.portal_status = 'SENT_BACK' THEN 1 ELSE 0 END) AS portal_sent_back,
                    SUM(CASE WHEN a.portal_status = 'DET_UPLOADED' THEN 1 ELSE 0 END) AS portal_det_uploaded,
                    SUM(CASE WHEN a.portal_status = 'SIDH_VERIFIED' THEN 1 ELSE 0 END) AS portal_verified,
                    SUM(CASE WHEN a.prn IS NOT NULL AND a.prn <> '' THEN 1 ELSE 0 END) AS with_prn
                 FROM admissions a WHERE a.institute_id = ?"
            );
            $admissionSummary->execute([$instituteId]);
            $admissions = $admissionSummary->fetch(PDO::FETCH_ASSOC);

            // DGT order dated 16.12.2026: a trainee not verified on SIDH by the session's deadline is
            // deactivated. These are local approved trainees still waiting for official verification.
            $warningQuery = $pdo->prepare(
                "SELECT acs.id AS academic_session_id, acs.session_year, acs.session_code, acs.verification_end_date,
                        COUNT(DISTINCT a.id) AS pending_trainees
                 FROM admissions a
                 JOIN enrollments e ON e.institute_id = a.institute_id AND e.admission_id = a.id
                 JOIN batches b ON b.id = a.batch_id AND b.institute_id = a.institute_id
                 JOIN academic_intakes ai ON ai.id = b.academic_intake_id
                 JOIN academic_sessions acs ON acs.id = ai.academic_session_id
                 WHERE a.institute_id = ? AND a.admission_status = 'APPROVED'
                   AND a.portal_status <> 'SIDH_VERIFIED'
                   AND e.status IN ('PROVISIONAL', 'ACTIVE')
                   AND acs.verification_end_date IS NOT NULL
                 GROUP BY acs.id, acs.session_year, acs.session_code, acs.verification_end_date
                 ORDER BY acs.verification_end_date, acs.session_year"
            );
            $warningQuery->execute([$instituteId]);
            $today = new DateTimeImmutable(DateValue::todayIst());
            foreach ($warningQuery->fetchAll() as $warning) {
                $end = new DateTimeImmutable($warning['verification_end_date']);
                $daysRemaining = (int) $today->diff($end)->format('%r%a');
                $verificationWarnings[] = [
                    'academic_session_id' => (int) $warning['academic_session_id'],
                    'session_year' => (int) $warning['session_year'],
                    'session_code' => $warning['session_code'],
                    'verification_end_date' => $warning['verification_end_date'],
                    'pending_trainees' => (int) $warning['pending_trainees'],
                    'days_remaining' => $daysRemaining,
                    'overdue' => $daysRemaining < 0,
                ];
            }

            // --- Batch Summary ---
            $batchSummary = $pdo->prepare(
                "SELECT
                    COUNT(*) AS total_batches,
                    SUM(CASE WHEN b.status = 'PLANNED' THEN 1 ELSE 0 END) AS planned_batches,
                    SUM(CASE WHEN b.status = 'ACTIVE' THEN 1 ELSE 0 END) AS active_batches,
                    SUM(CASE WHEN b.status = 'COMPLETED' THEN 1 ELSE 0 END) AS completed_batches,
                    SUM(CASE WHEN b.status = 'CANCELLED' THEN 1 ELSE 0 END) AS cancelled_batches,
                    SUM(b.approved_admissions) AS total_approved_admissions,
                    -- Only planned and active batches have seats to fill; a completed or cancelled batch offers none.
                    SUM(CASE WHEN b.status IN ('PLANNED','ACTIVE') THEN b.occupied_seats ELSE 0 END) AS total_occupied_seats,
                    SUM(CASE WHEN b.status IN ('PLANNED','ACTIVE') THEN b.seat_capacity ELSE 0 END) AS total_capacity
                 FROM (
                    SELECT b.*,
                        (SELECT COUNT(*) FROM admissions a WHERE a.institute_id = b.institute_id AND a.batch_id = b.id AND a.admission_status = 'APPROVED') AS approved_admissions,
                        " . SeatRule::batchColumns('b') . ",
                        t.unit_strength AS seat_capacity
                    FROM batches b
                    JOIN itsu_register g ON g.id = b.itsu_register_id AND g.institute_id = b.institute_id
                    JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
                    JOIN cts_trades t ON t.id = u.cts_trade_id
                    WHERE b.institute_id = ?
                 ) b"
            );
            $batchSummary->execute([$instituteId]);
            $batches = $batchSummary->fetch(PDO::FETCH_ASSOC);

            // --- Recent Admissions ---
            $recentAdmissions = $pdo->prepare(
                "SELECT a.id, a.application_number, a.admission_status, a.portal_status, a.created_at,
                        st.full_name, b.batch_code
                 FROM admissions a
                 JOIN students st ON st.id = a.student_id AND st.institute_id = a.institute_id
                 JOIN batches b ON b.id = a.batch_id AND b.institute_id = a.institute_id
                 WHERE a.institute_id = ?
                 ORDER BY a.created_at DESC LIMIT 5"
            );
            $recentAdmissions->execute([$instituteId]);
            $recentAdmissionsData = $recentAdmissions->fetchAll();
        }

        $feesData = null;
        $pendingWorkflow = null;
        $drawersData = null;
        $recentPaymentsData = [];
        if ($canFees) {
            // --- Fee Summary (account counts without join fan-out; balances from the ledger) ---
            $feeSummary = $pdo->prepare(
                "SELECT
                    COUNT(*) AS total_accounts,
                    SUM(CASE WHEN account_status = 'OPEN' THEN 1 ELSE 0 END) AS open_accounts,
                    SUM(CASE WHEN account_status = 'CLOSED' THEN 1 ELSE 0 END) AS closed_accounts
                 FROM student_fee_accounts
                 WHERE institute_id = ?"
            );
            $feeSummary->execute([$instituteId]);
            $feeAccounts = $feeSummary->fetch(PDO::FETCH_ASSOC) ?: [
                'total_accounts' => 0, 'open_accounts' => 0, 'closed_accounts' => 0
            ];

            $ledgerSummary = $pdo->prepare(
                "SELECT
                    COALESCE(SUM(GREATEST(l.balance, 0)), 0) AS total_outstanding,
                    COALESCE(SUM(GREATEST(-l.balance, 0)), 0) AS total_credit_balance
                 FROM student_fee_accounts a
                 LEFT JOIN (
                    SELECT student_fee_account_id, SUM(debit_amount - credit_amount) AS balance
                    FROM student_fee_ledger_entries
                    WHERE institute_id = ?
                    GROUP BY student_fee_account_id
                 ) l ON l.student_fee_account_id = a.id
                 WHERE a.institute_id = ?"
            );
            $ledgerSummary->execute([$instituteId, $instituteId]);
            $fees = array_merge($feeAccounts, $ledgerSummary->fetch(PDO::FETCH_ASSOC) ?: [
                'total_outstanding' => 0, 'total_credit_balance' => 0
            ]);

            // --- Fee Collections (last 30 days) ---
            $collections = $pdo->prepare(
                "SELECT
                    COALESCE(SUM(p.amount), 0) AS collected_amount,
                    COUNT(*) AS payment_count
                 FROM fee_payments p
                 JOIN student_fee_accounts f ON f.id = p.student_fee_account_id AND f.institute_id = p.institute_id
                 WHERE p.institute_id = ? AND p.status = 'POSTED' AND p.payment_date >= UTC_TIMESTAMP() - INTERVAL 30 DAY"
            );
            $collections->execute([$instituteId]);
            $collectionsData = $collections->fetch(PDO::FETCH_ASSOC);
            $feesData = array_merge($fees, $collectionsData ?: ['collected_amount' => 0, 'payment_count' => 0]);

            // --- Waivers/Refunds/Reversals (pending) ---
            $pendingWaivers = $pdo->prepare("SELECT COUNT(*) FROM fee_waivers WHERE institute_id = ? AND status = 'PENDING'");
            $pendingWaivers->execute([$instituteId]);
            $pendingRefunds = $pdo->prepare("SELECT COUNT(*) FROM fee_refunds WHERE institute_id = ? AND status = 'PENDING'");
            $pendingRefunds->execute([$instituteId]);
            $pendingReversals = $pdo->prepare("SELECT COUNT(*) FROM fee_payment_reversals WHERE institute_id = ? AND status = 'PENDING'");
            $pendingReversals->execute([$instituteId]);
            $pendingAdjustments = $pdo->prepare("SELECT COUNT(*) FROM student_fee_charge_adjustments WHERE institute_id = ? AND status = 'PENDING'");
            $pendingAdjustments->execute([$instituteId]);
            $pendingWorkflow = [
                'waivers' => (int) $pendingWaivers->fetchColumn(),
                'refunds' => (int) $pendingRefunds->fetchColumn(),
                'reversals' => (int) $pendingReversals->fetchColumn(),
                'adjustments' => (int) $pendingAdjustments->fetchColumn(),
            ];

            // --- Cash Drawer Status ---
            $openDrawers = $pdo->prepare(
                "SELECT COUNT(*) AS open_drawers, COALESCE(SUM(opening_balance), 0) AS total_opening
                 FROM cash_drawer_sessions WHERE institute_id = ? AND status = 'OPEN'"
            );
            $openDrawers->execute([$instituteId]);
            $drawersData = $openDrawers->fetch(PDO::FETCH_ASSOC);

            // --- Recent Payments ---
            $recentPayments = $pdo->prepare(
                "SELECT p.id, p.payment_number, p.amount, p.payment_method, p.payment_date,
                        st.full_name, f.id AS account_id
                 FROM fee_payments p
                 JOIN student_fee_accounts f ON f.id = p.student_fee_account_id AND f.institute_id = p.institute_id
                 JOIN enrollments e ON e.id = f.enrollment_id AND e.institute_id = f.institute_id
                 JOIN students st ON st.id = e.student_id AND st.institute_id = e.institute_id
                 WHERE p.institute_id = ? AND p.status = 'POSTED'
                 ORDER BY p.payment_date DESC LIMIT 5"
            );
            $recentPayments->execute([$instituteId]);
            $recentPaymentsData = $recentPayments->fetchAll();
        }

        $exams = $certs = null;
        $recentExamResultsData = [];
        if ($canCertificates) {
            // --- Certificate Summary ---
            $certSummary = $pdo->prepare(
                "SELECT
                    COUNT(*) AS total_certificates,
                    SUM(CASE WHEN c.issue_status = 'ISSUED' THEN 1 ELSE 0 END) AS issued_certificates,
                    SUM(CASE WHEN c.issue_status = 'NOT_ISSUED' THEN 1 ELSE 0 END) AS pending_certificates
                 FROM student_certificates c WHERE c.institute_id = ?"
            );
            $certSummary->execute([$instituteId]);
            $certs = $certSummary->fetch(PDO::FETCH_ASSOC);
        }
        if ($canExams) {
            // --- Exam Summary ---
            $examSummary = $pdo->prepare(
                "SELECT
                    COUNT(*) AS total_attempts,
                    SUM(CASE WHEN a.result_status = 'PASS' THEN 1 ELSE 0 END) AS passed_attempts,
                    SUM(CASE WHEN a.result_status = 'FAIL' THEN 1 ELSE 0 END) AS failed_attempts,
                    SUM(CASE WHEN a.result_status = 'ABSENT' THEN 1 ELSE 0 END) AS absent_attempts,
                    SUM(CASE WHEN a.result_status = 'PENDING' THEN 1 ELSE 0 END) AS pending_attempts,
                    SUM(CASE WHEN a.course_year = 1 THEN 1 ELSE 0 END) AS year1_attempts,
                    SUM(CASE WHEN a.course_year = 2 THEN 1 ELSE 0 END) AS year2_attempts
                 FROM student_exam_attempts a
                 JOIN enrollments e ON e.id = a.enrollment_id AND e.institute_id = a.institute_id
                 WHERE a.institute_id = ?"
            );
            $examSummary->execute([$instituteId]);
            $exams = $examSummary->fetch(PDO::FETCH_ASSOC);

            // --- Recent Exam Results ---
            $recentExamResults = $pdo->prepare(
                "SELECT a.id, a.result_status, a.result_declared_on, a.course_year,
                        st.full_name, b.batch_code
                 FROM student_exam_attempts a
                 JOIN enrollments e ON e.id = a.enrollment_id AND e.institute_id = a.institute_id
                 JOIN students st ON st.id = e.student_id AND st.institute_id = e.institute_id
                 JOIN admissions ad ON ad.id = e.admission_id AND ad.institute_id = e.institute_id
                 JOIN batches b ON b.id = ad.batch_id AND b.institute_id = ad.institute_id
                 WHERE a.institute_id = ? AND a.result_status IN ('PASS','FAIL','ABSENT')
                 ORDER BY a.result_declared_on DESC LIMIT 5"
            );
            $recentExamResults->execute([$instituteId]);
            $recentExamResultsData = $recentExamResults->fetchAll();
        }

        ApiResponse::json([
            'students' => $canAdmissions ? $students : null,
            'enrollments' => $canAdmissions ? $enrollments : null,
            'admissions' => $canAdmissions ? $admissions : null,
            'sidh_verification_warnings' => $canAdmissions ? $verificationWarnings : null,
            'batches' => $canAdmissions ? $batches : null,
            'fees' => $canFees ? $feesData : null,
            'pending_workflows' => $canFees ? $pendingWorkflow : null,
            'exams' => $canExams ? $exams : null,
            'certificates' => $canCertificates ? $certs : null,
            'cash_drawers' => $canFees ? $drawersData : null,
            'recent_activity' => [
                'admissions' => $recentAdmissionsData,
                'payments' => $recentPaymentsData,
                'exam_results' => $recentExamResultsData,
            ],
        ]);
    }

    public function dashboardRoutes(string $method, string $path, ?array $session): bool
    {
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/dashboard$#', $path, $matches) === 1) {
            if (!$session) {
                ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            }
            if ($method === 'GET') {
                $this->getDashboard($session, (int) $matches[1]);
            } else {
                ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
            }
            return true;
        }
        return false;
    }
}
