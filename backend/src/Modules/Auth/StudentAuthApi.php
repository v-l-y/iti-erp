<?php
declare(strict_types=1);

require_once __DIR__ . '/../../Core/bootstrap.php';
require_once __DIR__ . '/../../Core/StudentInstituteResolver.php';

final class StudentAuthApi extends ApiModule
{
    use StudentInstituteResolver;

    public function getStudentProfile(array $session): never
    {
        $student = $this->getStudentContext($this->db, (int) $session['user_id']);
        $instituteId = $student['institute_id'];
        $studentId = $student['student_id'];
        $this->requireStudentPermission($this->db, (int) $session['user_id'], $instituteId, 'student.profile.view');

        $this->audit($session['user_id'], null, $instituteId, 'STUDENT_PROFILE_VIEW', 'SUCCESS');

        // Only what the portal's header shows; the application tab reads the rest of the record.
        $stmt = $this->db->prepare("
            SELECT s.id, s.full_name, i.official_name AS institute_name, i.mis_code,
                   e.status AS enrollment_status, b.batch_code, t.trade_name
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

        ApiResponse::json(['data' => $student]);
    }
}
