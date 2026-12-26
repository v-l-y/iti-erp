<?php
declare(strict_types=1);

/** Turns the record reference of audit entries into the number staff know, for example a payment or application number. */
final class AuditRecords
{
    /** Record type => [name shown, query for its number by institute and ids; null when only the id is shown]. */
    private const TYPES = [
        'admission' => ['Application', 'SELECT id, application_number FROM admissions WHERE institute_id = ? AND id IN (%s)'],
        'enrollment' => ['Enrollment', 'SELECT e.id, a.application_number FROM enrollments e
            JOIN admissions a ON a.id = e.admission_id AND a.institute_id = e.institute_id WHERE e.institute_id = ? AND e.id IN (%s)'],
        'fee_account' => ['Fee account', 'SELECT f.id, a.application_number FROM student_fee_accounts f
            JOIN enrollments e ON e.id = f.enrollment_id AND e.institute_id = f.institute_id
            JOIN admissions a ON a.id = e.admission_id AND a.institute_id = e.institute_id WHERE f.institute_id = ? AND f.id IN (%s)'],
        'exam_attempt' => ['Exam attempt', 'SELECT x.id, a.application_number FROM student_exam_attempts x
            JOIN enrollments e ON e.id = x.enrollment_id AND e.institute_id = x.institute_id
            JOIN admissions a ON a.id = e.admission_id AND a.institute_id = e.institute_id WHERE x.institute_id = ? AND x.id IN (%s)'],
        'certificate' => ['Certificate', 'SELECT c.id, a.application_number FROM student_certificates c
            JOIN enrollments e ON e.id = c.enrollment_id AND e.institute_id = c.institute_id
            JOIN admissions a ON a.id = e.admission_id AND a.institute_id = e.institute_id WHERE c.institute_id = ? AND c.id IN (%s)'],
        'fee_payment' => ['Payment', 'SELECT id, payment_number FROM fee_payments WHERE institute_id = ? AND id IN (%s)'],
        'fee_adjustment' => ['Adjustment', 'SELECT id, adjustment_number FROM student_fee_charge_adjustments WHERE institute_id = ? AND id IN (%s)'],
        'fee_waiver' => ['Waiver', 'SELECT id, waiver_number FROM fee_waivers WHERE institute_id = ? AND id IN (%s)'],
        'fee_refund' => ['Refund', 'SELECT id, refund_number FROM fee_refunds WHERE institute_id = ? AND id IN (%s)'],
        'fee_reversal' => ['Reversal', 'SELECT id, reversal_number FROM fee_payment_reversals WHERE institute_id = ? AND id IN (%s)'],
        'fee_structure' => ['Fee structure', 'SELECT id, structure_code FROM fee_structures WHERE institute_id = ? AND id IN (%s)'],
        'fee_head' => ['Fee head', 'SELECT id, head_code FROM fee_heads WHERE institute_id = ? AND id IN (%s)'],
        'fee_concession' => ['Concession', 'SELECT id, concession_name FROM fee_concessions WHERE institute_id = ? AND id IN (%s)'],
        'batch' => ['Batch', 'SELECT id, batch_code FROM batches WHERE institute_id = ? AND id IN (%s)'],
        'message_type' => ['Message type', 'SELECT id, title FROM institute_message_types WHERE institute_id = ? AND id IN (%s)'],
        'cash_drawer' => ['Cash drawer', null],
        'bulk_operation' => ['Bulk operation', null],
        'trade_unit' => ['Trade unit', null],
        'itsu' => ['ITSU', null],
        'certificate_authority' => ['Certificate authority', null],
    ];

    /**
     * Adds record_label to audit rows that carry record_type and record_id; null for entries without a record.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    public static function withLabels(PDO $db, int $instituteId, array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            if (isset(self::TYPES[$row['record_type']]) && $row['record_id'] !== null) $ids[$row['record_type']][(int) $row['record_id']] = true;
        }
        $numbers = [];
        foreach ($ids as $type => $set) {
            $sql = self::TYPES[$type][1];
            if ($sql === null) continue;
            $query = $db->prepare(sprintf($sql, implode(',', array_fill(0, count($set), '?'))));
            $query->execute([$instituteId, ...array_keys($set)]);
            $numbers[$type] = $query->fetchAll(PDO::FETCH_KEY_PAIR);
        }
        return array_map(static function (array $row) use ($numbers): array {
            $type = $row['record_type'];
            $row['record_label'] = $type === null || $row['record_id'] === null ? null
                : (self::TYPES[$type][0] ?? $type) . ' ' . ($numbers[$type][$row['record_id']] ?? '#' . $row['record_id']);
            return $row;
        }, $rows);
    }
}
