<?php

declare(strict_types=1);

namespace App;

use App\Geo\Geolocator;
use App\Http\HttpClient;
use App\Logging\Logger;
use App\Logging\LogLevel;
use App\Notify\DiscordNotifier;
use App\Security\RateLimiter;
use App\Storage\JsonLineStore;
use App\Support\Id;
use App\Visitor\Normalizer;

/**
 * Tiny service container. Everything is constructed once per request and the
 * global exception handler is installed here.
 */
final class App
{
    public readonly Config $config;
    public readonly Logger $logger;
    public readonly HttpClient $http;
    public readonly Geolocator $geo;
    public readonly JsonLineStore $store;
    public readonly RateLimiter $limiter;
    public readonly DiscordNotifier $discord;
    public readonly Normalizer $normalizer;
    public readonly string $requestId;

    private function __construct(
        Config $config,
        Logger $logger,
        HttpClient $http,
        Geolocator $geo,
        JsonLineStore $store,
        RateLimiter $limiter,
        DiscordNotifier $discord,
        Normalizer $normalizer,
        string $requestId,
    ) {
        $this->config = $config;
        $this->logger = $logger;
        $this->http = $http;
        $this->geo = $geo;
        $this->store = $store;
        $this->limiter = $limiter;
        $this->discord = $discord;
        $this->normalizer = $normalizer;
        $this->requestId = $requestId;
    }

    public static function boot(string $root): self
    {
        $config = Config::fromEnvironment($root);
        date_default_timezone_set($config->string('app.timezone', 'UTC'));

        $requestId = Id::hex(8);
        $logger = new Logger(
            $config->string('paths.logs'),
            LogLevel::fromName($config->string('log.level', 'info')),
            $config->int('log.max_days', 14),
            $config->int('log.max_bytes', 5_242_880),
            $requestId,
        );

        foreach (['paths.storage', 'paths.logs', 'paths.data', 'paths.cache', 'paths.ratelimit'] as $key) {
            $dir = $config->string($key);
            if ($dir !== '' && !is_dir($dir)) {
                @mkdir($dir, 0o775, true);
            }
        }

        $http = new HttpClient();
        $geo = new Geolocator($config, $http, $logger);
        $store = new JsonLineStore(
            $config->string('storage.file'),
            $config->int('storage.max_bytes', 5_242_880),
            $config->int('storage.keep_files', 5),
            $logger,
        );
        $limiter = new RateLimiter($config->string('paths.ratelimit'), $logger);
        $discord = new DiscordNotifier($config, $http, $logger);
        $normalizer = new Normalizer($config);

        set_exception_handler(static function (\Throwable $exception) use ($logger, $config): void {
            $logger->error('unhandled exception', [
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
                'trace' => $config->bool('app.debug') ? $exception->getTraceAsString() : null,
            ]);

            if (PHP_SAPI === 'cli') {
                fwrite(STDERR, 'Error: ' . $exception->getMessage() . "\n");

                return;
            }

            if (!headers_sent()) {
                http_response_code(500);
                header('Content-Type: application/json; charset=utf-8');
                header('Cache-Control: no-store');
                header('X-Content-Type-Options: nosniff');
            }

            echo json_encode([
                'status' => 'error',
                'code' => 'internal_error',
                'message' => $config->bool('app.debug') ? $exception->getMessage() : 'Internal server error',
            ], JSON_UNESCAPED_SLASHES);
        });

        $logger->info('request started', [
            'method' => $_SERVER['REQUEST_METHOD'] ?? 'CLI',
            'uri' => $_SERVER['REQUEST_URI'] ?? '',
            'script' => $_SERVER['SCRIPT_NAME'] ?? '',
        ]);

        return new self($config, $logger, $http, $geo, $store, $limiter, $discord, $normalizer, $requestId);
    }
}
