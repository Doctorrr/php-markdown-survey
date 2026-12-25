<?php

declare(strict_types=1);

namespace MarkSurvey\I18n;

/** Interface strings from lang/{locale}.php with English as the fallback. */
final class Translator
{
    /** Common mistakes: country codes used as language codes. */
    private const array ALIASES = ['cn' => 'zh', 'ua' => 'uk', 'jp' => 'ja', 'kr' => 'ko'];
    private const array RTL = ['ar', 'fa', 'he', 'ur'];

    /** @var array<string,string> */
    private readonly array $strings;
    public readonly string $htmlLang;

    public function __construct(string $dir, public readonly string $locale)
    {
        $this->htmlLang = self::ALIASES[$locale] ?? $locale;
        $strings = require $dir . '/en.php';
        foreach ([substr($this->htmlLang, 0, 2), $this->htmlLang] as $candidate) {
            if (preg_match('/^[a-z-]+$/D', $candidate) && is_file("{$dir}/{$candidate}.php")) {
                $strings = array_merge($strings, require "{$dir}/{$candidate}.php");
            }
        }
        $this->strings = $strings;
    }

    /** @param array<string,string|int> $replace */
    public function get(string $key, array $replace = []): string
    {
        $text = $this->strings[$key] ?? $key;
        foreach ($replace as $name => $value) {
            $text = str_replace('{' . $name . '}', (string) $value, $text);
        }
        return $text;
    }

    public function direction(): string
    {
        return in_array(substr($this->htmlLang, 0, 2), self::RTL, true) ? 'rtl' : 'ltr';
    }

    public static function nativeName(string $locale): string
    {
        $tag = self::ALIASES[$locale] ?? $locale;
        return mb_convert_case(\Locale::getDisplayName($tag, $tag) ?: $locale, MB_CASE_TITLE, 'UTF-8');
    }

    public static function htmlLang(string $locale): string
    {
        return self::ALIASES[$locale] ?? $locale;
    }
}
