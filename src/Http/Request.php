<?php

declare(strict_types=1);

namespace MarkSurvey\Http;

final class Request
{
    /**
     * @param array<array-key,mixed>  $query
     * @param array<array-key,mixed>  $post
     * @param array<array-key,mixed>  $cookies
     * @param array<string,mixed>     $server
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query = [],
        public readonly array $post = [],
        public readonly array $cookies = [],
        public readonly array $server = [],
        public readonly string $baseUrl = '',
    ) {
    }

    public static function fromGlobals(): self
    {
        $base = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php'))), '/');
        $path = explode('?', (string) ($_SERVER['REQUEST_URI'] ?? '/'), 2)[0];
        if ($base !== '' && str_starts_with($path, $base . '/')) {
            $path = substr($path, strlen($base));
        }
        return new self(
            strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')),
            $path,
            $_GET,
            $_POST,
            $_COOKIE,
            $_SERVER,
            $base,
        );
    }

    public function postString(string $key): string
    {
        $value = $this->post[$key] ?? '';
        return is_string($value) ? $value : '';
    }

    public function serverString(string $key): string
    {
        $value = $this->server[$key] ?? '';
        return is_scalar($value) ? (string) $value : '';
    }
}
