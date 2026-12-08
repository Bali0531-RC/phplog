<?php

declare(strict_types=1);

/** @var \App\App $app */
$app = require __DIR__ . '/bootstrap.php';

$config = $app->config;
$token = $config->string('admin.token');

// Disabled unless an admin token is explicitly configured.
if ($token === '') {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Not found.';
    exit;
}

$cookieName = 'phplog_admin';
$cookieValue = hash_hmac('sha256', 'phplog-admin', $token);
$secureCookie = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';

$escape = static fn (mixed $value): string => htmlspecialchars(
    is_scalar($value) ? (string) $value : '',
    ENT_QUOTES | ENT_SUBSTITUTE,
    'UTF-8'
);

$styleVersion = is_file(__DIR__ . '/assets/style.css')
    ? (string) filemtime(__DIR__ . '/assets/style.css')
    : '1';

if (($_GET['logout'] ?? '') !== '') {
    setcookie($cookieName, '', [
        'expires' => time() - 3600,
        'path' => '/',
        'secure' => $secureCookie,
        'httponly' => true,
        'samesite' => 'Strict',
    ]);

    header('Location: admin.php');
    exit;
}

$loginError = null;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && is_string($_POST['token'] ?? null)) {
    if (hash_equals($token, (string) $_POST['token'])) {
        setcookie($cookieName, $cookieValue, [
            'expires' => time() + 60 * 60 * 8,
            'path' => '/',
            'secure' => $secureCookie,
            'httponly' => true,
            'samesite' => 'Strict',
        ]);

        $app->logger->info('admin login succeeded', ['ip' => $_SERVER['REMOTE_ADDR'] ?? null]);

        header('Location: admin.php');
        exit;
    }

    $loginError = 'Invalid token.';
    $app->logger->warning('admin login failed', ['ip' => $_SERVER['REMOTE_ADDR'] ?? null]);
}

$authenticated = is_string($_COOKIE[$cookieName] ?? null)
    && hash_equals($cookieValue, (string) $_COOKIE[$cookieName]);

if (!$authenticated) {
    if (!headers_sent()) {
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Frame-Options: DENY');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        header(
            "Content-Security-Policy: default-src 'none'; style-src 'self'; img-src 'self' data:; "
            . "base-uri 'none'; form-action 'self'; frame-ancestors 'none'"
        );
    }
    ?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Sign in · phplog</title>
    <link rel="stylesheet" href="assets/style.css?v=<?= $escape($styleVersion) ?>">
</head>
<body>
<main class="login">
    <h1>phplog</h1>
    <p class="hint">Enter the admin token to view logged visitors.</p>
    <?php if ($loginError !== null): ?>
        <p class="error"><?= $escape($loginError) ?></p>
    <?php endif; ?>
    <form method="post" action="admin.php" autocomplete="off">
        <input type="password" name="token" placeholder="Admin token" aria-label="Admin token" required>
        <button type="submit" class="button">Sign in</button>
    </form>
</main>
</body>
</html>
    <?php
    exit;
}

$limit = max(1, min(1000, (int) ($_GET['limit'] ?? $config->int('admin.page_size', 100))));
$records = array_reverse($app->store->recent($limit));

if (($_GET['format'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="visitors-' . gmdate('Ymd-His') . '.csv"');
    header('Cache-Control: no-store');

    $out = fopen('php://output', 'wb');
    if ($out !== false) {
        fputcsv($out, [
            'received_at', 'id', 'ip', 'country', 'region', 'city', 'isp', 'asn',
            'browser', 'operating_system', 'screen_size', 'viewport', 'time_zone',
            'language', 'battery', 'charging', 'gpu', 'cpu_cores', 'device_memory_gb',
            'ua_architecture', 'ua_bitness', 'ua_platform', 'ua_platform_version',
            'screen_width', 'screen_height', 'refresh_rate_hz', 'webgpu_description',
            'connection_type', 'connection_rtt', 'media_audio_inputs', 'media_video_inputs',
            'audio_sample_rate', 'referrer', 'consent', 'reverse_dns',
        ], ',', '"', '');

        foreach ($records as $record) {
            fputcsv($out, flattenRecord($record), ',', '"', '');
        }

        fclose($out);
    }

    exit;
}

$app->logger->debug('admin viewer opened', ['records' => count($records)]);

if (!headers_sent()) {
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header(
        "Content-Security-Policy: default-src 'none'; style-src 'self'; img-src 'self' data:; "
        . "base-uri 'none'; form-action 'self'; frame-ancestors 'none'"
    );
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Visitors · phplog</title>
    <link rel="stylesheet" href="assets/style.css?v=<?= $escape($styleVersion) ?>">
</head>
<body class="admin-page">
<main class="admin-wrap">
    <header class="admin-header">
        <h1>Visitor log</h1>
        <span class="admin-meta">
            <?= count($records) ?> shown · <?= (int) $app->store->countActive() ?> in active file ·
            schema v2
        </span>
    </header>

    <nav class="toolbar">
        <a href="admin.php?limit=100">Last 100</a>
        <a href="admin.php?limit=500">Last 500</a>
        <a href="admin.php?format=csv&amp;limit=5000">Export CSV</a>
        <a href="index.php" target="_blank" rel="noopener">Open landing page</a>
        <a href="admin.php?logout=1">Sign out</a>
    </nav>

    <?php if ($records === []): ?>
        <div class="table-wrap"><p class="empty">No visitor records yet.</p></div>
    <?php else: ?>
        <div class="table-wrap">
            <table>
                <thead>
                <tr>
                    <th>Received (UTC)</th>
                    <th>IP</th>
                    <th>Location</th>
                    <th>ISP / ASN</th>
                    <th>Device</th>
                    <th>CPU / RAM</th>
                    <th>GPU</th>
                    <th>Screen</th>
                    <th>Consent</th>
                    <th>Details</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($records as $record): ?>
                    <?php
                    $client = is_array($record['client'] ?? null) ? $record['client'] : [];
                    $device = is_array($record['device'] ?? null) ? $record['device'] : [];
                    $server = is_array($record['server'] ?? null) ? $record['server'] : [];
                    $location = implode(', ', array_filter([
                        (string) ($server['city'] ?? ''),
                        (string) ($server['region'] ?? ''),
                        (string) ($server['country'] ?? ''),
                    ], static fn (string $value): bool => $value !== '' && $value !== 'Unknown'));
                    $cpuRam = implode(' · ', array_filter([
                        ($device['cpu_cores'] ?? '') !== '' ? ($device['cpu_cores'] . ' cores') : '',
                        ($device['device_memory_gb'] ?? '') !== '' ? ('~' . $device['device_memory_gb'] . ' GB') : '',
                    ], static fn (string $value): bool => $value !== ''));
                    $gpu = trim((string) ($device['webgpu_description'] ?? ''));
                    if ($gpu === '') {
                        $gpu = trim((string) ($device['gpu_renderer'] ?? $client['gpu'] ?? ''));
                    }
                    ?>
                    <tr>
                        <td class="mono"><?= $escape($record['received_at'] ?? '') ?></td>
                        <td class="mono"><?= $escape($server['ip'] ?? '') ?></td>
                        <td><?= $escape($location !== '' ? $location : 'Unknown') ?></td>
                        <td><?= $escape(trim(($server['isp'] ?? 'Unknown') . ' ' . ($server['asn'] ?? ''))) ?></td>
                        <td><?= $escape(trim(($client['operating_system'] ?? 'Unknown') . ' · ' . ($client['browser'] ?? 'Unknown'))) ?></td>
                        <td><?= $escape($cpuRam !== '' ? $cpuRam : 'Unknown') ?></td>
                        <td class="truncate" title="<?= $escape($gpu) ?>"><?= $escape($gpu !== '' ? mb_substr($gpu, 0, 48, 'UTF-8') : 'Unknown') ?></td>
                        <td><?= $escape($client['screen_size'] ?? 'Unknown') ?></td>
                        <td><span class="pill"><?= $escape($client['consent'] ?? 'no') ?></span></td>
                        <td>
                            <details>
                                <summary>JSON</summary>
                                <pre class="mono"><?= $escape(json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) ?></pre>
                            </details>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</main>
</body>
</html>
<?php
exit;

/**
 * @param array<string, mixed> $record
 * @return list<string>
 */
function flattenRecord(array $record): array
{
    $client = is_array($record['client'] ?? null) ? $record['client'] : [];
    $device = is_array($record['device'] ?? null) ? $record['device'] : [];
    $server = is_array($record['server'] ?? null) ? $record['server'] : [];

    $value = static fn (array $source, string $key): string => is_scalar($source[$key] ?? null)
        ? (string) $source[$key]
        : '';

    return [
        $value($record, 'received_at'),
        $value($record, 'id'),
        $value($server, 'ip'),
        $value($server, 'country'),
        $value($server, 'region'),
        $value($server, 'city'),
        $value($server, 'isp'),
        $value($server, 'asn'),
        $value($client, 'browser'),
        $value($client, 'operating_system'),
        $value($client, 'screen_size'),
        $value($client, 'viewport'),
        $value($client, 'time_zone'),
        $value($client, 'language'),
        $value($client, 'battery'),
        $value($client, 'charging'),
        $value($client, 'gpu'),
        $value($device, 'cpu_cores'),
        $value($device, 'device_memory_gb'),
        $value($device, 'ua_architecture'),
        $value($device, 'ua_bitness'),
        $value($device, 'ua_platform'),
        $value($device, 'ua_platform_version'),
        $value($device, 'screen_width'),
        $value($device, 'screen_height'),
        $value($device, 'refresh_rate_hz'),
        $value($device, 'webgpu_description'),
        $value($device, 'connection_type'),
        $value($device, 'connection_rtt'),
        $value($device, 'media_audio_inputs'),
        $value($device, 'media_video_inputs'),
        $value($device, 'audio_sample_rate'),
        $value($client, 'referrer'),
        $value($client, 'consent'),
        $value($server, 'reverse_dns'),
    ];
}
