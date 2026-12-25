<?php

declare(strict_types=1);

namespace MarkSurvey\Render;

final class Html
{
    public static function e(string|int|float|null $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    /** @param array<string,string|int|bool|null> $attributes true renders a bare attribute, false/null skips it */
    public static function attrs(array $attributes): string
    {
        $html = '';
        foreach ($attributes as $name => $value) {
            if ($value === false || $value === null) {
                continue;
            }
            $html .= $value === true ? " {$name}" : " {$name}=\"" . self::e($value) . '"';
        }
        return $html;
    }
}
