<?php

declare(strict_types=1);

namespace MarkSurvey\Storage;

use MarkSurvey\Config;

/** Thin PDO wrapper for SQLite, PostgreSQL and MySQL/MariaDB. All values are bound, never concatenated. */
final class Database
{
    public const array DRIVERS = ['sqlite', 'pgsql', 'mysql'];

    private function __construct(public readonly \PDO $pdo, public readonly string $driver)
    {
    }

    public static function connect(Config $config): self
    {
        $driver = (string) $config->get('db.driver');
        $dsn = (string) $config->get('db.dsn');
        if (!in_array($driver, self::DRIVERS, true) || !str_starts_with($dsn, $driver . ':')) {
            throw new \RuntimeException('config: db.driver must be sqlite, pgsql or mysql and match db.dsn');
        }
        $pdo = new \PDO($dsn, $config->get('db.user'), $config->get('db.pass'), [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $db = new self($pdo, $driver);
        if ($driver === 'sqlite') {
            $file = substr($dsn, 7);
            if (is_file($file) && (fileperms($file) & 0o077) !== 0) {
                @chmod($file, 0o600); // Other accounts on a shared server must not read the answers.
            }
            $pdo->exec('PRAGMA busy_timeout = 5000');
            $pdo->exec('PRAGMA journal_mode = WAL');
            $pdo->exec('PRAGMA synchronous = NORMAL');
        }
        $db->ensureSchema();
        return $db;
    }

    /** @param list<string|int|null> $parameters */
    public function run(string $sql, array $parameters = []): \PDOStatement
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($parameters);
        return $statement;
    }

    /**
     * Runs a transaction and repeats it after a unique-key conflict or a deadlock.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function transaction(callable $work): mixed
    {
        for ($attempt = 1; ; $attempt++) {
            // SQLite must take the write lock up front: upgrading a read lock fails without waiting.
            $this->driver === 'sqlite' ? $this->pdo->exec('BEGIN IMMEDIATE') : $this->pdo->beginTransaction();
            try {
                $result = $work();
                $this->driver === 'sqlite' ? $this->pdo->exec('COMMIT') : $this->pdo->commit();
                return $result;
            } catch (\Throwable $e) {
                $this->driver === 'sqlite' ? $this->pdo->exec('ROLLBACK') : $this->pdo->rollBack();
                $retry = $e instanceof \PDOException && (self::isConflict($e) || self::isDeadlock($e));
                if (!$retry || $attempt >= 5) {
                    throw $e;
                }
                usleep(random_int(5_000, 30_000) * $attempt);
            }
        }
    }

    public static function isConflict(\PDOException $e): bool
    {
        return in_array((string) $e->getCode(), ['23000', '23505'], true);
    }

    private static function isDeadlock(\PDOException $e): bool
    {
        // 1020: MariaDB snapshot conflict ("Record has changed since last read").
        return in_array((string) $e->getCode(), ['40001', '40P01'], true) || ($e->errorInfo[1] ?? null) === 1020;
    }

    private function ensureSchema(): void
    {
        try {
            $this->pdo->query('SELECT 1 FROM notifications WHERE 1 = 0');
            return;
        } catch (\PDOException) {
            // The tables do not exist yet.
        }
        $schema = (string) file_get_contents(__DIR__ . '/schema/' . $this->driver . '.sql');
        for ($attempt = 1; ; $attempt++) {
            try {
                foreach (array_filter(array_map(trim(...), explode(';', $schema))) as $statement) {
                    $this->pdo->exec($statement);
                }
                return;
            } catch (\PDOException $e) {
                // Parallel first requests can race in PostgreSQL even with IF NOT EXISTS.
                if ($attempt >= 3) {
                    throw $e;
                }
                usleep(50_000);
            }
        }
    }
}
