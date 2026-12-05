<?php
declare(strict_types=1);

final class Database
{
    private static ?PDO $connection = null;

    /** Rolls back an open transaction on the request's connection, if one was opened and not committed. */
    public static function rollBackOpenTransaction(): void
    {
        if (self::$connection instanceof PDO && self::$connection->inTransaction()) {
            self::$connection->rollBack();
        }
    }

    public static function connection(): PDO
    {
        if (self::$connection instanceof PDO) {
            return self::$connection;
        }

        $host = ApiConfig::get('DB_HOST');
        $port = ApiConfig::get('DB_PORT', '3306');
        $name = ApiConfig::get('DB_NAME');
        $user = ApiConfig::get('DB_USER');
        $password = ApiConfig::get('DB_PASSWORD', '');
        if (!$host || !$name || $user === null || $password === null) {
            throw new RuntimeException('Database configuration is incomplete.');
        }

        if (!ctype_digit($port) || (int) $port < 1 || (int) $port > 65535) {
            throw new RuntimeException('Database port configuration is invalid.');
        }

        $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $host, $port, $name);
        self::$connection = new PDO($dsn, $user, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        // Store and return every timestamp in UTC, whatever the server's system zone. UTC_TIMESTAMP(),
        // CURRENT_TIMESTAMP defaults and TIMESTAMP columns then agree; the UI renders them in Asia/Kolkata.
        // Calendar dates (DATE columns) are unaffected.
        self::$connection->exec("SET time_zone = '+00:00'");

        return self::$connection;
    }
}
