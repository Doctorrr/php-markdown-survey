<?php

declare(strict_types=1);

namespace MarkSurvey\Tests\Integration;

use MarkSurvey\Log;
use MarkSurvey\Notify\Dispatcher;
use MarkSurvey\Notify\EmailNotifier;
use MarkSurvey\Notify\OutgoingAddress;
use MarkSurvey\Notify\TelegramNotifier;
use MarkSurvey\Tests\AppTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class NotifyTest extends AppTestCase
{
    /** @var list<resource> */
    private array $servers = [];

    protected function tearDown(): void
    {
        foreach ($this->servers as $server) {
            proc_terminate($server);
            proc_close($server);
        }
        parent::tearDown();
    }

    private function server(string $mode): int
    {
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/../fixtures/server.php', $mode, $this->dir . '/received.txt'],
            [1 => ['pipe', 'w']],
            $pipes,
        );
        $this->servers[] = $process;
        return (int) fgets($pipes[1]);
    }

    /** @param array<string,mixed> $smtp */
    private function email(array $smtp, ?array &$calls, string $ip = ''): EmailNotifier
    {
        $calls = [];
        return new EmailNotifier(
            ['to' => 'owner@example.com', 'from' => 'survey@example.com', 'smtp' => $smtp],
            new Log($this->dir . '/app.log'),
            static function (string ...$arguments) use (&$calls): bool {
                $calls[] = $arguments;
                return true;
            },
            new OutgoingAddress($ip),
        );
    }

    public function testSmtpDelivery(): void
    {
        $smtp = ['host' => '127.0.0.1', 'port' => $this->server('smtp'), 'encryption' => 'none',
            'user' => 'u', 'pass' => 'secret-pass', 'timeout' => 3];
        $this->email($smtp, $calls)->send('Новый ответ', 'Summary', [['q' => 'Вопрос', 'a' => "one\ntwo"]]);
        self::assertSame([], $calls);
        $received = file_get_contents($this->dir . '/received.txt');
        self::assertStringContainsString('RCPT TO:<owner@example.com>', $received);
        self::assertStringContainsString(base64_encode('secret-pass'), $received);
        [$headers, $body] = explode("\r\n\r\n", explode("DATA\r\n", $received)[1], 2);
        self::assertStringContainsString('Новый ответ', mb_decode_mimeheader($headers));
        self::assertSame("Summary\n\nВопрос\n  one\n  two\n", base64_decode(explode("\r\n.", $body)[0]));
    }

    public function testFallsBackToMailWhenSmtpFails(): void
    {
        $cases = [
            ['host' => '127.0.0.1', 'port' => 1, 'encryption' => 'none', 'timeout' => 1],
            ['host' => '127.0.0.1', 'port' => $this->server('smtp-reject'), 'encryption' => 'none',
                'user' => 'u', 'pass' => 'secret-pass', 'timeout' => 3],
            ['host' => ''],
        ];
        foreach ($cases as $smtp) {
            $this->email($smtp, $calls)->send('Subject', 'Summary', []);
            self::assertCount(1, $calls);
            self::assertSame('owner@example.com', $calls[0][0]);
            self::assertSame('-fsurvey@example.com', $calls[0][4]);
        }
        $log = file_get_contents($this->dir . '/app.log');
        self::assertStringContainsString('falling back to mail()', $log);
        self::assertStringNotContainsString('secret-pass', $log);
        self::assertStringNotContainsString(base64_encode('secret-pass'), $log);
    }

    public function testTelegramSendsPlainText(): void
    {
        $url = 'http://127.0.0.1:' . $this->server('telegram');
        $settings = ['bot_token' => '1:abc', 'chat_id' => '42', 'api_url' => $url];
        new TelegramNotifier($settings)->send('New', 'Summary', [['q' => 'Q', 'a' => '*bold* <b>x</b> ' . str_repeat('я', 9000)]]);
        $body = json_decode(explode("\r\n\r\n", file_get_contents($this->dir . '/received.txt'), 2)[1], true);
        self::assertSame('42', $body['chat_id']);
        self::assertArrayNotHasKey('parse_mode', $body);
        self::assertStringContainsString('*bold* <b>x</b>', $body['text']);
        self::assertLessThanOrEqual(4096, mb_strlen($body['text']));
    }

    public function testTelegramErrorDoesNotLeakTheToken(): void
    {
        $settings = ['bot_token' => '1:abc', 'chat_id' => '42', 'api_url' => 'http://127.0.0.1:1'];
        try {
            new TelegramNotifier($settings)->send('New', 'Summary', []);
            self::fail('Expected an exception');
        } catch (\RuntimeException $e) {
            self::assertStringNotContainsString('1:abc', $e->getMessage());
        }
    }

    public function testConnectionsUseTheOutgoingIp(): void
    {
        // Linux accepts the whole 127.0.0.0/8 network; other systems may not.
        if (@stream_socket_server('tcp://127.0.0.2:0') === false) {
            self::markTestSkipped('127.0.0.2 is not available');
        }
        $peer = $this->dir . '/received.txt.peer';
        foreach (['' => '127.0.0.1:', '127.0.0.2' => '127.0.0.2:'] as $ip => $expected) {
            $smtp = ['host' => 'localhost', 'port' => $this->server('smtp'), 'encryption' => 'none', 'timeout' => 3];
            $this->email($smtp, $calls, $ip)->send('Subject', 'Summary', []);
            self::assertSame([], $calls);
            self::assertStringStartsWith($expected, (string) file_get_contents($peer));

            // Through the config, as in production.
            $port = $this->server('telegram');
            $telegram = ['bot_token' => '1:abc', 'chat_id' => '42', 'api_url' => "http://localhost:{$port}"];
            $this->configure(['outgoing_ip' => $ip, 'notify' => ['telegram' => $telegram]]);
            $channels = new Dispatcher($this->config, $this->db(), new Log($this->dir . '/app.log'))->channels();
            $channels['telegram']->send('New', 'Summary', []);
            self::assertStringStartsWith($expected, (string) file_get_contents($peer));
            $request = (string) file_get_contents($this->dir . '/received.txt');
            self::assertStringContainsString("\r\nHost: localhost:{$port}\r\n", $request);
            self::assertSame(1, substr_count($request, 'Host: '));
        }
    }

    /** @return array<string,array{string,string}> */
    public static function unusableAddresses(): array
    {
        return [
            'address of another server' => ['203.0.113.5', 'not available on this server'],
            'not an address' => ['example', 'is not an IP address'],
            'address with a port' => ['127.0.0.1:25', 'is not an IP address'],
        ];
    }

    #[DataProvider('unusableAddresses')]
    public function testNothingIsSentFromAnotherAddress(string $ip, string $reason): void
    {
        $url = 'http://127.0.0.1:' . $this->server('telegram');
        $settings = ['bot_token' => '1:abc', 'chat_id' => '42', 'api_url' => $url];
        try {
            new TelegramNotifier($settings, new OutgoingAddress($ip))->send('New', 'Summary', []);
            self::fail('Expected an exception');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString($reason, $e->getMessage());
        }
        $smtp = ['host' => '127.0.0.1', 'port' => $this->server('smtp'), 'encryption' => 'none', 'timeout' => 3];
        $this->email($smtp, $calls, $ip)->send('Subject', 'Summary', []);
        self::assertCount(1, $calls, 'mail() is still the fallback');
        self::assertStringContainsString($reason, (string) file_get_contents($this->dir . '/app.log'));
        self::assertFileDoesNotExist($this->dir . '/received.txt.peer');
    }

    public function testIpVersionsAreNotMixed(): void
    {
        if (@stream_socket_server('tcp://[::1]:0') === false) {
            self::markTestSkipped('IPv6 is not available');
        }
        self::assertSame('[::1]', new OutgoingAddress('::1')->target('[::1]'));
        $this->expectExceptionMessage('has no IPv6 address');
        new OutgoingAddress('::1')->target('127.0.0.1');
    }

    public function testQueueRetriesAndSendsOnce(): void
    {
        $telegram = ['bot_token' => '1:abc', 'chat_id' => '42', 'api_url' => 'http://127.0.0.1:1'];
        $this->configure(['notify' => ['telegram' => $telegram]]);
        $response = $this->post(['company' => 'Private name', 'consent' => '1']);
        self::assertSame(303, $response->status);
        self::assertNotNull($response->afterSend);

        $log = new Log($this->dir . '/app.log');
        self::assertSame(0, new Dispatcher($this->config, $this->db(), $log)->work('telegram'));
        $job = $this->db()->run('SELECT * FROM notifications')->fetch();
        self::assertSame(1, (int) $job['attempts']);
        self::assertGreaterThan(time(), (int) $job['next_at']);

        $telegram['api_url'] = 'http://127.0.0.1:' . $this->server('telegram');
        $this->configure(['notify' => ['telegram' => $telegram]]);
        $this->db()->run('UPDATE notifications SET next_at = 0');
        $dispatcher = new Dispatcher($this->config, $this->db(), $log);
        self::assertSame(1, $dispatcher->work('telegram'));
        self::assertSame(0, $dispatcher->work('telegram'));
        self::assertStringNotContainsString('Private name', file_get_contents($this->dir . '/received.txt'));
    }

    /** @param array<string,string> $env */
    private function worker(array $env, string ...$arguments): string
    {
        $process = proc_open([PHP_BINARY, self::ROOT . '/bin/worker.php', ...$arguments], [1 => ['pipe', 'w']], $pipes, null, $env + getenv());
        $output = (string) stream_get_contents($pipes[1]);
        proc_close($process);
        return $output;
    }

    public function testWorkerRunsWhenStartedByACgiSite(): void
    {
        self::assertStringContainsString('ready', $this->worker(['REQUEST_METHOD' => 'POST'], 'check'));
    }

    public function testWebProcessSendsWhenBackgroundPhpDoesNotWork(): void
    {
        $php = $this->dir . '/old-php';
        file_put_contents($php, "#!/bin/sh\necho 'this is PHP 7.4'\nexit 1\n");
        chmod($php, 0700);
        $telegram = ['bot_token' => '1:abc', 'chat_id' => '42', 'api_url' => 'http://127.0.0.1:' . $this->server('telegram')];
        $this->configure(['notify' => ['php_cli' => $php, 'telegram' => $telegram]]);
        $response = $this->post(['company' => 'Acme', 'consent' => '1']);
        ($response->afterSend)();
        self::assertFileExists($this->dir . '/received.txt');
        self::assertStringContainsString('this is PHP 7.4', (string) file_get_contents($this->dir . '/app.log'));
        self::assertSame(0, new Dispatcher($this->config, $this->db(), new Log($this->dir . '/app.log'))->unsent());
    }

    public function testConfiguredPhpIsUsedForBackgroundSending(): void
    {
        $php = $this->dir . '/my-php';
        file_put_contents($php, "#!/bin/sh\nexec " . escapeshellarg(PHP_BINARY) . " \"$@\"\n");
        chmod($php, 0700);
        $this->configure(['notify' => ['php_cli' => $php]]);
        self::assertSame($php, new Dispatcher($this->config, $this->db(), new Log($this->dir . '/app.log'))->backgroundPhp());
    }

    public function testRetrySendsMessagesThatRanOutOfAttempts(): void
    {
        $telegram = ['bot_token' => '1:abc', 'chat_id' => '42', 'api_url' => 'http://127.0.0.1:' . $this->server('telegram')];
        $this->configure(['notify' => ['telegram' => $telegram]]);
        $this->post(['company' => 'Acme', 'consent' => '1']);
        $this->db()->run('UPDATE notifications SET attempts = 6');
        $dispatcher = new Dispatcher($this->config, $this->db(), new Log($this->dir . '/app.log'));
        self::assertSame(0, $dispatcher->work('telegram'));
        $dispatcher->retry();
        self::assertSame(1, $dispatcher->work('telegram'));
    }

    public function testTestMessageReportsTheReason(): void
    {
        $telegram = ['bot_token' => '1:abc', 'chat_id' => '42', 'api_url' => 'http://127.0.0.1:1'];
        $this->configure(['notify' => ['telegram' => $telegram]]);
        $result = new Dispatcher($this->config, $this->db(), new Log($this->dir . '/app.log'))->test();
        self::assertStringContainsString('127.0.0.1', (string) $result['telegram']);
        self::assertStringNotContainsString('1:abc', (string) $result['telegram']);
    }

    public function testNothingIsQueuedWithoutChannels(): void
    {
        $this->post(['company' => 'Acme', 'consent' => '1']);
        self::assertSame(0, (int) $this->db()->run('SELECT COUNT(*) FROM notifications')->fetchColumn());
    }
}
