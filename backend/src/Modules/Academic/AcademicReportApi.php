<?php
declare(strict_types=1);

require_once __DIR__ . '/../../Core/bootstrap.php';

final class AcademicReportApi extends ApiModule
{
    public function getAcademicReport(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'institute.view');
        $pdo = $this->db;
        $userId = (int) $session['user_id'];
        // Each report section carries a different domain. Keep the batch/course-year structure available to
        // institute.view, but omit aggregates the caller cannot read through the matching domain grant.
        $canAdmissions = $this->instituteAuthorizer->allows($userId, $instituteId, 'admission.view');
        $canExams = $this->instituteAuthorizer->allows($userId, $instituteId, 'examination.view');
        $canCertificates = $canExams || $this->instituteAuthorizer->allows($userId, $instituteId, 'certificate.issue');
        

        // --- Batch Summary with Progress ---
        $batchSummary = $pdo->prepare(
            "SELECT
                b.id, b.batch_code, b.status, b.itsu_register_id,
                t.trade_name, t.dgt_trade_code, t.duration_months,
                u.unit_number, s.shift_name, s.shift_number,
                ai.id AS intake_id, ai.training_pattern,
                acs.session_year, acs.session_code,
                ai.admission_start_date, ai.admission_end_date,
                ai.training_start_date, ai.training_period_end_date,
                (SELECT COUNT(*) FROM admissions a WHERE a.institute_id = b.institute_id AND a.batch_id = b.id AND a.admission_status = 'APPROVED') AS approved_admissions,
                " . SeatRule::batchColumns('b') . ",
                (SELECT COUNT(*) FROM admissions a WHERE a.institute_id = b.institute_id AND a.batch_id = b.id AND a.admission_status IN ('PENDING','CORRECTION_REQUIRED')) AS pending_admissions,
                (SELECT COUNT(*) FROM admissions a WHERE a.institute_id = b.institute_id AND a.batch_id = b.id AND a.admission_status = 'APPROVED' AND a.prn IS NOT NULL) AS with_prn,
                t.unit_strength AS seat_capacity
             FROM batches b
             JOIN itsu_register g ON g.id = b.itsu_register_id AND g.institute_id = b.institute_id
             JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
             JOIN cts_trades t ON t.id = u.cts_trade_id
             JOIN shifts s ON s.id = g.shift_id
             JOIN academic_intakes ai ON ai.id = b.academic_intake_id
             JOIN academic_sessions acs ON acs.id = ai.academic_session_id
             WHERE b.institute_id = ?
             ORDER BY ai.training_start_date DESC, t.trade_name, b.batch_code"
        );
        $batchSummary->execute([$instituteId]);
        $batches = $batchSummary->fetchAll(PDO::FETCH_ASSOC);
        if (!$canAdmissions) {
            // Admission counts are admission-domain data even though they sit beside the batch structure.
            foreach ($batches as $index => $batch) {
                unset(
                    $batches[$index]['approved_admissions'], $batches[$index]['pending_admissions'],
                    $batches[$index]['with_prn'], $batches[$index]['occupied_seats'], $batches[$index]['released_seats'],
                );
            }
        }

        // --- Course Year Progress per Batch ---
        $courseYearProgress = $pdo->prepare(
            "SELECT
                bcy.batch_id,
                bcy.course_year,
                bcy.planning_status,
                bcy.training_start_date,
                bcy.expected_end_date,
                bcy.academic_intake_id,
                ai.training_pattern,
                acs.session_year AS training_session_year,
                acs.session_code AS training_session_code
             FROM batch_course_years bcy
             LEFT JOIN academic_intakes ai ON ai.id = bcy.academic_intake_id
             LEFT JOIN academic_sessions acs ON acs.id = ai.academic_session_id
             WHERE bcy.institute_id = ?
             ORDER BY bcy.batch_id, bcy.course_year"
        );
        $courseYearProgress->execute([$instituteId]);
        $courseYears = $courseYearProgress->fetchAll(PDO::FETCH_ASSOC);

        // --- Enrollment Progress per Batch ---
        $enrollmentData = null;
        if ($canAdmissions) {
            $enrollmentProgress = $pdo->prepare(
                "SELECT
                    b.id AS batch_id,
                    COUNT(e.id) AS total_enrollments,
                    SUM(CASE WHEN e.status = 'PROVISIONAL' THEN 1 ELSE 0 END) AS provisional_enrollments,
                    SUM(CASE WHEN e.status = 'ACTIVE' THEN 1 ELSE 0 END) AS active_enrollments,
                    SUM(CASE WHEN e.status = 'COMPLETED' THEN 1 ELSE 0 END) AS completed_enrollments,
                    SUM(CASE WHEN e.status = 'WITHDRAWN' THEN 1 ELSE 0 END) AS withdrawn_enrollments,
                    SUM(CASE WHEN e.status = 'CANCELLED' THEN 1 ELSE 0 END) AS cancelled_enrollments
                 FROM batches b
                 LEFT JOIN admissions a ON a.batch_id = b.id AND a.institute_id = b.institute_id AND a.admission_status = 'APPROVED'
                 LEFT JOIN enrollments e ON e.admission_id = a.id AND e.institute_id = a.institute_id
                 WHERE b.institute_id = ?
                 GROUP BY b.id"
            );
            $enrollmentProgress->execute([$instituteId]);
            $enrollmentData = $enrollmentProgress->fetchAll(PDO::FETCH_ASSOC);
        }

        // --- Exam Results per Batch ---
        $examData = null;
        if ($canExams) {
            $examResults = $pdo->prepare(
                "SELECT
                    b.id AS batch_id,
                    ea.course_year,
                    COUNT(*) AS total_attempts,
                    SUM(CASE WHEN ea.result_status = 'PASS' THEN 1 ELSE 0 END) AS passed,
                    SUM(CASE WHEN ea.result_status = 'FAIL' THEN 1 ELSE 0 END) AS failed,
                    SUM(CASE WHEN ea.result_status = 'ABSENT' THEN 1 ELSE 0 END) AS absent,
                    SUM(CASE WHEN ea.result_status = 'PENDING' THEN 1 ELSE 0 END) AS pending
                 FROM batches b
                 JOIN admissions a ON a.batch_id = b.id AND a.institute_id = b.institute_id AND a.admission_status = 'APPROVED'
                 JOIN enrollments e ON e.admission_id = a.id AND e.institute_id = a.institute_id
                 JOIN student_exam_attempts ea ON ea.enrollment_id = e.id AND ea.institute_id = e.institute_id
                 WHERE b.institute_id = ?
                 GROUP BY b.id, ea.course_year"
            );
            $examResults->execute([$instituteId]);
            $examData = $examResults->fetchAll(PDO::FETCH_ASSOC);
        }

        // --- Certificate Eligibility per Batch ---
        $certData = null;
        if ($canCertificates) {
            $certEligibility = $pdo->prepare(
                "SELECT
                    b.id AS batch_id,
                    COUNT(DISTINCT e.id) AS total_enrollments,
                    SUM(CASE WHEN e.status = 'COMPLETED' THEN 1 ELSE 0 END) AS completed_enrollments,
                    SUM(CASE WHEN e.status = 'COMPLETED' AND c.issue_status = 'ISSUED' THEN 1 ELSE 0 END) AS certificates_issued,
                    SUM(CASE WHEN e.status = 'COMPLETED' AND c.issue_status = 'NOT_ISSUED' THEN 1 ELSE 0 END) AS certificates_pending,
                    SUM(CASE WHEN e.status = 'ACTIVE' AND c.id IS NULL THEN 1 ELSE 0 END) AS certificates_not_created
                 FROM batches b
                 JOIN admissions a ON a.batch_id = b.id AND a.institute_id = b.institute_id AND a.admission_status = 'APPROVED'
                 JOIN enrollments e ON e.admission_id = a.id AND e.institute_id = a.institute_id
                 LEFT JOIN student_certificates c ON c.enrollment_id = e.id AND c.institute_id = e.institute_id
                 WHERE b.institute_id = ?
                 GROUP BY b.id"
            );
            $certEligibility->execute([$instituteId]);
            $certData = $certEligibility->fetchAll(PDO::FETCH_ASSOC);
        }

        // --- ITSU Utilization ---
        $itsuData = null;
        if ($canAdmissions) {
            $itsuUtilization = $pdo->prepare(
                "SELECT
                    g.id, g.trade_unit_id, g.shift_id, g.is_dst_affiliated, g.status,
                    t.trade_name, t.dgt_trade_code, t.duration_months, t.unit_strength,
                    u.unit_number, u.affiliation_status, u.affiliation_order_number,
                    s.shift_name, s.shift_number,
                    COUNT(b.id) AS batch_count,
                    SUM(CASE WHEN b.status = 'ACTIVE' THEN 1 ELSE 0 END) AS active_batches,
                    SUM(CASE WHEN b.status = 'PLANNED' THEN 1 ELSE 0 END) AS planned_batches,
                    COALESCE(SUM(adm.cnt), 0) AS total_admissions
                 FROM itsu_register g
                 JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
                 JOIN cts_trades t ON t.id = u.cts_trade_id
                 JOIN shifts s ON s.id = g.shift_id
                 LEFT JOIN batches b ON b.itsu_register_id = g.id AND b.institute_id = g.institute_id
                 LEFT JOIN (
                     SELECT batch_id, COUNT(*) AS cnt
                     FROM admissions
                     WHERE institute_id = ? AND admission_status = 'APPROVED'
                     GROUP BY batch_id
                 ) adm ON adm.batch_id = b.id
                 WHERE g.institute_id = ?
                 GROUP BY g.id
                 ORDER BY t.trade_name, u.unit_number, s.shift_number"
            );
            $itsuUtilization->execute([$instituteId, $instituteId]);
            $itsuData = $itsuUtilization->fetchAll(PDO::FETCH_ASSOC);
        }

        // --- SIDH Portal Status Summary ---
        $portalData = null;
        if ($canAdmissions) {
            $portalStatus = $pdo->prepare(
                "SELECT
                    a.portal_status,
                    COUNT(*) AS count,
                    b.batch_code
                 FROM admissions a
                 JOIN batches b ON b.id = a.batch_id AND b.institute_id = a.institute_id
                 WHERE a.institute_id = ?
                 GROUP BY a.portal_status, b.id
                 ORDER BY b.batch_code, a.portal_status"
            );
            $portalStatus->execute([$instituteId]);
            $portalData = $portalStatus->fetchAll(PDO::FETCH_ASSOC);
        }

        ApiResponse::json([
            'batches' => $batches,
            'course_years' => $courseYears,
            'enrollment_progress' => $enrollmentData,
            'exam_results' => $examData,
            'certificate_eligibility' => $certData,
            'itsu_utilization' => $itsuData,
            'portal_status' => $portalData,
        ]);
    }

    public function academicReportRoutes(string $method, string $path, ?array $session): bool
    {
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/academic-report$#', $path, $matches) === 1) {
            if (!$session) {
                ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            }
            if ($method === 'GET') {
                $this->getAcademicReport($session, (int) $matches[1]);
            } else {
                ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
            }
            return true;
        }
        return false;
    }
}
