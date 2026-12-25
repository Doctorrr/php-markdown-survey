<?php

declare(strict_types=1);

// Sends queued notifications. The site starts it after every submission; cron retries failed messages
// and covers hostings where PHP cannot start processes:
//
//   */5 * * * * /usr/bin/php /path/to/marksurvey/bin/worker.php
//
// Usage: php bin/worker.php [email|telegram]

use MarkSurvey\Config;
use MarkSurvey\Log;
use MarkSurvey\Notify\Dispatcher;
use MarkSurvey\Storage\Database;

if (isset($_SERVER['REQUEST_METHOD'])) {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/src/autoload.php';

$config = Config::load(dirname(__DIR__));
$dispatcher = new Dispatcher($config, Database::connect($config), new Log($config->dataDir() . '/app.log'));
$channels = array_keys($dispatcher->channels());
if (isset($argv[1])) {
    $channels = array_intersect($channels, [$argv[1]]);
}
foreach ($channels as $channel) {
    printf("%s: %d sent\n", $channel, $dispatcher->work($channel));
}
