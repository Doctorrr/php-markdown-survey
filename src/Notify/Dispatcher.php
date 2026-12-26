<?php

declare(strict_types=1);

namespace MarkSurvey\Notify;

use MarkSurvey\Config;
use MarkSurvey\Log;
use MarkSurvey\Storage\Database;
use MarkSurvey\Storage\Ulid;

/**
 * Notification queue. Each channel runs in its own background process; when that is not possible,
 * the web process sends the messages itself after the reply. Cron repeats failed ones.
 */
final class Dispatcher
{
    private const int MAX_ATTEMPTS = 6;
    private const int LEASE = 120;
    private const int WEB_BATCH = 5;

    public function __construct(
        private readonly Config $config,
        private readonly Database $db,
        private readonly Log $log,
    ) {
    }

    /** @return array<string,Notifier> configured channels only */
    public function channels(): array
    {
        $channels = [];
        $outgoing = new OutgoingAddress((string) $this->config->get('outgoing_ip', ''));
        if ((string) $this->config->get('notify.email.to', '') !== '') {
            $channels['email'] = new EmailNotifier((array) $this->config->get('notify.email'), $this->log, null, $outgoing);
        }
        if ((string) $this->config->get('notify.telegram.bot_token', '') !== '') {
            $channels['telegram'] = new TelegramNotifier((array) $this->config->get('notify.telegram'), $outgoing);
        }
        return $channels;
    }

    public function enqueue(string $responseId): void
    {
        foreach (array_keys($this->channels()) as $channel) {
            $this->db->run(
                'INSERT INTO notifications (id, response_id, channel, attempts, next_at) VALUES (?, ?, ?, 0, ?)',
                [Ulid::make(), $responseId, $channel, time()],
            );
        }
    }

    /** Starts sending without making the visitor wait. */
    public function start(): void
    {
        $channels = array_keys($this->channels());
        if ($channels === []) {
            return;
        }
        ignore_user_abort(true);
        // Without the first two functions the reply still leaves now, unless the web server buffers it.
        match (true) {
            function_exists('fastcgi_finish_request') => fastcgi_finish_request(),
            function_exists('litespeed_finish_request') => litespeed_finish_request(),
            default => flush(),
        };
        $php = $this->backgroundPhp($problem);
        if ($php === null) {
            $this->log->write('warning', "Background PHP does not work, sending from the web process instead: {$problem}");
        }
        foreach ($channels as $channel) {
            if ($php === null) {
                $this->work($channel, self::WEB_BATCH);
            } else {
                exec($this->command($php, $channel) . ' > /dev/null 2>&1 &');
            }
        }
    }

    /** @return array<string,string|null> channel => error, null when the test message was accepted */
    public function test(): array
    {
        $results = [];
        foreach ($this->channels() as $channel => $notifier) {
            try {
                $notifier->send('MarkSurvey: test message', 'Notifications work.', []);
                $results[$channel] = null;
            } catch (\Throwable $e) {
                $results[$channel] = $e->getMessage();
            }
        }
        return $results;
    }

    public function unsent(): int
    {
        return (int) $this->db->run('SELECT COUNT(*) FROM notifications WHERE sent_at IS NULL')->fetchColumn();
    }

    /** Makes every unsent message due now. */
    public function retry(): void
    {
        $this->db->run('UPDATE notifications SET attempts = 0, next_at = 0 WHERE sent_at IS NULL');
    }

    /** Sends due messages of one channel. Returns the number sent. */
    public function work(string $channel, int $limit = 50): int
    {
        $notifier = $this->channels()[$channel] ?? null;
        if ($notifier === null) {
            return 0;
        }
        $sent = 0;
        $jobs = $this->db->run(
            'SELECT id, response_id, attempts, next_at FROM notifications'
            . ' WHERE channel = ? AND sent_at IS NULL AND attempts < ? AND next_at <= ? ORDER BY id LIMIT ' . $limit,
            [$channel, self::MAX_ATTEMPTS, time()],
        )->fetchAll();
        foreach ($jobs as $job) {
            // Taking the job moves next_at forward, so only one worker gets it. Failed jobs return with a growing delay.
            $attempt = (int) $job['attempts'] + 1;
            $claimed = $this->db->run(
                'UPDATE notifications SET attempts = ?, next_at = ? WHERE id = ? AND attempts = ? AND sent_at IS NULL',
                [$attempt, time() + self::LEASE * 2 ** ($attempt - 1), $job['id'], (int) $job['attempts']],
            )->rowCount();
            if ($claimed === 0) {
                continue;
            }
            try {
                $this->deliver($notifier, $job['response_id']);
                $this->db->run(
                    'UPDATE notifications SET sent_at = ? WHERE id = ?',
                    [gmdate('Y-m-d\TH:i:s\Z'), $job['id']],
                );
                $sent++;
            } catch (\Throwable $e) {
                $this->log->write('error', "Notification {$channel}, attempt {$attempt}: " . $e->getMessage());
            }
        }
        return $sent;
    }

    private function deliver(Notifier $notifier, string $responseId): void
    {
        $row = $this->db->run('SELECT * FROM responses WHERE id = ?', [$responseId])->fetch();
        if ($row === false) {
            return; // Merged into a newer submission, which has its own notification.
        }
        $answers = $notifier->includesAnswers() ? json_decode($row['data_text'], true, 16, JSON_THROW_ON_ERROR) : [];
        $kind = $row['updated_at'] === $row['completed_at'] ? 'New response' : 'Updated response';
        $notifier->send(
            "{$kind}: {$row['survey']}",
            "Survey: {$row['survey']} ({$row['locale']})\nTime: {$row['updated_at']}\nID: {$row['id']}",
            $answers,
        );
    }

    /** Finds a command-line PHP that can really run the worker: hostings often have several versions. */
    public function backgroundPhp(?string &$problem = null): ?string
    {
        if (!function_exists('exec') || PHP_OS_FAMILY === 'Windows') {
            $problem = 'exec() is not available';
            return null;
        }
        $version = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
        $configured = (string) $this->config->get('notify.php_cli', '');
        $candidates = $configured !== '' ? [$configured] : array_unique([
            PHP_BINDIR . '/php' . $version, PHP_BINDIR . '/php', '/usr/bin/php' . $version, '/usr/bin/php', '/usr/local/bin/php',
        ]);
        $problems = [];
        foreach ($candidates as $php) {
            $output = [];
            @exec($this->command($php, 'check') . ' 2>&1', $output);
            $last = trim((string) end($output));
            if ($last === 'ready') {
                return $php;
            }
            $problems[] = $php . ': ' . ($last === '' ? 'no output' : mb_strimwidth($last, 0, 200, '…', 'UTF-8'));
        }
        $problem = implode('; ', $problems);
        return null;
    }

    private function command(string $php, string $argument): string
    {
        return escapeshellarg($php) . ' ' . escapeshellarg($this->config->root . '/bin/worker.php') . ' '
            . escapeshellarg($argument);
    }
}
