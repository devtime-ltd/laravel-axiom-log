<?php

declare(strict_types=1);

namespace DevtimeLtd\LaravelAxiomLog\Console;

use DevtimeLtd\LaravelAxiomLog\AxiomHandler;
use DevtimeLtd\LaravelAxiomLog\IngestClient;
use DevtimeLtd\LaravelAxiomLog\SpoolShipper;

trait ResolvesSpoolShippers
{
    /**
     * @return array<string, SpoolShipper> keyed by logging channel name
     */
    protected function spoolShippers(): array
    {
        $shippers = [];

        foreach (config('logging.channels', []) as $name => $channel) {
            $with = $channel['handler_with'] ?? [];
            if (($with['transport'] ?? null) !== 'spool') {
                continue;
            }

            $shippers[$name] = new SpoolShipper(
                spoolDir: $with['spoolPath'] ?? storage_path('logs/axiom-spool'),
                client: new IngestClient(
                    apiToken: $with['apiToken'] ?? '',
                    dataset: $with['dataset'] ?? '',
                    host: $with['host'] ?? AxiomHandler::DEFAULT_HOST,
                    edge: $with['edge'] ?? null,
                ),
                maxSpoolBytes: (int) ($with['spoolMaxBytes'] ?? 64 * 1024 * 1024),
            );
        }

        return $shippers;
    }

    /**
     * @param  array<string, SpoolShipper>  $shippers
     */
    protected function shipPass(array $shippers): ?int
    {
        $retryAfter = null;

        foreach ($shippers as $name => $shipper) {
            $result = $shipper->ship();
            if ($result['shipped'] || $result['failed'] || $result['dropped'] || $result['rejected']) {
                $this->line(sprintf(
                    '[%s] shipped=%d failed=%d dropped-files=%d rejected=%d%s',
                    $name, $result['shipped'], $result['failed'], $result['dropped'], $result['rejected'],
                    $result['retry_after'] === null ? '' : ' retry-after='.$result['retry_after'].'s',
                ));
            }
            if ($result['retry_after'] !== null) {
                $retryAfter = max($retryAfter ?? 0, $result['retry_after']);
            }
        }

        return $retryAfter;
    }
}
