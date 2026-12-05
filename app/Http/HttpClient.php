<?php

declare(strict_types=1);

namespace App\Http;

/**
 * Small cURL wrapper with hard timeouts, retry/backoff and a normalised
 * result shape. Used for the geo provider and Discord webhook so a slow
 * third party can never hang a visitor request.
 */
final class HttpClient
{
    /**
     * @return array{ok:bool, status:int, body:string, error:?string, ms:float, retry_after:?int}
     */
    public function get(string $url, int $timeout = 3): array
    {
        return $this->execute('GET', $url, null, $timeout);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{ok:bool, status:int, body:string, error:?string, ms:float, retry_after:?int}
     */
    public function postJson(string $url, array $payload, int $timeout = 3, int $retries = 0): array
    {
        $body = json_encode(
            $payload,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        );

        $attempts = max(1, $retries + 1);
        $result = null;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            $result = $this->execute('POST', $url, $body, $timeout);

            if ($result['ok']) {
                return $result;
            }

            if ($attempt < $attempts) {
                usleep($this->backoffMicros($result, $attempt));
            }
        }

        return $result;
    }

    /**
     * @return array{ok:bool, status:int, body:string, error:?string, ms:float, retry_after:?int}
     */
    private function execute(string $method, string $url, ?string $body, int $timeout): array
    {
        $start = microtime(true);
        $retryAfter = null;

        $handle = curl_init($url);
        if ($handle === false) {
            return [
                'ok' => false,
                'status' => 0,
                'body' => '',
                'error' => 'unable to initialise curl',
                'ms' => 0.0,
                'retry_after' => null,
            ];
        }

        $headers = ['Accept: application/json', 'User-Agent: phplog/2.0 (+https://github.com/Bali0531-RC/phplog)'];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
        }

        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => max(1, min(2, $timeout)),
            CURLOPT_TIMEOUT => max(1, $timeout),
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $header) use (&$retryAfter): int {
                if (stripos($header, 'retry-after:') === 0) {
                    $retryAfter = (int) trim(substr($header, 12));
                }

                return strlen($header);
            },
        ]);

        if ($body !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
        }

        $responseBody = curl_exec($handle);
        $errno = curl_errno($handle);
        $error = $errno !== 0 ? curl_error($handle) : null;
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);

        curl_close($handle);

        return [
            'ok' => $errno === 0 && $status >= 200 && $status < 300,
            'status' => $status,
            'body' => is_string($responseBody) ? $responseBody : '',
            'error' => $error,
            'ms' => round((microtime(true) - $start) * 1000, 2),
            'retry_after' => $retryAfter,
        ];
    }

    /**
     * @param array{status:int, retry_after:?int} $result
     */
    private function backoffMicros(array $result, int $attempt): int
    {
        if ($result['status'] === 429 && $result['retry_after'] !== null) {
            return (int) min(5, max(1, $result['retry_after'])) * 1_000_000;
        }

        return (int) (250_000 * $attempt);
    }
}
