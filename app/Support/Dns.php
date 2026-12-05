<?php

declare(strict_types=1);

namespace App\Support;

final class Dns
{
    /**
     * Best-effort reverse DNS. Note: gethostbyaddr() has no per-call timeout,
     * which is why it is disabled by default in config (REVERSE_DNS=false).
     */
    public static function reverse(string $ip): ?string
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return null;
        }

        $host = @gethostbyaddr($ip);

        if (!is_string($host) || $host === '' || $host === $ip) {
            return null;
        }

        return $host;
    }
}
