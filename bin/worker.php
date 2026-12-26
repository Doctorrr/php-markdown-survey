<?php

declare(strict_types=1);

// Sends queued notifications. The site starts it after every submission; cron retries failed messages:
//
//   */5 * * * * /usr/bin/php /path/to/marksurvey/bin/worker.php
//
// The site starts this file with the PHP from "notify.php_cli" in the config, or finds one itself: see Dispatcher.
// In cron and by hand, the PHP is the one you type in the command.
//
// Usage: php bin/worker.php [email|telegram]   send what is due, all channels or one
//        php bin/worker.php test               send a test message now and show the result
//        php bin/worker.php retry              send everything unsent, including messages that ran out of attempts
//        php bin/worker.php check              print "ready" if this PHP can send (used by the site)

use MarkSurvey\Config;
use MarkSurvey\Log;
use MarkSurvey\Notify\Dispatcher;
use MarkSurvey\Storage\Database;

// A process started by a CGI site inherits REQUEST_METHOD, so it alone does not mean a web request.
if (PHP_SAPI !== 'cli' && isset($_SERVER['REQUEST_METHOD'])) {
    http_response_code(404);
    exit;
}
if (PHP_VERSION_ID < 80400) {
    echo 'this is PHP ' . PHP_VERSION . ", 8.4 or newer is needed\n";
    exit(1);
}

require dirname(__DIR__) . '/src/autoload.php';

$command = $argv[1] ?? '';
try {
    $config = Config::load(dirname(__DIR__));
    $dispatcher = new Dispatcher($config, Database::connect($config), new Log($config->dataDir() . '/app.log'));
    $channels = array_keys($dispatcher->channels());
} catch (Throwable $e) {
    echo $e->getMessage() . "\n";
    exit(1);
}
if ($command === 'check') {
    echo "ready\n";
    exit;
}
if ($command === 'test') {
    if ($channels === []) {
        echo "No channel is configured: set notify.email.to or notify.telegram.bot_token.\n";
        exit(1);
    }
    $failed = false;
    foreach ($dispatcher->test() as $channel => $error) {
        $failed = $failed || $error !== null;
        echo $channel . ': ' . ($error ?? 'the test message is accepted') . "\n";
    }
    $php = $dispatcher->backgroundPhp($problem);
    echo 'PHP the site uses for background sending: ' . ($php ?? "none works, the site will send by itself ({$problem})") . "\n";
    printf("Unsent messages in the queue: %d\n", $dispatcher->unsent());
    exit($failed ? 1 : 0);
}
if ($command === 'retry') {
    $dispatcher->retry();
} elseif ($command !== '') {
    $channels = array_intersect($channels, [$command]);
}
foreach ($channels as $channel) {
    printf("%s: %d sent\n", $channel, $dispatcher->work($channel));
}
