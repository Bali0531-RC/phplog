<?php

declare(strict_types=1);

/**
 * Dependency-free test suite. Run with: php tests/run.php
 */

require __DIR__ . '/../app/autoload.php';

use App\Config;
use App\Geo\Geolocator;
use App\Http\HttpClient;
use App\Http\Request;
use App\Logging\Logger;
use App\Logging\LogLevel;
use App\Notify\DiscordNotifier;
use App\Security\RateLimiter;
use App\Storage\JsonLineStore;
use App\Support\Env;
use App\Visitor\Normalizer;

$failures = 0;
$checks = 0;

function check(string $name, bool $condition): void
{
    global $failures, $checks;
    $checks++;

    if ($condition) {
        echo "  ok   {$name}\n";
    } else {
        $failures++;
        echo "  FAIL {$name}\n";
    }
}

function removeTree(string $path): void
{
    if (is_file($path) || is_link($path)) {
        @unlink($path);

        return;
    }

    if (!is_dir($path)) {
        return;
    }

    foreach (scandir($path) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }

        removeTree($path . '/' . $entry);
    }

    @rmdir($path);
}

$tmp = sys_get_temp_dir() . '/phplog-test-' . bin2hex(random_bytes(4));
mkdir($tmp, 0o775, true);

try {
    echo "Config\n";
    Env::set('REQUIRE_CONSENT', '');
    Env::set('GEO_PROVIDER', 'none');
    Env::set('RATE_LIMIT_MAX', '2');
    $defaultConfig = Config::fromEnvironment(dirname(__DIR__));
    check('consent gate is off by default', $defaultConfig->bool('privacy.require_consent') === false);
    check('referrer mentions default on', $defaultConfig->bool('discord.mention_referrer') === true);
    check('device signals default on', $defaultConfig->bool('privacy.collect_device') === true);

    Env::set('REQUIRE_CONSENT', 'true');
    $config = Config::fromEnvironment(dirname(__DIR__));
    check('consent can be enabled', $config->bool('privacy.require_consent') === true);
    check('geo provider is read from env', $config->string('geo.provider') === 'none');
    check('rate limit is read from env', $config->int('security.rate_limit_max') === 2);
    check('storage path is derived', str_ends_with($config->string('storage.file'), '/data/visitors.ndjson'));

    echo "Logger\n";
    $logger = new Logger($tmp . '/logs', LogLevel::Debug);
    $logger->info('test entry', ['webhook' => 'https://secret', 'nested' => ['token' => 'abc']]);
    $logFiles = glob($tmp . '/logs/app-*.log') ?: [];
    $content = $logFiles !== [] ? (string) file_get_contents($logFiles[0]) : '';

    check('log file is created', count($logFiles) === 1);
    check('secrets are redacted', !str_contains($content, 'https://secret') && !str_contains($content, '"abc"'));
    check('log line is valid JSON', json_decode(trim($content), true) !== null);

    echo "Normalizer\n";
    $normalizer = new Normalizer($config);
    $client = $normalizer->sanitizeClient([
        'userAgent' => "Mozilla/5.0\n<script>alert(1)</script>",
        'battery' => '80%',
        'evil' => 'drop me',
        'gpu' => str_repeat('x', 500),
        'consent' => true,
    ]);

    check('camelCase alias mapped', isset($client['user_agent']));
    check('control characters stripped', !str_contains($client['user_agent'], "\n"));
    check('unknown keys dropped', !array_key_exists('evil', $client));
    check('length is capped', mb_strlen($client['gpu'], 'UTF-8') === 200);
    check('boolean consent cast to scalar', ($client['consent'] ?? '') === '1');

    $device = $normalizer->sanitizeDevice([
        'cpu_cores' => '16',
        'webgpu_description' => str_repeat('g', 300),
        'gpu_renderer' => "NVIDIA\nRTX",
        'unknown_device_key' => 'drop me',
        'api_usb' => true,
        'nested' => ['x' => 'y'],
    ]);

    check('device whitelist accepts known keys', ($device['cpu_cores'] ?? '') === '16');
    check('device value is capped', mb_strlen($device['webgpu_description'], 'UTF-8') === 200);
    check('device control characters stripped', !str_contains($device['gpu_renderer'], "\n"));
    check('unknown device keys dropped', !array_key_exists('unknown_device_key', $device));
    check('nested device values dropped', !array_key_exists('nested', $device));
    check('device boolean cast to scalar', ($device['api_usb'] ?? '') === '1');

    $record = $normalizer->buildRecord($client, ['request_id' => 'req1'], $device);
    check('record embeds device block', ($record['device']['cpu_cores'] ?? '') === '16');
    check('record keeps schema version', ($record['schema'] ?? 0) === 2);

    echo "RateLimiter\n";
    $limiter = new RateLimiter($tmp . '/rl', $logger);
    $first = $limiter->hit('client', 2, 60);
    $second = $limiter->hit('client', 2, 60);
    $third = $limiter->hit('client', 2, 60);

    check('first request allowed', $first['allowed'] === true);
    check('second request allowed', $second['allowed'] === true);
    check('third request blocked', $third['allowed'] === false);
    check('retry-after is positive', $third['retry_after'] > 0);

    echo "JsonLineStore\n";
    $store = new JsonLineStore($tmp . '/data/v.ndjson', 1_000_000, 3, $logger);
    $store->append(['id' => 'a', 'client' => ['browser' => 'X']]);
    $store->append(['id' => 'b']);
    $recent = $store->recent(10);

    check('appends are readable', count($recent) === 2);
    check('order is preserved', ($recent[0]['id'] ?? '') === 'a' && ($recent[1]['id'] ?? '') === 'b');
    check('active count matches', $store->countActive() === 2);

    $rotating = new JsonLineStore($tmp . '/data/r.ndjson', 10, 3, $logger);
    $rotating->append(['id' => str_repeat('x', 60)]);
    $rotating->append(['id' => 'new']);

    check('rotation creates archive', is_file($tmp . '/data/r.ndjson.1'));
    check('active file keeps newest record', str_contains((string) file_get_contents($tmp . '/data/r.ndjson'), 'new'));

    echo "Request\n";
    check('IPv4 CIDR match', Request::ipInList('10.1.2.3', ['10.0.0.0/8']));
    check('IPv4 CIDR miss', !Request::ipInList('11.1.2.3', ['10.0.0.0/8']));
    check('IPv6 CIDR match', Request::ipInList('2001:db8::1', ['2001:db8::/32']));
    check('exact IP match', Request::ipInList('203.0.113.9', ['203.0.113.9']));

    echo "Geo cache\n";
    Env::set('STORAGE_PATH', $tmp . '/geostore');
    $geoConfig = Config::fromEnvironment(dirname(__DIR__));
    $geoCacheDir = $geoConfig->string('paths.cache') . '/geo';
    mkdir($geoCacheDir, 0o775, true);

    $publicIp = '8.8.8.8';
    $cachedPayload = [
        'country' => 'Testland',
        'region' => 'Test Region',
        'city' => 'Cached City',
        'isp' => 'Test ISP',
        'asn' => 'AS64500',
        'latitude' => null,
        'longitude' => null,
        'source' => 'ipwho',
        'cached' => false,
    ];
    file_put_contents(
        $geoCacheDir . '/' . hash('sha256', $publicIp) . '.json',
        (string) json_encode($cachedPayload)
    );

    $geo = new Geolocator($geoConfig, new HttpClient(), $logger);
    $geoResult = $geo->lookup($publicIp);

    check('cached lookup is used', ($geoResult['cached'] ?? false) === true);
    check('cached values are returned', ($geoResult['city'] ?? '') === 'Cached City');

    echo "Discord payload safety\n";
    $discord = new DiscordNotifier($config, new HttpClient(), $logger);
    $buildPayload = new ReflectionMethod(DiscordNotifier::class, 'buildPayload');
    $buildPayload->setAccessible(true);
    $payload = $buildPayload->invoke($discord, [
        'id' => 'req123',
        'received_at' => gmdate('c'),
        'client' => ['referrer' => '123456789', 'consent' => 'yes'],
        'server' => ['ip' => '203.0.113.9', 'country' => 'Testland'],
    ]);
    $encoded = (string) json_encode($payload);

    check('mentions are not parsed (no ping)', ($payload['allowed_mentions']['parse'] ?? null) === []);
    check('no separate ping message is sent', !array_key_exists('content', $payload));
    check('numeric ref renders as a mention', str_contains($encoded, '<@123456789>'));

    $textPayload = $buildPayload->invoke($discord, [
        'id' => 'req124',
        'received_at' => gmdate('c'),
        'client' => ['referrer' => '@everyone', 'consent' => 'yes'],
        'server' => ['ip' => '203.0.113.9', 'country' => 'Testland'],
    ]);
    check(
        'non-ID ref stays plain text',
        !str_contains((string) json_encode($textPayload), '<@'),
    );

    $hardwarePayload = $buildPayload->invoke($discord, [
        'id' => 'req125',
        'received_at' => gmdate('c'),
        'client' => ['consent' => 'yes'],
        'device' => [
            'cpu_cores' => '16',
            'device_memory_gb' => '32',
            'webgpu_description' => 'NVIDIA GeForce RTX 4090',
            'screen_width' => '2560',
            'screen_height' => '1440',
            'refresh_rate_hz' => '144',
            'connection_type' => '4g',
        ],
        'server' => ['ip' => '203.0.113.9', 'country' => 'Testland'],
    ]);
    $hardwareFields = implode(' | ', array_map(
        static fn (array $field): string => $field['name'] . '=' . $field['value'],
        $hardwarePayload['embeds'][0]['fields'] ?? [],
    ));

    check(
        'discord payload includes CPU and RAM',
        str_contains($hardwareFields, '16 logical cores') && str_contains($hardwareFields, '~32 GB RAM'),
    );
    check('discord payload includes GPU', str_contains($hardwareFields, 'NVIDIA GeForce RTX 4090'));
    check(
        'discord payload includes display and refresh rate',
        str_contains($hardwareFields, '2560×1440') && str_contains($hardwareFields, '144 Hz'),
    );

    $legacyPayload = $buildPayload->invoke($discord, [
        'id' => 'req126',
        'received_at' => gmdate('c'),
        'client' => [
            'consent' => 'yes',
            'hardware_concurrency' => '8',
            'device_memory' => '4',
            'platform' => 'Win32',
            'connection' => '3g',
            'gpu' => 'Legacy GPU',
            'touch_screen' => 'Yes',
        ],
        'server' => ['ip' => '203.0.113.9', 'country' => 'Testland'],
    ]);
    $legacyFields = implode(' | ', array_map(
        static fn (array $field): string => $field['name'] . '=' . $field['value'],
        $legacyPayload['embeds'][0]['fields'] ?? [],
    ));

    check(
        'discord falls back to legacy client hardware',
        str_contains($legacyFields, '8 logical cores')
        && str_contains($legacyFields, '~4 GB RAM')
        && str_contains($legacyFields, 'Win32')
        && str_contains($legacyFields, '3g')
        && str_contains($legacyFields, 'Legacy GPU'),
    );
    check('discord legacy touch fallback', str_contains($legacyFields, 'Touch: Yes'));
} finally {
    removeTree($tmp);
}

echo "\n{$checks} checks, {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
