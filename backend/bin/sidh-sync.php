<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/Core/bootstrap.php';
require_once __DIR__ . '/../src/Core/AdmissionPortalPolicy.php';
require_once __DIR__ . '/../src/Core/SidhApiClient.php';
require_once __DIR__ . '/../src/Modules/Auth/AccountLifecycleApi.php';

final class SidhSyncCommand
{
    private PDO $pdo;
    private SidhApiClient $client;
    private int $syncLogId = 0;
    private bool $dryRun = false;
    private ?int $instituteId = null;

    public function __construct()
    {
        $this->pdo = Database::connection();
        $this->client = SidhApiClient::getInstance();
    }

    public function run(array $arguments): void
    {
        if (PHP_SAPI !== 'cli') {
            fwrite(STDERR, "This command can only run from the trusted server shell.\n");
            exit(1);
        }

        $options = $this->parseOptions($arguments);
        $this->dryRun = $options['dry-run'];

        if (!$this->client->isEnabled()) {
            fwrite(STDERR, "SIDH API not configured. Set SIDH_API_ENABLED=true and provide credentials in .env\n");
            exit(1);
        }

        if ($options['test']) {
            $this->testConnection();
            return;
        }

        // A dry run performs reads only: no sync-log row, no audit row and no portal history row.
        if (!$this->dryRun) {
            $this->instituteId = $this->resolveInstituteId($options['institute-id']);
            $syncType = $options['srn'] ? 'SINGLE_SRN' : 'FULL';
            $this->createSyncLog($syncType);
        }

        if ($options['srn']) {
            $this->syncSingleSrn($options['srn']);
            return;
        }

        $this->syncAll();
    }

    /** Resolve a real institute for the sync log; never write the log against a fallback 0. */
    private function resolveInstituteId(?int $explicitId): int
    {
        if ($explicitId !== null) {
            $stmt = $this->pdo->prepare('SELECT id FROM institutes WHERE id = ?');
            $stmt->execute([$explicitId]);
            $id = $stmt->fetchColumn();
            if (!$id) throw new RuntimeException("Institute {$explicitId} was not found; cannot write the SIDH sync log.");
            return (int) $id;
        }

        $code = $this->client->getConfig()['institute_code'] ?? null;
        if (!is_string($code) || trim($code) === '') {
            throw new RuntimeException('SIDH_API_INSTITUTE_CODE is empty. Set it to the institute MIS code, or pass --institute-id=<id>.');
        }
        $stmt = $this->pdo->prepare('SELECT id FROM institutes WHERE mis_code = ? LIMIT 1');
        $stmt->execute([trim($code)]);
        $id = $stmt->fetchColumn();
        if (!$id) {
            throw new RuntimeException("No institute has MIS code '{$code}'. Set SIDH_API_INSTITUTE_CODE to the institute MIS code, or pass --institute-id=<id>; cannot write the SIDH sync log.");
        }
        return (int) $id;
    }

    private function createSyncLog(string $syncType): void
    {
        if ($this->dryRun || $this->instituteId === null) return;
        $stmt = $this->pdo->prepare(
            "INSERT INTO sidh_sync_log (institute_id, sync_type, status, started_at) VALUES (?, ?, 'STARTED', UTC_TIMESTAMP(6))"
        );
        $stmt->execute([$this->instituteId, $syncType]);
        $this->syncLogId = (int) $this->pdo->lastInsertId();
    }

    private function completeSyncLog(string $status, int $fetched, int $updated, int $skipped, int $failed, string $errorMessage = ''): void
    {
        if ($this->syncLogId === 0) return;

        $stmt = $this->pdo->prepare(
            "UPDATE sidh_sync_log SET status = ?, records_fetched = ?, records_updated = ?, records_skipped = ?, records_failed = ?, error_message = ?, completed_at = UTC_TIMESTAMP(6) WHERE id = ?"
        );
        $stmt->execute([$status, $fetched, $updated, $skipped, $failed, $errorMessage ?: null, $this->syncLogId]);
    }

    private function parseOptions(array $arguments): array
    {
        $options = ['test' => false, 'srn' => null, 'dry-run' => false, 'institute-id' => null];

        foreach ($arguments as $arg) {
            if (!is_string($arg)) continue;
            if ($arg === '--test') {
                $options['test'] = true;
            } elseif ($arg === '--dry-run') {
                $options['dry-run'] = true;
            } elseif (str_starts_with($arg, '--srn=')) {
                $srn = trim(substr($arg, 6));
                if ($srn === '') throw new InvalidArgumentException('--srn needs a State Registration Number.');
                $options['srn'] = $srn;
            } elseif (str_starts_with($arg, '--institute-id=')) {
                $value = substr($arg, 15);
                if (ctype_digit($value) === false || (int) $value < 1) {
                    throw new InvalidArgumentException('--institute-id must be a positive integer.');
                }
                $options['institute-id'] = (int) $value;
            } elseif ($arg === '--help' || $arg === '-h') {
                fwrite(STDOUT, "Usage: php backend/bin/sidh-sync.php [--test] [--dry-run] [--srn=<SRN>] [--institute-id=<id>]\n");
                exit(0);
            } else {
                throw new InvalidArgumentException("Unknown option: {$arg}");
            }
        }
        return $options;
    }

    private function testConnection(): void
    {
        fwrite(STDOUT, "Testing SIDH API connection...\n");
        $result = $this->client->testConnection();

        if ($result['success']) {
            fwrite(STDOUT, "Connection successful\n");
            if (isset($result['data'])) {
                fwrite(STDOUT, "Institute info: " . json_encode($result['data']) . "\n");
            }
        } else {
            fwrite(STDERR, "Connection failed: " . $result['message'] . "\n");
            exit(1);
        }
    }

    private function syncSingleSrn(string $srn): void
    {
        fwrite(STDOUT, ($this->dryRun ? 'Checking (dry run) admission with SRN: ' : 'Syncing admission with SRN: ') . "{$srn}\n");

        try {
            $admission = $this->client->pullAdmissionStatusBySrn($srn);
            if (!is_array($admission)) {
                throw new RuntimeException("Failed to fetch status for SRN: {$srn}");
            }
            $result = $this->processAdmission($admission, true);
        } catch (Throwable $e) {
            fwrite(STDERR, $e->getMessage() . "\n");
            $this->completeSyncLog('FAILED', 1, 0, 0, 1, $e->getMessage());
            exit(1);
        }

        if ($result === 'updated') {
            $this->completeSyncLog('COMPLETED', 1, 1, 0, 0);
        } else {
            $this->completeSyncLog('COMPLETED', 1, 0, 1, 0);
        }
    }

    private function syncAll(): void
    {
        fwrite(STDOUT, "Starting SIDH sync for all admissions...\n");

        $admissions = $this->client->pullAdmissionStatuses();
        if (!is_array($admissions)) {
            fwrite(STDERR, "Failed to fetch admission statuses from SIDH API\n");
            $this->completeSyncLog('FAILED', 0, 0, 0, 0, 'Failed to fetch admission statuses from SIDH API');
            exit(1);
        }

        $fetched = count($admissions);
        fwrite(STDOUT, "Fetched {$fetched} admission records from SIDH\n");
        if ($fetched >= 500) {
            // SidhApiClient::pullAdmissionStatuses() asks for limit=500 and has no page parameter.
            fwrite(STDERR, "Warning: SIDH returned the 500-record page maximum. The client has no pagination method, so later records may be missing.\n");
        }

        $updated = 0;
        $skipped = 0;
        $errors = 0;

        foreach ($admissions as $index => $admission) {
            $srnForLog = 'row ' . ((int) $index + 1);
            if (is_array($admission)) {
                $rawSrn = $admission['srn'] ?? null;
                if (is_string($rawSrn) && trim($rawSrn) !== '') $srnForLog = trim($rawSrn);
            }
            try {
                $result = $this->processAdmission($admission);
                if ($result === 'updated') $updated++;
                else $skipped++;
            } catch (Throwable $e) {
                $errors++;
                error_log("SIDH sync error for SRN {$srnForLog}: " . $e->getMessage());
                fwrite(STDERR, "SIDH sync error for SRN {$srnForLog}: " . $e->getMessage() . "\n");
            }
        }

        $this->completeSyncLog('COMPLETED', $fetched, $updated, $skipped, $errors,
            $errors > 0 ? "{$errors} record(s) could not be applied; see the server log." : '');
        fwrite(STDOUT, "Sync complete: {$updated} updated, {$skipped} skipped, {$errors} errors\n");
    }

    /**
     * Validate one SIDH observation against the locked local admission and apply it atomically.
     * Returns 'updated' or 'skipped'; malformed observations and rejected transitions throw.
     *
     * @param mixed $admission
     */
    private function processAdmission(mixed $admission, bool $verbose = false): string
    {
        if (!is_array($admission)) {
            throw new InvalidArgumentException('Malformed SIDH observation: expected an object.');
        }

        $srn = $admission['srn'] ?? null;
        if (!is_string($srn) || trim($srn) === '' || strlen(trim($srn)) > 30) {
            throw new InvalidArgumentException('Malformed SIDH observation: srn must be non-empty text of at most 30 characters.');
        }
        $srn = trim($srn);

        $portalStatus = $admission['portal_status'] ?? null;
        if (!is_string($portalStatus) || !in_array(trim($portalStatus), AdmissionPortalPolicy::ACCEPTED_STATUSES, true)) {
            throw new InvalidArgumentException("Invalid SIDH observation for SRN {$srn}: portal_status must be SENT_BACK, DET_UPLOADED or SIDH_VERIFIED.");
        }
        $portalStatus = trim($portalStatus);
        $returnStage = $admission['return_stage'] ?? null;
        if ($returnStage !== null) {
            if (!is_string($returnStage) || !in_array(trim($returnStage), ['DET', 'SIDH'], true)) {
                throw new InvalidArgumentException("Invalid SIDH observation for SRN {$srn}: return_stage must be DET or SIDH when supplied.");
            }
            $returnStage = trim($returnStage);
        }

        $portalReference = $admission['portal_reference'] ?? null;
        if (!is_string($portalReference) || trim($portalReference) === '') {
            throw new InvalidArgumentException("Malformed SIDH observation for SRN {$srn}: portal_reference is required.");
        }
        $portalReference = trim($portalReference);
        $referenceLength = Text::length($portalReference);
        if ($referenceLength === false || $referenceLength > 191) {
            throw new InvalidArgumentException("Malformed SIDH observation for SRN {$srn}: portal_reference must be at most 191 characters.");
        }

        $prn = $admission['prn'] ?? null;
        if ($prn !== null) {
            if (!is_string($prn)) {
                throw new InvalidArgumentException("Malformed SIDH observation for SRN {$srn}: prn must be text.");
            }
            $prn = trim($prn);
            if ($prn === '') $prn = null;
            if ($prn !== null && strlen($prn) > 30) {
                throw new InvalidArgumentException("Malformed SIDH observation for SRN {$srn}: prn must be at most 30 characters.");
            }
        }

        // Locate the institute-scoped admission by SRN; the full locked read follows.
        $find = $this->pdo->prepare('SELECT id, institute_id FROM admissions WHERE state_registration_number = ? LIMIT 1');
        $find->execute([$srn]);
        $local = $find->fetch();
        if (!$local) {
            if ($verbose) fwrite(STDERR, "No local admission found for SRN: {$srn}\n");
            return 'skipped';
        }
        if ($this->instituteId !== null && (int) $local['institute_id'] !== $this->instituteId) {
            throw new RuntimeException("SRN {$srn} belongs to a different institute than the configured SIDH institute; observation refused.");
        }

        $select = 'SELECT a.id, a.institute_id, a.admission_status, a.portal_status, a.portal_return_stage, a.portal_reference,
                          a.verification_status, a.prn, a.state_registration_number, a.admission_source,
                          a.admission_undertaking, a.anti_ragging_undertaking, a.declaration_accepted, a.old_record, a.portal_updated_by, a.created_by, st.email, st.highest_qualification, a.eligibility_qualification_id AS eligibility_qualification,
                          st.uid_last4, st.aadhaar_not_available, st.nationality, st.state_reservation_category, st.economically_weaker_section,
                          st.bihar_domicile, st.perm_address_line, st.perm_village_city, st.perm_post_office, st.perm_police_station,
                          st.perm_district, st.perm_state, st.perm_pin_code, st.has_disability, st.pwd_category, st.pwd_percentage, st.udid_number,
                          a.bc_ebc_certificate_number, a.bc_ebc_certificate_issue_date, a.caste_certificate_authority,
                          a.ews_certificate_number, a.ews_certificate_issue_date, a.ews_certificate_authority,
                          a.residential_certificate_number, a.residential_certificate_issue_date, a.residential_certificate_authority,
                          a.other_quota, a.other_quota_detail, a.previous_iti_training, a.previous_iti_name, a.previous_iti_trade,
                          a.previous_iti_session, a.previous_iti_enrolment_number, a.iticat_roll_number, a.allotment_letter_number, a.allotment_round,
                          (SELECT e.status FROM enrollments e WHERE e.institute_id = a.institute_id AND e.admission_id = a.id) AS enrollment_status,
                          (SELECT q.result_type FROM student_qualifications q WHERE q.id = a.eligibility_qualification_id) AS eligibility_result_type
                   FROM admissions a
                   JOIN students st ON st.id = a.student_id AND st.institute_id = a.institute_id
                   WHERE a.id = ? AND a.institute_id = ?';

        if ($this->dryRun) {
            $stmt = $this->pdo->prepare($select);
            $stmt->execute([(int) $local['id'], (int) $local['institute_id']]);
            $current = $stmt->fetch();
            if (!$current || $this->enrollmentEnded($current, $srn, $verbose)) return 'skipped';

            $decision = AdmissionPortalPolicy::decide($current, [
                'portal_status' => $portalStatus,
                'prn' => $prn,
                'state_registration_number' => $srn,
                'return_stage' => $returnStage,
            ]);
            if (!$decision['ok']) {
                throw new RuntimeException("{$decision['code']}: {$decision['message']} (SRN {$srn})");
            }
            $this->requireUploadDetails($current, $portalStatus);
            $enrollmentStmt = $this->pdo->prepare('SELECT id, status FROM enrollments WHERE institute_id = ? AND admission_id = ?');
            $enrollmentStmt->execute([(int) $current['institute_id'], (int) $current['id']]);
            $enrollment = $enrollmentStmt->fetch();
            $needsConfirmation = $portalStatus === 'SIDH_VERIFIED' && $enrollment && $enrollment['status'] === 'PROVISIONAL';
            $changes = $this->describeChanges($current, $decision, $portalStatus, $portalReference);
            if ($needsConfirmation) $changes[] = 'enrollment confirmed';
            if ($changes === []) {
                if ($verbose) fwrite(STDOUT, "No changes for SRN: {$srn}\n");
                return 'skipped';
            }
            if ($verbose) {
                fwrite(STDOUT, "(dry run) Would update SRN {$srn}: " . implode(', ', $changes) . "\n");
            } else {
                fwrite(STDOUT, ".");
            }
            return 'updated';
        }

        $this->pdo->beginTransaction();
        try {
            // Read + recheck + write under one row lock: another worker cannot change the local state
            // between the transition check and the update.
            $lock = $this->pdo->prepare($select . ' FOR UPDATE');
            $lock->execute([(int) $local['id'], (int) $local['institute_id']]);
            $current = $lock->fetch();
            if (!$current || $this->enrollmentEnded($current, $srn, $verbose)) {
                $this->pdo->rollBack();
                return 'skipped';
            }

            $decision = AdmissionPortalPolicy::decide($current, [
                'portal_status' => $portalStatus,
                'prn' => $prn,
                'state_registration_number' => $srn,
                'return_stage' => $returnStage,
            ]);
            if (!$decision['ok']) {
                throw new RuntimeException("{$decision['code']}: {$decision['message']} (SRN {$srn})");
            }
            $this->requireUploadDetails($current, $portalStatus);

            $enrollmentStmt = $this->pdo->prepare(
                'SELECT id, status FROM enrollments WHERE institute_id = ? AND admission_id = ? FOR UPDATE'
            );
            $enrollmentStmt->execute([(int) $current['institute_id'], (int) $current['id']]);
            $enrollment = $enrollmentStmt->fetch();
            $needsConfirmation = $portalStatus === 'SIDH_VERIFIED' && $enrollment && $enrollment['status'] === 'PROVISIONAL';

            $changes = $this->describeChanges($current, $decision, $portalStatus, $portalReference);
            if ($changes === [] && !$needsConfirmation) {
                $this->pdo->commit();
                if ($verbose) fwrite(STDOUT, "No changes for SRN: {$srn}\n");
                return 'skipped';
            }
            if ($needsConfirmation) $changes[] = 'enrollment confirmed';

            if ($needsConfirmation) {
                // The trusted sync has no signed-in user. Attribute the confirmation to the staff user who
                // last recorded a portal stage for this admission, or to the staff member who created it.
                $confirmedBy = (int) (($current['portal_updated_by'] ?? null) ?: $current['created_by']);
                $this->pdo->prepare(
                    "UPDATE enrollments SET status = 'ACTIVE', confirmed_at = UTC_TIMESTAMP(), confirmed_by = ?
                     WHERE institute_id = ? AND admission_id = ? AND status = 'PROVISIONAL'"
                )->execute([$confirmedBy, (int) $current['institute_id'], (int) $current['id']]);
            }
            $update = $this->pdo->prepare(
                'UPDATE admissions SET portal_status = ?, portal_reference = ?, portal_updated_at = UTC_TIMESTAMP(),
                        portal_updated_by = NULL, portal_return_stage = ?, verification_status = ?, prn = ?, state_registration_number = ?
                 WHERE id = ? AND institute_id = ?'
            );
            $update->execute([
                $portalStatus, $portalReference, $decision['return_stage'], $decision['verification_status'], $decision['prn'],
                $decision['state_registration_number'], (int) $current['id'], (int) $current['institute_id'],
            ]);

            $historyStmt = $this->pdo->prepare(
                "INSERT INTO admission_portal_history
                 (institute_id, admission_id, event_type, portal_status, return_stage, portal_reference, prn, recorded_by)
                 VALUES (?, ?, 'OBSERVED', ?, ?, ?, ?, NULL)"
            );
            $historyStmt->execute([(int) $current['institute_id'], (int) $current['id'], $portalStatus, $decision['return_stage'], $portalReference, $decision['prn']]);

            $auditStmt = $this->pdo->prepare(
                "INSERT INTO auth_audit_logs (actor_user_id, target_user_id, institute_id, event_code, record_type, record_id, outcome, occurred_at, ip_address)
                 VALUES (NULL, NULL, ?, ?, 'admission', ?, 'SUCCESS', UTC_TIMESTAMP(6), NULL)"
            );
            $auditStmt->execute([(int) $current['institute_id'], 'ADMISSION_PORTAL_' . $portalStatus, (int) $current['id']]);

            $this->pdo->commit();

            if ($verbose) {
                fwrite(STDOUT, "Updated SRN {$srn}: " . implode(', ', $changes) . "\n");
            } else {
                fwrite(STDOUT, ".");
            }
            return 'updated';
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** A withdrawn or cancelled enrollment is no longer followed here, so its official stage is left as recorded. */
    private function enrollmentEnded(array $current, string $srn, bool $verbose): bool
    {
        $ended = in_array($current['enrollment_status'], ['WITHDRAWN', 'CANCELLED'], true);
        if ($ended && $verbose) fwrite(STDOUT, "Enrollment ended for SRN: {$srn}; not updated\n");
        return $ended;
    }

    /** The same awaited-details gate as the manual DET / SIDH endpoint, shared through AdmissionPortalPolicy. */
    private function requireUploadDetails(array $current, string $portalStatus): void
    {
        // The missing details of an old admission never hold up its verification.
        if ((int) $current['old_record'] === 1 || !in_array($portalStatus, AdmissionPortalPolicy::REQUIRES_UNDERTAKINGS, true)) return;
        $pending = AdmissionPortalPolicy::pendingDetailLabels($current);
        if ($pending !== []) {
            throw new RuntimeException(
                'DETAILS_PENDING: Complete these details (edit the application) before the DET / SIDH upload: '
                . implode(', ', $pending) . '.'
            );
        }
    }

    /**
     * @param array<string, mixed> $current
     * @param array{verification_status:string,prn:?string,state_registration_number:?string,return_stage:?string} $decision
     * @return list<string>
     */
    private function describeChanges(array $current, array $decision, string $portalStatus, string $portalReference): array
    {
        $changes = [];
        if ((string) $current['portal_status'] !== $portalStatus) {
            $changes[] = "portal_status: {$current['portal_status']} -> {$portalStatus}";
        }
        if ((string) ($current['portal_reference'] ?? '') !== $portalReference) {
            $changes[] = 'portal_reference changed';
        }
        if ((string) ($current['prn'] ?? '') !== (string) ($decision['prn'] ?? '')) {
            $changes[] = 'prn: ' . ($current['prn'] ?? 'null') . ' -> ' . ($decision['prn'] ?? 'null');
        }
        if ((string) ($current['verification_status'] ?? '') !== $decision['verification_status']) {
            $changes[] = "verification_status: {$current['verification_status']} -> {$decision['verification_status']}";
        }
        if ((string) ($current['state_registration_number'] ?? '') !== (string) ($decision['state_registration_number'] ?? '')) {
            $changes[] = 'state_registration_number changed';
        }
        if ((string) ($current['portal_return_stage'] ?? '') !== (string) ($decision['return_stage'] ?? '')) {
            $changes[] = 'portal_return_stage changed';
        }
        return $changes;
    }
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try {
        (new SidhSyncCommand())->run(array_slice($argv, 1));
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . PHP_EOL);
        exit(1);
    }
}
