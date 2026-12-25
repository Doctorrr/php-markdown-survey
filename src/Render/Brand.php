<?php

declare(strict_types=1);

namespace MarkSurvey\Render;

/** Brand settings from brand.json, exposed as validated CSS variables. */
final class Brand
{
    /** Text pairs need 4.5:1, control borders and focus rings need 3:1 (WCAG 2.2 AA). */
    private const array CONTRAST = [
        ['text', 'background', 4.5], ['text', 'surface', 4.5],
        ['muted', 'background', 4.5], ['muted', 'surface', 4.5],
        ['primary', 'background', 4.5], ['primary', 'surface', 4.5],
        ['on_primary', 'primary', 4.5],
        ['danger', 'surface', 4.5], ['border', 'surface', 3.0],
    ];
    private const array DEFAULTS = [
        'light' => [
            'primary' => '#0f766e', 'on_primary' => '#ffffff', 'background' => '#f5f7f6', 'surface' => '#ffffff',
            'text' => '#1b2422', 'muted' => '#53615d', 'border' => '#7b8984', 'danger' => '#b42318',
        ],
        'dark' => [
            'primary' => '#5eead4', 'on_primary' => '#06231f', 'background' => '#0f1514', 'surface' => '#182120',
            'text' => '#e6eeeb', 'muted' => '#a5b4af', 'border' => '#71827c', 'danger' => '#ffa198',
        ],
    ];

    /** @param array<string,mixed> $data */
    public function __construct(private readonly array $data)
    {
    }

    public static function load(string $file): self
    {
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : [];
        if (!is_array($data)) {
            throw new \RuntimeException('brand.json is not valid JSON');
        }
        return new self($data);
    }

    public function text(string $key, string $default = ''): string
    {
        $value = $this->data[$key] ?? $default;
        return is_string($value) ? $value : $default;
    }

    /** A value may be one string or a map of locale => string. */
    public function localized(string $key, string $locale): string
    {
        $value = $this->data[$key] ?? '';
        if (is_array($value)) {
            $value = $value[$locale] ?? $value['en'] ?? reset($value);
        }
        return is_string($value) ? $value : '';
    }

    /** @return array<string,string> */
    public function colors(string $theme): array
    {
        $colors = self::DEFAULTS[$theme];
        foreach ($colors as $name => $default) {
            $value = $this->data['colors'][$theme][$name] ?? $default;
            if (is_string($value) && preg_match('/^#[0-9a-f]{6}$/Di', $value)) {
                $colors[$name] = strtolower($value);
            }
        }
        return $colors;
    }

    public function css(): string
    {
        $font = $this->text('font');
        if (!preg_match('/^[A-Za-z0-9 ,"\'_-]+$/D', $font)) {
            $font = 'system-ui, -apple-system, "Segoe UI", Roboto, "Noto Sans", "Noto Sans SC", sans-serif';
        }
        $radius = $this->text('radius');
        if (!preg_match('/^\d+(\.\d+)?(px|rem)$/D', $radius)) {
            $radius = '0.5rem';
        }
        $css = ":root{--bs-body-font-family:{$font};--bs-border-radius:{$radius}}";
        foreach (['light', 'dark'] as $theme) {
            $c = $this->colors($theme);
            $css .= "[data-bs-theme={$theme}]{color-scheme:{$theme};"
                . "--bs-primary:{$c['primary']};--ms-on-primary:{$c['on_primary']};"
                . "--bs-body-bg:{$c['background']};--ms-surface:{$c['surface']};"
                . "--bs-body-color:{$c['text']};--bs-secondary-color:{$c['muted']};"
                . "--ms-border:{$c['border']};--ms-danger:{$c['danger']};"
                . '--bs-link-color-rgb:' . self::rgb($c['primary']) . ';'
                . '--bs-link-hover-color-rgb:' . self::rgb($c['text']) . '}';
        }
        return $css;
    }

    /** @return list<string> human-readable accessibility problems */
    public function contrastProblems(): array
    {
        $problems = [];
        foreach (['light', 'dark'] as $theme) {
            $colors = $this->colors($theme);
            foreach (self::CONTRAST as [$front, $back, $minimum]) {
                $ratio = self::contrast($colors[$front], $colors[$back]);
                if ($ratio < $minimum) {
                    $problems[] = sprintf(
                        '%s theme: %s on %s is %.2f:1, needs %.1f:1',
                        $theme,
                        $front,
                        $back,
                        $ratio,
                        $minimum,
                    );
                }
            }
        }
        return $problems;
    }

    public static function contrast(string $a, string $b): float
    {
        $x = self::luminance($a);
        $y = self::luminance($b);
        return (max($x, $y) + 0.05) / (min($x, $y) + 0.05);
    }

    private static function luminance(string $hex): float
    {
        $channels = array_map(static function (string $part): float {
            $value = hexdec($part) / 255;
            return $value <= 0.04045 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        }, str_split(substr($hex, 1), 2));
        return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
    }

    private static function rgb(string $hex): string
    {
        return implode(',', array_map('hexdec', str_split(substr($hex, 1), 2)));
    }
}
