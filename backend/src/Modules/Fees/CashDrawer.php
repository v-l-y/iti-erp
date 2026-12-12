<?php
declare(strict_types=1);

require_once __DIR__ . '/../../Core/bootstrap.php';

/**
 * Cash drawer arithmetic shared by drawer close, cash refunds, reversals and manual adjustments.
 * The session row is locked by the caller's transaction before a payout is checked.
 */
final class CashDrawer
{
    /** @return int opening cash plus every recorded inflow minus every outflow, in paise */
    public static function balanceCents(PDO $pdo, int $instituteId, int $drawerId): int
    {
        $query = $pdo->prepare(
            "SELECT opening_balance FROM cash_drawer_sessions
             WHERE id = ? AND institute_id = ? AND status = 'OPEN' FOR UPDATE"
        );
        $query->execute([$drawerId, $instituteId]);
        $opening = $query->fetchColumn();
        if ($opening === false) {
            throw new CashDrawerException('DRAWER_NOT_OPEN', 'Open cash drawer was not found.', 404);
        }

        $movements = $pdo->prepare(
            "SELECT COALESCE(SUM(CASE WHEN movement_type IN ('PAYMENT_IN','ADJUSTMENT_IN') THEN amount ELSE -amount END),0)
             FROM cash_drawer_movements WHERE institute_id = ? AND cash_drawer_session_id = ?"
        );
        $movements->execute([$instituteId, $drawerId]);
        $openingCents = Money::parseCents((string) $opening);
        $movementCents = Money::parseSignedCents((string) $movements->fetchColumn());
        if ($openingCents === false || $movementCents === false) {
            throw new RuntimeException('Invalid cash drawer balance.');
        }
        return $openingCents + $movementCents;
    }

    /** Refuses a cash payout that the drawer cannot cover. */
    public static function requirePayoutCapacity(PDO $pdo, int $instituteId, int $drawerId, int $amountCents, string $message): void
    {
        if ($amountCents > self::balanceCents($pdo, $instituteId, $drawerId)) {
            throw new CashDrawerException('CASH_DRAWER_INSUFFICIENT', $message, 422);
        }
    }
}

final class CashDrawerException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status = 422,
    ) {
        parent::__construct($message);
    }
}
