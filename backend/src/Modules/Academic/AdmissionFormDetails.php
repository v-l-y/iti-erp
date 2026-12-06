<?php
declare(strict_types=1);

/** Institute admission evidence; checklist statuses never imply portal verification. */
final class AdmissionFormDetails
{
    public static function validate(mixed $input, array $student, string $admittedOn): ?array
    {
        if ($input === null) return null; // Older clients and records remain supported.
        if (!is_array($input) || array_is_list($input)) self::invalid('Admission form details must be an object.');
        $details = [];
        $text = ['permanent_locality'=>100,'correspondence_locality'=>100,'correspondence_address'=>255,'correspondence_district'=>100,'correspondence_state'=>100,'correspondence_pin'=>6,
            'qualifying_board'=>150,'qualifying_roll'=>50,'disability_certificate'=>100,'remarks'=>1000];
        foreach ($text as $key=>$max) {
            $value = $input[$key] ?? null;
            if ($value === null) continue;
            if (!is_string($value) || (Text::length(trim($value)) === false || Text::length(trim($value)) > $max)) self::invalid("Invalid {$key}.");
            $details[$key] = trim($value);
        }
        if (empty($details['permanent_locality'])) self::invalid('Enter the permanent village / city.');
        foreach (['same_address','declaration_confirmed','documents_checked'] as $key) {
            if (!is_bool($input[$key] ?? null)) self::invalid("Confirm {$key}.");
            $details[$key] = $input[$key];
        }
        if (!$details['declaration_confirmed'] || !$details['documents_checked']) self::invalid('Confirm the trainee declaration and original document check.');
        if (!$details['same_address']) {
            foreach (['correspondence_address','correspondence_locality','correspondence_district','correspondence_state'] as $key) if (empty($details[$key])) self::invalid('Complete the correspondence address.');
            if (!preg_match('/^[1-9][0-9]{5}$/D', $details['correspondence_pin'] ?? '')) self::invalid('Enter a valid correspondence PIN code.');
        } else foreach (['correspondence_address','correspondence_locality','correspondence_district','correspondence_state','correspondence_pin'] as $key) unset($details[$key]);
        $exam = $input['qualifying_examination'] ?? null;
        $ranks = ['8TH'=>1,'10TH'=>2,'12TH'=>3,'DIPLOMA'=>4,'GRADUATE_AND_ABOVE'=>5];
        if (!in_array($exam, ['8TH','10TH','12TH'], true) || ($ranks[$student['highest_qualification'] ?? ''] ?? 0) < $ranks[$exam]) self::invalid('Choose a qualifying examination consistent with highest qualification.');
        $details['qualifying_examination'] = $exam;
        if ($exam !== '8TH') {
            if (!in_array($input['tenth_subject_basis'] ?? null, ['SCIENCE_MATHEMATICS','SAME_SECTOR_VOCATIONAL','NEITHER'], true)) self::invalid('Choose qualifying subjects.');
            $details['tenth_subject_basis'] = $input['tenth_subject_basis'];
        }
        if (empty($details['qualifying_board']) || empty($details['qualifying_roll'])) self::invalid('Enter the qualifying board and roll number.');
        $year = $input['qualifying_year'] ?? null;
        if (!is_int($year) || $year <= (int)substr($student['date_of_birth'],0,4) || $year > (int)substr($admittedOn,0,4)) self::invalid('Enter a valid qualifying passing year.');
        $details['qualifying_year'] = $year;
        $obtained = $input['obtained_marks'] ?? null; $total = $input['total_marks'] ?? null;
        if ($obtained !== null || $total !== null) {
            if ((!is_int($obtained) && !is_float($obtained)) || (!is_int($total) && !is_float($total)) || $total <= 0 || $obtained < 0 || $obtained > $total) self::invalid('Enter valid obtained and total marks together.');
            $details['obtained_marks'] = $obtained; $details['total_marks'] = $total;
        }
        foreach (['document_qualification','document_dob','document_photo','document_category','document_disability'] as $key) {
            if ($key === 'document_disability' && !$student['has_disability']) continue;
            if ($key === 'document_category' && $student['category'] === 'GENERAL' && !$student['economically_weaker_section']) continue;
            $allowed = $key === 'document_photo' ? ['PENDING','AVAILABLE'] : ['PENDING','VERIFIED'];
            if (!in_array($input[$key] ?? null, $allowed, true)) self::invalid("Choose the status for {$key}.");
            $details[$key] = $input[$key];
        }
        if ($student['has_disability']) {
            if (isset($input['disability_percentage'])) {
                $percent = $input['disability_percentage'];
                if ((!is_int($percent) && !is_float($percent)) || $percent < 0 || $percent > 100) self::invalid('Disability percentage must be between 0 and 100.');
                $details['disability_percentage'] = $percent;
            }
        } else unset($details['disability_certificate']);
        return $details;
    }

    private static function invalid(string $message): never
    {
        ApiResponse::error('VALIDATION_FAILED', $message, 422);
    }
}
