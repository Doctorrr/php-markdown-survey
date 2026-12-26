<?php

declare(strict_types=1);

namespace MarkSurvey\Notify;

use MarkSurvey\Log;

/** Plain-text email through SMTP, falling back to PHP mail() when SMTP is not configured or fails. */
final class EmailNotifier implements Notifier
{
    private readonly \Closure $mail;

    /**
     * @param array<string,mixed> $settings the "notify.email" block of config.php
     * @param (\Closure(string,string,string,string,string): bool)|null $mail replacement for mail() in tests
     */
    public function __construct(
        private readonly array $settings,
        private readonly Log $log,
        ?\Closure $mail = null,
        private readonly OutgoingAddress $outgoing = new OutgoingAddress(),
    ) {
        $this->mail = $mail ?? static fn (string $to, string $subject, string $body, string $headers, string $params): bool
            => function_exists('mail') && @mail($to, $subject, $body, $headers, $params);
    }

    public function includesAnswers(): bool
    {
        return (bool) ($this->settings['include_answers'] ?? true);
    }

    public function send(string $subject, string $summary, array $answers): void
    {
        $to = $this->address('to');
        $from = $this->address('from', $to);
        $text = $summary . "\n";
        foreach ($answers as $answer) {
            $text .= "\n{$answer['q']}\n  " . str_replace("\n", "\n  ", $answer['a']) . "\n";
        }
        $body = chunk_split(base64_encode($text));
        $subject = self::encodeHeader($subject);
        $headers = "From: {$from}\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: base64\r\nAuto-Submitted: auto-generated";

        $smtp = (array) ($this->settings['smtp'] ?? []);
        if (($smtp['host'] ?? '') !== '') {
            $id = bin2hex(random_bytes(12)) . '@' . substr((string) strrchr($from, '@'), 1);
            try {
                new SmtpClient(
                    (string) $smtp['host'],
                    (int) ($smtp['port'] ?? 587),
                    (string) ($smtp['encryption'] ?? 'tls'),
                    (string) ($smtp['user'] ?? ''),
                    (string) ($smtp['pass'] ?? ''),
                    (int) ($smtp['timeout'] ?? 10),
                    $this->outgoing,
                )->send($from, $to, "To: {$to}\r\nSubject: {$subject}\r\nDate: " . date(DATE_RFC2822)
                    . "\r\nMessage-ID: <{$id}>\r\n{$headers}\r\n\r\n{$body}");
                return;
            } catch (\RuntimeException $e) {
                $this->log->write('warning', $e->getMessage() . '; falling back to mail()');
            }
        }
        if (!($this->mail)($to, $subject, $body, $headers, '-f' . $from)) {
            throw new \RuntimeException('mail() did not accept the message');
        }
    }

    /** Encodes a header value. Line breaks are removed first, so extra headers cannot be injected. */
    public static function encodeHeader(string $value): string
    {
        $value = trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value) ?? '');
        if (preg_match('/^[\x20-\x7E]*$/D', $value) && strlen($value) < 70) {
            return $value;
        }
        $words = array_map(
            static fn (string $part): string => '=?UTF-8?B?' . base64_encode($part) . '?=',
            mb_str_split(mb_substr($value, 0, 200, 'UTF-8'), 11, 'UTF-8'),
        );
        return implode("\r\n ", $words);
    }

    private function address(string $key, string $default = ''): string
    {
        $address = (string) ($this->settings[$key] ?? '') ?: $default;
        // Also protects the "-f" parameter of mail() from shell characters.
        if (filter_var($address, FILTER_VALIDATE_EMAIL) === false || !preg_match('/^[A-Za-z0-9._+@-]+$/D', $address)) {
            throw new \RuntimeException("config: notify.email.{$key} is not a valid address");
        }
        return $address;
    }
}
