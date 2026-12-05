<?php

declare(strict_types=1);

namespace App\Support;

final class Id
{
    public static function hex(int $bytes = 8): string
    {
        return bin2hex(random_bytes(max(1, $bytes)));
    }
}
