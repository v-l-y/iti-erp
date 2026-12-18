<?php
declare(strict_types=1);

require_once __DIR__ . '/../../Core/bootstrap.php';
require_once __DIR__ . '/../../Core/StudentInstituteResolver.php';

final class StudentApi extends ApiModule
{
    use StudentInstituteResolver;

    public function getAdmission(array $session): never
    {
        ['institute_id' => $instituteId, 'student_id' => $studentId] = $this->getStudentContext($this->db, (int) $session['user_id']);

        $stmt = $this->db->prepare("
            SELECT a.id, a.application_number, a.state_registration_number, a.prn, a.admitted_on,
                   a.trainee_type, a.is_dual_mode, a.admission_status, a.portal_status, a.portal_return_stage,
                   a.verification_status,
                   s.uid_last4, b.batch_code, b.status as batch_status,
                   t.trade_name, t.duration_months, t.dgt_trade_code,
                   u.unit_number, s2.shift_name,
                   acs.session_year, acs.session_code,
                   ai.training_pattern, ai.admission_start_date, ai.admission_end_date,
                   ai.training_start_date, ai.training_period_end_date
            FROM admissions a
            JOIN students s ON s.id = a.student_id AND s.institute_id = a.institute_id
            JOIN batches b ON b.id = a.batch_id AND b.institute_id = a.institute_id
            JOIN academic_intakes ai ON ai.id = b.academic_intake_id
            JOIN academic_sessions acs ON acs.id = ai.academic_session_id
            JOIN itsu_register g ON g.id = b.itsu_register_id AND g.institute_id = b.institute_id
            JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
             JOIN cts_trades t ON t.id = u.cts_trade_id
             JOIN shifts s2 ON s2.id = g.shift_id
             WHERE a.student_id = ? AND a.institute_id = ?
             ORDER BY a.created_at DESC, a.id DESC
             LIMIT 1
        ");
        $stmt->execute([$studentId, $instituteId]);
        $admission = $stmt->fetch();
        if (!$admission) {
            ApiResponse::error('ADMISSION_NOT_FOUND', 'No admission found for this student.', 404);
        }

        // Add computed fields
        $admission['uid_masked'] = $admission['uid_last4'] ? 'XXXX XXXX ' . $admission['uid_last4'] : 'Not given';
        unset($admission['uid_last4']);
        
        $this->audit($session['user_id'], null, $instituteId, 'STUDENT_ADMISSION_VIEW', 'SUCCESS');
        ApiResponse::json(['data' => $admission]);
    }

    public function getFeeAccount(array $session): never
    {
        ['institute_id' => $instituteId, 'student_id' => $studentId] = $this->getStudentContext($this->db, (int) $session['user_id']);

        $stmt = $this->db->prepare("
            SELECT e.id as enrollment_id, e.status as enrollment_status,
                   f.id as fee_account_id, f.account_status, f.next_due_date, f.opening_reason,
                   fs.structure_name, fs.version_no, fs.effective_from, fs.effective_to,
                   COALESCE(SUM(l.debit_amount - l.credit_amount), 0) as balance
            FROM enrollments e
            JOIN admissions a ON a.id = e.admission_id AND a.institute_id = e.institute_id
            LEFT JOIN student_fee_accounts f ON f.enrollment_id = e.id AND f.institute_id = e.institute_id
            LEFT JOIN fee_structures fs ON fs.id = f.fee_structure_id AND fs.institute_id = f.institute_id
            LEFT JOIN student_fee_ledger_entries l ON l.student_fee_account_id = f.id AND l.institute_id = f.institute_id
            WHERE e.student_id = ? AND e.institute_id = ?
            GROUP BY e.id, f.id
        ");
        $stmt->execute([$studentId, $instituteId]);
        $accounts = $stmt->fetchAll();

        // Get charges for all accounts in a single query (avoid N+1)
        $accountIds = array_column(array_filter($accounts, fn($a) => $a['fee_account_id']), 'fee_account_id');
        $chargesByAccount = [];
        if ($accountIds) {
            $placeholders = implode(',', array_fill(0, count($accountIds), '?'));
            $chargesSql = "
                SELECT c.id, c.student_fee_account_id, h.head_name, c.amount, c.charged_at,
                       COALESCE((SELECT SUM(pa.allocated_amount) FROM fee_payment_allocations pa
                           JOIN fee_payments p ON p.id = pa.fee_payment_id AND p.institute_id = pa.institute_id AND p.status = 'POSTED'
                           WHERE pa.institute_id = c.institute_id AND pa.student_fee_charge_id = c.id), 0) as paid,
                       COALESCE((SELECT SUM(wa.allocated_amount) FROM fee_waiver_allocations wa
                           JOIN fee_waivers w ON w.id = wa.fee_waiver_id AND w.institute_id = wa.institute_id AND w.status = 'APPROVED'
                           WHERE wa.institute_id = c.institute_id AND wa.student_fee_charge_id = c.id), 0) as waived,
                       COALESCE((SELECT SUM(CASE WHEN ad.adjustment_type = 'DEBIT' THEN ad.amount ELSE -ad.amount END)
                           FROM student_fee_charge_adjustments ad
                           WHERE ad.institute_id = c.institute_id AND ad.student_fee_charge_id = c.id AND ad.status = 'APPROVED'), 0) as adjusted,
                       COALESCE((SELECT SUM(ra.allocated_amount) FROM fee_refund_allocations ra
                           JOIN fee_refunds rf ON rf.id = ra.fee_refund_id AND rf.institute_id = ra.institute_id AND rf.status = 'PAID'
                           WHERE ra.institute_id = c.institute_id AND ra.student_fee_charge_id = c.id), 0) as refunded_amount
                FROM student_fee_charges c
                JOIN fee_heads h ON h.id = c.fee_head_id AND h.institute_id = c.institute_id
                WHERE c.student_fee_account_id IN ($placeholders) AND c.institute_id = ?
                ORDER BY c.charged_at, c.id
            ";
            $chargesStmt = $this->db->prepare(str_replace('$placeholders', $placeholders, $chargesSql));
            $chargesStmt->execute([...$accountIds, $instituteId]);
            foreach ($chargesStmt->fetchAll() as $charge) {
                $chargesByAccount[$charge['student_fee_account_id']][] = $charge;
            }
        }

        foreach ($accounts as &$account) {
            $account['charges'] = $chargesByAccount[$account['fee_account_id']] ?? [];
        }

        $this->audit($session['user_id'], null, $instituteId, 'STUDENT_FEE_ACCOUNT_VIEW', 'SUCCESS');
        ApiResponse::json(['data' => $accounts]);
    }
    
    public function getExamResults(array $session): never
    {
        ['institute_id' => $instituteId, 'student_id' => $studentId] = $this->getStudentContext($this->db, (int) $session['user_id']);

        $stmt = $this->db->prepare("
            SELECT ea.id, ea.course_year, ea.attempt_number, ea.attempt_type, ea.result_status,
                   ea.exam_date, ea.result_declared_on, ea.attendance_percentage,
                   ea.attendance_relaxation_reason, ea.remarks,
                   b.batch_code, t.trade_name
            FROM student_exam_attempts ea
            JOIN enrollments e ON e.id = ea.enrollment_id AND e.institute_id = ea.institute_id
            JOIN admissions a ON a.id = e.admission_id AND a.institute_id = e.institute_id
            JOIN batches b ON b.id = a.batch_id AND b.institute_id = a.institute_id
            JOIN itsu_register g ON g.id = b.itsu_register_id AND g.institute_id = b.institute_id
            JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
            JOIN cts_trades t ON t.id = u.cts_trade_id
            WHERE e.student_id = ? AND e.institute_id = ?
            ORDER BY ea.course_year, ea.attempt_number
        ");
        $stmt->execute([$studentId, $instituteId]);
        $attempts = $stmt->fetchAll();

        // Fetch subject results for all attempts in one query rather than preparing per attempt.
        $subjectsByAttempt = [];
        $attemptIds = array_map('intval', array_column($attempts, 'id'));
        if ($attemptIds !== []) {
            $placeholders = implode(',', array_fill(0, count($attemptIds), '?'));
            $subjects = $this->db->prepare(
                "SELECT exam_attempt_id, subject_name, maximum_marks, marks_obtained, result_status
                 FROM student_exam_subject_results
                 WHERE institute_id = ? AND exam_attempt_id IN ($placeholders)
                 ORDER BY exam_attempt_id, subject_name"
            );
            $subjects->execute([$instituteId, ...$attemptIds]);
            foreach ($subjects->fetchAll() as $subject) {
                $attemptId = (int) $subject['exam_attempt_id'];
                unset($subject['exam_attempt_id']);
                $subjectsByAttempt[$attemptId][] = $subject;
            }
        }
        foreach ($attempts as &$attempt) {
            $attempt['subjects'] = $subjectsByAttempt[(int) $attempt['id']] ?? [];
        }
        unset($attempt);

        $this->audit($session['user_id'], null, $instituteId, 'STUDENT_EXAM_RESULTS_VIEW', 'SUCCESS');
        ApiResponse::json(['data' => $attempts]);
    }

    public function getCertificates(array $session): never
    {
        ['institute_id' => $instituteId, 'student_id' => $studentId] = $this->getStudentContext($this->db, (int) $session['user_id']);

        $stmt = $this->db->prepare("
            SELECT c.id, c.certificate_type, c.issue_status, c.certificate_number,
                   c.issued_on, c.remarks, c.draft_certificate_number, c.draft_issued_on,
                   b.batch_code, t.trade_name
            FROM student_certificates c
            JOIN enrollments e ON e.id = c.enrollment_id AND e.institute_id = c.institute_id
            JOIN admissions a ON a.id = e.admission_id AND a.institute_id = e.institute_id
            JOIN batches b ON b.id = a.batch_id AND b.institute_id = a.institute_id
            JOIN itsu_register g ON g.id = b.itsu_register_id AND g.institute_id = b.institute_id
            JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
            JOIN cts_trades t ON t.id = u.cts_trade_id
            WHERE e.student_id = ? AND e.institute_id = ?
        ");
        $stmt->execute([$studentId, $instituteId]);
        $certificates = $stmt->fetchAll();

        $this->audit($session['user_id'], null, $instituteId, 'STUDENT_CERTIFICATE_VIEW', 'SUCCESS');
        ApiResponse::json(['data' => $certificates]);
    }

    public function getPaymentHistory(array $session): never
    {
        ['institute_id' => $instituteId, 'student_id' => $studentId] = $this->getStudentContext($this->db, (int) $session['user_id']);

        $stmt = $this->db->prepare("
            SELECT p.id, p.payment_number, p.amount, p.payment_method, p.reference_number,
                   p.payment_date, p.status, r.receipt_number, r.receipt_book_number,
                   f.id as fee_account_id
            FROM fee_payments p
            JOIN student_fee_accounts f ON f.id = p.student_fee_account_id AND f.institute_id = p.institute_id
            JOIN enrollments e ON e.id = f.enrollment_id AND e.institute_id = f.institute_id
            LEFT JOIN fee_receipts r ON r.payment_id = p.id AND r.institute_id = p.institute_id
            WHERE e.student_id = ? AND e.institute_id = ?
            ORDER BY p.payment_date DESC, p.id DESC
        ");
        $stmt->execute([$studentId, $instituteId]);
        $payments = $stmt->fetchAll();

        $this->audit($session['user_id'], null, $instituteId, 'STUDENT_PAYMENT_HISTORY_VIEW', 'SUCCESS');
        ApiResponse::json(['data' => $payments]);
    }

    public function studentRoutes(string $method, string $path, ?array $session): bool
    {
        if (!$session) {
            ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
        }

        // Verify student role
        $roleCheck = $this->db->prepare(
            "SELECT 1 FROM user_institute_roles uir
             JOIN roles r ON r.id = uir.role_id
             WHERE uir.user_id = ? AND uir.status = 'ACTIVE' AND r.code = 'STUDENT'"
        );
        $roleCheck->execute([$session['user_id']]);
        if (!$roleCheck->fetchColumn()) {
            ApiResponse::error('STUDENT_ROLE_REQUIRED', 'Student access required.', 403);
        }

        if (preg_match('#^/api/student/profile$#', $path, $m) === 1 && $method === 'GET') {
            // Redirect to student profile in Auth module
            return false;
        }

        if (preg_match('#^/api/student/admission$#', $path, $m) === 1 && $method === 'GET') {
            $this->requireStudentPermission(
                $this->db,
                (int) $session['user_id'],
                $this->getStudentContext($this->db, (int) $session['user_id'])['institute_id'],
                'student.admission.view'
            );
            $this->getAdmission($session);
            return true;
        }

        if (preg_match('#^/api/student/fee-account$#', $path, $m) === 1 && $method === 'GET') {
            $this->requireStudentPermission(
                $this->db,
                (int) $session['user_id'],
                $this->getStudentContext($this->db, (int) $session['user_id'])['institute_id'],
                'student.fee_account.view'
            );
            $this->getFeeAccount($session);
            return true;
        }

        if (preg_match('#^/api/student/exam-results$#', $path, $m) === 1 && $method === 'GET') {
            $this->requireStudentPermission(
                $this->db,
                (int) $session['user_id'],
                $this->getStudentContext($this->db, (int) $session['user_id'])['institute_id'],
                'student.exam_results.view'
            );
            $this->getExamResults($session);
            return true;
        }

        if (preg_match('#^/api/student/certificates$#', $path, $m) === 1 && $method === 'GET') {
            $this->requireStudentPermission(
                $this->db,
                (int) $session['user_id'],
                $this->getStudentContext($this->db, (int) $session['user_id'])['institute_id'],
                'student.certificate.view'
            );
            $this->getCertificates($session);
            return true;
        }

        if (preg_match('#^/api/student/payment-history$#', $path, $m) === 1 && $method === 'GET') {
            $this->requireStudentPermission(
                $this->db,
                (int) $session['user_id'],
                $this->getStudentContext($this->db, (int) $session['user_id'])['institute_id'],
                'student.payment_history.view'
            );
            $this->getPaymentHistory($session);
            return true;
        }

        return false;
    }
}
