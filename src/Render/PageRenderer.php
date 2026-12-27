<?php

declare(strict_types=1);

namespace MarkSurvey\Render;

use MarkSurvey\I18n\Translator;

/** The shared page shell: header with logo, language switcher, main area and footer. */
final class PageRenderer
{
    public function __construct(
        private readonly Brand $brand,
        private readonly Markdown $markdown,
        private readonly Translator $t,
        private readonly string $root,
        private readonly string $baseUrl,
        private readonly string $nonce,
        private readonly string $originTrialToken = '',
        private readonly Analytics $analytics = new Analytics(),
    ) {
    }

    /** @param array<string,string> $languageLinks locale => URL; the switcher appears when there are two or more */
    public function page(
        string $title,
        string $content,
        array $languageLinks = [],
        string $description = '',
        bool $hasForm = false,
    ): string {
        $e = Html::e(...);
        $head = '';
        if ($description !== '') {
            $head .= '<meta name="description" content="' . $e($description) . "\">\n";
        }
        if ($hasForm && $this->originTrialToken !== '') {
            $head .= '<meta http-equiv="origin-trial" content="' . $e($this->originTrialToken) . "\">\n";
        }
        $logo = $this->logoFile();
        if ($logo !== null) {
            $head .= '<link rel="icon" href="' . $e($this->baseUrl . '/' . $logo) . "\">\n";
        }
        $lang = $e($this->t->htmlLang);
        $dir = $this->t->direction();
        $css = $this->brand->css();
        $skip = $hasForm ? '<a class="ms-skip" href="#survey-form">' . $e($this->t->get('skip')) . '</a>' : '';
        $scripts = '';
        if (count($languageLinks) > 1) {
            $scripts .= '<script defer src="' . $e($this->asset('vendor/bootstrap.bundle.min.js')) . "\"></script>\n";
        }
        if ($hasForm) {
            $scripts .= '<script defer src="' . $e($this->asset('app.js')) . "\"></script>\n";
        }
        return <<<HTML
            <!doctype html>
            <html lang="{$lang}" dir="{$dir}" data-bs-theme="light">
            <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <meta name="color-scheme" content="light dark">
            <title>{$e($title)} · {$e($this->brand->text('name', 'MarkSurvey'))}</title>
            {$head}<script src="{$e($this->asset('theme.js'))}"></script>
            <link rel="stylesheet" href="{$e($this->asset('vendor/bootstrap.min.css'))}">
            <link rel="stylesheet" href="{$e($this->asset('app.css'))}">
            <style nonce="{$e($this->nonce)}">{$css}</style>
            {$scripts}</head>
            <body>
            {$skip}
            {$this->header($logo, $languageLinks)}
            <main class="ms-container pb-5" id="main">
            {$content}
            </main>
            <footer class="ms-footer"><div class="ms-container py-4">{$this->markdown->inline(
                $this->brand->localized('footer', $this->t->htmlLang),
            )}</div></footer>
            {$this->analytics->html($this->nonce)}
            </body>
            </html>

            HTML;
    }

    /** @param array<string,string> $links */
    private function header(?string $logo, array $links): string
    {
        $e = Html::e(...);
        $name = $this->brand->text('name', 'MarkSurvey');
        $brand = $logo === null ? '' : '<img src="' . $e($this->baseUrl . '/' . $logo) . '" alt="" height="36">';
        $brand .= '<span>' . $e($name) . '</span>';
        $home = $this->brand->text('home_url');
        $brand = preg_match('~^https?://~i', $home)
            ? '<a class="ms-brand" href="' . $e($home) . '">' . $brand . '</a>'
            : '<span class="ms-brand">' . $brand . '</span>';

        $switcher = '';
        if (count($links) > 1) {
            $items = '';
            foreach ($links as $locale => $url) {
                $current = $locale === $this->t->locale;
                $items .= '<li><a' . Html::attrs([
                    'class' => 'dropdown-item' . ($current ? ' active' : ''),
                    'href' => $url,
                    'lang' => Translator::htmlLang($locale),
                    'hreflang' => Translator::htmlLang($locale),
                    'aria-current' => $current ? 'true' : null,
                ]) . '>' . $e(Translator::nativeName($locale)) . '</a></li>';
            }
            $label = $this->t->get('language') . ': ' . Translator::nativeName($this->t->locale);
            $switcher = '<nav class="dropdown" aria-label="' . $e($this->t->get('language')) . '">'
                . '<button class="btn ms-btn-quiet dropdown-toggle" type="button" data-bs-toggle="dropdown"'
                . ' aria-expanded="false" aria-label="' . $e($label) . '">'
                . $e(Translator::nativeName($this->t->locale)) . '</button>'
                . '<ul class="dropdown-menu dropdown-menu-end">' . $items . '</ul></nav>';
        }
        return '<header class="ms-container ms-header">' . $brand . $switcher . '</header>';
    }

    private function logoFile(): ?string
    {
        $logo = $this->brand->text('logo');
        return preg_match('/^[A-Za-z0-9_-]+\.(?:svg|png|jpe?g|webp)$/Di', $logo)
            ? Markdown::publicPath($this->root, $logo)
            : null;
    }

    private function asset(string $file): string
    {
        $version = @filemtime($this->root . '/assets/' . $file) ?: 0;
        return $this->baseUrl . '/assets/' . $file . '?v=' . $version;
    }
}
