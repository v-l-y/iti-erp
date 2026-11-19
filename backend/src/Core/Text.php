<?php
declare(strict_types=1);

final class Text
{
    public static function length(string $value): int|false
    {
        $length = preg_match_all('/./us', $value);
        return $length === false ? false : $length;
    }
}
