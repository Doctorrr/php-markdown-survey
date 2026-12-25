<?php

declare(strict_types=1);

namespace MarkSurvey\Http;

final class Response
{
    /** @param array<string,string> $headers */
    public function __construct(
        public readonly int $status,
        public readonly string $body = '',
        public array $headers = [],
        public ?string $sessionCookie = null,
        public ?\Closure $afterSend = null,
    ) {
    }

    /** @param array<string,mixed> $data */
    public static function json(int $status, array $data): self
    {
        return new self($status, json_encode($data, JSON_THROW_ON_ERROR), [
            'Content-Type' => 'application/json; charset=utf-8',
        ]);
    }

    public static function redirect(string $url): self
    {
        return new self(303, '', ['Location' => $url]);
    }
}
