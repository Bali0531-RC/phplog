<?php

declare(strict_types=1);

namespace App\Notify;

use App\Config;
use App\Http\HttpClient;
use App\Logging\Logger;

/**
 * Sends a compact Discord embed for each logged visitor.
 *
 * Deliberately contains no user-mention/ping behaviour: user-controlled
 * content must never be able to ping arbitrary Discord accounts. Mentions are
 * disabled at the API level with allowed_mentions.parse = [].
 */
final class DiscordNotifier
{
    public function __construct(
        private readonly Config $config,
        private readonly HttpClient $http,
        private readonly Logger $logger,
    ) {
    }

    /**
     * @param array<string, mixed> $record
     * @return array{ok:bool, status:int, ms:float, error:?string, skipped:bool}
     */
    public function send(array $record): array
    {
        $url = $this->config->string('discord.url');

        if (!$this->config->bool('discord.enabled', true) || $url === '') {
            return ['ok' => false, 'status' => 0, 'ms' => 0.0, 'error' => null, 'skipped' => true];
        }

        if (!filter_var($url, FILTER_VALIDATE_URL) || !str_starts_with($url, 'https://')) {
            $this->logger->warning('discord webhook url is missing or not https');

            return ['ok' => false, 'status' => 0, 'ms' => 0.0, 'error' => 'invalid webhook url', 'skipped' => true];
        }

        $response = $this->http->postJson(
            $url,
            $this->buildPayload($record),
            $this->config->int('discord.timeout', 3),
            $this->config->int('discord.retries', 1),
        );

        if (!$response['ok']) {
            $this->logger->warning('discord delivery failed', [
                'status' => $response['status'],
                'error' => $response['error'],
            ]);
        }

        return [
            'ok' => $response['ok'],
            'status' => $response['status'],
            'ms' => $response['ms'],
            'error' => $response['error'],
            'skipped' => false,
        ];
    }

    /**
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private function buildPayload(array $record): array
    {
        $client = is_array($record['client'] ?? null) ? $record['client'] : [];
        $device = is_array($record['device'] ?? null) ? $record['device'] : [];
        $server = is_array($record['server'] ?? null) ? $record['server'] : [];

        $location = trim(implode(', ', array_filter([
            (string) ($server['city'] ?? ''),
            (string) ($server['region'] ?? ''),
            (string) ($server['country'] ?? ''),
        ], static fn (string $value): bool => $value !== '' && $value !== 'Unknown'))) ?: 'Unknown';

        // Prefer the device block, but fall back to the legacy client fields so
        // visitors running a cached/older app.js still show useful hardware info.
        $cpuCores = $this->cleanValue($device['cpu_cores'] ?? '');
        if ($cpuCores === '') {
            $cpuCores = $this->cleanValue($client['hardware_concurrency'] ?? '');
        }

        $ram = $this->cleanValue($device['device_memory_gb'] ?? '');
        if ($ram === '') {
            $ram = $this->cleanValue($client['device_memory'] ?? '');
        }

        $audio = $this->cleanValue($device['audio_sample_rate'] ?? '');
        $cpuRam = $this->joinParts([
            $cpuCores !== '' ? ($cpuCores . ' logical cores') : '',
            $ram !== '' ? ('~' . $ram . ' GB RAM') : '',
            $audio !== '' ? ($audio . ' Hz audio') : '',
        ]);

        $gpu = $this->cleanValue($device['webgpu_description'] ?? '');
        if ($gpu === '') {
            $gpu = $this->joinParts([
                $this->cleanValue($device['webgpu_vendor'] ?? ''),
                $this->cleanValue($device['webgpu_architecture'] ?? ''),
                $this->cleanValue($device['webgpu_device'] ?? ''),
            ]);
        }
        if ($gpu === 'Unknown') {
            $gpu = $this->cleanValue($device['gpu_renderer'] ?? '');
        }
        if ($gpu === '') {
            $gpu = $this->cleanValue($client['gpu'] ?? '');
        }
        if ($gpu === '') {
            $gpu = 'Unknown';
        }

        $uaArch = $this->cleanValue($device['ua_architecture'] ?? '');
        $uaBits = $this->cleanValue($device['ua_bitness'] ?? '');
        $uaPlatform = $this->joinParts([
            $this->cleanValue($device['ua_platform'] ?? ''),
            $this->cleanValue($device['ua_platform_version'] ?? ''),
        ], ' ');

        $archPlatform = $this->joinParts([
            $uaArch,
            $uaBits !== '' ? ($uaBits . '-bit') : '',
            $uaPlatform,
        ]);
        if ($archPlatform === 'Unknown') {
            $archPlatform = $this->cleanValue($client['platform'] ?? '');
        }
        if ($archPlatform === '') {
            $archPlatform = $this->cleanValue($client['operating_system'] ?? '');
        }
        if ($archPlatform === '') {
            $archPlatform = 'Unknown';
        }

        $screenWidth = $this->cleanValue($device['screen_width'] ?? '');
        $screenHeight = $this->cleanValue($device['screen_height'] ?? '');
        $screen = $screenWidth !== '' && $screenHeight !== ''
            ? ($screenWidth . '×' . $screenHeight)
            : $this->cleanValue($client['screen_size'] ?? '');
        $refresh = $this->cleanValue($device['refresh_rate_hz'] ?? '');
        $colourDepth = $this->cleanValue($device['screen_color_depth'] ?? '');
        $colourGamut = $this->cleanValue($device['colour_gamut'] ?? '');
        $display = $this->joinParts([
            $screen,
            $refresh !== '' ? ($refresh . ' Hz') : '',
            $colourDepth !== '' ? ($colourDepth . '-bit') : '',
            $colourGamut,
        ]);

        $connectionType = $this->cleanValue($device['connection_type'] ?? '');
        if ($connectionType === '') {
            $connectionType = $this->cleanValue($client['connection'] ?? '');
        }
        $rtt = $this->cleanValue($device['connection_rtt'] ?? '');
        $downlink = $this->cleanValue($device['connection_downlink'] ?? '');
        $network = $this->joinParts([
            $connectionType,
            $rtt !== '' ? ($rtt . ' ms RTT') : '',
            $downlink !== '' ? ($downlink . ' Mbps') : '',
        ]);

        $pointer = $this->cleanValue($device['pointer'] ?? '');
        $touchPoints = $this->cleanValue($device['max_touch_points'] ?? '');
        $input = $this->joinParts([
            $pointer !== '' ? ($pointer . ' pointer') : '',
            $touchPoints !== '' ? ($touchPoints . ' touch points') : '',
        ]);
        if ($input === 'Unknown') {
            $touch = $this->cleanValue($client['touch_screen'] ?? '');
            $input = $touch !== '' ? ('Touch: ' . $touch) : 'Unknown';
        }

        $fields = [
            ['name' => 'IP address', 'value' => (string) ($server['ip'] ?? 'Unknown'), 'inline' => true],
            ['name' => 'Location', 'value' => $location, 'inline' => true],
            ['name' => 'ISP / ASN', 'value' => trim(($server['isp'] ?? 'Unknown') . ' ' . ($server['asn'] ?? '')), 'inline' => true],
            ['name' => 'Device', 'value' => trim(($client['operating_system'] ?? 'Unknown') . ' · ' . ($client['browser'] ?? 'Unknown')), 'inline' => true],
            ['name' => 'CPU / RAM', 'value' => $cpuRam, 'inline' => true],
            ['name' => 'Architecture / platform', 'value' => $archPlatform, 'inline' => true],
            ['name' => 'GPU', 'value' => $gpu, 'inline' => false],
            ['name' => 'Display', 'value' => $display, 'inline' => true],
            ['name' => 'Network', 'value' => $network, 'inline' => true],
            ['name' => 'Input', 'value' => $input, 'inline' => true],
            ['name' => 'Timezone / language', 'value' => ($client['time_zone'] ?? 'Unknown') . ' · ' . ($client['language'] ?? 'Unknown'), 'inline' => true],
            ['name' => 'Battery', 'value' => ($client['battery'] ?? 'Unknown') . ' · charging: ' . ($client['charging'] ?? 'Unknown'), 'inline' => true],
            ['name' => 'Referrer', 'value' => $this->formatReferrer((string) ($client['referrer'] ?? 'none')), 'inline' => false],
            ['name' => 'Logged', 'value' => (string) ($record['received_at'] ?? '') . ' · `' . (string) ($record['id'] ?? '') . '`', 'inline' => false],
        ];

        return [
            'username' => $this->config->string('discord.username', 'phplog'),
            'embeds' => [[
                'title' => 'Visitor logged',
                'color' => 0x2E7D32,
                'fields' => $this->fitFields($fields),
                'footer' => ['text' => 'phplog · ' . (string) ($record['id'] ?? '')],
                'timestamp' => gmdate('c'),
            ]],
            // Empty parse still renders mentions but notifies nobody.
            'allowed_mentions' => ['parse' => [], 'users' => []],
        ];
    }

    private function cleanValue(mixed $value): string
    {
        $value = trim((string) $value);

        return in_array(strtolower($value), ['', 'unknown', 'unsupported', 'no adapter'], true) ? '' : $value;
    }

    /**
     * Join non-empty, non-"Unknown" parts into a compact human-readable string.
     *
     * @param list<string> $parts
     */
    private function joinParts(array $parts, string $separator = ' · '): string
    {
        $clean = array_filter(
            array_map(static fn ($part): string => trim((string) $part), $parts),
            static fn (string $part): bool => $part !== '' && $part !== 'Unknown',
        );

        return $clean === [] ? 'Unknown' : implode($separator, $clean);
    }

    /**
     * Turn a ?ref=<id> value into a Discord mention. Because the payload sets
     * allowed_mentions.parse = [], this renders as a mention without pinging.
     */
    private function formatReferrer(string $value): string
    {
        $value = trim($value);

        if ($value === '' || strcasecmp($value, 'none') === 0 || strcasecmp($value, 'no referrer') === 0) {
            return 'none';
        }

        $value = mb_substr($value, 0, 512, 'UTF-8');

        if (!$this->config->bool('discord.mention_referrer', true)) {
            return $value;
        }

        if (preg_match('/^<@!?(\d{1,25})>$/', $value, $matches) === 1) {
            return '<@' . $matches[1] . '>';
        }

        if (preg_match('/^\d{1,25}$/', $value) === 1) {
            return '<@' . $value . '>';
        }

        return $value;
    }

    /**
     * @param list<array{name:string, value:string, inline:bool}> $fields
     * @return list<array{name:string, value:string, inline:bool}>
     */
    private function fitFields(array $fields): array
    {
        $out = [];
        $total = 0;

        foreach ($fields as $field) {
            $name = mb_substr(trim($field['name']), 0, 256, 'UTF-8');
            $value = mb_substr(trim($field['value']), 0, 1024, 'UTF-8');
            if ($value === '') {
                $value = '—';
            }

            $total += mb_strlen($name, 'UTF-8') + mb_strlen($value, 'UTF-8');

            if (count($out) >= 25 || $total > 5600) {
                break;
            }

            $out[] = ['name' => $name, 'value' => $value, 'inline' => $field['inline']];
        }

        return $out;
    }
}
