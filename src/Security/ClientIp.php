<?php

declare(strict_types=1);

namespace MarkSurvey\Security;

/** Resolves the visitor address. X-Forwarded-For counts only when it was added by a trusted proxy. */
final class ClientIp
{
    /** @param list<string> $trustedProxies */
    public static function resolve(string $remote, string $forwardedFor, array $trustedProxies): string
    {
        if (!in_array($remote, $trustedProxies, true)) {
            return $remote;
        }
        // Walk from the nearest hop: everything left of the first untrusted address can be forged.
        foreach (array_reverse(array_map(trim(...), explode(',', $forwardedFor))) as $hop) {
            if (filter_var($hop, FILTER_VALIDATE_IP) === false) {
                break;
            }
            if (!in_array($hop, $trustedProxies, true)) {
                return $hop;
            }
        }
        return $remote;
    }

    /** One IPv6 subscriber controls a whole /64, so it counts as one client. */
    public static function bucket(string $ip): string
    {
        $packed = @inet_pton($ip);
        if ($packed !== false && strlen($packed) === 16 && !str_starts_with($packed, "\0\0\0\0\0\0\0\0\0\0\xff\xff")) {
            return bin2hex(substr($packed, 0, 8));
        }
        return $ip;
    }
}
