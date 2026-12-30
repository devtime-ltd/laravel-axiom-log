<?php

use DevtimeLtd\LaravelAxiomLog\IngestClient;
use DevtimeLtd\LaravelAxiomLog\Tests\TestCase;

uses(TestCase::class)->in(__DIR__);

ini_set('error_log', '/dev/null');

function spoolDir(): string
{
    $dir = sys_get_temp_dir().'/axiom-spool-test-'.uniqid();
    mkdir($dir, 0775, true);

    return $dir;
}

function spoolLines(string $dir, int $count, string $name = 'ds.ndjson', int $from = 0): string
{
    $lines = '';
    for ($i = $from; $i < $from + $count; $i++) {
        $lines .= json_encode(['message' => 'm'.$i])."\n";
    }
    file_put_contents($dir.'/'.$name, $lines);

    return $dir.'/'.$name;
}

/**
 * @param  list<int|array{status: int, retry_after?: int}>  $replies  replies in order; 200 once they run out
 */
function scriptedClient(array $replies = []): IngestClient
{
    return new class($replies) extends IngestClient
    {
        /** @var list<list<string>> */
        public array $received = [];

        /** @var list<string> */
        public array $accepted = [];

        /** @var (\Closure(): void)|null */
        public ?Closure $onSend = null;

        public function __construct(private array $replies)
        {
            parent::__construct('t', 'ds');
        }

        public function send(string $json): array
        {
            $messages = array_column(json_decode($json, true), 'message');
            $this->received[] = $messages;
            if ($this->onSend) {
                ($this->onSend)();
            }

            $reply = array_shift($this->replies) ?? 200;
            $reply = is_int($reply) ? ['status' => $reply] : $reply;
            if ($reply['status'] >= 200 && $reply['status'] < 300) {
                array_push($this->accepted, ...$messages);
            }

            return ['status' => $reply['status'], 'body' => '', 'error' => '', 'retry_after' => $reply['retry_after'] ?? null];
        }
    };
}

function messageRange(int $from, int $to): array
{
    return array_map(fn ($i) => 'm'.$i, range($from, $to));
}

function withFakeAxiom(string $routerCode, Closure $callback): mixed
{
    $router = sys_get_temp_dir().'/axiom-fake-'.uniqid().'.php';
    file_put_contents($router, '<?php '.$routerCode);
    $port = random_int(20000, 40000);
    $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:'.$port, $router], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);

    try {
        for ($i = 0; $i < 50 && ! @fsockopen('127.0.0.1', $port); $i++) {
            usleep(100_000);
        }

        return $callback('http://127.0.0.1:'.$port);
    } finally {
        proc_terminate($server);
        proc_close($server);
        @unlink($router);
    }
}
