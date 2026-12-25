<?php

declare(strict_types=1);

namespace MarkSurvey\Security;

use MarkSurvey\Storage\Database;

/** Fixed-window counter in the database. Addresses are stored only as keyed hashes. */
final class RateLimiter
{
    public function __construct(private readonly Database $db, private readonly string $secret)
    {
    }

    /** Counts one hit. Returns 0 when allowed, otherwise the number of seconds to wait. */
    public function hit(string $scope, string $ip, int $limit, int $window, int $now): int
    {
        $bucket = hash_hmac('sha256', 'rate|' . $scope . '|' . ClientIp::bucket($ip), $this->secret);
        $this->increment($bucket, $window, $now);
        $row = $this->db->run('SELECT hits, reset_at FROM rate_limits WHERE bucket = ?', [$bucket])->fetch();
        if (random_int(1, 200) === 1) {
            $this->db->run('DELETE FROM rate_limits WHERE reset_at <= ?', [$now]);
        }
        if ($row === false || (int) $row['hits'] <= $limit) {
            return 0;
        }
        return max(1, (int) $row['reset_at'] - $now);
    }

    /** Every statement is atomic, so parallel requests cannot lose hits. */
    private function increment(string $bucket, int $window, int $now): void
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $updated = $this->db->run(
                'UPDATE rate_limits SET hits = hits + 1 WHERE bucket = ? AND reset_at > ?',
                [$bucket, $now],
            )->rowCount();
            if ($updated > 0) {
                return;
            }
            $restarted = $this->db->run(
                'UPDATE rate_limits SET hits = 1, reset_at = ? WHERE bucket = ? AND reset_at <= ?',
                [$now + $window, $bucket, $now],
            )->rowCount();
            if ($restarted > 0) {
                return;
            }
            try {
                $this->db->run(
                    'INSERT INTO rate_limits (bucket, hits, reset_at) VALUES (?, 1, ?)',
                    [$bucket, $now + $window],
                );
                return;
            } catch (\PDOException $e) {
                if (!Database::isConflict($e)) {
                    throw $e;
                }
            }
        }
    }
}
