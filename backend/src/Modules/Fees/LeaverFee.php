<?php
declare(strict_types=1);

require_once __DIR__ . '/../../Core/bootstrap.php';

/** The fee of course years that had not started on the day a trainee left (enrollment withdrawn or cancelled). */
final class LeaverFee
{
    /** What a charge still asks for, before payments: its amount less waivers and corrections. */
    private const ASSESSED =
        "c.amount
         - COALESCE((SELECT SUM(wa.allocated_amount) FROM fee_waiver_allocations wa
               JOIN fee_waivers w ON w.id = wa.fee_waiver_id AND w.institute_id = wa.institute_id AND w.status = 'APPROVED'
               WHERE wa.institute_id = c.institute_id AND wa.student_fee_charge_id = c.id), 0)
         + COALESCE((SELECT SUM(IF(ad.adjustment_type = 'DEBIT', ad.amount, -ad.amount)) FROM student_fee_charge_adjustments ad
               WHERE ad.institute_id = c.institute_id AND ad.student_fee_charge_id = c.id AND ad.status = 'APPROVED'), 0)";

    /** A session's structure posts each of its lines once per course year, first year first; a whole-course line is posted once. */
    private const COURSE_YEAR =
        '(SELECT COUNT(*) FROM student_fee_charges earlier
          WHERE earlier.institute_id = c.institute_id AND earlier.student_fee_account_id = c.student_fee_account_id
            AND earlier.source_structure_item_id = c.source_structure_item_id AND earlier.id <= c.id)';

    /** Those charges, inside a query that has the fee account as `a` and its enrollment as `e`. */
    private const CHARGES =
        "JOIN admissions c_adm ON c_adm.id = e.admission_id AND c_adm.institute_id = e.institute_id
         JOIN batches c_batch ON c_batch.id = c_adm.batch_id AND c_batch.institute_id = c_adm.institute_id
         JOIN academic_intakes c_intake ON c_intake.id = c_batch.academic_intake_id
         LEFT JOIN batch_course_years cy ON cy.batch_id = c_batch.id AND cy.institute_id = c_batch.institute_id AND cy.course_year = " . self::COURSE_YEAR . "
         WHERE c.institute_id = a.institute_id AND c.student_fee_account_id = a.id AND c.source_structure_item_id IS NOT NULL
           AND " . self::COURSE_YEAR . " > 1
           AND COALESCE(cy.training_start_date, DATE_ADD(c_intake.training_start_date, INTERVAL " . self::COURSE_YEAR . " - 1 YEAR))
               > DATE(CONVERT_TZ(e.ended_at, '+00:00', '+05:30'))";

    /** Column of the fee account list: the amount that can be removed, 0 for a trainee who has not left. */
    public const COLUMN =
        "CASE WHEN a.account_status = 'OPEN' AND e.status IN ('WITHDRAWN', 'CANCELLED')
              THEN COALESCE((SELECT SUM(" . self::ASSESSED . ') FROM student_fee_charges c ' . self::CHARGES . '), 0) ELSE 0 END';

    /**
     * Charge id => cents to remove. Call inside the posting transaction, after locking the fee-account row.
     *
     * @return array<int, int>|null null when the trainee has not left
     */
    public static function charges(PDO $db, int $instituteId, int $accountId): ?array
    {
        $enrollment = $db->prepare(
            "SELECT e.status FROM student_fee_accounts a JOIN enrollments e ON e.id = a.enrollment_id AND e.institute_id = a.institute_id
             WHERE a.id = ? AND a.institute_id = ?"
        );
        $enrollment->execute([$accountId, $instituteId]);
        if (!in_array($enrollment->fetchColumn(), ['WITHDRAWN', 'CANCELLED'], true)) return null;
        $query = $db->prepare(
            'SELECT x.id, x.assessed FROM (
                 SELECT c.id, ' . self::ASSESSED . ' AS assessed
                 FROM student_fee_accounts a
                 JOIN enrollments e ON e.id = a.enrollment_id AND e.institute_id = a.institute_id
                 JOIN student_fee_charges c ON c.student_fee_account_id = a.id AND c.institute_id = a.institute_id ' . self::CHARGES . ' AND a.id = ? AND a.institute_id = ?) x WHERE x.assessed > 0 ORDER BY x.id'
        );
        $query->execute([$accountId, $instituteId]);
        $charges = [];
        foreach ($query->fetchAll(PDO::FETCH_KEY_PAIR) as $id => $amount) $charges[(int) $id] = Money::parseCents((string) $amount);
        return $charges;
    }
}
