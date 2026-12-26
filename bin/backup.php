<?php

declare(strict_types=1);

/*
 * Backs up the SQLite database to data/backups/ and deletes copies older than "backup_keep_days".
 * Cron example, every night at 03:15:
 *
 *   15 3 * * * /usr/bin/php /path/to/marksurvey/bin/backup.php
 *
 * PostgreSQL and MySQL have their own tools; the script prints a ready example for them.
 */

use MarkSurvey\Config;
use MarkSurvey\Log;
use MarkSurvey\Storage\Backup;
use MarkSurvey\Storage\Database;

if (PHP_SAPI !== 'cli' && isset($_SERVER['REQUEST_METHOD'])) {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/src/autoload.php';

$config = Config::load(dirname(__DIR__));
$driver = $config->get('db.driver');
if ($driver !== 'sqlite') {
    fwrite(STDERR, "This script backs up SQLite only. Use the database's own tool, for example:\n");
    fwrite(STDERR, $driver === 'pgsql'
        ? '  15 3 * * * pg_dump -Fc -f /path/to/backups/survey-$(date +\%F).dump survey' . "\n"
        : '  15 3 * * * mysqldump --single-transaction survey > /path/to/backups/survey-$(date +\%F).sql' . "\n");
    exit(2);
}

$log = new Log($config->dataDir() . '/app.log');
try {
    $path = substr((string) $config->get('db.dsn'), strlen('sqlite:'));
    $backup = new Backup(Database::connect($config)->pdo, $path, $config->dataDir() . '/backups');
    $result = $backup->create();
    $deleted = $backup->prune((int) $config->get('backup_keep_days', 14), time());
    if ($result['method'] === 'copy') {
        $log->write('warning', 'Backup: VACUUM INTO failed, a file copy (fallback) was made');
    }
    printf("%s (%s), old copies deleted: %d\n", $result['file'], $result['method'], $deleted);
} catch (Throwable $e) {
    $log->write('error', 'Backup failed: ' . $e->getMessage());
    fwrite(STDERR, 'Backup failed: ' . $e->getMessage() . "\n");
    exit(1);
}
