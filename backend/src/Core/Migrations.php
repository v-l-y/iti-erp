<?php
declare(strict_types=1);

/** The schema_migrations register: the frozen baseline plus numbered files in backend/database/migrations. */
final class Migrations
{
    public const BASELINE = 'baseline_2026_12_19';
    private const DIRECTORY = __DIR__ . '/../../database/migrations';

    public function __construct(private readonly PDO $db)
    {
    }

    /** @return array<string, string> migration name => file path, in number order */
    public static function files(): array
    {
        $files = [];
        $numbers = [];
        foreach (glob(self::DIRECTORY . '/*.php') ?: [] as $path) {
            $name = basename($path, '.php');
            if (preg_match('/\A(\d{4})_[a-z0-9_]{1,80}\z/', $name, $match) !== 1 || isset($numbers[$match[1]])) {
                throw new RuntimeException("Migration file {$name}.php needs a unique name like 0001_short_name.php.");
            }
            $numbers[$match[1]] = true;
            $files[$name] = $path;
        }
        ksort($files);
        return $files;
    }

    /** @return list<string> empty when the register does not exist yet */
    public function applied(): array
    {
        $exists = $this->db->query(
            "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'schema_migrations'"
        )->fetchColumn();
        return (int) $exists === 0 ? [] : $this->db->query('SELECT name FROM schema_migrations ORDER BY name')->fetchAll(PDO::FETCH_COLUMN);
    }

    /** Call only after the database was checked against the baseline definitions. */
    public function recordBaseline(): void
    {
        // Same definition as in schema.sql.
        $this->db->exec('CREATE TABLE IF NOT EXISTS schema_migrations (
            name VARCHAR(100) PRIMARY KEY,
            applied_at DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $this->record(self::BASELINE);
    }

    /** A fresh schema.sql already contains the baseline and every migration. */
    public function recordFreshInstall(): void
    {
        foreach ([self::BASELINE, ...array_keys(self::files())] as $name) {
            $this->record($name);
        }
    }

    public function apply(string $name): void
    {
        $migration = require self::files()[$name];
        if (!$migration instanceof Closure) {
            throw new RuntimeException("Migration {$name} must return a function.");
        }
        $migration($this->db);
        $this->record($name);
    }

    private function record(string $name): void
    {
        $this->db->prepare(
            'INSERT INTO schema_migrations (name, applied_at) VALUES (?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE name = VALUES(name)'
        )->execute([$name]);
    }
}
