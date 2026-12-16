<?php
declare(strict_types=1);

/**
 * Batch seats (owner decision, 17 December 2026): an approved admission occupies one seat. Withdrawing or cancelling
 * its enrollment frees the seat when it ended (IST date) on or before the intake's effective admission closing date;
 * an enrollment ended after that date keeps the seat occupied. A freed seat is recorded (enrollments.seat_released),
 * so shortening the closing date later does not take it back; an extension frees seats ended within the new date.
 */
final class SeatRule
{
    /** SQL condition on the admissions alias: its enrollment ended while admissions were open, so its seat is free. */
    public static function releasedSql(string $alias): string
    {
        return "EXISTS (SELECT 1 FROM enrollments seat_e
                 JOIN batches seat_b ON seat_b.id = {$alias}.batch_id AND seat_b.institute_id = {$alias}.institute_id
                 JOIN academic_intakes seat_i ON seat_i.id = seat_b.academic_intake_id
                 WHERE seat_e.institute_id = {$alias}.institute_id AND seat_e.admission_id = {$alias}.id
                   AND seat_e.status IN ('WITHDRAWN','CANCELLED')
                   AND (seat_e.seat_released = TRUE
                     OR DATE(seat_e.ended_at + INTERVAL 330 MINUTE) <= seat_i.admission_end_date))";
    }

    /** SQL condition on the admissions alias: the admission occupies a seat of its batch. */
    public static function occupiedSql(string $alias): string
    {
        return "({$alias}.admission_status = 'APPROVED' AND NOT " . self::releasedSql($alias) . ')';
    }

    /** Correlated counts for a batch alias, selected as occupied_seats and released_seats. */
    public static function batchColumns(string $batch): string
    {
        $count = static fn(string $condition): string =>
            "(SELECT COUNT(*) FROM admissions seat_a WHERE seat_a.institute_id = {$batch}.institute_id
                AND seat_a.batch_id = {$batch}.id AND {$condition})";
        return $count(self::occupiedSql('seat_a')) . ' AS occupied_seats, '
            . $count("seat_a.admission_status = 'APPROVED' AND " . self::releasedSql('seat_a')) . ' AS released_seats';
    }
}
