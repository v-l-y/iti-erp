<?php
declare(strict_types=1);

require_once __DIR__ . '/FeePosting.php';

/**
 * The institute's own fee concessions. No DGT or Bihar order fixes one for private ITIs, so the Principal sets them and
 * decides every waiver that comes from them. Percentages are of the training fee only:
 * the exam fees are not the institute's income (CBT fee to NIMI, practical fee to the State).
 */
final class FeeConcessions
{
    /** CHOSEN is given by the staff (brother or sister, whole fee paid at once); the others are read from the admission. */
    public const GROUPS = ['CHOSEN', 'FEMALE', 'SC_ST', 'BC_EBC', 'EWS', 'PWD'];
    /** Waivers and concessions are given on the training fee only (owner, 31 December 2026), never on the exam fees. */
    public const SCOPES = ['TRAINING'];

    /** @return list<string> the groups the trainee of a fee account belongs to, by the admission record */
    public static function groupsOf(PDO $db, int $instituteId, int $accountId): array
    {
        $query = $db->prepare(
            'SELECT s.gender, s.category, s.state_reservation_category, s.economically_weaker_section, s.has_disability
             FROM student_fee_accounts f JOIN enrollments e ON e.id = f.enrollment_id AND e.institute_id = f.institute_id
             JOIN students s ON s.id = e.student_id AND s.institute_id = e.institute_id WHERE f.id = ? AND f.institute_id = ?'
        );
        $query->execute([$accountId, $instituteId]);
        $trainee = $query->fetch(PDO::FETCH_ASSOC) ?: [];
        $state = $trainee['state_reservation_category'] ?? null;
        return array_keys(array_filter([
            'CHOSEN' => true,
            'FEMALE' => ($trainee['gender'] ?? null) === 'FEMALE',
            'SC_ST' => in_array($trainee['category'] ?? null, ['SC', 'ST'], true),
            'BC_EBC' => in_array($state, ['BC', 'EBC'], true),
            'EWS' => (int) ($trainee['economically_weaker_section'] ?? 0) === 1,
            'PWD' => (int) ($trainee['has_disability'] ?? 0) === 1,
        ]));
    }

    /**
     * Asks for the concession of a newly opened account: the one worth most among those for the trainee's groups. It stays
     * a request until the Principal approves it. Call inside the transaction that posted the charges.
     */
    public static function requestForNewAccount(PDO $db, int $instituteId, int $accountId, int $userId): void
    {
        $query = $db->prepare("SELECT * FROM fee_concessions WHERE institute_id = ? AND status = 'ACTIVE' AND applies_to <> 'CHOSEN' ORDER BY id");
        $query->execute([$instituteId]);
        $concessions = $query->fetchAll(PDO::FETCH_ASSOC);
        if ($concessions === []) return;
        $groups = self::groupsOf($db, $instituteId, $accountId);
        $best = null;
        foreach ($concessions as $concession) {
            if (!in_array($concession['applies_to'], $groups, true)) continue;
            $terms = FeePosting::concessionTerms($concession);
            try {
                $amount = FeePosting::percentAmount($db, $instituteId, $accountId, $terms);
            } catch (FeePostingException) {
                continue; // For example a second-year concession in a one-year trade.
            }
            if ($best === null || $amount > $best[0]) $best = [$amount, $terms, $concession['concession_name']];
        }
        if ($best !== null) FeePosting::insertWaiver($db, $instituteId, $userId, $accountId, $best[0], "Concession: {$best[2]}", $best[1]);
    }
}
