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

try {
    $request = Request::capture($config->int('security.max_payload_bytes', 65_536));

    if (!in_array($request->method, ['GET', 'HEAD'], true)) {
        throw new HttpException(405, 'Only GET requests are accepted.', 'method_not_allowed');
    }

    $ip = $request->clientIp($config->stringList('security.trusted_proxies'));

    $rate = $app->limiter->hit(
        'ip:' . $ip,
        $config->int('security.rate_limit_max', 12),
        $config->int('security.rate_limit_window', 60),
    );

    if (!$rate['allowed']) {
        JsonResponse::send(
            ['status' => 'error', 'code' => 'rate_limited', 'message' => 'Too many requests. Please slow down.'],
            429,
            ['Retry-After' => (string) $rate['retry_after']],
        );
    }

    $geo = $app->geo->lookup($ip);
    $hostName = $config->bool('geo.reverse_dns', false) ? Dns::reverse($ip) : null;

    $logger->debug('ip info served', [
        'ip' => $ip,
        'source' => $geo['source'],
        'cached' => $geo['cached'],
    ]);

    JsonResponse::send([
        'ip' => $ip,
        'country' => $geo['country'],
        'region' => $geo['region'],
        'city' => $geo['city'],
        'hostName' => $hostName,
        'isp' => $geo['isp'],
        'asn' => $geo['asn'],
        'latitude' => $geo['latitude'],
        'longitude' => $geo['longitude'],
        'source' => $geo['source'],
        'cached' => $geo['cached'],
    ]);
} catch (HttpException $exception) {
    $logger->warning('ip info request rejected', [
        'status' => $exception->status,
        'code' => $exception->errorCode,
    ]);

    JsonResponse::error(
        $exception->getMessage(),
        $exception->status,
        $exception->errorCode,
        [],
        $exception->status === 405 ? ['Allow' => 'GET, HEAD'] : [],
    );
} catch (\Throwable $exception) {
    $logger->error('ip info lookup failed', [
        'exception' => $exception::class,
        'message' => $exception->getMessage(),
    ]);

    JsonResponse::error('Unable to resolve IP information.', 500, 'internal_error');
}
