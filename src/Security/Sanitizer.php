<?php

declare(strict_types=1);

namespace MarkSurvey\Security;

/** Cleans incoming text. This is a second layer: output is always escaped and SQL is always bound. */
final class Sanitizer
{
    /** @param array<string,bool> $rules the "sanitize" block of config.php */
    public function __construct(private readonly array $rules)
    {
    }

    public function clean(string $value): string
    {
        // Broken UTF-8 and null bytes are unsafe for every database, so this step is not optional.
        $value = str_replace(["\0", "\r\n", "\r"], ['', "\n", "\n"], mb_scrub($value, 'UTF-8'));
        if ($this->on('strip_control_chars')) {
            // Also removes bidirectional overrides, which can disguise links and file names.
            $value = preg_replace('/[\x01-\x08\x0B-\x1F\x7F]|[\x{80}-\x{9F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $value) ?? '';
        }
        if ($this->on('normalize_unicode')) {
            $value = \Normalizer::normalize($value, \Normalizer::FORM_C) ?: $value;
        }
        if ($this->on('strip_tags')) {
            $value = strip_tags($value);
        }
        if ($this->on('angle_brackets')) {
            $value = strtr($value, ['<' => '[', '>' => ']']);
        }
        if ($this->on('quotes_to_double')) {
            $value = str_replace("'", '"', $value);
        }
        return trim($value);
    }

    private function on(string $rule): bool
    {
        return (bool) ($this->rules[$rule] ?? false);
    }
}
