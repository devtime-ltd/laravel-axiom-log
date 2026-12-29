<?php

declare(strict_types=1);

namespace DevtimeLtd\LaravelAxiomLog\Console;

use Illuminate\Console\Command;

class DaemonCommand extends Command
{
    use ResolvesSpoolShippers;

    private const MAX_RETRY_AFTER = 300;

    protected $signature = 'axiom-log:daemon
                            {--interval=5 : Seconds between shipping passes}';

    protected $description = 'Continuously ship spooled Axiom log events to the ingest API';

    private bool $stopping = false;

    public function handle(): int
    {
        $shippers = $this->spoolShippers();

        if ($shippers === []) {
            $this->warn('No logging channels configured with the spool transport.');

            return self::SUCCESS;
        }

        $this->trap(fn () => [SIGTERM, SIGINT], function () use ($shippers) {
            $this->stopping = true;
            foreach ($shippers as $shipper) {
                $shipper->stop();
            }
        });

        while (! $this->stopping) {
            $retryAfter = $this->shipPass($shippers);
            $this->pause(max(1, (int) $this->option('interval'), min($retryAfter ?? 0, self::MAX_RETRY_AFTER)));
        }

        return self::SUCCESS;
    }

    private function pause(int $seconds): void
    {
        for ($slept = 0; $slept < $seconds && ! $this->stopping; $slept++) {
            sleep(1);
        }
    }
}
