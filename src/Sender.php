<?php

declare(strict_types=1);

namespace DevtimeLtd\LaravelAxiomLog;

/**
 * The spool sender behind bin/axiom-log. It runs without Laravel, so its
 * settings come from the environment, a .env file and its options.
 */
class Sender
{
    public const DEFAULT_SPOOL = 'storage/logs/axiom-spool';

    private const MAX_RETRY_AFTER = 300;

    private const OPTIONS = ['interval', 'spool', 'dataset', 'edge', 'host', 'env-file', 'max-bytes'];

    private const USAGE = <<<'TEXT'
    Usage:
      axiom-log daemon [options]   Send the spool every few seconds until stopped
      axiom-log ship [options]     Send the spool once

    Run it from the application's root. The token is read from AXIOM_LOG_TOKEN,
    in the environment or in .env.

    Options:
      --interval=5        Seconds between passes (daemon)
      --spool=PATH        Spool folder [storage/logs/axiom-spool]
      --dataset=NAME      Dataset [AXIOM_LOG_DATASET]
      --edge=DOMAIN       Edge deployment's base domain [AXIOM_LOG_EDGE]
      --host=URL          API host when no edge is set [https://api.axiom.co]
      --max-bytes=BYTES   Size at which the oldest spool files are dropped [67108864]
      --env-file=PATH     Env file [.env]

    TEXT;

    private bool $stopping = false;

    /**
     * @param  array<string, string>  $environment
     * @param  resource  $stdout
     * @param  resource  $stderr
     */
    public function __construct(
        private readonly string $directory,
        private readonly array $environment,
        private $stdout = STDOUT,
        private $stderr = STDERR,
    ) {}

    /**
     * @param  list<string>  $arguments
     */
    public function run(array $arguments): int
    {
        $command = null;
        $options = [];

        while ($arguments !== []) {
            $argument = array_shift($arguments);

            if ($argument === '--help' || $argument === '-h') {
                fwrite($this->stdout, self::USAGE);

                return 0;
            }

            if (! str_starts_with($argument, '--')) {
                if ($command !== null) {
                    return $this->misused('Unexpected argument "'.$argument.'".');
                }
                $command = $argument;

                continue;
            }

            [$name, $value] = array_pad(explode('=', substr($argument, 2), 2), 2, null);
            if (! in_array($name, self::OPTIONS, true)) {
                return $this->misused('Unknown option "--'.$name.'".');
            }

            $value ??= array_shift($arguments);
            if ($value === null || str_starts_with($value, '--')) {
                return $this->misused('Option "--'.$name.'" needs a value.');
            }
            $options[$name] = $value;
        }

        if (! in_array($command, ['daemon', 'ship'], true)) {
            return $this->misused($command === null ? 'No command given.' : 'Unknown command "'.$command.'".');
        }

        foreach (['interval', 'max-bytes'] as $name) {
            if (isset($options[$name]) && (! ctype_digit($options[$name]) || (int) $options[$name] < 1)) {
                return $this->misused('Option "--'.$name.'" takes a whole number above zero.');
            }
        }

        $envFile = $this->path($options['env-file'] ?? '.env');
        if (isset($options['env-file']) && ! is_file($envFile)) {
            return $this->failed('Env file '.$envFile.' was not found.');
        }
        $environment = $this->environment + EnvFile::read($envFile, $this->environment);

        $token = $environment['AXIOM_LOG_TOKEN'] ?? '';
        if ($token === '') {
            return $this->failed('AXIOM_LOG_TOKEN is not set in the environment or in '.$envFile.'.');
        }

        $dataset = $options['dataset'] ?? $environment['AXIOM_LOG_DATASET'] ?? '';
        if ($dataset === '') {
            return $this->failed('No dataset: set AXIOM_LOG_DATASET or pass --dataset.');
        }

        $spool = $this->path($options['spool'] ?? self::DEFAULT_SPOOL);
        $client = $this->client(
            $token,
            $dataset,
            $options['host'] ?? IngestClient::DEFAULT_HOST,
            $options['edge'] ?? $environment['AXIOM_LOG_EDGE'] ?? null,
        );
        $shipper = new SpoolShipper($spool, $client, (int) ($options['max-bytes'] ?? 64 * 1024 * 1024));

        if ($command === 'ship') {
            $this->pass($shipper, $dataset);

            return 0;
        }

        $interval = (int) ($options['interval'] ?? 5);
        fwrite($this->stdout, sprintf("Sending %s to %s every %ds\n", $spool, $client->url(), $interval));

        $trapped = $this->stopOnSignal($shipper);
        try {
            while (! $this->stopping) {
                $retryAfter = $this->pass($shipper, $dataset);
                $this->pause(max($interval, min($retryAfter ?? 0, self::MAX_RETRY_AFTER)));
            }
        } finally {
            foreach ($trapped as $signal) {
                pcntl_signal($signal, SIG_DFL);
            }
        }

        return 0;
    }

    protected function client(string $token, string $dataset, string $host, ?string $edge): IngestClient
    {
        return new IngestClient(apiToken: $token, dataset: $dataset, host: $host, edge: $edge);
    }

    private function pass(SpoolShipper $shipper, string $dataset): ?int
    {
        $result = $shipper->ship();

        if ($result['shipped'] || $result['failed'] || $result['dropped'] || $result['rejected']) {
            fwrite($this->stdout, sprintf(
                "[%s] shipped=%d failed=%d dropped-files=%d rejected=%d%s\n",
                $dataset, $result['shipped'], $result['failed'], $result['dropped'], $result['rejected'],
                $result['retry_after'] === null ? '' : ' retry-after='.$result['retry_after'].'s',
            ));
        }

        return $result['retry_after'];
    }

    /**
     * @return list<int> the signals now handled
     */
    private function stopOnSignal(SpoolShipper $shipper): array
    {
        if (! function_exists('pcntl_async_signals') || ! function_exists('pcntl_signal')) {
            return [];
        }

        pcntl_async_signals(true);
        foreach ([SIGTERM, SIGINT] as $signal) {
            pcntl_signal($signal, function () use ($shipper): void {
                $this->stopping = true;
                $shipper->stop();
            });
        }

        return [SIGTERM, SIGINT];
    }

    private function pause(int $seconds): void
    {
        for ($slept = 0; $slept < $seconds && ! $this->stopping; $slept++) {
            sleep(1);
        }
    }

    private function path(string $path): string
    {
        return preg_match('#^(/|[A-Za-z]:[\\\\/])#', $path) ? $path : rtrim($this->directory, '/').'/'.$path;
    }

    private function misused(string $message): int
    {
        fwrite($this->stderr, $message."\n\n".self::USAGE);

        return 2;
    }

    private function failed(string $message): int
    {
        fwrite($this->stderr, $message."\n");

        return 1;
    }
}
