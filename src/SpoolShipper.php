<?php

declare(strict_types=1);

namespace DevtimeLtd\LaravelAxiomLog;

/**
 * Ships spooled NDJSON event files to Axiom out-of-band. Web workers only
 * ever append to the live spool file; the shipper claims work by renaming,
 * so writers and the shipper never contend on the same file.
 */
class SpoolShipper
{
    public const LINES_PER_BATCH = 1000;

    private const PROGRESS_SUFFIX = '.offset';

    private const REJECTED_STATUSES = [400, 413, 422];

    private bool $stopping = false;

    public function __construct(
        private readonly string $spoolDir,
        private readonly IngestClient $client,
        private readonly int $maxSpoolBytes = 64 * 1024 * 1024,
    ) {}

    public function stop(): void
    {
        $this->stopping = true;
    }

    /**
     * @return array{shipped: int, failed: int, dropped: int, rejected: int, retry_after: int|null}
     */
    public function ship(): array
    {
        $result = ['shipped' => 0, 'failed' => 0, 'dropped' => 0, 'rejected' => 0, 'retry_after' => null];

        if (! is_dir($this->spoolDir) || $this->stopping) {
            return $result;
        }

        $result['dropped'] = $this->enforceCap();

        // Claim the live spool by renaming it; writers recreate it on next append.
        foreach (glob($this->spoolDir.'/*.ndjson') ?: [] as $live) {
            $claim = $live.'.'.uniqid().'.shipping';
            @rename($live, $claim);
        }

        $this->removeOrphanedProgress();

        foreach (glob($this->spoolDir.'/*.shipping') ?: [] as $file) {
            if ($this->stopping) {
                break;
            }

            $outcome = $this->shipFile($file);
            $result['shipped'] += $outcome['shipped'];
            $result['rejected'] += $outcome['rejected'];
            $result['failed'] += $outcome['failed'];

            if ($outcome['done']) {
                @unlink($file);
                @unlink($file.self::PROGRESS_SUFFIX);
            }

            if ($outcome['retry_after'] !== null) {
                $result['retry_after'] = $outcome['retry_after'];
                break;
            }
        }

        return $result;
    }

    /**
     * @return array{shipped: int, rejected: int, failed: int, done: bool, retry_after: int|null}
     */
    private function shipFile(string $file): array
    {
        $outcome = ['shipped' => 0, 'rejected' => 0, 'failed' => 0, 'done' => false, 'retry_after' => null];

        $handle = @fopen($file, 'r');
        if ($handle === false) {
            return $outcome;
        }

        fseek($handle, $this->readProgress($file));
        $events = [];

        while (true) {
            $line = fgets($handle);
            if ($line !== false) {
                $decoded = json_decode($line, true);
                if (is_array($decoded)) {
                    $events[] = $decoded;
                }
                if (count($events) < self::LINES_PER_BATCH) {
                    continue;
                }
            }

            if ($events !== []) {
                $reply = $this->sendBatch($events);

                if ($reply['status'] >= 200 && $reply['status'] < 300) {
                    $outcome['shipped'] += count($events);
                } elseif (in_array($reply['status'], self::REJECTED_STATUSES, true)) {
                    $outcome['rejected'] += count($events);
                    $this->warnRejected($file, count($events), $reply);
                } else {
                    $outcome['failed'] = count($events) + $this->countRemaining($handle);
                    $outcome['retry_after'] = $reply['retry_after'];
                    fclose($handle);

                    return $outcome;
                }

                $events = [];
                $this->saveProgress($file, (int) ftell($handle));
            }

            if ($line === false) {
                break;
            }

            if ($this->stopping) {
                fclose($handle);

                return $outcome;
            }
        }

        fclose($handle);
        $outcome['done'] = true;

        return $outcome;
    }

    /**
     * @param  resource  $handle
     */
    private function countRemaining($handle): int
    {
        $count = 0;
        while (($line = fgets($handle)) !== false) {
            if (is_array(json_decode($line, true))) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @param  list<array<string, mixed>>  $events
     * @return array{status: int, body: string, error: string, retry_after: int|null}
     */
    private function sendBatch(array $events): array
    {
        try {
            $json = json_encode($events, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        } catch (\JsonException) {
            return ['status' => 200, 'body' => '', 'error' => '', 'retry_after' => null]; // unshippable; treat as done rather than retrying forever
        }

        $reply = $this->client->send($json);

        return [
            'status' => (int) $reply['status'],
            'body' => (string) ($reply['body'] ?? ''),
            'error' => (string) ($reply['error'] ?? ''),
            'retry_after' => $reply['retry_after'] ?? null,
        ];
    }

    private function readProgress(string $file): int
    {
        $saved = @file_get_contents($file.self::PROGRESS_SUFFIX);
        if ($saved === false || ! ctype_digit(trim($saved))) {
            return 0;
        }

        $offset = (int) trim($saved);

        return $offset <= (int) @filesize($file) ? $offset : 0;
    }

    private function saveProgress(string $file, int $offset): void
    {
        $sidecar = $file.self::PROGRESS_SUFFIX;
        if (@file_put_contents($sidecar.'.tmp', (string) $offset) !== false) {
            @rename($sidecar.'.tmp', $sidecar);
        }
    }

    private function removeOrphanedProgress(): void
    {
        foreach (['', '.tmp'] as $tail) {
            $suffix = self::PROGRESS_SUFFIX.$tail;
            foreach (glob($this->spoolDir.'/*'.$suffix) ?: [] as $sidecar) {
                if (! file_exists(substr($sidecar, 0, -strlen($suffix)))) {
                    @unlink($sidecar);
                }
            }
        }
    }

    /**
     * @param  array{status: int, body: string, error: string, retry_after: int|null}  $reply
     */
    private function warnRejected(string $file, int $records, array $reply): void
    {
        $detail = $reply['body'] !== '' ? $reply['body'] : 'no response body';
        if (strlen($detail) > 500) {
            $detail = substr($detail, 0, 500).'... (truncated)';
        }

        try {
            error_log(sprintf(
                'laravel-axiom-log: Axiom rejected a batch from %s with HTTP %d (%s); dropped %d record(s).',
                $file, $reply['status'], $detail, $records,
            ));
        } catch (\Throwable) {
        }
    }

    /**
     * Oldest-first eviction when the spool exceeds the cap (e.g. Axiom is
     * down for an extended period). Losing old logs beats filling the disk.
     */
    private function enforceCap(): int
    {
        $files = array_filter(
            glob($this->spoolDir.'/*') ?: [],
            fn ($f) => ! str_ends_with($f, self::PROGRESS_SUFFIX) && ! str_ends_with($f, self::PROGRESS_SUFFIX.'.tmp'),
        );
        usort($files, fn ($a, $b) => filemtime($a) <=> filemtime($b));

        $total = array_sum(array_map(fn ($f) => (int) @filesize($f), $files));
        $droppedFiles = 0;

        foreach ($files as $file) {
            if ($total <= $this->maxSpoolBytes) {
                break;
            }
            $total -= (int) @filesize($file);
            @unlink($file);
            @unlink($file.self::PROGRESS_SUFFIX);
            $droppedFiles++;
        }

        return $droppedFiles;
    }
}
