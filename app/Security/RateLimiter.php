<?php

declare(strict_types=1);

namespace App\Security;

use App\Logging\Logger;

/**
 * File-backed sliding-window rate limiter. Fails open (with a warning) if the
 * storage directory is not writable so logging never becomes unavailable.
 */
final class RateLimiter
{
    public function __construct(
        private readonly string $dir,
        private readonly Logger $logger,
    ) {
    }

    /**
     * @return array{allowed:bool, remaining:int, retry_after:int, limit:int}
     */
    public function hit(string $key, int $max, int $window): array
    {
        $max = max(1, $max);
        $window = max(1, $window);

        if (!is_dir($this->dir)) {
            @mkdir($this->dir, 0o775, true);
        }

        if (random_int(1, 200) === 1) {
            $this->pruneStale();
        }

        $file = $this->dir . '/' . hash('sha256', $key) . '.json';
        $now = time();

        $handle = @fopen($file, 'c+');
        if ($handle === false) {
            $this->logger->warning('rate limiter storage unavailable; allowing request', [
                'key' => substr(hash('sha256', $key), 0, 12),
            ]);

            return ['allowed' => true, 'remaining' => $max, 'retry_after' => 0, 'limit' => $max];
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                return ['allowed' => true, 'remaining' => $max, 'retry_after' => 0, 'limit' => $max];
            }

            $raw = stream_get_contents($handle);
            $stamps = [];

            if (is_string($raw) && $raw !== '') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    $stamps = array_values(array_filter($decoded, 'is_int'));
                }
            }

            $stamps = array_values(array_filter(
                $stamps,
                static fn (int $stamp): bool => $stamp > $now - $window
            ));

            $allowed = count($stamps) < $max;
            $retryAfter = 0;

            if ($allowed) {
                $stamps[] = $now;
            } elseif ($stamps !== []) {
                $retryAfter = max(1, $stamps[0] + $window - $now);
            }

            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, json_encode($stamps));
            fflush($handle);
            flock($handle, LOCK_UN);

            return [
                'allowed' => $allowed,
                'remaining' => max(0, $max - count($stamps)),
                'retry_after' => $retryAfter,
                'limit' => $max,
            ];
        } finally {
            fclose($handle);
        }
    }

    private function pruneStale(): void
    {
        $cutoff = time() - 86_400;

        foreach (glob($this->dir . '/*.json') ?: [] as $file) {
            $mtime = @filemtime($file);
            if ($mtime !== false && $mtime < $cutoff) {
                @unlink($file);
            }
        }
    }
}
