<?php

declare(strict_types=1);

namespace MarkSurvey\Parser;

/** Finds surveys/{name}.{locale}.md or surveys/{name}.md. */
final class SurveyRepository
{
    public const string NAME = '/^[a-z0-9][a-z0-9_-]{0,63}$/D';
    private const string LOCALE = '/^[a-z]{2}(-[a-z]{2,4})?$/D';

    public function __construct(private readonly string $dir, private readonly string $defaultLocale)
    {
    }

    /** @return array<string,string> locale => file path; a file without a locale counts as the default one */
    public function locales(string $name): array
    {
        if (!preg_match(self::NAME, $name)) {
            return [];
        }
        $found = [];
        foreach (scandir($this->dir) ?: [] as $file) {
            if (!str_starts_with($file, $name . '.') || !str_ends_with($file, '.md')) {
                continue;
            }
            $locale = substr($file, strlen($name) + 1, -3);
            if (preg_match(self::LOCALE, $locale)) {
                $found[$locale] = $this->dir . '/' . $file;
            }
        }
        $bare = $this->dir . '/' . $name . '.md';
        if (!isset($found[$this->defaultLocale]) && is_file($bare)) {
            $found[$this->defaultLocale] = $bare;
        }
        ksort($found);
        return $found;
    }

    /** @param array<string,string> $locales */
    public function choose(array $locales, ?string $requested): ?string
    {
        foreach ([$requested, $this->defaultLocale, 'en'] as $candidate) {
            if ($candidate !== null && isset($locales[$candidate])) {
                return $candidate;
            }
        }
        return array_key_first($locales);
    }

    public function load(string $path): Survey
    {
        $source = file_get_contents($path);
        if ($source === false) {
            throw new \RuntimeException('Cannot read survey file');
        }
        return (new SurveyParser())->parse($source);
    }
}
