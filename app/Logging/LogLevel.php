<?php

declare(strict_types=1);

namespace App\Logging;

enum LogLevel: string
{
    case Debug = 'debug';
    case Info = 'info';
    case Notice = 'notice';
    case Warning = 'warning';
    case Error = 'error';
    case Critical = 'critical';

    public function severity(): int
    {
        return match ($this) {
            self::Debug => 10,
            self::Info => 20,
            self::Notice => 30,
            self::Warning => 40,
            self::Error => 50,
            self::Critical => 60,
        };
    }

    public static function fromName(string $name): self
    {
        return self::tryFrom(strtolower(trim($name))) ?? self::Info;
    }
}
