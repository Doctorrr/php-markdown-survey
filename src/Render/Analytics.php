<?php

declare(strict_types=1);

namespace MarkSurvey\Render;

/** Visitor counters from the "analytics" block of config.php. Off while the code is empty. */
final class Analytics
{
    /** @var list<string> */
    public readonly array $hosts;
    /** @var list<string> entries of "hosts" that cannot be used */
    public readonly array $invalidHosts;

    /** @param list<string> $hosts */
    public function __construct(private readonly string $code = '', array $hosts = [])
    {
        // Hosts go into a header, so anything that could add another rule there is refused.
        $valid = static fn (mixed $host): bool => is_string($host)
            && preg_match('~^(?:https|wss)://(?:\*\.)?[a-z0-9-]+(?:\.[a-z0-9-]+)+(?::\d+)?$~Di', $host) === 1;
        $this->hosts = array_values(array_filter($hosts, $valid));
        $this->invalidHosts = array_values(array_map(
            static fn (mixed $host): string => is_string($host) ? $host : get_debug_type($host),
            array_filter($hosts, static fn (mixed $host): bool => !$valid($host)),
        ));
    }

    public function enabled(): bool
    {
        return trim($this->code) !== '';
    }

    /** The code as written in the config; the nonce lets its scripts run under the page's security policy. */
    public function html(string $nonce): string
    {
        return $this->enabled()
            ? (string) preg_replace('/<script(?=[\s>])/i', '<script nonce="' . Html::e($nonce) . '"', trim($this->code))
            : '';
    }

    public function policy(string $nonce): string
    {
        $hosts = $this->enabled() ? rtrim(' ' . implode(' ', $this->hosts)) : '';
        return "default-src 'none'; script-src 'self'" . ($this->enabled() ? " 'nonce-{$nonce}'" : '') . $hosts
            . "; style-src 'self' 'nonce-{$nonce}'; img-src 'self' data:{$hosts}; connect-src 'self'{$hosts}; "
            . ($this->enabled() ? "child-src blob:{$hosts}; " : '')
            . "form-action 'self'; base-uri 'none'; frame-ancestors 'none'";
    }
}
