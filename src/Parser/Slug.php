<?php

declare(strict_types=1);

namespace MarkSurvey\Parser;

/** Turns a label in any script into a safe ASCII key. */
final class Slug
{
    public static function make(string $label, string $fallback): string
    {
        $latin = transliterator_transliterate('Any-Latin; Latin-ASCII; Lower()', $label);
        $slug = trim(preg_replace('/[^a-z0-9]+/', '_', $latin === false ? '' : $latin) ?? '', '_');
        $slug = rtrim(substr($slug, 0, 30), '_');
        if ($slug === '') {
            return $fallback;
        }
        return ctype_digit($slug[0]) ? $fallback . '_' . $slug : $slug;
    }

    /** @param array<string,mixed> $taken */
    public static function unique(string $slug, array $taken): string
    {
        $candidate = $slug;
        for ($i = 2; isset($taken[$candidate]); $i++) {
            $candidate = $slug . '_' . $i;
        }
        return $candidate;
    }
}
