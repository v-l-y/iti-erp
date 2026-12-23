<?php
declare(strict_types=1);

require_once __DIR__ . '/../../Core/bootstrap.php';
require_once __DIR__ . '/../../Core/StudentInstituteResolver.php';

final class StudentAuthApi extends ApiModule
{
    use StudentInstituteResolver;

    /**
     * Legacy student login. Old bookmarks and tests still call it, but it is now a thin alias of the one
     * login endpoint so email, username and mobile resolve through exactly the same code.
     */
    public function login(): never
    {
        (new AuthApi($this->db, $this->request))->login();
    }

    public function getStudentProfile(array $session): never
    {
        $student = $this->getStudentContext($this->db, (int) $session['user_id']);
        $instituteId = $student['institute_id'];
        $studentId = $student['student_id'];
        $this->requireStudentPermission($this->db, (int) $session['user_id'], $instituteId, 'student.profile.view');
        $this->verifyStudentInInstitute($this->db, $studentId, $instituteId);

        $this->audit($session['user_id'], null, $instituteId, 'STUDENT_PROFILE_VIEW', 'SUCCESS');

        // Get student details with related data
        $stmt = $this->db->prepare("
            SELECT s.*, i.official_name as institute_name, i.mis_code,
                   e.id as enrollment_id, e.status as enrollment_status,
                   a.admission_status, a.application_number, a.portal_status, a.prn,
                   b.batch_code, b.status as batch_status,
                   t.trade_name, t.duration_months
            FROM students s
            JOIN institutes i ON i.id = s.institute_id
            -- The running enrollment, or the latest ended one, so a trainee who finished still sees the course.
            LEFT JOIN enrollments e ON e.id = (SELECT x.id FROM enrollments x WHERE x.student_id = s.id AND x.institute_id = s.institute_id
                ORDER BY x.status IN ('PROVISIONAL','ACTIVE') DESC, x.id DESC LIMIT 1)
            LEFT JOIN admissions a ON a.id = e.admission_id AND a.institute_id = e.institute_id
            LEFT JOIN batches b ON b.id = a.batch_id AND b.institute_id = a.institute_id
            LEFT JOIN itsu_register g ON g.id = b.itsu_register_id AND g.institute_id = b.institute_id
            LEFT JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
            LEFT JOIN cts_trades t ON t.id = u.cts_trade_id
            WHERE s.id = ? AND s.institute_id = ?
        ");
        $stmt->execute([$studentId, $instituteId]);
        $student = $stmt->fetch();
        if (!$student) {
            ApiResponse::error('STUDENT_NOT_FOUND', 'Student not found.', 404);
        }

        // Mask Aadhaar; the encrypted number and its lookup hash never leave the server. The bank account is masked too.
        $student['uid_masked'] = $student['uid_last4'] ? 'XXXX XXXX ' . $student['uid_last4'] : 'Not given';
        $student['bank_account_masked'] = BankAccountVault::mask($student['bank_account_last4']);
        unset($student['uid_cipher'], $student['uid_hash'], $student['bank_account_cipher'], $student['bank_account_last4']);

        ApiResponse::json(['data' => $student]);
    }
}
