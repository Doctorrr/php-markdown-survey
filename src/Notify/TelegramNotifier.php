<?php

declare(strict_types=1);

namespace MarkSurvey\Notify;

/** Telegram Bot API message without parse_mode, so answers are never interpreted as markup. */
final class TelegramNotifier implements Notifier
{
    private const int LIMIT = 4000;

    /** @param array<string,mixed> $settings the "notify.telegram" block of config.php */
    public function __construct(
        private readonly array $settings,
        private readonly OutgoingAddress $outgoing = new OutgoingAddress(),
    ) {
    }

    public function includesAnswers(): bool
    {
        return (bool) ($this->settings['include_answers'] ?? false);
    }

    public function send(string $subject, string $summary, array $answers): void
    {
        $text = $subject . "\n" . $summary;
        foreach ($answers as $answer) {
            $text .= "\n\n{$answer['q']}\n{$answer['a']}";
        }
        if (mb_strlen($text, 'UTF-8') > self::LIMIT) {
            $text = mb_substr($text, 0, self::LIMIT, 'UTF-8') . '…';
        }
        $base = (string) ($this->settings['api_url'] ?? 'https://api.telegram.org');
        $host = (string) parse_url($base, PHP_URL_HOST);
        $port = parse_url($base, PHP_URL_PORT);
        $target = $this->outgoing->target($host);
        // The connection may go to a resolved address, so the real name is given in "Host" and for the certificate.
        $base = substr_replace($base, $target, (int) strpos($base, $host), strlen($host));
        $context = stream_context_create(['ssl' => ['peer_name' => $host], 'http' => [
            'method' => 'POST',
            'header' => ['Content-Type: application/json', 'Host: ' . $host . ($port === null ? '' : ":{$port}")],
            'content' => json_encode([
                'chat_id' => (string) $this->settings['chat_id'],
                'text' => $text,
                'link_preview_options' => ['is_disabled' => true],
            ], JSON_THROW_ON_ERROR),
            'timeout' => 15,
            'ignore_errors' => true,
        ]] + $this->outgoing->context());
        // The address contains the bot token: keep it out of every error message.
        $reply = @file_get_contents("{$base}/bot{$this->settings['bot_token']}/sendMessage", false, $context);
        $result = $reply === false ? null : json_decode($reply, true);
        if (!is_array($result) || ($result['ok'] ?? false) !== true) {
            $reason = is_array($result) ? (string) ($result['description'] ?? 'unknown error') : 'no reply';
            throw new \RuntimeException('Telegram: ' . $reason);
        }
    }
}
