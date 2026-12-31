<?php
declare(strict_types=1);

/** The institute's closed fee months: no payment can be dated on or before the last closed day. */
final class FeeBooks
{
    /** The last closed day (YYYY-MM-DD), or null when no month is closed. Locks the row when called to post. */
    public static function closedTo(PDO $db, int $instituteId, bool $lock = false): ?string
    {
        $query = $db->prepare('SELECT closed_to FROM fee_month_closings WHERE institute_id = ? ORDER BY id DESC LIMIT 1' . ($lock ? ' FOR UPDATE' : ''));
        $query->execute([$instituteId]);
        return $query->fetchColumn() ?: null;
    }

    /** Call inside the posting transaction. */
    public static function assertOpen(PDO $db, int $instituteId, string $date): void
    {
        $closedTo = self::closedTo($db, $instituteId, true);
        if ($closedTo !== null && $date <= $closedTo) {
            throw new FeePostingException('FEE_MONTH_CLOSED', 'The fee months up to ' . DateValue::display($closedTo) . ' are closed. Use a later date, or ask the Principal to open the month again.', 409);
        }
    }
}
