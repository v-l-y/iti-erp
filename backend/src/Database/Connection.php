<?php

declare(strict_types=1);

namespace ItiErp\Database;

use PDO;
use RuntimeException;

final class Connection
{
    /** @param array<string, string> $config */
    public static function open(array $config): PDO
    {
        $host = $config['DB_HOST'] ?? '127.0.0.1';
        $port = $config['DB_PORT'] ?? '3306';
        $name = $config['DB_NAME'] ?? '';
        $user = $config['DB_USER'] ?? '';
        if ($name === '' || $user === '' || !ctype_digit($port)) {
            throw new RuntimeException('Incomplete database configuration');
        }
        return new PDO(sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $host, $port, $name), $user, $config['DB_PASSWORD'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
    }
}
