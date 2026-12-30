<?php

declare(strict_types=1);

namespace DevtimeLtd\LaravelAxiomLog;

/**
 * Posts event batches to the Axiom ingest API. Reuses one curl handle for
 * the lifetime of the client, so long-running shippers get connection
 * keep-alive across batches.
 */
class IngestClient
{
    public const DEFAULT_HOST = 'https://api.axiom.co';

    public const DEFAULT_TIMEOUT = 5;

    /** @var \CurlHandle|null */
    private $handle = null;

    public function __construct(
        private readonly string $apiToken,
        private readonly string $dataset,
        private readonly string $host = self::DEFAULT_HOST,
        private readonly int $timeout = self::DEFAULT_TIMEOUT,
        private readonly ?string $edge = null,
    ) {}

    public function url(): string
    {
        return self::ingestUrl($this->dataset, $this->host, $this->edge);
    }

    public static function ingestUrl(string $dataset, string $host = self::DEFAULT_HOST, ?string $edge = null): string
    {
        if ($edge === null || $edge === '') {
            return rtrim($host, '/').'/v1/datasets/'.$dataset.'/ingest';
        }

        $base = str_contains($edge, '://') ? $edge : 'https://'.$edge;

        return rtrim($base, '/').'/v1/ingest/'.$dataset;
    }

    /**
     * @return array{status: int, body: string, error: string, retry_after: int|null}
     */
    public function send(string $json): array
    {
        $retryAfter = null;
        $ch = $this->handle ??= curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $this->url(),
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $json,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer '.$this->apiToken,
                'Content-Type: application/json',
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_HEADERFUNCTION => function ($ch, string $header) use (&$retryAfter): int {
                if (str_starts_with($header, 'HTTP/')) {
                    $retryAfter = null;
                } elseif (stripos($header, 'retry-after:') === 0) {
                    $retryAfter = self::parseRetryAfter(substr($header, 12));
                }

                return strlen($header);
            },
        ]);

        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);

        return [
            'status' => $status,
            'body' => is_string($response) ? $response : '',
            'error' => $error,
            'retry_after' => $retryAfter,
        ];
    }

    public static function parseRetryAfter(string $value): ?int
    {
        $value = trim($value);
        if (ctype_digit($value)) {
            return (int) $value;
        }

        $at = strtotime($value);

        return $at === false ? null : max(0, $at - time());
    }
    public function __destruct()
    {
        if ($this->handle !== null) {
            curl_close($this->handle);
        }
    }
}
