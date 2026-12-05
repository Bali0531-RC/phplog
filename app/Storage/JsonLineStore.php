<?php

declare(strict_types=1);

namespace App\Storage;

use App\Logging\Logger;
use JsonException;
use RuntimeException;

/**
 * Append-only NDJSON store with exclusive locking, size-based rotation and
 * bounded reads for the admin viewer. NDJSON append is O(1) and avoids the
 * read-modify-write races of the original JSON array file.
 */
final class JsonLineStore
{
    public function __construct(
        private readonly string $file,
        private readonly int $maxBytes,
        private readonly int $keepFiles,
        private readonly Logger $logger,
    ) {
    }

    /** @param array<string, mixed> $record */
    public function append(array $record): void
    {
        $dir = dirname($this->file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0o775, true);
        }

        $this->rotateIfNeeded();

        try {
            $line = json_encode(
                $record,
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
            );
        } catch (JsonException $exception) {
            throw new RuntimeException('Unable to encode record: ' . $exception->getMessage(), 0, $exception);
        }

        $handle = @fopen($this->file, 'ab');
        if ($handle === false) {
            throw new RuntimeException('Unable to open the data store for writing.');
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                throw new RuntimeException('Unable to lock the data store.');
            }

            if (fwrite($handle, $line . "\n") === false) {
                throw new RuntimeException('Unable to write to the data store.');
            }

            fflush($handle);
            flock($handle, LOCK_UN);
        } finally {
            fclose($handle);
        }
    }

    /** @return list<array<string, mixed>> */
    public function recent(int $limit): array
    {
        $limit = max(1, $limit);
        $records = $this->tailActive($limit);

        for ($i = 1; $i < $this->keepFiles && count($records) < $limit; $i++) {
            $archive = $this->file . '.' . $i;
            if (!is_file($archive)) {
                break;
            }

            $older = $this->readAll($archive);
            $records = array_merge($older, $records);
        }

        return array_slice($records, -$limit);
    }

    public function countActive(): int
    {
        if (!is_file($this->file)) {
            return 0;
        }

        $handle = @fopen($this->file, 'rb');
        if ($handle === false) {
            return 0;
        }

        $count = 0;
        while (!feof($handle)) {
            $line = fgets($handle);
            if ($line !== false && trim($line) !== '') {
                $count++;
            }
        }
        fclose($handle);

        return $count;
    }

    private function rotateIfNeeded(): void
    {
        clearstatcache(true, $this->file);

        if (!is_file($this->file) || filesize($this->file) < $this->maxBytes) {
            return;
        }

        $lock = @fopen($this->file . '.lock', 'c');
        if ($lock === false) {
            $this->logger->warning('unable to open data rotation lock');

            return;
        }

        try {
            if (!flock($lock, LOCK_EX)) {
                return;
            }

            clearstatcache(true, $this->file);
            if (!is_file($this->file) || filesize($this->file) < $this->maxBytes) {
                return;
            }

            for ($i = $this->keepFiles - 1; $i >= 1; $i--) {
                $from = $this->file . '.' . $i;
                $to = $this->file . '.' . ($i + 1);
                if (is_file($from)) {
                    @rename($from, $to);
                }
            }

            @rename($this->file, $this->file . '.1');
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return list<array<string, mixed>> */
    private function tailActive(int $limit): array
    {
        if (!is_file($this->file)) {
            return [];
        }

        return $this->decodeLines($this->tailLines($this->file, $limit));
    }

    /** @return list<string> */
    private function tailLines(string $file, int $count): array
    {
        $handle = @fopen($file, 'rb');
        if ($handle === false) {
            return [];
        }

        $buffer = '';
        $chunk = 8192;
        fseek($handle, 0, SEEK_END);
        $position = (int) ftell($handle);

        while ($position > 0 && substr_count($buffer, "\n") <= $count) {
            $read = min($chunk, $position);
            $position -= $read;
            fseek($handle, $position);
            $chunkData = fread($handle, $read);
            $buffer = (is_string($chunkData) ? $chunkData : '') . $buffer;
        }
        fclose($handle);

        $lines = preg_split('/\R/', trim($buffer)) ?: [];

        return array_values(array_slice($lines, -$count));
    }

    /** @return list<array<string, mixed>> */
    private function readAll(string $file): array
    {
        $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];

        return $this->decodeLines($lines);
    }

    /**
     * @param list<string> $lines
     * @return list<array<string, mixed>>
     */
    private function decodeLines(array $lines): array
    {
        $out = [];

        foreach ($lines as $line) {
            if (trim($line) === '') {
                continue;
            }

            try {
                $data = json_decode($line, true, 64, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                $this->logger->warning('skipping malformed data line');

                continue;
            }

            if (is_array($data)) {
                $out[] = $data;
            }
        }

        return $out;
    }
}
