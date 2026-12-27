<?php
declare(strict_types=1);

/** Checks against the database shared by batches, applications and reviews: free ITSU, vacant seat, open batch and ITICAT roll. */
final class AdmissionChecks
{
    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * Serialize occupancy checks on the physical unit/shift. Unknown year dates reserve it conservatively.
     * The other batches are read without a lock: every change to a batch or its course years holds the ITSU row too, and
     * locking them here deadlocks with an admission to one of those batches that is already waiting for the ITSU row.
     */
    public function requireFreeItsu(int $instituteId, int $batchId): void
    {
        $lock = $this->db->prepare('SELECT g.id FROM itsu_register g JOIN batches b ON b.itsu_register_id=g.id AND b.institute_id=g.institute_id WHERE b.id=? AND b.institute_id=? FOR UPDATE');
        $lock->execute([$batchId,$instituteId]);
        $itsuId = $lock->fetchColumn();
        $query = $this->db->prepare("SELECT other.id FROM batches candidate
            JOIN academic_intakes ci ON ci.id=candidate.academic_intake_id
            JOIN batch_course_years cp ON cp.batch_id=candidate.id AND cp.institute_id=candidate.institute_id
            JOIN batches other ON other.institute_id=candidate.institute_id AND other.itsu_register_id=candidate.itsu_register_id AND other.id<>candidate.id AND other.status IN ('PLANNED','ACTIVE')
            JOIN academic_intakes oi ON oi.id=other.academic_intake_id
            JOIN batch_course_years op ON op.batch_id=other.id AND op.institute_id=other.institute_id
            WHERE candidate.id=? AND candidate.institute_id=? AND candidate.status IN ('PLANNED','ACTIVE')
              AND COALESCE(cp.training_start_date,ci.training_start_date)<=COALESCE(op.expected_end_date,'9999-12-31')
              AND COALESCE(op.training_start_date,oi.training_start_date)<=COALESCE(cp.expected_end_date,'9999-12-31') LIMIT 1");
        $query->execute([$batchId,$instituteId]);
        if ($query->fetchColumn()) ApiResponse::error('ITSU_OCCUPIED','This ITSU has an overlapping batch. Use another unit/shift or resolve its course-year dates.',409);
    }

    /**
     * DGT CTS Training Calendar Session 2026 (File DGT-MIS011/1/2026-O/o DIR (TC) [77713], 08.05.2026),
     * Annexure-II row 14: shifts 1,2,3 for 1-/2-year trades and 6-month session I; 6,7,8 for 6-month session II.
     */
    public static function requireIntakeShift(string $pattern, int $shift): void
    {
        $allowed = $pattern === 'BATCH_II' ? [6, 7, 8] : [1, 2, 3];
        if (!in_array($shift, $allowed, true)) {
            ApiResponse::error('INVALID_INTAKE_SHIFT', 'This intake requires shift ' . implode(', ', $allowed) . '.', 422);
        }
    }

    public const ENDED_WITHOUT_COMPLETION = ['WITHDRAWN', 'CANCELLED'];

    public function occupiedSeatCount(int $instituteId, int $batchId): int
    {
        $count = $this->db->prepare(
            'SELECT COUNT(*) FROM admissions a WHERE a.institute_id = ? AND a.batch_id = ? AND ' . SeatRule::occupiedSql('a')
        );
        $count->execute([$instituteId, $batchId]);
        return (int) $count->fetchColumn();
    }

    /** Refuses a full batch; says when seats are still held by trainees who left after the closing date. */
    public function requireVacantSeat(int $instituteId, int $batchId, array $batch): void
    {
        if ($this->occupiedSeatCount($instituteId, $batchId) < (int) $batch['seat_capacity']) return;
        $held = $this->db->prepare(
            "SELECT COUNT(*) FROM admissions a
             JOIN enrollments e ON e.institute_id = a.institute_id AND e.admission_id = a.id
             WHERE a.institute_id = ? AND a.batch_id = ? AND e.status IN ('WITHDRAWN','CANCELLED') AND " . SeatRule::occupiedSql('a')
        );
        $held->execute([$instituteId, $batchId]);
        $heldCount = (int) $held->fetchColumn();
        ApiResponse::error('SEAT_CAPACITY_REACHED', 'All seats for this batch have been filled.' . ($heldCount === 0 ? ''
            : " Seats kept by trainees withdrawn or cancelled after admissions closed on "
                . DateValue::display($batch['admission_end_date']) . ": {$heldCount}."), 409);
    }

    /**
     * @param list<string> $uidLookupHashes every lookup-hash version that matches the submitted Aadhaar;
     *        empty when the submission does not state an Aadhaar number
     */
    public static function traineeDetailsMatch(array $submitted, array $stored, array $uidLookupHashes = []): bool
    {
        return self::differentTraineeDetails($submitted, $stored, $uidLookupHashes) === [];
    }

    /** @return list<string> the submitted fields whose value is not the stored one */
    public static function differentTraineeDetails(array $submitted, array $stored, array $uidLookupHashes = []): array
    {
        $different = [];
        foreach ($submitted as $field => $value) {
            // The Aadhaar ciphertext differs on every encryption; its keyed hash is compared instead.
            if ($field === 'uid_cipher') continue;
            if ($field === 'bank_account_cipher') {
                if (!BankAccountVault::same($value, $stored[$field] ?? null)) $different[] = $field;
                continue;
            }
            // Admission-level values carried with the student details (quota applied) are not trainee columns.
            if (!array_key_exists($field, $stored)) continue;
            // The stored hash may be from an older key version than the submitted (current) one.
            if ($field === 'uid_hash' && $uidLookupHashes !== []) {
                if (!in_array((string) ($stored['uid_hash'] ?? ''), $uidLookupHashes, true)) $different[] = $field;
                continue;
            }
            if (is_bool($value) ? (int) $value !== (int) $stored[$field]
                : (string) ($value ?? '') !== (string) ($stored[$field] ?? '')) {
                $different[] = $field;
            }
        }
        return $different;
    }

    public function lockAdmissionBatch(int $instituteId, int $batchId): array
    {
        $batch = $this->db->prepare(
            "SELECT t.unit_strength AS seat_capacity,
                    u.affiliation_order_number,
                    b.academic_intake_id, t.trade_name, u.unit_number,
                    acs.session_year AS dgt_session, acs.session_code AS dgt_session_code, ai.training_pattern,
                    ai.admission_start_date, ai.admission_end_date, ai.training_start_date, g.is_dst_affiliated, s.shift_number,
                    t.entry_qualification, t.entry_subjects, t.minimum_age_years, t.maximum_age_years, t.entry_qualification_level, t.entry_subject_rule
             FROM batches b
             JOIN academic_intakes ai ON ai.id = b.academic_intake_id
             JOIN academic_sessions acs ON acs.id = ai.academic_session_id
             JOIN itsu_register g ON g.id = b.itsu_register_id AND g.institute_id = b.institute_id
             JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
             JOIN cts_trades t ON t.id = u.cts_trade_id
             JOIN shifts s ON s.id = g.shift_id
             WHERE b.id = ? AND b.institute_id = ? AND b.status = 'ACTIVE' AND ai.status = 'ACTIVE'
               AND g.status = 'ACTIVE' AND u.status = 'ACTIVE' AND u.affiliation_status = 'AFFILIATED'
                   AND TRIM(COALESCE(u.affiliation_order_number, '')) <> ''
               AND t.status = 'ACTIVE' AND s.status = 'ACTIVE' FOR UPDATE"
        );
        $batch->execute([$batchId, $instituteId]);
        $row = $batch->fetch();
        if (!$row) {
            ApiResponse::error('BATCH_NOT_READY', 'Select an active batch, intake and affiliated ITSU in this institute.', 422);
        }
        self::requireIntakeShift($row['training_pattern'], (int) $row['shift_number']);
        if (trim((string) $row['affiliation_order_number']) === '') {
            ApiResponse::error('AFFILIATION_REQUIRED', 'Confirm the trade-unit affiliation order before admitting trainees.', 422);
        }
        $this->requireFreeItsu($instituteId, $batchId);
        return $row;
    }

    /**
     * First lock for every admission write that can touch an enrollment or student. This is deliberately the
     * same batches/ITSU row pair used by course-year date edits and new-admission capture, so admission review,
     * resubmission, portal confirmation and re-admission requests serialize on one common row before touching
     * admission, student or enrollment rows. It imposes no active-status rule; callers keep their own checks.
     */
    public function lockAdmissionBatchRow(int $instituteId, int $batchId): void
    {
        $lock = $this->db->prepare(
            'SELECT b.id FROM batches b
             JOIN itsu_register g ON g.id = b.itsu_register_id AND g.institute_id = b.institute_id
             WHERE b.id = ? AND b.institute_id = ? FOR UPDATE'
        );
        $lock->execute([$batchId, $instituteId]);
        if (!$lock->fetchColumn()) {
            ApiResponse::error('BATCH_NOT_FOUND', 'Batch was not found in this institute.', 404);
        }
    }

    /** One ITICAT roll number belongs to one open or approved admission in the institute. */
    public function requireFreeIticatRoll(int $instituteId, ?string $roll, ?int $exceptAdmissionId): void
    {
        if ($roll === null) return;
        $query = $this->db->prepare(
            "SELECT 1 FROM admissions WHERE institute_id = ? AND iticat_roll_number = ? AND id <> ?
               AND iticat_roll_released = FALSE
               AND admission_status IN ('PENDING','CORRECTION_REQUIRED','APPROVED') LIMIT 1"
        );
        $query->execute([$instituteId, $roll, $exceptAdmissionId ?? 0]);
        if ($query->fetchColumn()) {
            ApiResponse::error('ITICAT_ROLL_IN_USE', 'This ITICAT roll number is already on another admission of this institute.', 409,
                ['fields' => ['iticat_roll_number' => 'Already used on another admission.']]);
        }
    }

    /**
     * Names the conflicting value. DGT CTS calendar 2026 para 6.1(b)/6.2(b): each trainee needs a unique
     * mobile number and email for the SIDH account, and the SRN is unique per trainee.
     */
    public static function duplicateError(PDOException $error): never
    {
        $message = $error->getMessage();
        foreach ([
            'uq_student_mobile' => ['MOBILE_IN_USE', 'mobile_number', 'This mobile number is already registered for another trainee. SIDH needs a unique mobile number per trainee.'],
            'uq_student_email' => ['EMAIL_IN_USE', 'email', 'This email address is already registered for another trainee. SIDH needs a unique email per trainee.'],
            'uq_student_uid' => ['UID_IN_USE', 'uid_number', 'This Aadhaar number is already recorded for a trainee in this institute.'],
            'uq_student_apaar' => ['APAAR_IN_USE', 'apaar_id', 'This APAAR ID is already recorded for another trainee in this institute.'],
            'uq_admission_srn' => ['SRN_IN_USE', 'state_registration_number', 'This State Registration Number is already recorded on another admission.'],
            'uq_admission_active_iticat_roll' => ['ITICAT_ROLL_IN_USE', 'iticat_roll_number', 'This ITICAT roll number is already on another admission of this institute.'],
        ] as $key => [$code, $field, $text]) {
            if (str_contains($message, $key)) {
                ApiResponse::error($code, $text, 409, ['fields' => [$field => $text]]);
            }
        }
        ApiResponse::error('ADMISSION_DUPLICATE', 'A student or registration value already exists.', 409);
    }
}
