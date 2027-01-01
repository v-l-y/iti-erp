<?php
declare(strict_types=1);

// DGT order dated 16.12.2026 fixes 08.01.2027 for CTS 2026-27 trainee verification. The other columns record
// official observations that the existing portal status did not carry: why DET/SIDH returned a record, its
// late fee per trainee, and how and when SIDH verification produced the PRN. Historical rows stay NULL.
return static function (PDO $db): void {
    $db->exec('ALTER TABLE academic_sessions ADD COLUMN verification_end_date DATE NULL AFTER latest_birth_date');

    $db->exec("ALTER TABLE admissions
        ADD COLUMN portal_return_reason ENUM('ERROR_LOG','SEAT_MATRIX_MISMATCH','MOBILE_NUMBER','OTHER') NULL AFTER portal_return_stage,
        ADD COLUMN portal_api_fine_per_trainee DECIMAL(10,2) NULL AFTER portal_return_reason,
        ADD COLUMN verification_mode ENUM('AADHAAR_EKYC','NODAL_ITI') NULL AFTER prn,
        ADD COLUMN prn_generated_on DATE NULL AFTER verification_mode,
        ADD CONSTRAINT chk_admission_portal_return_details CHECK
            (portal_status = 'SENT_BACK'
             OR (portal_return_reason IS NULL AND portal_api_fine_per_trainee IS NULL)),
        ADD CONSTRAINT chk_admission_portal_fine_nonnegative CHECK
            (portal_api_fine_per_trainee IS NULL OR portal_api_fine_per_trainee >= 0),
        ADD CONSTRAINT chk_admission_portal_verification_details CHECK
            (portal_status = 'SIDH_VERIFIED'
             OR (verification_mode IS NULL AND prn_generated_on IS NULL))");

    $db->exec("ALTER TABLE admission_portal_history
        ADD COLUMN return_reason ENUM('ERROR_LOG','SEAT_MATRIX_MISMATCH','MOBILE_NUMBER','OTHER') NULL AFTER return_stage,
        ADD COLUMN api_fine_per_trainee DECIMAL(10,2) NULL AFTER return_reason,
        ADD COLUMN verification_mode ENUM('AADHAAR_EKYC','NODAL_ITI') NULL AFTER prn,
        ADD COLUMN prn_generated_on DATE NULL AFTER verification_mode,
        ADD CONSTRAINT chk_admission_portal_history_return_details CHECK
            (portal_status = 'SENT_BACK'
             OR (return_reason IS NULL AND api_fine_per_trainee IS NULL)),
        ADD CONSTRAINT chk_admission_portal_history_fine_nonnegative CHECK
            (api_fine_per_trainee IS NULL OR api_fine_per_trainee >= 0),
        ADD CONSTRAINT chk_admission_portal_history_verification_details CHECK
            (portal_status = 'SIDH_VERIFIED'
             OR (verification_mode IS NULL AND prn_generated_on IS NULL))");

    $set = $db->prepare('UPDATE academic_sessions SET verification_end_date = ? WHERE session_year = ? AND verification_end_date IS NULL');
    $set->execute(['2027-01-08', 2026]);
};
