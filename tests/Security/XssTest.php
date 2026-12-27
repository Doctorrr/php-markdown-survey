<?php

declare(strict_types=1);

namespace MarkSurvey\Tests\Security;

use MarkSurvey\Render\Markdown;
use MarkSurvey\Tests\AppTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class XssTest extends AppTestCase
{
    /** @return iterable<string,array{string}> */
    public static function payloads(): iterable
    {
        yield 'script' => ['<script>alert(1)</script>'];
        yield 'attribute' => ['"><img src=x onerror=alert(1)>'];
        yield 'single quote' => ["' autofocus onfocus=alert(1) x='"];
        yield 'svg' => ['<svg/onload=alert(1)>'];
        yield 'textarea' => ['</textarea><script>alert(1)</script>'];
        yield 'entities' => ['&lt;script&gt;alert(1)&lt;/script&gt;&#60;b&#62;'];
        yield 'broken utf-8' => ["\xC0\xBCscript\xC0\xBEalert(1)\xF0"];
        yield 'fullwidth' => ['＜script＞alert(1)＜/script＞'];
        yield 'comment' => ['<!--<script>-->'];
    }

    /** Parses the page like a browser and fails if a payload became an element or an event handler. */
    private function assertClean(string $html): void
    {
        $dom = @\Dom\HTMLDocument::createFromString($html);
        foreach ($dom->querySelectorAll('*') as $element) {
            foreach ($element->attributes as $attribute) {
                self::assertStringStartsNotWith('on', strtolower($attribute->name));
                if (in_array($attribute->name, ['href', 'src', 'action'], true)) {
                    self::assertDoesNotMatchRegularExpression('/^\s*(javascript|data|vbscript):/i', $attribute->value);
                }
            }
            self::assertNotContains(strtolower($element->localName), ['iframe', 'object', 'embed', 'base']);
        }
        foreach ($dom->querySelectorAll('script') as $script) {
            self::assertStringNotContainsString('alert(', $script->getAttribute('type') === 'application/json' ? '' : $script->textContent);
        }
        self::assertSame(0, $dom->querySelectorAll('svg, main script:not([type="application/json"])')->length);
    }

    #[DataProvider('payloads')]
    public function testSubmittedValuesAreEscapedWhenShownAgain(string $payload): void
    {
        // Even with all input cleaning off, output escaping alone must be enough.
        foreach ([true, false] as $sanitize) {
            $this->configure(['sanitize' => array_fill_keys(
                ['angle_brackets', 'strip_control_chars', 'normalize_unicode'],
                $sanitize,
            )]);
            $response = $this->post(['company' => '', 'email' => $payload, 'pain' => $payload, 'links' => [$payload],
                'kind' => $payload, 'tags' => [$payload], 'score' => $payload, '_token' => $payload]);
            self::assertContains($response->status, [403, 422]);
            $this->assertClean($response->body);
        }
    }

    #[DataProvider('payloads')]
    public function testSurveyTextIsEscapedEverywhere(string $payload): void
    {
        $payload = mb_scrub($payload);
        file_put_contents($this->dir . '/surveys/x.en.md', <<<MD
            ---
            title: {$payload}
            description: {$payload}
            ---
            # @welcome
            {$payload} **{$payload}** [{$payload}](https://e.com/{$payload})
            ## {$payload}
            {$payload}
            - [text*] a | {$payload} | {$payload}
            - [select] b | {$payload}
              - x: {$payload}
              - y: Y
            - [radio] c | {$payload}
              - x: {$payload}
              - y: Y
            # @thanks
            {$payload}
            # @agent-prompt
            {$payload}
            MD);
        $form = $this->get('/x/');
        self::assertSame(200, $form->status);
        $this->assertClean($form->body);
        $this->assertClean($this->post([], [], '/x/')->body);
        $this->assertClean($this->get('/x/', ['done' => '1'])->body);
    }

    /** @return iterable<string,array{string}> */
    public static function badLinks(): iterable
    {
        yield 'javascript' => ['[x](javascript:alert(1))'];
        yield 'mixed case' => ['[x](JaVaScRiPt:alert`1`)'];
        yield 'entity' => ['[x](java&#115;cript:alert`1`)'];
        yield 'data' => ['[x](data:text/html,1)'];
        yield 'vbscript' => ['[x](vbscript:msgbox)'];
        yield 'protocol relative' => ['[x](//evil.example)'];
        yield 'quote' => ['[x](https://e.com/"onclick="alert`1`)'];
        yield 'nested' => ['[a[x](javascript:1)](https://e.com/"onmouseover="1)'];
        yield 'placeholder' => ["\x020\x03 `<b>`"];
        yield 'image protocol' => ['![x](javascript:alert`1`)'];
        yield 'remote image' => ['![x](https://evil.example/x.png)'];
        yield 'traversal' => ['![x](../demo.png)'];
        yield 'encoded traversal' => ['![x](%2e%2e/demo.png)'];
        yield 'absolute' => ['![x](/etc/passwd)'];
        yield 'null byte' => ["![x](demo.png\0.php)"];
        yield 'double extension' => ['![x](demo.jpg.php)'];
        yield 'php' => ['![x](index.php)'];
        yield 'alt breakout' => ['![" onerror="alert`1`](demo.png)'];
        yield 'pdf traversal' => ['[x](../data/a.pdf)'];
    }

    #[DataProvider('badLinks')]
    public function testDangerousMarkdownTargets(string $source): void
    {
        $html = new Markdown(realpath(self::ROOT), '')->inline($source);
        $this->assertClean('<!doctype html><p>' . $html . '</p>');
        self::assertDoesNotMatchRegularExpression('~(?:href|src)="(?!https://e\.com/|/assets/demo\.png")~', $html);
    }

    public function testCountersRunOnlyFromListedAddresses(): void
    {
        $this->configure(['analytics' => [
            'code' => "<script async src=\"https://c.example/t.js\"></script>\n<script>start()</script>",
            'hosts' => ['https://c.example', 'https://*.stat.example', 'wss://c.example',
                "https://bad.example; script-src 'unsafe-inline'", "https://bad.example\r\nX: 1", 'https://*', '*',
                "'unsafe-inline'", 'http://bad.example', 'https://bad.example/path', ['https://bad.example']],
        ]]);
        foreach ([$this->get('/test/'), $this->get('/test/', ['done' => '1'])] as $response) {
            $policy = $response->headers['Content-Security-Policy'];
            preg_match("/script-src 'self' 'nonce-([0-9a-f]{32})' https:/", $policy, $m);
            self::assertStringContainsString("connect-src 'self' https://c.example https://*.stat.example wss://c.example;", $policy);
            self::assertStringNotContainsString('bad.example', $policy);
            self::assertStringNotContainsString('unsafe', $policy);
            self::assertStringContainsString("<script nonce=\"{$m[1]}\">start()</script>", $response->body);
            self::assertStringContainsString("<script nonce=\"{$m[1]}\" async src=\"https://c.example/t.js\">", $response->body);
        }
    }

    public function testListedAddressesDoNothingWithoutACounter(): void
    {
        $default = $this->get('/test/')->headers['Content-Security-Policy'];
        $this->configure(['analytics' => ['hosts' => ['https://c.example']]]);
        $withoutNonce = static fn (string $policy): ?string => preg_replace('/nonce-[0-9a-f]+/', '', $policy);
        self::assertSame($withoutNonce($default), $withoutNonce($this->get('/test/')->headers['Content-Security-Policy']));
    }

    public function testStrictContentSecurityPolicy(): void
    {
        $response = $this->get('/test/');
        $policy = $response->headers['Content-Security-Policy'];
        self::assertStringContainsString("default-src 'none'; script-src 'self';", $policy);
        self::assertStringNotContainsString('unsafe', $policy);
        preg_match("/'nonce-([0-9a-f]{32})'/", $policy, $m);
        self::assertStringContainsString("<style nonce=\"{$m[1]}\">", $response->body);
        self::assertStringNotContainsString($m[1], $this->get('/test/')->body, 'a nonce must not repeat');
        // Inline scripts would be blocked, so the page must not contain any.
        self::assertDoesNotMatchRegularExpression('~<script(?![^>]*(?:src=|application/json))~', $response->body);
        self::assertDoesNotMatchRegularExpression('~(?:src|href)="https?://(?!github\.com)~', $response->body);
    }
}
