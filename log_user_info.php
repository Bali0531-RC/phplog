<?php

declare(strict_types=1);

use App\Http\HttpException;
use App\Http\JsonResponse;
use App\Http\Request;
use App\Support\Dns;

/** @var \App\App $app */
$app = require __DIR__ . '/bootstrap.php';

$config = $app->config;
$logger = $app->logger;
$startedAt = microtime(true);

try {
    $maxBytes = $config->int('security.max_payload_bytes', 65_536);
    $request = Request::capture($maxBytes);

    if ($request->method !== 'POST') {
        throw new HttpException(405, 'Only POST requests are accepted.', 'method_not_allowed');
    }

    if (!$request->isJson()) {
        throw new HttpException(415, 'Content-Type must be application/json.', 'unsupported_media_type');
    }

    assertAllowedOrigin($request, $config->stringList('security.allowed_origins'));

    $ip = $request->clientIp($config->stringList('security.trusted_proxies'));

    $rate = $app->limiter->hit(
        'log:' . $ip,
        $config->int('security.rate_limit_max', 12),
        $config->int('security.rate_limit_window', 60),
    );

    if (!$rate['allowed']) {
        $logger->warning('rate limit exceeded', [
            'ip' => $ip,
            'limit' => $rate['limit'],
            'retry_after' => $rate['retry_after'],
        ]);

        JsonResponse::send(
            ['status' => 'error', 'code' => 'rate_limited', 'message' => 'Too many requests. Please slow down.'],
            429,
            ['Retry-After' => (string) $rate['retry_after']],
        );
    }

    $input = $request->json($maxBytes);
    $client = $app->normalizer->sanitizeClient($input);
    $device = $config->bool('privacy.collect_device', true)
        ? $app->normalizer->sanitizeDevice(is_array($input['device'] ?? null) ? $input['device'] : [])
        : [];

    $consent = in_array($client['consent'] ?? '', ['1', 'true', 'yes'], true);
    if ($config->bool('privacy.require_consent', false) && !$consent) {
        $logger->notice('record rejected: consent missing', ['ip' => $ip]);

        throw new HttpException(403, 'Consent is required before data can be stored.', 'consent_required');
    }
    $client['consent'] = $consent ? 'yes' : 'no';

    $geoStartedAt = microtime(true);
    $geo = $app->geo->lookup($ip);
    $geoMs = round((microtime(true) - $geoStartedAt) * 1000, 2);

    $server = [
        'request_id' => $app->requestId,
        'ip' => $ip,
        'forwarded_for' => $request->forwardedChain(),
        'country' => $geo['country'],
        'region' => $geo['region'],
        'city' => $geo['city'],
        'isp' => $geo['isp'],
        'asn' => $geo['asn'],
        'latitude' => $geo['latitude'],
        'longitude' => $geo['longitude'],
        'geo_source' => $geo['source'],
        'geo_cached' => $geo['cached'],
        'geo_ms' => $geoMs,
        'reverse_dns' => $config->bool('geo.reverse_dns', false) ? Dns::reverse($ip) : null,
        'user_agent' => trim((string) $request->userAgent()),
        'accept_language' => trim((string) $request->acceptLanguage()),
        'referer' => trim((string) $request->referer()),
        'origin' => trim((string) $request->origin()),
        'method' => $request->method,
        'path' => (string) (strtok($request->uri, '?') ?: $request->uri),
        'host' => $request->host(),
        'secure' => $request->isSecure(),
    ];

    $record = $app->normalizer->buildRecord($client, $server, $device);
    $record['meta'] = [
        'consent_required' => $config->bool('privacy.require_consent', false),
        'device_signals' => $config->bool('privacy.collect_device', true),
        'device_signal_count' => count($device),
        'storage_backend' => 'ndjson',
    ];

    $stored = false;
    $storageError = null;
    try {
        $app->store->append($record);
        $stored = true;
    } catch (\Throwable $exception) {
        $storageError = $exception->getMessage();
        $logger->error('failed to persist visitor record', [
            'exception' => $exception::class,
            'message' => $exception->getMessage(),
        ]);
    }

    $discord = $app->discord->send($record);

    $elapsedMs = round((microtime(true) - $startedAt) * 1000, 2);

    $logger->info('visitor record processed', [
        'id' => $app->requestId,
        'ip' => $ip,
        'stored' => $stored,
        'storage_error' => $storageError,
        'consent' => $consent,
        'device_signals' => count($device),
        'geo_source' => $geo['source'],
        'geo_cached' => $geo['cached'],
        'geo_ms' => $geoMs,
        'discord_ok' => $discord['ok'],
        'discord_skipped' => $discord['skipped'],
        'discord_status' => $discord['status'],
        'discord_ms' => $discord['ms'],
        'processing_ms' => $elapsedMs,
    ]);

    JsonResponse::send([
        'status' => 'ok',
        'id' => $app->requestId,
        'stored' => $stored,
        'redirect' => $config->string('redirect.url'),
    ]);
} catch (HttpException $exception) {
    $logger->warning('request rejected', [
        'status' => $exception->status,
        'code' => $exception->errorCode,
        'message' => $exception->getMessage(),
        'processing_ms' => round((microtime(true) - $startedAt) * 1000, 2),
    ]);

    $headers = $exception->status === 405 ? ['Allow' => 'POST'] : [];
    JsonResponse::error($exception->getMessage(), $exception->status, $exception->errorCode, [], $headers);
} catch (\Throwable $exception) {
    $logger->error('unhandled failure while logging visitor', [
        'exception' => $exception::class,
        'message' => $exception->getMessage(),
        'trace' => $config->bool('app.debug') ? $exception->getTraceAsString() : null,
    ]);

    JsonResponse::error('Unable to record visitor data.', 500, 'internal_error');
}

/**
 * @param list<string> $allowedOrigins
 */
function assertAllowedOrigin(Request $request, array $allowedOrigins): void
{
    $origin = $request->origin();

    if ($allowedOrigins !== []) {
        if ($origin === null || !in_array($origin, $allowedOrigins, true)) {
            throw new HttpException(403, 'Origin is not allowed.', 'origin_denied');
        }

        return;
    }

    if ($origin === null) {
        return;
    }

    $originHost = strtolower((string) parse_url($origin, PHP_URL_HOST));
    $requestHost = strtolower((string) parse_url('http://' . $request->host(), PHP_URL_HOST));

    if ($originHost !== '' && $requestHost !== '' && !hash_equals($originHost, $requestHost)) {
        throw new HttpException(403, 'Cross-origin requests are not allowed.', 'origin_denied');
    }
}
