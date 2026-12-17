<?php
declare(strict_types=1);

/**
 * Batch seats (owner decision, 17 December 2026): an approved admission occupies one seat. Withdrawing or cancelling
 * its enrollment frees the seat only when admissions are open on that day. The decision is stored at that moment
 * (enrollments.seat_released); a later admission-date change, extension or shortening does not recalculate it.
 */
final class SeatRule
{
    /** SQL condition on the admissions alias: its enrollment ended while admissions were open, so its seat is free. */
    public static function releasedSql(string $alias): string
    {
        return "EXISTS (SELECT 1 FROM enrollments seat_e
                 WHERE seat_e.institute_id = {$alias}.institute_id AND seat_e.admission_id = {$alias}.id
                   AND seat_e.status IN ('WITHDRAWN','CANCELLED')
                   AND seat_e.seat_released = TRUE)";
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
