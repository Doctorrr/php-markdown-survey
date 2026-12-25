<?php

declare(strict_types=1);

namespace MarkSurvey\Security;

/** Stateless CSRF tokens: an HMAC bound to a random cookie, the survey and an issue time. */
final class Csrf
{
    public const string COOKIE = 'ms_sid';

    public function __construct(private readonly string $secret, private readonly int $ttl)
    {
    }

    public function issue(string $sessionId, string $survey, int $now): string
    {
        return $now . '.' . $this->sign($sessionId, $survey, $now);
    }

    public function check(string $token, string $sessionId, string $survey, int $now): bool
    {
        if (!preg_match('/^(\d{1,12})\.([0-9a-f]{64})$/D', $token, $m) || !self::isSessionId($sessionId)) {
            return false;
        }
        $issued = (int) $m[1];
        return hash_equals($this->sign($sessionId, $survey, $issued), $m[2])
            && $issued <= $now
            && $now - $issued <= $this->ttl;
    }

    public static function isSessionId(string $value): bool
    {
        return preg_match('/^[0-9a-f]{32}$/D', $value) === 1;
    }

    private function sign(string $sessionId, string $survey, int $issued): string
    {
        return hash_hmac('sha256', "csrf|{$sessionId}|{$survey}|{$issued}", $this->secret);
    }
}
