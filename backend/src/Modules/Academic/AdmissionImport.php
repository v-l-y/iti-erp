<?php
declare(strict_types=1);

final class AdmissionImport
{
    public const FIELDS = ['full_name','father_guardian_name','mother_name','mobile_number','uid_number',
        'date_of_birth','gender','email','category','highest_qualification','has_disability','pwd_category',
        'economically_weaker_section','trade_name','unit_number','shift_number','state_registration_number',
        'dgt_session_code','admitted_on','recorded_admission_reference','trainee_type','is_dual_mode',
        'undertaking_received','source_review_confirmed'];

    public static function install(PDO $db): void
    {
        $schema = file_get_contents(__DIR__ . '/../../../database/schema.sql');
        if (!preg_match('/CREATE TABLE admission_import_rows \(.*?\) ENGINE=InnoDB.*?;/s', $schema, $match)) {
            throw new RuntimeException('Import schema definition missing.');
        }
        $db->exec(str_replace('CREATE TABLE admission_import_rows', 'CREATE TABLE IF NOT EXISTS admission_import_rows', $match[0]));
    }

    public static function normalise(array $details): array
    {
        $result = array_fill_keys(self::FIELDS, null);
        foreach (array_intersect_key($details, $result) as $key => $value) {
            $result[$key] = is_string($value) ? (trim($value) === '' ? null : trim($value)) : $value;
        }
        foreach (['unit_number','shift_number'] as $key) if ($result[$key] !== null) $result[$key] = (int) $result[$key];
        return $result;
    }

    public static function ingest(PDO $db, int $instituteId, int $intakeId, int $actorId, string $sourceKey, array $rows): array
    {
        if (!$rows || count($rows) > 1000 || !preg_match('/^[A-Za-z0-9_-]{1,100}$/D',$sourceKey)) throw new InvalidArgumentException('Invalid source import.');
        $seen = []; $inserted = 0; $existing = 0;
        $db->beginTransaction();
        try {
            // Serialize one source import within the institute, including idempotent retries.
            $lock = $db->prepare('SELECT id FROM institutes WHERE id = ? FOR UPDATE'); $lock->execute([$instituteId]);
            if (!$lock->fetchColumn()) throw new RuntimeException('Institute not found.');
            foreach ($rows as $row) {
                $number = filter_var($row['source_row_number'] ?? null,FILTER_VALIDATE_INT);
                if (!$number || $number < 1 || $number > 65535 || isset($seen[$number])) throw new InvalidArgumentException('Invalid or repeated source row number.');
                $seen[$number] = true;
                $details = self::normalise($row['details_data'] ?? []);
                if (self::errors($details)) throw new InvalidArgumentException('Invalid supplied values in source row ' . $number);
                $source = json_encode($row['source_data'],JSON_THROW_ON_ERROR);
                $find = $db->prepare('SELECT source_data FROM admission_import_rows WHERE institute_id = ? AND academic_intake_id = ? AND source_key = ? AND source_row_number = ?');
                $find->execute([$instituteId,$intakeId,$sourceKey,$number]);
                $saved = $find->fetchColumn();
                if ($saved !== false) {
                    if (json_decode($saved,true) !== $row['source_data']) throw new RuntimeException('Source row conflict: ' . $number);
                    $existing++; continue;
                }
                $insert = $db->prepare('INSERT INTO admission_import_rows(institute_id,academic_intake_id,source_key,source_row_number,source_reference,source_library_file_id,source_data,details_data,created_by,updated_by) VALUES(?,?,?,?,?,?,?,?,?,?)');
                $insert->execute([$instituteId,$intakeId,$sourceKey,$number,$row['source_reference'],$row['source_library_file_id'] ?? null,$source,json_encode($details,JSON_THROW_ON_ERROR),$actorId,$actorId]);
                $inserted++;
            }
            if ($inserted > 0) (new AuditLogger($db))->record($actorId,null,$instituteId,'ADMISSION_SOURCE_IMPORTED','SUCCESS');
            $db->commit();
        } catch (Throwable $error) { if ($db->inTransaction()) $db->rollBack(); throw $error; }
        return ['inserted'=>$inserted,'existing'=>$existing,'total'=>count($rows)];
    }

    public static function errors(array $details): array
    {
        $rules = [];
        foreach (self::FIELDS as $field) $rules[$field] = ['max' => 191];
        foreach (['full_name','father_guardian_name','mother_name'] as $field) $rules[$field] = ['max' => 99];
        $rules['email'] = ['max' => 254, 'email' => true];
        $rules['mobile_number'] = ['pattern' => '/^[6-9][0-9]{9}$/D'];
        $rules['uid_number'] = ['pattern' => '/^[1-9][0-9]{11}$/D'];
        foreach (['date_of_birth','admitted_on'] as $field) $rules[$field] = ['date' => true];
        $rules['unit_number'] = ['type'=>'integer','min'=>1,'max'=>40];
        $rules['shift_number'] = ['type'=>'integer','min'=>1,'max'=>8];
        $rules['state_registration_number'] = ['max'=>30,'pattern'=>'/^[A-Za-z0-9]+$/D'];
        $rules['dgt_session_code'] = ['max'=>15];
        $rules['gender'] = ['values'=>['MALE','FEMALE','OTHERS']];
        $rules['category'] = ['values'=>['GENERAL','OBC','SC','ST','EBC','BC']];
        $rules['highest_qualification'] = ['values'=>['8TH','10TH','12TH','DIPLOMA','GRADUATE_AND_ABOVE']];
        $rules['trainee_type'] = ['values'=>['PRIVATE','TRAINEE']];
        foreach (['has_disability','economically_weaker_section','is_dual_mode','undertaking_received','source_review_confirmed'] as $field) {
            $rules[$field] = ['values'=>['Yes','No']];
        }
        return ApiValidator::errors($details, $rules);
    }

    public static function missing(array $details): array
    {
        $optional = ['uid_number','pwd_category','recorded_admission_reference'];
        $missing = [];
        foreach (array_diff(self::FIELDS, $optional) as $key) if (!isset($details[$key]) || $details[$key] === '') $missing[] = $key;
        if (($details['undertaking_received'] ?? null) !== 'Yes') $missing[] = 'signed_undertaking_confirmation';
        if (($details['source_review_confirmed'] ?? null) !== 'Yes') $missing[] = 'source_transcription_review';
        return array_values(array_unique($missing));
    }
}
