<?php

declare(strict_types=1);

namespace MarkSurvey\Render;

/**
 * Deliberately small Markdown subset: paragraphs, lists, ### headings, bold, code, links, images.
 * Text is escaped first, so raw HTML can never reach the page.
 */
final class Markdown
{
    private const string LOCAL_IMAGE = '/^[A-Za-z0-9_-]+\.(?:jpe?g|png|webp)$/Di';
    private const string LOCAL_PDF = '/^[A-Za-z0-9_-]+\.pdf$/Di';

    /** @param (\Closure(string): void)|null $onProblem */
    public function __construct(
        private readonly string $root,
        private readonly string $baseUrl,
        private readonly ?\Closure $onProblem = null,
    ) {
    }

    public function block(string $text): string
    {
        $html = '';
        $list = null;
        $paragraph = [];
        $closeParagraph = function () use (&$html, &$paragraph): void {
            if ($paragraph !== []) {
                $html .= '<p>' . $this->inline(implode("\n", $paragraph)) . "</p>\n";
                $paragraph = [];
            }
        };
        $closeList = static function () use (&$html, &$list): void {
            if ($list !== null) {
                $html .= "</{$list}>\n";
                $list = null;
            }
        };
        foreach (explode("\n", $text) as $line) {
            $line = trim($line);
            if ($line === '') {
                $closeParagraph();
                $closeList();
            } elseif (preg_match('/^###\s+(.+)$/u', $line, $m)) {
                $closeParagraph();
                $closeList();
                $html .= '<h2 class="h5">' . $this->inline($m[1]) . "</h2>\n";
            } elseif (preg_match('/^(?:([-*])|\d+\.)\s+(.+)$/u', $line, $m)) {
                $closeParagraph();
                $tag = $m[1] !== '' ? 'ul' : 'ol';
                if ($list !== $tag) {
                    $closeList();
                    $html .= "<{$tag}>\n";
                    $list = $tag;
                }
                $html .= '<li>' . $this->inline($m[2]) . "</li>\n";
            } else {
                $closeList();
                $paragraph[] = $line;
            }
        }
        $closeParagraph();
        $closeList();
        return $html;
    }

    public function inline(string $text): string
    {
        $text = preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', '', $text) ?? '';
        $html = Html::e($text);
        // Finished tags are parked so that later rules cannot touch their attributes.
        $parked = [];
        $park = static function (string $tag) use (&$parked): string {
            $parked[] = $tag;
            return "\x02" . (count($parked) - 1) . "\x03";
        };
        $html = preg_replace_callback(
            '/`([^`]+)`/u',
            static fn (array $m): string => $park('<code>' . $m[1] . '</code>'),
            $html,
        ) ?? '';
        $html = preg_replace_callback(
            '/!\[([^\[\]]*)\]\(([^()\s]*)\)/u',
            fn (array $m): string => $park($this->image($m[1], $m[2])),
            $html,
        ) ?? '';
        $html = preg_replace_callback(
            '/\[([^\[\]]+)\]\(([^()\s]*)\)/u',
            function (array $m) use ($park): string {
                $open = $this->linkOpen($m[2]);
                return $open === null ? $m[1] : $park($open) . $m[1] . $park('</a>');
            },
            $html,
        ) ?? '';
        $html = preg_replace('/\*\*(.+?)\*\*/su', '<strong>$1</strong>', $html) ?? '';
        return preg_replace_callback(
            '/\x02(\d+)\x03/',
            static fn (array $m): string => $parked[(int) $m[1]],
            $html,
        ) ?? '';
    }

    /** Finds an image or PDF in assets/. Files next to index.php still work: they were kept there before. */
    public static function publicPath(string $root, string $file): ?string
    {
        foreach (['assets/', ''] as $dir) {
            if (is_file("{$root}/{$dir}{$file}")) {
                return $dir . $file;
            }
        }
        return null;
    }

    /** @param string $url already HTML-escaped */
    private function linkOpen(string $url): ?string
    {
        $raw = html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (preg_match(self::LOCAL_PDF, $raw)) {
            $path = self::publicPath($this->root, $raw);
            if ($path === null) {
                $this->problem('PDF is missing: assets/' . $raw);
            }
            return '<a href="' . Html::e($this->baseUrl . '/' . ($path ?? 'assets/' . $raw)) . '" target="_blank" rel="noopener">';
        }
        if (preg_match('~^mailto:[^\s<>"\']+$~Di', $raw)) {
            return '<a href="' . $url . '">';
        }
        if (preg_match('~^https?://[^\s<>"\'\\\\]+$~Di', $raw)) {
            return '<a href="' . $url . '" target="_blank" rel="noopener noreferrer">';
        }
        $this->problem('Link target is not allowed: ' . $raw);
        return null;
    }

    private function image(string $alt, string $file): string
    {
        $path = preg_match(self::LOCAL_IMAGE, $file) ? self::publicPath($this->root, $file) : null;
        if ($path === null) {
            $this->problem('Image is missing or not allowed: ' . $file);
            return $alt;
        }
        $size = @getimagesize($this->root . '/' . $path);
        if ($size === false) {
            $this->problem('File is not an image: ' . $file);
            return $alt;
        }
        return sprintf(
            '<img src="%s" alt="%s" width="%d" height="%d" class="img-fluid rounded" loading="lazy">',
            Html::e($this->baseUrl . '/' . $path),
            $alt,
            $size[0],
            $size[1],
        );
    }

    private function problem(string $message): void
    {
        if ($this->onProblem !== null) {
            ($this->onProblem)($message);
        }
    }
}
