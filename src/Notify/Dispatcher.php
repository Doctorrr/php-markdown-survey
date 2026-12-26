<?php

declare(strict_types=1);

namespace MarkSurvey\Notify;

use MarkSurvey\Config;
use MarkSurvey\Log;
use MarkSurvey\Storage\Database;
use MarkSurvey\Storage\Ulid;

/**
 * Notification queue. Each channel runs in its own background process; when processes are not
 * available, the queue is sent after the reply (PHP-FPM) or by the cron job.
 */
final class Dispatcher
{
    private const int MAX_ATTEMPTS = 6;
    private const int LEASE = 120;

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
        $left = array_filter($channels, fn (string $channel): bool => !$this->spawn($channel));
        if ($left !== [] && function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
            foreach ($left as $channel) {
                $this->work($channel);
            }
        }
        // Anything still queued is picked up by bin/worker.php from cron.
    }

    /** Sends due messages of one channel. Returns the number sent. */
    public function work(string $channel): int
    {
        $notifier = $this->channels()[$channel] ?? null;
        if ($notifier === null) {
            return 0;
        }
        $sent = 0;
        $jobs = $this->db->run(
            'SELECT id, response_id, attempts, next_at FROM notifications'
            . ' WHERE channel = ? AND sent_at IS NULL AND attempts < ? AND next_at <= ? ORDER BY id LIMIT 50',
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

    private function spawn(string $channel): bool
    {
        if (!function_exists('exec') || PHP_OS_FAMILY === 'Windows') {
            return false;
        }
        $php = (string) $this->config->get('notify.php_cli', '');
        if ($php === '') {
            foreach ([PHP_BINDIR . '/php', '/usr/bin/php', '/usr/local/bin/php'] as $candidate) {
                if (@is_executable($candidate)) {
                    $php = $candidate;
                    break;
                }
            }
        }
        if ($php === '') {
            return false;
        }
        $command = escapeshellarg($php) . ' ' . escapeshellarg($this->config->root . '/bin/worker.php') . ' '
            . escapeshellarg($channel) . ' > /dev/null 2>&1 & echo started';
        return @exec($command) === 'started';
    }
}
