<?php

declare(strict_types=1);

namespace MarkSurvey\Notify;

/** Telegram Bot API message without parse_mode, so answers are never interpreted as markup. */
final class TelegramNotifier implements Notifier
{
    private const int LIMIT = 4000;
    private const int TIMEOUT = 15;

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
        $body = json_encode([
            'chat_id' => trim((string) ($this->settings['chat_id'] ?? '')),
            'text' => $text,
            'link_preview_options' => ['is_disabled' => true],
        ], JSON_THROW_ON_ERROR);
        $base = (string) ($this->settings['api_url'] ?? 'https://api.telegram.org');
        $token = trim((string) $this->settings['bot_token']);
        [$reply, $error] = extension_loaded('curl')
            ? $this->curl("{$base}/bot{$token}/sendMessage", $body)
            : $this->stream($base, "/bot{$token}/sendMessage", $body);
        $result = $reply === null ? null : json_decode($reply, true);
        if (!is_array($result) || ($result['ok'] ?? false) !== true) {
            $reason = is_array($result) ? (string) ($result['description'] ?? 'unknown error') : ($error ?: 'unexpected reply');
            // The address contains the bot token: keep it out of every error message.
            throw new \RuntimeException('Telegram: ' . str_replace($token, '***', $reason));
        }
    }

    /**
     * Preferred: works with allow_url_fopen off and moves on quickly when IPv6 is broken.
     *
     * @return array{?string,string} reply and error
     */
    private function curl(string $url, string $body): array
    {
        $this->outgoing->target((string) parse_url($url, PHP_URL_HOST));
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => self::TIMEOUT,
        ] + $this->outgoing->curlOptions());
        $reply = curl_exec($curl);
        return [is_string($reply) ? $reply : null, curl_error($curl)];
    }

    /** @return array{?string,string} reply and error */
    private function stream(string $base, string $path, string $body): array
    {
        if (!filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOL)) {
            return [null, 'enable the PHP extension "curl" or the setting allow_url_fopen'];
        }
        $host = (string) parse_url($base, PHP_URL_HOST);
        $port = parse_url($base, PHP_URL_PORT);
        $target = $this->outgoing->target($host);
        // The connection may go to a resolved address, so the real name is given in "Host" and for the certificate.
        $base = substr_replace($base, $target, (int) strpos($base, $host), strlen($host));
        $context = stream_context_create(['ssl' => ['peer_name' => $host], 'http' => [
            'method' => 'POST',
            'header' => ['Content-Type: application/json', 'Host: ' . $host . ($port === null ? '' : ":{$port}")],
            'content' => $body,
            'timeout' => self::TIMEOUT,
            'ignore_errors' => true,
        ]] + $this->outgoing->context());
        error_clear_last();
        $reply = @file_get_contents($base . $path, false, $context);
        return $reply === false ? [null, error_get_last()['message'] ?? 'no reply'] : [$reply, ''];
    }
}
