<?php
declare(strict_types=1);

/** Trade, age, date and session eligibility, and when the Principal's certificate check is needed again. */
final class AdmissionEligibility
{
    /**
     * DGT trade curriculum: "Entry Qualification" (8th or 10th pass, some trades with Science and Mathematics)
     * and "Minimum Age ... as on first day of academic session" (the intake's training start date).
     * The syllabus wording is shown to users; the check uses the internal qualification-level code recorded with it.
     * An optional maximum age (NULL = no upper limit) is applied on the same date when one is recorded.
     * $subjectMarksMissing: 10th records entered with marks but without the Science and Mathematics marks.
     */
    public static function requireTradeEntry(array $trade, array $student, ?array $eligibility = null, bool $resultsRequired = false, array $subjectMarksMissing = []): void
    {
        if ($trade['entry_qualification'] === null || $trade['entry_qualification_level'] === null
            || $trade['entry_subject_rule'] === null || $trade['minimum_age_years'] === null) {
            ApiResponse::error('TRADE_ENTRY_RULES_MISSING',
                "Record the DGT entry qualification and minimum age for {$trade['trade_name']} (global-master.php trade entry) before admitting trainees.", 422);
        }
        // The qualification named for trade eligibility is checked against the trade master; admissions recorded
        // before the final form (no eligibility record) are checked on the highest qualification only.
        $level = $eligibility['qualification_level'] ?? $student['highest_qualification'] ?? '';
        $rank = AdmissionQualifications::QUALIFICATION_RANK[$level] ?? 0;
        if ($level === 'OTHER') {
            // Its level is not known to the ERP: it counts only as an equivalent, which the Principal checks on approval.
            if ($eligibility['subject_basis'] !== 'EQUIVALENT') {
                $text = 'An Other qualification counts for trade eligibility only as an equivalent qualification, with the basis of its equivalence.';
                ApiResponse::error('TRADE_QUALIFICATION_NOT_MET', $text, 422, ['fields' => ['eligibility_qualification' => $text]]);
            }
            // SIDH gets the level recorded as the highest qualification, so that one has to meet the trade.
            $highest = $student['highest_qualification'] ?? null;
            if ($highest !== null && AdmissionQualifications::QUALIFICATION_RANK[$highest] < AdmissionQualifications::QUALIFICATION_RANK[$trade['entry_qualification_level']]) {
                ApiResponse::error('TRADE_QUALIFICATION_NOT_MET', "{$trade['trade_name']} entry qualification: {$trade['entry_qualification']}", 422,
                    ['fields' => ['highest_qualification' => "Needs {$trade['entry_qualification']}"]]);
            }
        } elseif ($rank < AdmissionQualifications::QUALIFICATION_RANK[$trade['entry_qualification_level']]) {
            ApiResponse::error('TRADE_QUALIFICATION_NOT_MET', "{$trade['trade_name']} entry qualification: {$trade['entry_qualification']}", 422,
                ['fields' => ['eligibility_qualification' => "Needs {$trade['entry_qualification']}"]]);
        }
        // 12th and Diploma share a rank for ordering only: a Diploma counts for a 12th-entry trade
        // only when the trainee's record is the equivalent qualification route.
        if ($level === 'DIPLOMA' && $trade['entry_qualification_level'] === '12TH'
            && ($eligibility['subject_basis'] ?? null) !== 'EQUIVALENT') {
            $text = "A Diploma is accepted for {$trade['trade_name']} (a 12th-entry trade) only as an equivalent qualification.";
            ApiResponse::error('TRADE_QUALIFICATION_NOT_MET', $text, 422,
                ['fields' => ['eligibility_qualification' => $text]]);
        }
        if ($subjectMarksMissing !== [] && $trade['entry_subject_rule'] === 'SCIENCE_MATHEMATICS') {
            ApiResponse::error('SUBJECT_MARKS_REQUIRED', 'Enter the Science and Mathematics marks of the 10th.', 422,
                ['fields' => ['qualifications' => 'Enter the Science and Mathematics marks of the 10th.']]);
        }
        // A Science-and-Mathematics record counts only with both subjects passed. A result not recorded (an application
        // saved before it was stored) is refused on a new or edited application, not at approval.
        if ($eligibility !== null && $trade['entry_subject_rule'] === 'SCIENCE_MATHEMATICS' && $eligibility['subject_basis'] === 'SCIENCE_MATHEMATICS') {
            $results = ['Mathematics' => $eligibility['mathematics_passed'] ?? null, 'Science' => $eligibility['science_passed'] ?? null];
            $failed = array_keys(array_filter($results, static fn($v) => $v !== null && !(int) $v));
            if ($failed !== []) {
                $text = "{$trade['trade_name']} needs Science and Mathematics passed; " . implode(' and ', $failed) . ' not passed in this qualification.';
                ApiResponse::error('TRADE_SUBJECTS_NOT_MET', $text, 422, ['fields' => ['eligibility_qualification' => $text]]);
            }
            if ($resultsRequired && $eligibility['result_type'] !== 'APPEARING' && in_array(null, $results, true)) {
                ApiResponse::error('TRADE_SUBJECTS_NOT_MET', 'Say whether Mathematics and Science were passed.', 422,
                    ['fields' => ['qualifications' => 'Say whether Mathematics and Science were passed.']]);
            }
        }
        // Trade syllabus entry qualification, e.g. Electrician: "10th class examination passed with Science and
        // Mathematics or with vocational subject in same sector or its equivalent."
        if ($eligibility !== null && $trade['entry_subject_rule'] === 'SCIENCE_MATHEMATICS'
            && !in_array($eligibility['subject_basis'], ['SCIENCE_MATHEMATICS', 'VOCATIONAL_SAME_SECTOR', 'EQUIVALENT'], true)) {
            ApiResponse::error('TRADE_SUBJECTS_NOT_MET', "{$trade['trade_name']} entry qualification: {$trade['entry_qualification']} {$trade['entry_subjects']}", 422,
                ['fields' => ['eligibility_qualification' => 'This trade needs Science and Mathematics, a vocational subject in the same sector, or an equivalent qualification.']]);
        }
        $start = new DateTimeImmutable($trade['training_start_date']);
        $years = (int) $trade['minimum_age_years'];
        $latestBirth = $start->modify("-{$years} years")->format('Y-m-d');
        if ($student['date_of_birth'] > $latestBirth) {
            ApiResponse::error('TRADE_MINIMUM_AGE_NOT_MET',
                "{$trade['trade_name']} requires a minimum age of {$years} years on the session start date " . DateValue::display($trade['training_start_date']) . '.', 422);
        }
        if ($trade['maximum_age_years'] !== null) {
            $maximum = (int) $trade['maximum_age_years'];
            // Older than the maximum: the (maximum + 1)th birthday falls on or before the session start date.
            $tooOldBirth = $start->modify('-' . ($maximum + 1) . ' years')->format('Y-m-d');
            if ($student['date_of_birth'] <= $tooOldBirth) {
                ApiResponse::error('TRADE_MAXIMUM_AGE_EXCEEDED',
                    "{$trade['trade_name']} allows a maximum age of {$maximum} years on the session start date " . DateValue::display($trade['training_start_date']) . '.', 422);
            }
        }
    }

    public static function requireAdmissionDate(array $intake, string $admittedOn, string $today): void
    {
        if ($admittedOn > $today) {
            ApiResponse::error('INVALID_ADMISSION_DATE', 'Admission date cannot be in the future.', 422);
        }
        if ($intake['admission_start_date'] !== null && $admittedOn < $intake['admission_start_date']) {
            ApiResponse::error('INVALID_ADMISSION_DATE', 'Admission date cannot precede the intake opening date.', 422);
        }
        // Without an opening date this still stops a wrong year: no admission of a session is before its own year.
        if ($admittedOn < $intake['dgt_session'] . '-01-01') {
            ApiResponse::error('INVALID_ADMISSION_DATE', "Admission date cannot be before {$intake['dgt_session']}, the year of the batch's session.", 422);
        }
        // DGT admission calendar: no admission after the notified last date. Extensions are
        // recorded by amending the intake dates (with the order reference), not per trainee.
        if ($admittedOn > $intake['admission_end_date']) {
            ApiResponse::error('INVALID_ADMISSION_DATE', 'Admission date is after the intake closing date (' . $intake['admission_end_date'] . ').', 422);
        }
    }

    /** The submitted code is not stored, so it is compared with the batch's session only when an application is saved. */
    public static function requireSessionCode(string $sessionCode, string $expectedCode): void
    {
        if ($sessionCode !== $expectedCode) {
            ApiResponse::error('DGT_SESSION_ELIGIBILITY_FAILED', 'Session code must match the selected batch academic session.', 422);
        }
    }

    /**
     * SIDH upload checklist for the session (DGT CTS calendar 2026, Annexure-II): row 6 "Trainee Age should be
     * greater than 14 years as on 2026-08-17". The 2025 value comes from the CTS 2025 calendar checklist.
     */
    public static function requireSessionAge(int $year, string $birthDate): void
    {
        // Signed rule RCARD-03 (22-Dec-2026): minimum 14 completed years is inclusive on the
        // session cut-off date. A trainee whose 14th birthday falls on the cut-off is eligible;
        // only a later birth date fails the SIDH session-age gate.
        $cutoff = [2025 => '2011-09-01', 2026 => '2012-08-17'][$year] ?? null;
        if ($cutoff !== null) {
            if ($birthDate > $cutoff) {
                ApiResponse::error('DGT_SESSION_ELIGIBILITY_FAILED',
                    "CTS Session {$year} requires a birth date on or before {$cutoff} (at least 14 completed years on the cut-off date).", 422);
            }
        }
        // Minimum age for every session is the trade's DGT minimum age on the session start date (requireTradeEntry).
    }

    public static function eligibilityRecord(array $admission): array
    {
        foreach ($admission['qualifications'] as $record) {
            if ($record['qualification_level'] === $admission['eligibility_qualification']) return $record;
        }
        throw new LogicException('Eligibility qualification is validated to be one of the records.');
    }

    /**
     * A vocational subject or equivalent qualification is accepted only after the Principal has checked it
     * against the original certificate. Approved edits re-check the trade-entry rules, so they must also
     * come back through this check when the basis of eligibility changes.
     */
    public static function eligibilityNeedsVerification(array $eligibility, string $entrySubjectRule): bool
    {
        $basis = $eligibility['subject_basis'] ?? null;
        return ($eligibility['qualification_level'] ?? null) === 'OTHER'
            || $basis === 'EQUIVALENT'
            || ($entrySubjectRule === 'SCIENCE_MATHEMATICS' && $basis === 'VOCATIONAL_SAME_SECTOR');
    }

    /**
     * The facts of the eligibility record that the Principal's certificate check covered: the basis of
     * equivalence plus the certificate / examination that was checked. Correcting any of them is a
     * different certificate, so it needs the check again.
     */
    public static function eligibilityVerificationSignature(array $eligibility): string
    {
        return implode("\x1F", [
            (string) ($eligibility['qualification_level'] ?? ''),
            (string) ($eligibility['qualification_name'] ?? ''),
            (string) ($eligibility['subject_basis'] ?? ''),
            (string) ($eligibility['equivalence_basis'] ?? ''),
            (string) ($eligibility['vocational_subject'] ?? ''),
            (string) ($eligibility['vocational_sector'] ?? ''),
            (string) ($eligibility['board_university'] ?? ''),
            (string) ($eligibility['institution_name'] ?? ''),
            (string) ($eligibility['passing_year'] ?? ''),
            (string) ($eligibility['roll_code'] ?? ''),
            (string) ($eligibility['roll_number'] ?? ''),
            (string) ($eligibility['certificate_number'] ?? ''),
        ]);
    }
}
