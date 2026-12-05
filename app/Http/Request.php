<?php

declare(strict_types=1);

namespace App\Http;

final class Request
{
    /** @param array<string, string> $headers @param array<string, mixed> $server */
    private function __construct(
        public readonly string $method,
        public readonly string $uri,
        public readonly array $headers,
        public readonly string $body,
        public readonly string $remoteAddr,
        public readonly array $server,
    ) {
    }

    public static function capture(int $maxBytes): self
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $headers = self::collectHeaders();

        $body = '';
        $stream = fopen('php://input', 'rb');
        if ($stream !== false) {
            $read = stream_get_contents($stream, $maxBytes + 1);
            $body = is_string($read) ? $read : '';
            fclose($stream);
        }

        if (strlen($body) > $maxBytes) {
            throw new HttpException(413, 'Request body is too large.', 'payload_too_large');
        }

        return new self(
            $method,
            $uri,
            $headers,
            $body,
            (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'),
            $_SERVER,
        );
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function isJson(): bool
    {
        $contentType = strtolower($this->header('content-type') ?? '');

        return str_contains($contentType, 'application/json') || str_contains($contentType, '+json');
    }

    /** @return array<string, mixed> */
    public function json(int $maxBytes): array
    {
        if ($this->body === '') {
            throw new HttpException(400, 'Empty request body.', 'empty_body');
        }

        if (strlen($this->body) > $maxBytes) {
            throw new HttpException(413, 'Request body is too large.', 'payload_too_large');
        }

        try {
            $data = json_decode($this->body, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new HttpException(400, 'Malformed JSON body.', 'malformed_json', $exception);
        }

        if (!is_array($data)) {
            throw new HttpException(400, 'JSON body must be an object.', 'invalid_shape');
        }

        return $data;
    }

    /**
     * Resolve the real client IP, honouring X-Forwarded-For only when the
     * immediate peer is a configured trusted proxy.
     *
     * @param list<string> $trustedProxies
     */
    public function clientIp(array $trustedProxies): string
    {
        $remote = $this->remoteAddr;

        if ($trustedProxies === [] || !self::ipInList($remote, $trustedProxies)) {
            return $remote;
        }

        $chain = $this->forwardedChain();

        for ($i = count($chain) - 1; $i >= 0; $i--) {
            $candidate = $chain[$i];
            if (!filter_var($candidate, FILTER_VALIDATE_IP)) {
                continue;
            }
            if (self::ipInList($candidate, $trustedProxies)) {
                continue;
            }

            return $candidate;
        }

        $realIp = $this->header('x-real-ip');

        return $realIp !== null && filter_var($realIp, FILTER_VALIDATE_IP) ? $realIp : $remote;
    }

    /** @return list<string> */
    public function forwardedChain(): array
    {
        $raw = $this->header('x-forwarded-for');
        if ($raw === null) {
            return [];
        }

        return array_values(array_filter(
            array_map('trim', explode(',', $raw)),
            static fn (string $value): bool => $value !== ''
        ));
    }

    public function origin(): ?string
    {
        return $this->header('origin');
    }

    public function userAgent(): ?string
    {
        return $this->header('user-agent');
    }

    public function referer(): ?string
    {
        return $this->header('referer');
    }

    public function acceptLanguage(): ?string
    {
        return $this->header('accept-language');
    }

    public function isSecure(): bool
    {
        $https = strtolower((string) ($this->server['HTTPS'] ?? ''));
        if ($https !== '' && $https !== 'off') {
            return true;
        }

        return strtolower((string) ($this->header('x-forwarded-proto') ?? '')) === 'https';
    }

    public function host(): string
    {
        return (string) ($this->server['HTTP_HOST'] ?? '');
    }

    /** @param list<string> $cidrs */
    public static function ipInList(string $ip, array $cidrs): bool
    {
        foreach ($cidrs as $cidr) {
            if (str_contains($cidr, '/')) {
                if (self::cidrMatch($ip, $cidr)) {
                    return true;
                }
            } elseif (hash_equals($cidr, $ip)) {
                return true;
            }
        }

        return false;
    }

    private static function cidrMatch(string $ip, string $cidr): bool
    {
        [$subnet, $bits] = array_pad(explode('/', $cidr, 2), 2, null);

        if ($subnet === null || $bits === null || !is_numeric($bits)) {
            return false;
        }

        $ipBin = @inet_pton($ip);
        $subnetBin = @inet_pton($subnet);

        if ($ipBin === false || $subnetBin === false || strlen($ipBin) !== strlen($subnetBin)) {
            return false;
        }

        $bits = (int) $bits;
        $maxBits = strlen($ipBin) * 8;

        if ($bits < 0 || $bits > $maxBits) {
            return false;
        }

        $wholeBytes = intdiv($bits, 8);
        $remainingBits = $bits % 8;

        if ($wholeBytes > 0 && substr($ipBin, 0, $wholeBytes) !== substr($subnetBin, 0, $wholeBytes)) {
            return false;
        }

        if ($remainingBits === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remainingBits)) & 0xFF;

        return (ord($ipBin[$wholeBytes]) & $mask) === (ord($subnetBin[$wholeBytes]) & $mask);
    }

    /** @return array<string, string> */
    private static function collectHeaders(): array
    {
        $headers = [];

        foreach ($_SERVER as $key => $value) {
            if (!is_string($value)) {
                continue;
            }

            if (str_starts_with($key, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = $value;
            } elseif ($key === 'CONTENT_TYPE' || $key === 'CONTENT_LENGTH') {
                $headers[strtolower(str_replace('_', '-', $key))] = $value;
            }
        }

        return $headers;
    }
}
