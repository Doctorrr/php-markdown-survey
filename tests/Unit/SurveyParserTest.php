<?php

declare(strict_types=1);

namespace MarkSurvey\Tests\Unit;

use MarkSurvey\Parser\Field;
use MarkSurvey\Parser\ParseException;
use MarkSurvey\Parser\Survey;
use MarkSurvey\Parser\SurveyParser;
use MarkSurvey\Parser\SurveyRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SurveyParserTest extends TestCase
{
    private const string HEAD = "---\ntitle: T\n---\n";

    private function parse(string $body): Survey
    {
        return new SurveyParser()->parse(self::HEAD . $body);
    }

    public function testParsesFieldParts(): void
    {
        $field = $this->parse("## S\n- [text*] company | Company \\| brand | A hint")->field('company');
        self::assertSame('Company | brand', $field->label);
        self::assertSame('A hint', $field->hint);
        self::assertTrue($field->required);
    }

    public function testBlocksAndSectionIntro(): void
    {
        $survey = $this->parse(
            "# @welcome\nHello\n\n- item\n## S\nIntro text\n- [text] a | A\n# @thanks\nBye\n# @agent-prompt\nFill it",
        );
        self::assertSame("Hello\n\n- item", $survey->welcome);
        self::assertSame("Intro text\n", $survey->sections[0]->intro);
        self::assertSame('Bye', $survey->thanks);
        self::assertSame('Fill it', $survey->agentPrompt);
    }

    public function testKeysAreTransliteratedWhenMissing(): void
    {
        $survey = $this->parse("## S\n- [text] Название компании\n- [text] | Название компании | Подсказка\n- [text] 您的公司");
        self::assertSame(['nazvanie_kompanii', 'nazvanie_kompanii_2', 'nin_de_gong_si'], array_keys($survey->fields()));
        self::assertSame('Подсказка', $survey->field('nazvanie_kompanii_2')->hint);
        self::assertCount(4, $survey->warnings);
    }

    public function testOptionValuesAreGeneratedWhenMissing(): void
    {
        $field = $this->parse("## S\n- [radio] a | A\n  - Да\n  - no: Нет")->field('a');
        self::assertSame(['da' => 'Да', 'no' => 'Нет'], $field->options);
    }

    public function testRanges(): void
    {
        $survey = $this->parse("## S\n- [scale] a | A\n- [scale:0-10*] b | B\n- [number:-5-5] c | C");
        self::assertSame([1, 5], [$survey->field('a')->min, $survey->field('a')->max]);
        self::assertSame([0, 10], [$survey->field('b')->min, $survey->field('b')->max]);
        self::assertSame([-5, 5], [$survey->field('c')->min, $survey->field('c')->max]);
    }

    public function testConsentIsAlwaysRequiredAndInviteNever(): void
    {
        $survey = $this->parse("## S\n- [consent] c | C\n- [consent_invite*] i | I");
        self::assertTrue($survey->field('c')->required);
        self::assertFalse($survey->field('i')->required);
    }

    public function testWindowsLineEndsAndBom(): void
    {
        $source = "\xEF\xBB\xBF" . str_replace("\n", "\r\n", self::HEAD . "## S\n- [text] a | A");
        self::assertCount(1, new SurveyParser()->parse($source)->fields());
    }

    /** @return iterable<string,array{string,int,string}> */
    public static function broken(): iterable
    {
        yield 'unknown type' => ["## S\n- [date] a | A", 5, 'unknown field type'];
        yield 'duplicate key' => ["## S\n- [text] a | A\n- [text] a | B", 6, 'duplicate key'];
        yield 'no options' => ["## S\n- [select] a | A", 5, 'at least two options'];
        yield 'option under text' => ["## S\n- [text] a | A\n  - x: X", 6, 'options are allowed only'];
        yield 'duplicate option' => ["## S\n- [radio] a | A\n  - x: X\n  - x: Y", 7, 'duplicate option'];
        yield 'reserved key' => ["## S\n- [text] contact_url_confirm | A", 5, 'reserved'];
        yield 'text outside' => ["Hello\n## S", 4, 'before the first'];
        yield 'text after field' => ["## S\n- [text] a | A\nHello", 6, 'unexpected text'];
        yield 'unknown block' => ["# @footer\nHello", 4, 'unknown block'];
        yield 'bad range' => ["## S\n- [scale:5-1] a | A", 5, 'range'];
        yield 'huge scale' => ["## S\n- [scale:0-900] a | A", 5, 'at most 11'];
        yield 'range on text' => ["## S\n- [text:1-5] a | A", 5, 'does not support'];
        yield 'too many bars' => ["## S\n- [text] a | A | B | C", 5, 'too many'];
        yield 'two consents' => ["## S\n- [consent] a | A\n- [consent] b | B", 6, 'only one'];
        yield 'no fields' => ['## S', 4, 'no fields'];
    }

    #[DataProvider('broken')]
    public function testErrorsNameTheLine(string $body, int $line, string $message): void
    {
        try {
            $this->parse($body);
            self::fail('Expected a ParseException');
        } catch (ParseException $e) {
            self::assertStringContainsString($message, $e->getMessage());
            self::assertSame($line, $e->surveyLine);
        }
    }

    public function testRejectsMissingOrUnclosedFrontMatter(): void
    {
        foreach (["## S\n", "---\ntitle: T\n## S", "---\n---\n## S\n- [text] a | A"] as $source) {
            try {
                new SurveyParser()->parse($source);
                self::fail('Expected a ParseException');
            } catch (ParseException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testDemoSurveysCoverEveryTypeAndShareKeys(): void
    {
        $shape = null;
        foreach (['en', 'ru', 'es', 'zh'] as $locale) {
            $source = file_get_contents(__DIR__ . "/../../surveys/demo.{$locale}.md");
            $survey = new SurveyParser()->parse($source);
            self::assertSame([], $survey->warnings, $locale);
            self::assertNotSame('', $survey->agentPrompt);
            $current = array_map(
                static fn (Field $f): array => [$f->type, $f->required, $f->min, $f->max, array_keys($f->options)],
                $survey->fields(),
            );
            $shape ??= $current;
            self::assertSame($shape, $current, "demo.{$locale}.md must have the same fields as demo.en.md");
            self::assertEqualsCanonicalizing(
                Field::TYPES,
                array_values(array_unique(array_column($current, 0))),
            );
        }
    }

    public function testLocaleSelection(): void
    {
        $dir = sys_get_temp_dir() . '/ms-loc-' . bin2hex(random_bytes(4));
        mkdir($dir);
        foreach (['a.md', 'b.md', 'b.en.md', 'b.ru.md', 'c.ru.md', 'b.backup.md'] as $file) {
            touch("{$dir}/{$file}");
        }
        $repository = new SurveyRepository($dir, 'en');
        self::assertSame(['en'], array_keys($repository->locales('a')));
        self::assertSame(['en', 'ru'], array_keys($repository->locales('b')));
        self::assertSame("{$dir}/b.en.md", $repository->locales('b')['en']);
        self::assertSame('ru', $repository->choose($repository->locales('b'), 'ru'));
        self::assertSame('en', $repository->choose($repository->locales('b'), 'de'));
        self::assertSame('ru', $repository->choose($repository->locales('c'), null));
        self::assertNull($repository->choose($repository->locales('zzz'), null));
        array_map(unlink(...), glob($dir . '/*'));
        rmdir($dir);
    }
}
