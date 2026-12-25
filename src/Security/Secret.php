<?php

declare(strict_types=1);

namespace MarkSurvey\Security;

/** Per-installation secret, created on first use in data/secret.key. */
final class Secret
{
    public static function load(string $dir): string
    {
        $file = $dir . '/secret.key';
        $secret = is_file($file) ? trim((string) file_get_contents($file)) : '';
        if ($secret !== '') {
            return $secret;
        }
        $temporary = $file . '.' . bin2hex(random_bytes(6));
        if (@file_put_contents($temporary, bin2hex(random_bytes(32))) === false) {
            throw new \RuntimeException('The data directory is not writable');
        }
        chmod($temporary, 0600);
        // link() fails if another request created the file first, so everyone reads the same secret.
        if (!@link($temporary, $file) && !is_file($file)) {
            rename($temporary, $file);
        }
        if (is_file($temporary)) {
            unlink($temporary);
        }
        return trim((string) file_get_contents($file));
    }
}
