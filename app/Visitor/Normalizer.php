<?php

declare(strict_types=1);

namespace App\Visitor;

use App\Config;

/**
 * Whitelists and bounds client-supplied fields. Anything not listed here is
 * dropped, which prevents storage abuse and accidental PII collection.
 */
final class Normalizer
{
    /** @var array<string, int> field => max length */
    private const CLIENT_FIELDS = [
        'date_time' => 40,
        'time_zone' => 80,
        'language' => 80,
        'user_time' => 80,
        'battery' => 16,
        'charging' => 8,
        'orientation' => 40,
        'incognito' => 8,
        'ad_blocker' => 8,
        'screen_size' => 40,
        'colour_scheme' => 16,
        'hdr_screen' => 8,
        'gpu' => 200,
        'user_agent' => 512,
        'browser' => 120,
        'operating_system' => 80,
        'touch_screen' => 8,
        'platform' => 120,
        'referrer' => 512,
        'viewport' => 40,
        'pixel_ratio' => 16,
        'hardware_concurrency' => 8,
        'device_memory' => 16,
        'connection' => 40,
        'consent' => 8,
    ];

    /** @var array<string, string> */
    private const ALIASES = [
        'dateTime' => 'date_time',
        'timezone' => 'time_zone',
        'userTime' => 'user_time',
        'adBlocker' => 'ad_blocker',
        'screenSize' => 'screen_size',
        'colourScheme' => 'colour_scheme',
        'hdrScreen' => 'hdr_screen',
        'userAgent' => 'user_agent',
        'operatingSystem' => 'operating_system',
        'touchScreen' => 'touch_screen',
        'hardwareConcurrency' => 'hardware_concurrency',
        'deviceMemory' => 'device_memory',
        'pixelRatio' => 'pixel_ratio',
    ];

    public function __construct(private readonly Config $config)
    {
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, string>
     */
    public function sanitizeClient(array $input): array
    {
        $out = [];

        foreach ($input as $key => $value) {
            if (!is_string($key)) {
                continue;
            }

            $key = self::ALIASES[$key] ?? $key;

            if (!array_key_exists($key, self::CLIENT_FIELDS) || !is_scalar($value)) {
                continue;
            }

            $string = preg_replace('/[\x00-\x1F\x7F]/u', '', (string) $value) ?? (string) $value;
            $string = trim($string);

            if ($string === '') {
                continue;
            }

            $out[$key] = mb_substr($string, 0, self::CLIENT_FIELDS[$key], 'UTF-8');
        }

        return $out;
    }

    /**
     * @param array<string, string> $client
     * @param array<string, mixed>  $server
     * @return array<string, mixed>
     */
    public function buildRecord(array $client, array $server): array
    {
        return [
            'schema' => 2,
            'id' => (string) ($server['request_id'] ?? ''),
            'received_at' => gmdate('c'),
            'client' => $client,
            'server' => $server,
        ];
    }
}
