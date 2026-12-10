<?php
declare(strict_types=1);

final class CourseYearPlanException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }
}

/** Course-year writes validate the complete batch while holding its lock. */
final class CourseYearIntake
{
    public static function validateBatch(PDO $db, int $instituteId, int $batchId, ?array $override = null): void
    {
        self::requireTransaction($db);
        $lock = $db->prepare('SELECT id FROM batches WHERE institute_id=? AND id=? FOR UPDATE');
        $lock->execute([$instituteId, $batchId]);
        if (!$lock->fetchColumn()) throw new CourseYearPlanException('BATCH_NOT_FOUND', 'Batch was not found in this institute.');
        $context = $db->prepare('SELECT b.academic_intake_id, ai.training_pattern, acs.session_year, t.duration_months
            FROM batches b JOIN academic_intakes ai ON ai.id=b.academic_intake_id
            JOIN academic_sessions acs ON acs.id=ai.academic_session_id
            JOIN itsu_register g ON g.id=b.itsu_register_id AND g.institute_id=b.institute_id
            JOIN trade_units u ON u.id=g.trade_unit_id AND u.institute_id=g.institute_id
            JOIN cts_trades t ON t.id=u.cts_trade_id WHERE b.institute_id=? AND b.id=?');
        $context->execute([$instituteId, $batchId]);
        $batch = $context->fetch(PDO::FETCH_ASSOC);
        $query = $db->prepare('SELECT * FROM batch_course_years WHERE institute_id=? AND batch_id=? ORDER BY course_year FOR UPDATE');
        $query->execute([$instituteId, $batchId]);
        $plans = $query->fetchAll(PDO::FETCH_ASSOC);
        $required = (int) $batch['duration_months'] > 12 ? 2 : 1;
        if (count($plans) !== $required) throw new CourseYearPlanException('COURSE_YEAR_NOT_ALLOWED', 'This trade must have exactly ' . $required . ' course-year plan(s).');
        $calendarQuery = $db->prepare('SELECT ai.training_pattern, acs.session_year FROM academic_intakes ai JOIN academic_sessions acs ON acs.id=ai.academic_session_id WHERE ai.id=?');
        foreach ($plans as $index => &$plan) {
            if ($override !== null && (int) $override['id'] === (int) $plan['id']) $plan = array_replace($plan, $override);
            $year = (int) $plan['course_year'];
            if ($year !== $index + 1) throw new CourseYearPlanException('COURSE_YEAR_NOT_ALLOWED', 'Course-year plans must start at First Year without gaps.');
            $patternAllowed = (int) $batch['duration_months'] <= 6
                ? in_array($batch['training_pattern'], ['BATCH_I', 'BATCH_II'], true) : $batch['training_pattern'] === 'REGULAR';
            if (!$patternAllowed) throw new CourseYearPlanException('COURSE_YEAR_INTAKE_MISMATCH', 'The admission calendar does not match the trade duration.');
            $intake = $plan['academic_intake_id'];
            if ($year === 1 && (int) $intake !== (int) $batch['academic_intake_id']) throw new CourseYearPlanException('COURSE_YEAR_INTAKE_MISMATCH', 'First Year must use the batch original admission intake.');
            if ($intake !== null) {
                $calendarQuery->execute([$intake]);
                $calendar = $calendarQuery->fetch(PDO::FETCH_ASSOC);
                if (!$calendar || (int) $calendar['session_year'] !== (int) $batch['session_year'] + $year - 1
                    || $calendar['training_pattern'] !== $batch['training_pattern']) {
                    throw new CourseYearPlanException('COURSE_YEAR_INTAKE_MISMATCH', 'Course Year must use its matching session and training pattern.');
                }
            }
            $start = $plan['training_start_date'];
            $end = $plan['expected_end_date'];
            if (($start === null) !== ($end === null) || ($start !== null && $end < $start)) throw new CourseYearPlanException('COURSE_YEAR_SEQUENCE_INVALID', 'Enter both training dates, with the end on or after the start.');
        }
        unset($plan);
        if ($required === 2 && $plans[0]['expected_end_date'] !== null && $plans[1]['training_start_date'] !== null
            && $plans[1]['training_start_date'] <= $plans[0]['expected_end_date']) {
            throw new CourseYearPlanException('COURSE_YEAR_SEQUENCE_INVALID', 'Second Year training must start after First Year training ends. First Year ends on the Academic Intake training period end, which must be the end of that course year (not of the two-year trade).');
        }
    }

    public static function recordHistory(PDO $db, array $before, array $after, string $source, string $reason, ?int $actor = null): void
    {
        self::requireTransaction($db);
        $query = $db->prepare('INSERT INTO batch_course_year_date_history
            (institute_id,batch_course_year_id,previous_academic_intake_id,new_academic_intake_id,
             previous_training_start_date,previous_expected_end_date,new_training_start_date,new_expected_end_date,
             previous_planning_status,new_planning_status,change_source,change_reason,changed_by)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $query->execute([$after['institute_id'],$after['id'],$before['academic_intake_id'],$after['academic_intake_id'],
            $before['training_start_date'],$before['expected_end_date'],$after['training_start_date'],$after['expected_end_date'],
            $before['planning_status'],$after['planning_status'],$source,$reason,$actor]);
    }

    public static function recordCreation(PDO $db, int $instituteId, int $batchId, int $actor): void
    {
        $query = $db->prepare('SELECT * FROM batch_course_years WHERE institute_id=? AND batch_id=? ORDER BY course_year');
        $query->execute([$instituteId,$batchId]);
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $plan) {
            $before = array_replace($plan, ['academic_intake_id'=>null,'training_start_date'=>null,'expected_end_date'=>null,'planning_status'=>'PLANNED']);
            self::recordHistory($db,$before,$plan,'AUTO_CREATE','Course-year plan created with original batch.',$actor);
        }
    }

    /** A null scope is reserved for an explicit upgrade/backfill. */
    public static function linkMissing(PDO $db, ?int $intakeId = null): int
    {
        self::requireTransaction($db);
        $query = $db->prepare('SELECT cy.id,cy.institute_id,cy.batch_id,target.id AS target_id
            FROM batch_course_years cy JOIN batches b ON b.id=cy.batch_id AND b.institute_id=cy.institute_id
            JOIN academic_intakes original ON original.id=b.academic_intake_id
            JOIN academic_sessions original_session ON original_session.id=original.academic_session_id
            JOIN academic_sessions target_session ON target_session.session_year=original_session.session_year+cy.course_year-1
            JOIN academic_intakes target ON target.academic_session_id=target_session.id AND target.training_pattern=original.training_pattern
            WHERE cy.academic_intake_id IS NULL' . ($intakeId === null ? '' : ' AND target.id=?') . ' ORDER BY cy.institute_id,cy.batch_id,cy.course_year');
        $query->execute($intakeId === null ? [] : [$intakeId]);
        $count = 0;
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $before = self::lockPlan($db,$row);
            if ($before['academic_intake_id'] !== null) continue;
            $after = array_replace($before, ['academic_intake_id'=>$row['target_id']]);
            self::validateBatch($db,(int)$row['institute_id'],(int)$row['batch_id'],$after);
            $db->prepare('UPDATE batch_course_years SET academic_intake_id=? WHERE id=? AND institute_id=?')->execute([$row['target_id'],$row['id'],$row['institute_id']]);
            self::recordHistory($db,$before,$after,'AUTO_LINK','Linked matching training calendar.');
            ++$count;
        }
        return $count;
    }

    public static function initializePending(PDO $db, int $intakeId): int
    {
        self::requireTransaction($db);
        $query = $db->prepare("SELECT cy.id,cy.institute_id,cy.batch_id FROM batch_course_years cy
            JOIN batches b ON b.id=cy.batch_id AND b.institute_id=cy.institute_id
            JOIN academic_intakes ai ON ai.id=cy.academic_intake_id
            WHERE ai.id=? AND cy.planning_status='PLANNED' AND cy.training_start_date IS NULL AND cy.expected_end_date IS NULL
            AND b.status IN ('PLANNED','ACTIVE') AND ai.status IN ('ACTIVE','COMPLETED')
            AND NOT EXISTS (SELECT 1 FROM batch_course_year_date_history h WHERE h.batch_course_year_id=cy.id AND h.institute_id=cy.institute_id AND h.change_source='MANUAL')
            ORDER BY cy.institute_id,cy.batch_id,cy.course_year");
        $query->execute([$intakeId]);
        $count = 0;
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $before = self::lockPlan($db,$row);
            $manual = $db->prepare("SELECT 1 FROM batch_course_year_date_history WHERE batch_course_year_id=? AND institute_id=? AND change_source='MANUAL' LIMIT 1 FOR UPDATE");
            $manual->execute([$row['id'],$row['institute_id']]);
            if ($before['training_start_date'] !== null || $before['expected_end_date'] !== null || $before['planning_status'] !== 'PLANNED'
                || !in_array($before['batch_status'], ['PLANNED','ACTIVE'], true) || $manual->fetchColumn()) continue;
            $calendar = $db->prepare("SELECT training_start_date,training_period_end_date FROM academic_intakes WHERE id=? AND status IN ('ACTIVE','COMPLETED')");
            $calendar->execute([$intakeId]);
            $dates = $calendar->fetch(PDO::FETCH_ASSOC);
            if (!$dates) continue;
            $after = array_replace($before, ['training_start_date'=>$dates['training_start_date'],'expected_end_date'=>$dates['training_period_end_date']]);
            self::validateBatch($db,(int)$row['institute_id'],(int)$row['batch_id'],$after);
            $db->prepare('UPDATE batch_course_years SET training_start_date=?,expected_end_date=? WHERE id=? AND institute_id=?')->execute([$after['training_start_date'],$after['expected_end_date'],$row['id'],$row['institute_id']]);
            self::recordHistory($db,$before,$after,'AUTO_DATES','Initialized pending dates from activated training calendar.');
            ++$count;
        }
        return $count;
    }

    private static function lockPlan(PDO $db, array $row): array
    {
        $lock = $db->prepare('SELECT status FROM batches WHERE institute_id=? AND id=? FOR UPDATE');
        $lock->execute([$row['institute_id'],$row['batch_id']]);
        $status = $lock->fetchColumn();
        $read = $db->prepare('SELECT * FROM batch_course_years WHERE id=? AND institute_id=? FOR UPDATE');
        $read->execute([$row['id'],$row['institute_id']]);
        return $read->fetch(PDO::FETCH_ASSOC) + ['batch_status'=>$status];
    }

    private static function requireTransaction(PDO $db): void
    {
        if (!$db->inTransaction()) throw new LogicException('Course-year changes require a transaction.');
    }
}
