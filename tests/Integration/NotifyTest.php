<?php

declare(strict_types=1);

namespace MarkSurvey\Tests\Integration;

use MarkSurvey\Log;
use MarkSurvey\Notify\Dispatcher;
use MarkSurvey\Notify\EmailNotifier;
use MarkSurvey\Notify\TelegramNotifier;
use MarkSurvey\Tests\AppTestCase;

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
    private function email(array $smtp, ?array &$calls): EmailNotifier
    {
        $calls = [];
        return new EmailNotifier(
            ['to' => 'owner@example.com', 'from' => 'survey@example.com', 'smtp' => $smtp],
            new Log($this->dir . '/app.log'),
            static function (string ...$arguments) use (&$calls): bool {
                $calls[] = $arguments;
                return true;
            },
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

    public function testNothingIsQueuedWithoutChannels(): void
    {
        $this->post(['company' => 'Acme', 'consent' => '1']);
        self::assertSame(0, (int) $this->db()->run('SELECT COUNT(*) FROM notifications')->fetchColumn());
    }
}
