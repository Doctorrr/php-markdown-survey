<?php

declare(strict_types=1);

namespace MarkSurvey\Tests\Unit;

use MarkSurvey\I18n\Translator;
use MarkSurvey\Render\Brand;
use PHPUnit\Framework\TestCase;

final class BrandAndLanguageTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../..';

    public function testShippedAndDefaultColorsMeetContrast(): void
    {
        self::assertSame([], Brand::load(self::ROOT . '/brand.json')->contrastProblems());
        self::assertSame([], new Brand([])->contrastProblems());
    }

    public function testContrastFormula(): void
    {
        self::assertEqualsWithDelta(21.0, Brand::contrast('#000000', '#ffffff'), 0.01);
        self::assertEqualsWithDelta(4.54, Brand::contrast('#767676', '#ffffff'), 0.01);
        self::assertNotSame([], new Brand(['colors' => ['light' => ['text' => '#cccccc']]])->contrastProblems());
    }

    public function testInvalidBrandValuesCannotBreakOutOfCss(): void
    {
        $css = new Brand([
            'font' => 'x}</style><script>', 'radius' => '1px}body{display:none',
            'colors' => ['light' => ['primary' => 'red;}</style>']],
        ])->css();
        self::assertStringNotContainsString('<', $css);
        self::assertStringNotContainsString('display:none', $css);
        self::assertStringContainsString('--bs-primary:#0f766e', $css);
    }

    public function testEveryLanguageHasTheSameStringsAndPlaceholders(): void
    {
        $english = require self::ROOT . '/lang/en.php';
        foreach (glob(self::ROOT . '/lang/*.php') as $file) {
            $strings = require $file;
            self::assertSame(array_keys($english), array_keys($strings), basename($file));
            foreach ($strings as $key => $text) {
                preg_match_all('/\{\w+\}/', $english[$key], $expected);
                preg_match_all('/\{\w+\}/', $text, $actual);
                self::assertEqualsCanonicalizing($expected[0], $actual[0], basename($file) . ": {$key}");
            }
        }
    }

    public function testCountryCodeAliasAndFallback(): void
    {
        self::assertSame('zh', new Translator(self::ROOT . '/lang', 'cn')->htmlLang);
        self::assertSame('提交', new Translator(self::ROOT . '/lang', 'cn')->get('submit'));
        self::assertSame('Submit', new Translator(self::ROOT . '/lang', 'fr')->get('submit'));
        self::assertSame('rtl', new Translator(self::ROOT . '/lang', 'ar')->direction());
        self::assertSame('Русский', Translator::nativeName('ru'));
    }
}
