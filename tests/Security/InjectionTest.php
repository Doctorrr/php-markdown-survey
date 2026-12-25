<?php

declare(strict_types=1);

namespace MarkSurvey\Tests\Security;

use MarkSurvey\Notify\EmailNotifier;
use MarkSurvey\Log;
use MarkSurvey\Security\Sanitizer;
use MarkSurvey\Tests\AppTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class InjectionTest extends AppTestCase
{
    /** @return iterable<string,array{string}> */
    public static function sql(): iterable
    {
        yield 'or' => ["' OR 1=1 --"];
        yield 'drop' => ["'; DROP TABLE responses;--"];
        yield 'double quote' => ['" OR ""="'];
        yield 'union' => ["' UNION SELECT id, token_hash FROM responses --"];
        yield 'backslash' => ["\\' OR 1=1 #"];
        yield 'multibyte' => ["\u{BF}' OR 1=1 /*"];
        yield 'placeholders' => ['? :id $1 %s'];
        yield 'json' => ['","completed_at":"x","a":"'];
    }

    #[DataProvider('sql')]
    public function testSqlIsStoredLiterally(string $payload): void
    {
        $fields = ['company' => $payload, 'pain' => $payload, 'links' => [$payload], 'consent' => '1'];
        $this->post(['_action' => 'autosave'] + $fields);
        self::assertSame(303, $this->post($fields)->status);
        self::assertCount(1, $this->rows());
        self::assertSame($payload, $this->data()['company']);
        self::assertSame([$payload], $this->data()['links']);
    }

    #[DataProvider('sql')]
    public function testSqlInTokenNameAndLanguage(string $payload): void
    {
        self::assertSame(403, $this->post(['company' => 'A', 'consent' => '1', '_token' => $payload])->status);
        self::assertSame(404, $this->get('/' . $payload . '/')->status);
        self::assertSame(200, $this->get('/test/', ['lang' => $payload])->status);
        self::assertSame([], $this->rows());
    }

    public function testNullBytesAndHugeStrings(): void
    {
        self::assertSame(303, $this->post(['company' => "A\0c\0me", 'consent' => '1'])->status);
        self::assertSame('Acme', $this->data()['company']);
        self::assertSame(422, $this->post(['company' => str_repeat("'", 100000), 'consent' => '1'])->status);
    }

    public function testSourceNeverBuildsSqlFromVariables(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT . '/src'));
        $checked = 0;
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            foreach (token_get_all(file_get_contents($file->getPathname())) as $token) {
                // A double-quoted string or heredoc with a variable inside is tokenized as T_ENCAPSED_AND_WHITESPACE.
                if (is_array($token) && $token[0] === T_ENCAPSED_AND_WHITESPACE) {
                    self::assertDoesNotMatchRegularExpression(
                        '/\b(SELECT .+ FROM|INSERT INTO|UPDATE \w+ SET|DELETE FROM|VACUUM INTO)\b/',
                        $token[1],
                        "{$file->getFilename()}:{$token[2]}",
                    );
                }
                $checked++;
            }
            self::assertDoesNotMatchRegularExpression(
                '/(SELECT|INSERT INTO|UPDATE|DELETE FROM|VACUUM INTO)\b[^\';]*\'\s*\.\s*\$/',
                file_get_contents($file->getPathname()),
                $file->getFilename(),
            );
        }
        self::assertGreaterThan(1000, $checked);
    }

    public function testEmailHeadersCannotBeInjected(): void
    {
        $calls = [];
        $notifier = new EmailNotifier(
            ['to' => 'o@example.com'],
            new Log($this->dir . '/app.log'),
            static function (string ...$arguments) use (&$calls): bool {
                $calls[] = $arguments;
                return true;
            },
        );
        $notifier->send("Hi\r\nBcc: victim@example.com", "x\r\n.\r\nMAIL FROM:<a@b.c>", [['q' => "Q\r\nBcc: v@e.com", 'a' => 'A']]);
        [, $subject, $body, $headers] = $calls[0];
        self::assertSame('Hi Bcc: victim@example.com', $subject);
        self::assertStringNotContainsString('Bcc', $headers . $body);
        self::assertStringNotContainsString('MAIL FROM', $body);
        foreach (['a@b.co -X/tmp/x', "a@b.co\nBcc: x@y.z", '"a -X x"@b.co'] as $address) {
            try {
                new EmailNotifier(['to' => $address], new Log($this->dir . '/app.log'), static fn (): bool => true)
                    ->send('S', 'B', []);
                self::fail('Expected an invalid address error');
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('not a valid address', $e->getMessage());
            }
        }
    }

    public function testLogLinesCannotBeForged(): void
    {
        new Log($this->dir . '/x.log')->write('info', "a\n2026-01-01 [error] fake");
        self::assertCount(1, file($this->dir . '/x.log'));
    }

    public function testSanitizerPolicies(): void
    {
        $clean = static fn (string $rule, string $value): string => new Sanitizer([$rule => true])->clean($value);
        self::assertSame('price [100 and ]50', $clean('angle_brackets', 'price <100 and >50'));
        self::assertSame('ab', $clean('strip_tags', '<b>a</b>b'));
        self::assertSame('O"Brien', $clean('quotes_to_double', "O'Brien"));
        self::assertSame('abc', $clean('strip_control_chars', "a\x07b\u{202E}c"));
        self::assertSame("\u{439}", $clean('normalize_unicode', "\u{438}\u{306}"));
        self::assertSame("<b>'x'", new Sanitizer([])->clean(" <b>'x'\0 "));
        $defaults = (require self::ROOT . '/config.php')['sanitize'];
        self::assertSame("don't [b]", new Sanitizer($defaults)->clean("don't <b>"));
    }
}
