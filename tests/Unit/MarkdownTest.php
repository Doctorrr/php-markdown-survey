<?php

declare(strict_types=1);

namespace MarkSurvey\Tests\Unit;

use MarkSurvey\Render\Markdown;
use PHPUnit\Framework\TestCase;

final class MarkdownTest extends TestCase
{
    private Markdown $markdown;

    protected function setUp(): void
    {
        $this->markdown = new Markdown(dirname(__DIR__, 2), '/base');
    }

    public function testBlocks(): void
    {
        self::assertSame(
            "<p>One\nline <strong>bold</strong></p>\n<ul>\n<li>a</li>\n<li>b</li>\n</ul>\n<ol>\n<li>c</li>\n</ol>\n"
                . "<h2 class=\"h5\">Title</h2>\n",
            $this->markdown->block("One\nline **bold**\n\n- a\n- b\n1. c\n\n### Title"),
        );
    }

    public function testLinks(): void
    {
        self::assertSame(
            '<a href="https://e.com/?a=1&amp;b=2" target="_blank" rel="noopener noreferrer">x</a>',
            $this->markdown->inline('[x](https://e.com/?a=1&b=2)'),
        );
        self::assertSame('<a href="mailto:a@b.co">x</a>', $this->markdown->inline('[x](mailto:a@b.co)'));
        self::assertStringContainsString('href="/base/assets/privacy.pdf"', $this->markdown->inline('[x](privacy.pdf)'));
    }

    public function testFilesNextToIndexStillWork(): void
    {
        $root = sys_get_temp_dir() . '/marksurvey-files-' . bin2hex(random_bytes(6));
        mkdir($root . '/assets', 0700, true);
        touch($root . '/a.pdf');
        $markdown = new Markdown($root, '');
        self::assertStringContainsString('href="/a.pdf"', $markdown->inline('[x](a.pdf)'));
        touch($root . '/assets/a.pdf');
        self::assertStringContainsString('href="/assets/a.pdf"', $markdown->inline('[x](a.pdf)'));
        array_map(unlink(...), [$root . '/assets/a.pdf', $root . '/a.pdf']);
        rmdir($root . '/assets');
        rmdir($root);
    }

    public function testMarkupInsideAttributesIsLeftAlone(): void
    {
        self::assertStringContainsString('href="https://e.com/**a**"', $this->markdown->inline('[x](https://e.com/**a**)'));
    }

    public function testImage(): void
    {
        $html = $this->markdown->inline('![An "alt"](demo.png)');
        self::assertStringContainsString('src="/base/assets/demo.png" alt="An &quot;alt&quot;" width="1200"', $html);
        self::assertSame('gone', $this->markdown->inline('![gone](missing.png)'));
    }

    public function testCodeIsLiteral(): void
    {
        self::assertSame('<code>[a](https://b.c) **d**</code>', $this->markdown->inline('`[a](https://b.c) **d**`'));
    }
}
