<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/Core/bootstrap.php';
require_once __DIR__ . '/../src/Modules/Academic/AdmissionImport.php';

/**
 * Trusted-operator CLI: capture an institute's source admission list (for example a
 * Bihar DET merit/allotment list) as DETAILS_PENDING rows. Rows create no admission,
 * enrollment, seat or fee; staff complete and review them in the ERP first.
 *
 * Keep source files (names, photos, identity data) outside the repository.
 *
 * JSON file format:
 * {
 *   "source_key": "bihar-det-2026-round1",
 *   "rows": [
 *     { "source_row_number": 1, "source_reference": "Merit list p.1 row 1",
 *       "source_data": { ...exact transcription... },
 *       "details_data": { "full_name": "...", "trade_name": "Electrician", ... } }
 *   ]
 * }
 */
const USAGE = "Usage: php backend/bin/admission-import.php <institute-id> <academic-intake-id> <json-file> [actor-user-id]\n"
    . "The actor defaults to the institute's active Principal.\n";

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(2);
}
$args = array_slice($argv, 1);
if (count($args) < 3 || count($args) > 4 || !ctype_digit($args[0]) || !ctype_digit($args[1])
    || (isset($args[3]) && !ctype_digit($args[3]))) {
    fwrite(STDERR, USAGE);
    exit(2);
}
[$instituteId, $intakeId, $file] = [(int) $args[0], (int) $args[1], $args[2]];

try {
    $raw = @file_get_contents($file);
    if ($raw === false) throw new InvalidArgumentException("Cannot read {$file}.");
    $payload = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
    if (!is_array($payload) || !is_string($payload['source_key'] ?? null) || !is_array($payload['rows'] ?? null)) {
        throw new InvalidArgumentException('The JSON file needs "source_key" and a "rows" array.');
    }
    $pdo = Database::connection();
    $intake = $pdo->prepare('SELECT id FROM academic_intakes WHERE id = ?');
    $intake->execute([$intakeId]);
    if (!$intake->fetchColumn()) throw new InvalidArgumentException('Academic intake not found.');

    if (isset($args[3])) {
        $actor = $pdo->prepare(
            "SELECT m.user_id FROM user_institute_roles m
             WHERE m.user_id = ? AND m.institute_id = ? AND m.status = 'ACTIVE' LIMIT 1"
        );
        $actor->execute([(int) $args[3], $instituteId]);
    } else {
        $actor = $pdo->prepare(
            "SELECT m.user_id FROM user_institute_roles m JOIN roles r ON r.id = m.role_id
             WHERE m.institute_id = ? AND m.status = 'ACTIVE' AND r.code = 'PRINCIPAL' LIMIT 1"
        );
        $actor->execute([$instituteId]);
    }
    $actorId = $actor->fetchColumn();
    if (!$actorId) throw new InvalidArgumentException('Actor must be an active member of this institute.');

    foreach ($payload['rows'] as $row) {
        if (!is_array($row) || !is_string($row['source_reference'] ?? null) || trim($row['source_reference']) === ''
            || !is_array($row['source_data'] ?? null) || (isset($row['details_data']) && !is_array($row['details_data']))) {
            throw new InvalidArgumentException('Each row needs source_row_number, source_reference, source_data and optional details_data.');
        }
    }
    $result = AdmissionImport::ingest($pdo, $instituteId, $intakeId, (int) $actorId, $payload['source_key'], $payload['rows']);
    echo "Source rows: {$result['total']}; inserted {$result['inserted']}; already present {$result['existing']}.", PHP_EOL;
    echo 'Rows stay DETAILS_PENDING until staff complete, review and link them to an admission.', PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'Import failed: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
