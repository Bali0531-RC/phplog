<?php

declare(strict_types=1);

namespace App\Geo;

use App\Config;
use App\Http\HttpClient;
use App\Logging\Logger;
use JsonException;

/**
 * IP geolocation with HTTPS-only providers, on-disk caching and graceful
 * degradation to "Unknown" so a provider outage never breaks logging.
 */
final class Geolocator
{
    /** @var array<string, mixed> */
    private const UNKNOWN = [
        'country' => 'Unknown',
        'region' => 'Unknown',
        'city' => 'Unknown',
        'isp' => 'Unknown',
        'asn' => null,
        'latitude' => null,
        'longitude' => null,
        'source' => 'none',
        'cached' => false,
    ];

    public function __construct(
        private readonly Config $config,
        private readonly HttpClient $http,
        private readonly Logger $logger,
    ) {
    }

    /** @return array<string, mixed> */
    public function lookup(string $ip): array
    {
        if (!$this->config->bool('geo.enabled', true)) {
            return self::UNKNOWN + ['source' => 'disabled'];
        }

        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return self::UNKNOWN + ['source' => 'private'];
        }

        if (random_int(1, 200) === 1) {
            $this->pruneCache();
        }

        $cached = $this->readCache($ip);
        if ($cached !== null) {
            $cached['cached'] = true;

            return $cached;
        }

        $result = match ($this->config->string('geo.provider', 'ipwho')) {
            'ipapi' => $this->lookupIpApi($ip),
            'none' => self::UNKNOWN,
            default => $this->lookupIpWho($ip),
        };

        $source = (string) ($result['source'] ?? 'none');
        if ($source !== 'none' && $source !== 'error') {
            $this->writeCache($ip, $result);
        }

        return $result;
    }

    /** @return array<string, mixed> */
    private function lookupIpWho(string $ip): array
    {
        $url = 'https://ipwho.is/' . rawurlencode($ip);
        $response = $this->http->get($url, $this->config->int('geo.timeout', 3));

        if (!$response['ok']) {
            $this->logger->warning('geo lookup failed', [
                'provider' => 'ipwho',
                'status' => $response['status'],
                'error' => $response['error'],
            ]);

            return self::UNKNOWN + ['source' => 'error'];
        }

        try {
            $data = json_decode($response['body'], true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return self::UNKNOWN + ['source' => 'error'];
        }

        if (!is_array($data) || ($data['success'] ?? false) !== true) {
            $this->logger->warning('geo provider returned no result', ['provider' => 'ipwho']);

            return self::UNKNOWN + ['source' => 'error'];
        }

        $connection = is_array($data['connection'] ?? null) ? $data['connection'] : [];
        $asn = $connection['asn'] ?? null;

        return [
            'country' => self::text($data['country'] ?? null),
            'region' => self::text($data['region'] ?? null),
            'city' => self::text($data['city'] ?? null),
            'isp' => self::text($connection['isp'] ?? null),
            'asn' => is_scalar($asn) && (string) $asn !== '' ? 'AS' . ltrim((string) $asn, 'AS') : null,
            'latitude' => is_numeric($data['latitude'] ?? null) ? (float) $data['latitude'] : null,
            'longitude' => is_numeric($data['longitude'] ?? null) ? (float) $data['longitude'] : null,
            'source' => 'ipwho',
            'cached' => false,
        ];
    }

    /** @return array<string, mixed> */
    private function lookupIpApi(string $ip): array
    {
        $url = 'https://ipapi.co/' . rawurlencode($ip) . '/json/';
        $response = $this->http->get($url, $this->config->int('geo.timeout', 3));

        if (!$response['ok']) {
            $this->logger->warning('geo lookup failed', [
                'provider' => 'ipapi',
                'status' => $response['status'],
                'error' => $response['error'],
            ]);

            return self::UNKNOWN + ['source' => 'error'];
        }

        try {
            $data = json_decode($response['body'], true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return self::UNKNOWN + ['source' => 'error'];
        }

        if (!is_array($data) || ($data['error'] ?? false) === true) {
            $this->logger->warning('geo provider returned no result', ['provider' => 'ipapi']);

            return self::UNKNOWN + ['source' => 'error'];
        }

        return [
            'country' => self::text($data['country_name'] ?? null),
            'region' => self::text($data['region'] ?? null),
            'city' => self::text($data['city'] ?? null),
            'isp' => self::text($data['org'] ?? null),
            'asn' => self::text($data['asn'] ?? null),
            'latitude' => is_numeric($data['latitude'] ?? null) ? (float) $data['latitude'] : null,
            'longitude' => is_numeric($data['longitude'] ?? null) ? (float) $data['longitude'] : null,
            'source' => 'ipapi',
            'cached' => false,
        ];
    }

    /** @return array<string, mixed>|null */
    private function readCache(string $ip): ?array
    {
        $ttl = $this->config->int('geo.cache_ttl', 86_400);
        if ($ttl <= 0) {
            return null;
        }

        $path = $this->cachePath($ip);
        if (!is_file($path)) {
            return null;
        }

        if ((filemtime($path) + $ttl) < time()) {
            @unlink($path);

            return null;
        }

        $raw = @file_get_contents($path);
        if ($raw === false) {
            return null;
        }

        try {
            $data = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($data) ? $data : null;
    }

    /** @param array<string, mixed> $data */
    private function writeCache(string $ip, array $data): void
    {
        $path = $this->cachePath($ip);
        $dir = dirname($path);

        if (!is_dir($dir) && !@mkdir($dir, 0o775, true) && !is_dir($dir)) {
            return;
        }

        $encoded = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($encoded === false) {
            return;
        }

        $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, $encoded) !== false) {
            @rename($tmp, $path);
        }
    }

    private function cachePath(string $ip): string
    {
        return rtrim($this->config->string('paths.cache'), '/') . '/geo/' . hash('sha256', $ip) . '.json';
    }

    private function pruneCache(): void
    {
        $ttl = max(3_600, $this->config->int('geo.cache_ttl', 86_400));
        $cutoff = time() - ($ttl * 2);

        foreach (glob(rtrim($this->config->string('paths.cache'), '/') . '/geo/*.json') ?: [] as $file) {
            $mtime = @filemtime($file);
            if ($mtime !== false && $mtime < $cutoff) {
                @unlink($file);
            }
        }
    }

    private static function text(mixed $value): string
    {
        if (!is_scalar($value)) {
            return 'Unknown';
        }

        $value = trim((string) $value);

        return $value === '' ? 'Unknown' : mb_substr($value, 0, 120, 'UTF-8');
    }
}
