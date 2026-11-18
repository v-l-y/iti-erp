<?php

declare(strict_types=1);

namespace ItiErp\Fee;

use InvalidArgumentException;

/** INR money: operate only on integer paise; never use float arithmetic. */
final class Money
{
    public static function paise(string $amount): int
    {
        if (!preg_match('/^(0|[1-9][0-9]{0,9})(?:\.([0-9]{1,2}))?$/D', $amount, $m)) {
            throw new InvalidArgumentException('Invalid INR amount');
        }

        $paise = (int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0');
        if ($paise > 999999999999) {
            throw new InvalidArgumentException('Amount exceeds DECIMAL(12,2)');
        }
        return $paise;
    }

    public static function decimal(int $paise): string
    {
        if ($paise < 0 || $paise > 999999999999) {
            throw new InvalidArgumentException('Amount out of range');
        }
        return intdiv($paise, 100) . '.' . str_pad((string) ($paise % 100), 2, '0', STR_PAD_LEFT);
    }

    public static function positive(string $amount): int
    {
        $n = self::paise($amount);
        if ($n === 0) {
            throw new InvalidArgumentException('Amount must be positive');
        }
        return $n;
    }
}
