<?php

declare(strict_types=1);

/**
 * Import the legacy user_data.json array into the new NDJSON store.
 *
 * Usage: php bin/migrate.php [path/to/user_data.json]
 */

require dirname(__DIR__) . '/app/autoload.php';

use App\Config;
use App\Logging\Logger;
use App\Logging\LogLevel;
use App\Storage\JsonLineStore;
use App\Support\Env;

$root = dirname(__DIR__);
Env::load($root . '/.env');

$config = Config::fromEnvironment($root);
$logger = new Logger($config->string('paths.logs'), LogLevel::Info);
$store = new JsonLineStore(
    $config->string('storage.file'),
    $config->int('storage.max_bytes', 5_242_880),
    $config->int('storage.keep_files', 5),
    $logger,
);

$source = $argv[1] ?? ($root . '/user_data.json');

if (!is_file($source)) {
    fwrite(STDERR, "Legacy file not found: {$source}\n");
    exit(1);
}

$rows = json_decode((string) file_get_contents($source), true);

if (!is_array($rows)) {
    fwrite(STDERR, "Legacy file is not a JSON array.\n");
    exit(1);
}

$aliases = [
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
];

$clientFields = [
    'date_time', 'time_zone', 'language', 'user_time', 'battery', 'charging', 'orientation',
    'incognito', 'ad_blocker', 'screen_size', 'colour_scheme', 'hdr_screen', 'gpu', 'user_agent',
    'browser', 'operating_system', 'touch_screen', 'platform', 'referrer',
];

$count = 0;

foreach ($rows as $row) {
    if (!is_array($row)) {
        continue;
    }

    $client = [];
    foreach ($row as $key => $value) {
        if (!is_string($key) || !is_scalar($value)) {
            continue;
        }

        $key = $aliases[$key] ?? $key;
        if (!in_array($key, $clientFields, true)) {
            continue;
        }

        $client[$key] = mb_substr(trim((string) $value), 0, 512, 'UTF-8');
    }

    $string = static fn (mixed $value): ?string => is_scalar($value) && (string) $value !== ''
        ? mb_substr(trim((string) $value), 0, 512, 'UTF-8')
        : null;

    $store->append([
        'schema' => 2,
        'id' => 'legacy-' . bin2hex(random_bytes(6)),
        'received_at' => $string($row['dateTime'] ?? null) ?? gmdate('c'),
        'client' => $client,
        'server' => [
            'ip' => $string($row['ipAddress'] ?? null),
            'country' => $string($row['country'] ?? null),
            'city' => null,
            'isp' => $string($row['isp'] ?? null),
            'reverse_dns' => $string($row['hostName'] ?? null),
            'geo_source' => 'legacy',
        ],
        'meta' => [
            'imported' => true,
            'source_file' => basename($source),
        ],
    ]);

    $count++;
}

echo "Imported {$count} record(s) into {$config->string('storage.file')}\n";
