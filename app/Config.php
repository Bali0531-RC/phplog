<?php

declare(strict_types=1);

namespace App;

use App\Support\Env;

final class Config
{
    /** @param array<string, mixed> $values */
    private function __construct(
        private readonly array $values,
        private readonly string $root,
    ) {
    }

    public static function fromEnvironment(string $root): self
    {
        $root = rtrim($root, '/');
        $storage = rtrim((string) Env::get('STORAGE_PATH', $root . '/storage'), '/');

        $values = [
            'app.env' => (string) Env::get('APP_ENV', 'production'),
            'app.debug' => self::toBool(Env::get('APP_DEBUG'), false),
            'app.timezone' => (string) Env::get('APP_TIMEZONE', 'UTC'),
            'app.url' => rtrim((string) Env::get('APP_URL', ''), '/'),

            'paths.root' => $root,
            'paths.storage' => $storage,
            'paths.logs' => $storage . '/logs',
            'paths.data' => $storage . '/data',
            'paths.cache' => $storage . '/cache',
            'paths.ratelimit' => $storage . '/ratelimit',

            'log.level' => strtolower((string) Env::get('LOG_LEVEL', 'info')),
            'log.max_days' => self::toInt(Env::get('LOG_MAX_DAYS'), 14),
            'log.max_bytes' => self::toInt(Env::get('LOG_MAX_BYTES'), 5_242_880),

            'storage.file' => (string) Env::get('STORAGE_FILE', $storage . '/data/visitors.ndjson'),
            'storage.max_bytes' => self::toInt(Env::get('STORAGE_MAX_BYTES'), 5_242_880),
            'storage.keep_files' => self::toInt(Env::get('STORAGE_KEEP_FILES'), 5),

            'security.max_payload_bytes' => self::toInt(Env::get('MAX_PAYLOAD_BYTES'), 65_536),
            'security.trusted_proxies' => self::toList(Env::get('TRUSTED_PROXIES', '')),
            'security.allowed_origins' => self::toList(Env::get('ALLOWED_ORIGINS', '')),
            'security.rate_limit_max' => self::toInt(Env::get('RATE_LIMIT_MAX'), 12),
            'security.rate_limit_window' => self::toInt(Env::get('RATE_LIMIT_WINDOW'), 60),

            'privacy.require_consent' => self::toBool(Env::get('REQUIRE_CONSENT'), false),
            'privacy.collect_device' => self::toBool(Env::get('COLLECT_DEVICE_SIGNALS'), true),
            'privacy.notice_url' => (string) Env::get('PRIVACY_NOTICE_URL', ''),
            'privacy.notice_text' => (string) Env::get(
                'PRIVACY_NOTICE_TEXT',
                'This page records technical information about your device and connection '
                . '(such as IP address, approximate location, browser, device capabilities '
                . 'and screen details) for security and analytics.'
            ),

            'geo.enabled' => self::toBool(Env::get('GEO_ENABLED'), true),
            'geo.provider' => strtolower((string) Env::get('GEO_PROVIDER', 'ipwho')),
            'geo.timeout' => self::toInt(Env::get('GEO_TIMEOUT'), 3),
            'geo.cache_ttl' => self::toInt(Env::get('GEO_CACHE_TTL'), 86_400),
            'geo.reverse_dns' => self::toBool(Env::get('REVERSE_DNS'), false),

            'discord.enabled' => self::toBool(Env::get('DISCORD_ENABLED'), true),
            'discord.url' => (string) Env::get('DISCORD_WEBHOOK_URL', ''),
            'discord.timeout' => self::toInt(Env::get('DISCORD_TIMEOUT'), 3),
            'discord.retries' => self::toInt(Env::get('DISCORD_RETRIES'), 1),
            'discord.username' => (string) Env::get('DISCORD_USERNAME', 'phplog'),
            'discord.mention_referrer' => self::toBool(Env::get('DISCORD_MENTION_REFERRER'), true),

            'admin.token' => (string) Env::get('ADMIN_TOKEN', ''),
            'admin.page_size' => self::toInt(Env::get('ADMIN_PAGE_SIZE'), 100),

            'redirect.url' => (string) Env::get('REDIRECT_URL', 'https://www.production-website.com'),
        ];

        return new self($values, $root);
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->values[$key] ?? $default;
    }

    public function string(string $key, string $default = ''): string
    {
        $value = $this->get($key, $default);

        return is_scalar($value) ? (string) $value : $default;
    }

    public function bool(string $key, bool $default = false): bool
    {
        $value = $this->get($key, $default);

        return is_bool($value) ? $value : self::toBool(is_scalar($value) ? (string) $value : null, $default);
    }

    public function int(string $key, int $default = 0): int
    {
        $value = $this->get($key, $default);

        return is_int($value) ? $value : self::toInt(is_scalar($value) ? (string) $value : null, $default);
    }

    /** @return list<string> */
    public function stringList(string $key): array
    {
        $value = $this->get($key, []);

        return is_array($value) ? array_values(array_map('strval', $value)) : [];
    }

    public function root(): string
    {
        return $this->root;
    }

    private static function toBool(?string $value, bool $default): bool
    {
        if ($value === null || $value === '') {
            return $default;
        }

        $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        return $parsed ?? $default;
    }

    private static function toInt(?string $value, int $default): int
    {
        if ($value === null || $value === '') {
            return $default;
        }

        return is_numeric($value) ? (int) $value : $default;
    }

    /** @return list<string> */
    private static function toList(?string $value): array
    {
        if ($value === null || trim($value) === '') {
            return [];
        }

        return array_values(array_filter(
            array_map('trim', explode(',', $value)),
            static fn (string $item): bool => $item !== ''
        ));
    }
}
