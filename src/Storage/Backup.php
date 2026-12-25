<?php

declare(strict_types=1);

namespace MarkSurvey\Storage;

/** SQLite backup: VACUUM INTO first, a checked file copy as the fallback. */
final class Backup
{
    public function __construct(private readonly \PDO $pdo, private readonly string $database, private readonly string $dir)
    {
    }

    /** @return array{file:string,method:string} */
    public function create(bool $forceCopy = false): array
    {
        if (!is_dir($this->dir) && !mkdir($this->dir, 0700, true) && !is_dir($this->dir)) {
            throw new \RuntimeException('Cannot create the backup directory');
        }
        $file = $this->dir . '/survey-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.sqlite';
        $method = 'vacuum';
        try {
            if ($forceCopy) {
                throw new \RuntimeException('copy requested');
            }
            $this->pdo->prepare('VACUUM INTO ?')->execute([$file]);
        } catch (\Throwable) {
            $method = 'copy';
            @unlink($file);
            $this->copy($file);
        }
        chmod($file, 0600);
        $check = new \PDO('sqlite:' . $file)->query('PRAGMA integrity_check')->fetchColumn();
        if ($check !== 'ok') {
            unlink($file);
            throw new \RuntimeException('The backup failed the integrity check and was deleted');
        }
        return ['file' => $file, 'method' => $method];
    }

    /** Deletes old backups made by this tool. @return int number of deleted files */
    public function prune(int $days, int $now): int
    {
        $deleted = 0;
        foreach (glob($this->dir . '/survey-*.sqlite') ?: [] as $file) {
            if (filemtime($file) < $now - $days * 86400 && unlink($file)) {
                $deleted++;
            }
        }
        return $deleted;
    }

    private function copy(string $file): void
    {
        // Move everything from the write-ahead log into the main file, then block writers while copying.
        $this->pdo->query('PRAGMA wal_checkpoint(TRUNCATE)')->fetchAll();
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            if (!copy($this->database, $file)) {
                throw new \RuntimeException('Cannot copy the database file');
            }
        } finally {
            $this->pdo->exec('ROLLBACK');
        }
    }
}
