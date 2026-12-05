<?php

declare(strict_types=1);

namespace App\Logging;

/**
 * Structured JSON-lines application logger with daily files, size rolling,
 * request correlation and automatic redaction of obvious secrets.
 */
final class Logger
{
    private const REDACT_KEYS = '/pass(word)?|secret|token|authorization|cookie|webhook|api[_-]?key/i';
    private const MAX_STRING = 4_000;

    public function __construct(
        private readonly string $dir,
        private readonly LogLevel $minLevel = LogLevel::Info,
        private readonly int $maxDays = 14,
        private readonly int $maxBytes = 5_242_880,
        private readonly ?string $requestId = null,
    ) {
    }

    public function withRequestId(string $requestId): self
    {
        $clone = clone $this;
        $clone->requestId = $requestId;

        return $clone;
    }

    public function requestId(): ?string
    {
        return $this->requestId;
    }

    /** @param array<string, mixed> $context */
    public function debug(string $message, array $context = []): void
    {
        $this->log(LogLevel::Debug, $message, $context);
    }

    /** @param array<string, mixed> $context */
    public function info(string $message, array $context = []): void
    {
        $this->log(LogLevel::Info, $message, $context);
    }

    /** @param array<string, mixed> $context */
    public function notice(string $message, array $context = []): void
    {
        $this->log(LogLevel::Notice, $message, $context);
    }

    /** @param array<string, mixed> $context */
    public function warning(string $message, array $context = []): void
    {
        $this->log(LogLevel::Warning, $message, $context);
    }

    /** @param array<string, mixed> $context */
    public function error(string $message, array $context = []): void
    {
        $this->log(LogLevel::Error, $message, $context);
    }

    /** @param array<string, mixed> $context */
    public function critical(string $message, array $context = []): void
    {
        $this->log(LogLevel::Critical, $message, $context);
    }

    /** @param array<string, mixed> $context */
    public function log(LogLevel $level, string $message, array $context = []): void
    {
        if ($level->severity() < $this->minLevel->severity()) {
            return;
        }

        $this->ensureDirectory();

        $file = $this->activeFile();

        $entry = [
            'time' => gmdate('c'),
            'level' => $level->value,
            'message' => $message,
            'context' => $this->redact($context),
        ];

        if ($this->requestId !== null) {
            $entry['request_id'] = $this->requestId;
        }

        $line = json_encode(
            $entry,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        );

        if ($line === false) {
            $line = sprintf(
                '{"time":"%s","level":"error","message":"log encoding failed"}',
                gmdate('c')
            );
        }

        $handle = @fopen($file, 'ab');
        if ($handle === false) {
            return;
        }

        if (flock($handle, LOCK_EX)) {
            fwrite($handle, $line . "\n");
            fflush($handle);
            flock($handle, LOCK_UN);
        }
        fclose($handle);

        $this->prune();
    }

    private function activeFile(): string
    {
        $file = $this->dir . '/app-' . gmdate('Y-m-d') . '.log';

        if (is_file($file) && filesize($file) > $this->maxBytes) {
            $file = $this->dir . '/app-' . gmdate('Y-m-d-His') . '.log';
        }

        return $file;
    }

    private function ensureDirectory(): void
    {
        if (!is_dir($this->dir)) {
            @mkdir($this->dir, 0o775, true);
        }
    }

    /** @param array<string, mixed> $context */
    private function redact(array $context): array
    {
        $out = [];

        foreach ($context as $key => $value) {
            $key = (string) $key;

            if (preg_match(self::REDACT_KEYS, $key) === 1) {
                $out[$key] = '[redacted]';
                continue;
            }

            if (is_array($value)) {
                $out[$key] = $this->redact($value);
                continue;
            }

            if (is_string($value) && strlen($value) > self::MAX_STRING) {
                $out[$key] = substr($value, 0, self::MAX_STRING) . '…[truncated]';
                continue;
            }

            $out[$key] = $value;
        }

        return $out;
    }

    private function prune(): void
    {
        // Pruning is best-effort and sampled so it never dominates a request.
        if (random_int(1, 100) !== 1) {
            return;
        }

        $files = glob($this->dir . '/app-*.log') ?: [];
        if (count($files) <= $this->maxDays) {
            return;
        }

        usort($files, static fn (string $a, string $b): int => filemtime($b) <=> filemtime($a));

        foreach (array_slice($files, $this->maxDays) as $old) {
            @unlink($old);
        }
    }
}
