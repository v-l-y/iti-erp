<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/Core/bootstrap.php';
require_once __DIR__ . '/../src/Core/SidhApiClient.php';
require_once __DIR__ . '/../src/Modules/Auth/AccountLifecycleApi.php';

final class SidhSyncCommand
{
    private PDO $pdo;
    private SidhApiClient $client;
    private int $syncLogId = 0;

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
        
        if (!$this->client->isEnabled()) {
            fwrite(STDERR, "SIDH API not configured. Set SIDH_API_ENABLED=true and provide credentials in .env\n");
            exit(1);
        }

        if ($options['test']) {
            $this->testConnection();
            return;
        }

        // Create sync log entry
        $syncType = $options['srn'] ? 'SINGLE_SRN' : 'FULL';
        $this->createSyncLog($syncType);

        if ($options['test']) {
            $this->testConnection();
            $this->completeSyncLog('COMPLETED', 0, 0, 0, 0);
            return;
        }

        if ($options['srn']) {
            $this->syncSingleSrn($options['srn']);
            $this->completeSyncLog('COMPLETED', 1, 0, 0, 0); // Will be updated in process
            return;
        }

        $this->syncAll();
    }

    private function createSyncLog(string $syncType): void
    {
        $instituteId = $this->client->getConfig()['institute_code'] ?? 0;
        // Get institute ID from code
        $stmt = $this->pdo->prepare("SELECT id FROM institutes WHERE mis_code = ?");
        $stmt->execute([$instituteId]);
        $instituteDbId = $stmt->fetchColumn() ?: 0;

        $stmt = $this->pdo->prepare(
            "INSERT INTO sidh_sync_log (institute_id, sync_type, status, started_at) VALUES (?, ?, 'STARTED', UTC_TIMESTAMP(6))"
        );
        $stmt->execute([$instituteDbId, $syncType]);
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
        $options = ['test' => false, 'srn' => null, 'dry-run' => false];
        
        foreach ($arguments as $arg) {
            if ($arg === '--test') {
                $options['test'] = true;
            } elseif ($arg === '--dry-run') {
                $options['dry-run'] = true;
            } elseif (str_starts_with($arg, '--srn=')) {
                $options['srn'] = substr($arg, 6);
            }
        }
        return $options;
    }

    private function testConnection(): void
    {
        fwrite(STDOUT, "Testing SIDH API connection...\n");
        $result = $this->client->testConnection();
        
        if ($result['success']) {
            fwrite(STDOUT, "✓ Connection successful\n");
            if (isset($result['data'])) {
                fwrite(STDOUT, "Institute info: " . json_encode($result['data']) . "\n");
            }
        } else {
            fwrite(STDERR, "✗ Connection failed: " . $result['message'] . "\n");
            exit(1);
        }
    }

    private function syncSingleSrn(string $srn): void
    {
        fwrite(STDOUT, "Syncing admission with SRN: {$srn}\n");
        
        $admission = $this->client->pullAdmissionStatusBySrn($srn);
        if (!$admission) {
            fwrite(STDERR, "Failed to fetch status for SRN: {$srn}\n");
            $this->completeSyncLog('FAILED', 1, 0, 0, 1, "Failed to fetch status for SRN: {$srn}");
            exit(1);
        }
        
        $result = $this->processAdmission($admission, true);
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
        if (!$admissions) {
            fwrite(STDERR, "Failed to fetch admission statuses from SIDH API\n");
            $this->completeSyncLog('FAILED', 0, 0, 0, 0, 'Failed to fetch admission statuses from SIDH API');
            exit(1);
        }
        
        $fetched = count($admissions);
        fwrite(STDOUT, "Fetched {$fetched} admission records from SIDH\n");
        
        $updated = 0;
        $errors = 0;
        $skipped = 0;
        
        foreach ($admissions as $admission) {
            try {
                $result = $this->processAdmission($admission);
                if ($result === 'updated') $updated++;
                elseif ($result === 'skipped') $skipped++;
            } catch (Throwable $e) {
                $errors++;
                error_log("SIDH sync error for SRN {$admission['srn']}: " . $e->getMessage());
            }
        }
        
        $this->completeSyncLog('COMPLETED', $fetched, $updated, $skipped, $errors);
        fwrite(STDOUT, "Sync complete: {$updated} updated, {$skipped} skipped, {$errors} errors\n");
    }

    private function processAdmission(array $admission, bool $verbose = false): string
    {
        $srn = $admission['srn'] ?? null;
        $portalStatus = $admission['portal_status'] ?? null;
        $portalReference = $admission['portal_reference'] ?? null;
        $prn = $admission['prn'] ?? null;
        
        if (!$srn || !$portalStatus) {
            if ($verbose) fwrite(STDERR, "Skipping: missing SRN or portal_status\n");
            return 'skipped';
        }
        
        // Validate portal status
        $validStatuses = ['NOT_TRACKED', 'SENT_BACK', 'MIGRATED', 'SIDH_VERIFIED'];
        if (!in_array($portalStatus, $validStatuses, true)) {
            if ($verbose) fwrite(STDERR, "Skipping: invalid portal_status '{$portalStatus}'\n");
            return 'skipped';
        }
        
        // Find local admission by SRN
        $stmt = $this->pdo->prepare("SELECT id, institute_id, portal_status, prn, admission_status FROM admissions WHERE state_registration_number = ?");
        $stmt->execute([$srn]);
        $local = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$local) {
            if ($verbose) fwrite(STDERR, "No local admission found for SRN: {$srn}\n");
            return 'skipped';
        }
        
        // Check if update is needed
        $needsUpdate = false;
        $changes = [];
        
        if ($local['portal_status'] !== $portalStatus) {
            $needsUpdate = true;
            $changes[] = "portal_status: {$local['portal_status']} → {$portalStatus}";
        }
        
        if ($portalReference && $local['portal_status'] !== 'SIDH_VERIFIED') {
            // We don't store portal_reference in admissions table currently
            // It's stored in admission_portal_history
        }
        
        if ($prn && $local['prn'] !== $prn) {
            if ($local['prn'] !== null && $local['prn'] !== $prn) {
                error_log("SIDH sync: PRN mismatch for SRN {$srn} - local: {$local['prn']}, remote: {$prn}");
            } else {
                $needsUpdate = true;
                $changes[] = "prn: {$local['prn']} → {$prn}";
            }
        }
        
        if (!$needsUpdate) {
            if ($verbose) fwrite(STDOUT, "No changes for SRN: {$srn}\n");
            return 'skipped';
        }
        
        // Check transition validity
        if (!$this->isValidTransition($local['portal_status'], $portalStatus, $local['admission_status'])) {
            error_log("SIDH sync: Invalid transition {$local['portal_status']} → {$portalStatus} for SRN {$srn}");
            return 'skipped';
        }
        
        // Update local record
        $this->pdo->beginTransaction();
        try {
            $updateFields = ['portal_status = ?', 'portal_updated_at = UTC_TIMESTAMP()', 'portal_updated_by = NULL'];
            $params = [$portalStatus];
            
            if ($portalStatus === 'SIDH_VERIFIED' && $prn) {
                $updateFields[] = 'prn = ?';
                $updateFields[] = 'verification_status = ?';
                $params[] = $prn;
                $params[] = 'VERIFIED';
            } elseif ($portalStatus === 'MIGRATED') {
                $updateFields[] = 'verification_status = ?';
                $params[] = 'PENDING';
            }
            
            $updateFields[] = 'portal_reference = ?';
            $params[] = $portalReference;
            
            $sql = "UPDATE admissions SET " . implode(', ', $updateFields) . " WHERE id = ? AND institute_id = ?";
            $params[] = $local['id'];
            $params[] = $local['institute_id'];
            
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            
            // Record in portal history
            $historyStmt = $this->pdo->prepare(
                "INSERT INTO admission_portal_history 
                 (institute_id, admission_id, event_type, portal_status, portal_reference, prn, recorded_by)
                 VALUES (?, ?, 'OBSERVED', ?, ?, ?, NULL)"
            );
            $historyStmt->execute([$local['institute_id'], $local['id'], $portalStatus, $portalReference, $prn]);
            
            // Audit log
            $auditStmt = $this->pdo->prepare(
                "INSERT INTO auth_audit_logs (actor_user_id, target_user_id, institute_id, event_code, outcome, occurred_at, ip_address)
                 VALUES (NULL, NULL, ?, 'ADMISSION_PORTAL_{$portalStatus}', 'SUCCESS', UTC_TIMESTAMP(6), NULL)"
            );
            $auditStmt->execute([$local['institute_id']]);
            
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

    private function isValidTransition(string $current, string $new, string $admissionStatus): bool
    {
        // Cannot move back from verified
        if ($current === 'SIDH_VERIFIED' && $new !== 'SIDH_VERIFIED') {
            return false;
        }
        
        // Cannot migrate/verify if admission is not approved
        if (in_array($new, ['MIGRATED', 'SIDH_VERIFIED'], true) 
            && !in_array($admissionStatus, ['APPROVED', 'PENDING', 'CORRECTION_REQUIRED'], true)) {
            return false;
        }
        
        return true;
    }
}

(new SidhSyncCommand())->run($argv);