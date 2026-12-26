<?php

declare(strict_types=1);

namespace MarkSurvey\Notify;

/** Minimal SMTP client: STARTTLS or implicit TLS, AUTH LOGIN, one message per connection. */
final class SmtpClient
{
    /** @var resource */
    private $socket;

    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly string $encryption,
        private readonly string $user,
        private readonly string $pass,
        private readonly int $timeout,
        private readonly OutgoingAddress $outgoing = new OutgoingAddress(),
    ) {
    }

    /** @param string $message complete message with headers and CRLF line ends */
    public function send(string $from, string $to, string $message): void
    {
        $target = $this->outgoing->target($this->host);
        $context = stream_context_create(
            ['ssl' => ['peer_name' => $this->host, 'SNI_enabled' => true]] + $this->outgoing->context(),
        );
        $scheme = $this->encryption === 'ssl' ? 'ssl' : 'tcp';
        $socket = @stream_socket_client(
            "{$scheme}://{$target}:{$this->port}",
            $code,
            $error,
            $this->timeout,
            STREAM_CLIENT_CONNECT,
            $context,
        );
        if ($socket === false) {
            throw new \RuntimeException("SMTP server is unavailable: {$error}");
        }
        $this->socket = $socket;
        stream_set_timeout($socket, $this->timeout);
        try {
            $this->expect(220);
            $hello = 'EHLO ' . (gethostname() ?: 'localhost');
            $this->command($hello, 250);
            if ($this->encryption === 'tls') {
                $this->command('STARTTLS', 220);
                if (@stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) !== true) {
                    throw new \RuntimeException('SMTP: TLS negotiation failed');
                }
                $this->command($hello, 250);
            }
            if ($this->user !== '') {
                $this->command('AUTH LOGIN', 334);
                $this->command(base64_encode($this->user), 334, 'user name');
                $this->command(base64_encode($this->pass), 235, 'password');
            }
            $this->command("MAIL FROM:<{$from}>", 250);
            $this->command("RCPT TO:<{$to}>", 250);
            $this->command('DATA', 354);
            $body = preg_replace('/^\./m', '..', $message) ?? $message;
            $this->write(rtrim($body, "\r\n") . "\r\n.\r\n");
            $this->expect(250);
            // The message is accepted; a failed goodbye must not cause a duplicate.
            @fwrite($socket, "QUIT\r\n");
        } finally {
            fclose($socket);
        }
    }

    private function command(string $line, int $expected, ?string $logAs = null): void
    {
        $this->write($line . "\r\n");
        $this->expect($expected, $logAs ?? $line);
    }

    private function write(string $data): void
    {
        for ($sent = 0, $size = strlen($data); $sent < $size;) {
            $count = @fwrite($this->socket, substr($data, $sent));
            if ($count === false || $count === 0) {
                throw new \RuntimeException('SMTP: connection lost');
            }
            $sent += $count;
        }
    }

    private function expect(int $expected, string $after = 'connect'): void
    {
        do {
            $line = fgets($this->socket, 2048);
            if ($line === false) {
                throw new \RuntimeException("SMTP: no reply after {$after}");
            }
        } while (isset($line[3]) && $line[3] === '-');
        if ((int) substr($line, 0, 3) !== $expected) {
            throw new \RuntimeException("SMTP: unexpected reply after {$after}: " . trim($line));
        }
    }
}
