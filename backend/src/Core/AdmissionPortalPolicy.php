<?php
declare(strict_types=1);

/**
 * Shared SIDH/DET portal observation rules for the API and the trusted sync command.
 *
 * Both entry points must lock the admission row before calling decide() and hold that lock until
 * the resulting values are written with the admission_portal_history row in the same transaction.
 */
final class AdmissionPortalPolicy
{
    /** Portal statuses staff or the sync may record (NOT_TRACKED is the initial local value only). */
    public const ACCEPTED_STATUSES = ['SENT_BACK', 'MIGRATED', 'SIDH_VERIFIED'];
    public const OPEN_ADMISSION_STATUSES = ['PENDING', 'CORRECTION_REQUIRED', 'APPROVED'];
    public const REQUIRES_SRN = ['MIGRATED', 'SIDH_VERIFIED'];
    public const REQUIRES_UNDERTAKINGS = ['MIGRATED', 'SIDH_VERIFIED'];

    /**
     * Resolve an observed portal status against the locked local admission.
     *
     * @param array{admission_status:string,portal_status:string,verification_status?:string,prn?:?string,
     *     state_registration_number?:?string,email?:?string,admission_source?:?string,
     *     admission_undertaking?:int|bool|string,anti_ragging_undertaking?:int|bool|string} $current
     * @param array{portal_status:string,prn?:?string,state_registration_number?:?string} $incoming
     * @return array{ok:true,verification_status:string,prn:?string,state_registration_number:?string}
     *     |array{ok:false,code:string,message:string,status:int,fields:array<string,string>}
     */
    public static function decide(array $current, array $incoming): array
    {
        $status = (string) ($incoming['portal_status'] ?? '');
        if (!in_array($status, self::ACCEPTED_STATUSES, true)) {
            return self::error('VALIDATION_FAILED', 'Choose SENT_BACK, MIGRATED or SIDH_VERIFIED.', 422);
        }
        $admissionStatus = (string) ($current['admission_status'] ?? '');
        $portalStatus = (string) ($current['portal_status'] ?? 'NOT_TRACKED');

        // Leaving SIDH_VERIFIED is never allowed; mirrored local decisions keep their own states.
        if (!in_array($admissionStatus, self::OPEN_ADMISSION_STATUSES, true)
            || ($portalStatus === 'SIDH_VERIFIED' && $status !== 'SIDH_VERIFIED')) {
            return self::error('INVALID_PORTAL_TRANSITION', 'This admission cannot receive the selected portal status.', 409);
        }

        $currentPrn = self::nullableText($current['prn'] ?? null);
        $incomingPrn = self::nullableText($incoming['prn'] ?? null);
        $currentSrn = self::nullableText($current['state_registration_number'] ?? null);
        $incomingSrn = self::nullableText($incoming['state_registration_number'] ?? null);

        // An official PRN/SRN once recorded is retained; the sync can only confirm it, never change it.
        if ($status === 'SIDH_VERIFIED' && $currentPrn !== null && $incomingPrn !== null && $currentPrn !== $incomingPrn) {
            return self::error('OFFICIAL_PRN_LOCKED', 'The recorded PRN is retained. Resolve discrepancies through the official SIDH process.', 409);
        }
        if ($incomingSrn !== null && $currentSrn !== null && $currentSrn !== $incomingSrn) {
            return self::error('OFFICIAL_SRN_LOCKED', 'The recorded State Registration Number is retained. Resolve discrepancies through the state portal.', 409);
        }
        $resolvedSrn = $currentSrn ?? $incomingSrn;

        $email = $current['email'] ?? null;
        if (($email === null || trim((string) $email) === '') && in_array($status, self::REQUIRES_SRN, true)) {
            return self::error(
                'EMAIL_REQUIRED_FOR_PORTAL',
                'Record the trainee email before the DET / SIDH upload: SIDH needs a unique email for the trainee account.',
                422,
                ['portal_status' => 'Add the trainee email first.']
            );
        }
        // An application not yet locally approved cannot be uploaded until the signed undertakings are on file.
        if ($admissionStatus !== 'APPROVED' && ($current['admission_source'] ?? null) !== null
            && in_array($status, self::REQUIRES_UNDERTAKINGS, true)
            && (!(int) ($current['admission_undertaking'] ?? 0) || !(int) ($current['anti_ragging_undertaking'] ?? 0))) {
            return self::error(
                'UNDERTAKING_REQUIRED',
                'Record the signed admission undertaking and anti-ragging undertaking (edit the application) before the DET / SIDH upload.',
                422,
                ['portal_status' => 'Record the signed undertakings first.']
            );
        }
        if ($resolvedSrn === null && in_array($status, self::REQUIRES_SRN, true)) {
            return self::error('SRN_REQUIRED', 'Enter the State Registration Number issued by the state portal.', 422);
        }

        if ($status === 'SIDH_VERIFIED') {
            // The recorded PRN wins; a first verification needs the official number from the observation.
            $resolvedPrn = $currentPrn ?? $incomingPrn;
            if ($resolvedPrn === null) {
                return self::error('PRN_REQUIRED', 'Enter the official PRN for SIDH verification.', 422, ['prn' => 'Enter the official PRN.']);
            }
            $verification = 'VERIFIED';
        } else {
            // Never clear a PRN already recorded. Verification is kept only on a locally approved admission.
            $resolvedPrn = $currentPrn;
            $verification = $admissionStatus === 'APPROVED'
                ? (string) ($current['verification_status'] ?? 'PENDING')
                : 'PENDING';
        }

        // Enforce the schema's verification/prn invariants before any write can reach the database.
        if ($verification === 'VERIFIED' && $resolvedPrn === null) {
            return self::error('PRN_REQUIRED', 'Verification needs the official PRN.', 422, ['prn' => 'Enter the official PRN.']);
        }
        if ($status === 'SIDH_VERIFIED' && $verification !== 'VERIFIED') {
            return self::error('INVALID_PORTAL_TRANSITION', 'SIDH verification requires verified status and a PRN.', 409);
        }

        return [
            'ok' => true,
            'verification_status' => $verification,
            'prn' => $resolvedPrn,
            'state_registration_number' => $resolvedSrn,
        ];
    }

    /** @return array{ok:false,code:string,message:string,status:int,fields:array<string,string>} */
    private static function error(string $code, string $message, int $status, array $fields = []): array
    {
        return ['ok' => false, 'code' => $code, 'message' => $message, 'status' => $status, 'fields' => $fields];
    }

    private static function nullableText(mixed $value): ?string
    {
        if (!is_string($value)) return null;
        $value = trim($value);
        return $value === '' ? null : $value;
    }
}
