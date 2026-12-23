<?php

declare(strict_types=1);

use DevtimeLtd\LaravelAxiomLog\AxiomHandler;
use DevtimeLtd\LaravelAxiomLog\Console\ResolvesSpoolShippers;
use DevtimeLtd\LaravelAxiomLog\IngestClient;
use DevtimeLtd\LaravelAxiomLog\SpoolShipper;
use Monolog\Level;
use Monolog\LogRecord;

function makeRecord(string $message = 'hello'): LogRecord
{
    return new LogRecord(
        datetime: new DateTimeImmutable,
        channel: 'testing',
        level: Level::Info,
        message: $message,
        context: ['k' => 'v'],
        extra: [],
    );
}

function spoolDir(): string
{
    $dir = sys_get_temp_dir().'/axiom-spool-test-'.uniqid();
    mkdir($dir, 0775, true);

    return $dir;
}

afterEach(function () {
    foreach (glob(sys_get_temp_dir().'/axiom-spool-test-*/*') ?: [] as $f) {
        @unlink($f);
    }
});

test('spool transport writes ndjson lines and never touches http', function () {
    $dir = spoolDir();
    $handler = new class('token', 'ds', spool: $dir) extends AxiomHandler
    {
        public int $httpCalls = 0;

        public function __construct(string $t, string $d, string $spool)
        {
            parent::__construct(apiToken: $t, dataset: $d, transport: 'spool', spoolPath: $spool);
        }

        protected function executeRequest(string $url, string $json): array
        {
            $this->httpCalls++;

            return ['status' => 200, 'body' => '', 'error' => ''];
        }
    };

    $handler->handle(makeRecord('one'));
    $handler->handle(makeRecord('two'));
    $handler->flush();

    $file = $dir.'/ds.ndjson';
    expect(file_exists($file))->toBeTrue();
    $lines = array_values(array_filter(explode("\n", file_get_contents($file))));
    expect($lines)->toHaveCount(2)
        ->and(json_decode($lines[0], true)['message'])->toBe('one')
        ->and(json_decode($lines[1], true)['message'])->toBe('two')
        ->and($handler->httpCalls)->toBe(0);
});

test('shipper ships spooled events and removes the file on success', function () {
    $dir = spoolDir();
    file_put_contents($dir.'/ds.ndjson', json_encode(['message' => 'a'])."\n".json_encode(['message' => 'b'])."\n");

    $client = new class('t', 'ds') extends IngestClient
    {
        public array $payloads = [];

        public function send(string $json): array
        {
            $this->payloads[] = json_decode($json, true);

            return ['status' => 200, 'body' => '', 'error' => ''];
        }
    };

    $result = (new SpoolShipper($dir, $client))->ship();

    expect($result['shipped'])->toBe(2)
        ->and($result['failed'])->toBe(0)
        ->and($client->payloads)->toHaveCount(1)
        ->and($client->payloads[0])->toHaveCount(2)
        ->and(glob($dir.'/*'))->toBeEmpty();
});

test('shipper retains the file when ingest fails', function () {
    $dir = spoolDir();
    file_put_contents($dir.'/ds.ndjson', json_encode(['message' => 'a'])."\n");

    $client = new class('t', 'ds') extends IngestClient
    {
        public function send(string $json): array
        {
            return ['status' => 500, 'body' => 'boom', 'error' => ''];
        }
    };

    $result = (new SpoolShipper($dir, $client))->ship();

    expect($result['failed'])->toBe(1)
        ->and(glob($dir.'/*.shipping'))->toHaveCount(1);
});

test('shipper skips corrupt lines instead of blocking the spool', function () {
    $dir = spoolDir();
    file_put_contents($dir.'/ds.ndjson', "{not json\n".json_encode(['message' => 'ok'])."\n");

    $client = new class('t', 'ds') extends IngestClient
    {
        public array $payloads = [];

        public function send(string $json): array
        {
            $this->payloads[] = json_decode($json, true);

            return ['status' => 200, 'body' => '', 'error' => ''];
        }
    };

    $result = (new SpoolShipper($dir, $client))->ship();

    expect($result['shipped'])->toBe(1)
        ->and($client->payloads[0])->toHaveCount(1);
});

test('cap eviction drops oldest files first', function () {
    $dir = spoolDir();
    file_put_contents($dir.'/old.ndjson.x.shipping', str_repeat('a', 600));
    touch($dir.'/old.ndjson.x.shipping', time() - 100);
    file_put_contents($dir.'/ds.ndjson', json_encode(['message' => 'keep'])."\n");

    $client = new class('t', 'ds') extends IngestClient
    {
        public function send(string $json): array
        {
            return ['status' => 200, 'body' => '', 'error' => ''];
        }
    };

    $result = (new SpoolShipper($dir, $client, maxSpoolBytes: 500))->ship();

    expect($result['dropped'])->toBe(1)
        ->and($result['shipped'])->toBe(1);
});

test('writer drops batches when the live spool exceeds the cap', function () {
    $dir = spoolDir();
    file_put_contents($dir.'/ds.ndjson', str_repeat('x', 2048)."\n");

    $handler = new AxiomHandler(apiToken: 't', dataset: 'ds', transport: 'spool', spoolPath: $dir, spoolMaxBytes: 1024);
    $handler->handle(makeRecord('dropped'));
    $handler->flush();

    expect(filesize($dir.'/ds.ndjson'))->toBe(2049)
        ->and(file_get_contents($dir.'/ds.ndjson'))->not->toContain('dropped');
});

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
 * @param  list<int>  $statuses  replies in order; 200 once they run out
 */
function scriptedClient(array $statuses = []): IngestClient
{
    return new class($statuses) extends IngestClient
    {
        /** @var list<list<string>> */
        public array $received = [];

        /** @var list<string> */
        public array $accepted = [];

        public function __construct(private array $statuses)
        {
            parent::__construct('t', 'ds');
        }

        public function send(string $json): array
        {
            $messages = array_column(json_decode($json, true), 'message');
            $this->received[] = $messages;

            $status = array_shift($this->statuses) ?? 200;
            if ($status >= 200 && $status < 300) {
                array_push($this->accepted, ...$messages);
            }

            return ['status' => $status, 'body' => '', 'error' => ''];
        }
    };
}

function messageRange(int $from, int $to): array
{
    return array_map(fn ($i) => 'm'.$i, range($from, $to));
}

test('accepted batches are not sent again after a later batch fails', function () {
    $dir = spoolDir();
    spoolLines($dir, 2500);
    $client = scriptedClient([200, 500]);
    $shipper = new SpoolShipper($dir, $client);

    $first = $shipper->ship();
    $second = $shipper->ship();

    expect($first)->toMatchArray(['shipped' => 1000, 'failed' => 1500, 'rejected' => 0])
        ->and($second)->toMatchArray(['shipped' => 1500, 'failed' => 0])
        ->and($client->accepted)->toBe(messageRange(0, 2499))
        ->and(glob($dir.'/*'))->toBeEmpty();
});

test('a permanently rejected batch is dropped once with one warning and the rest of the file ships', function () {
    $dir = spoolDir();
    spoolLines($dir, 2500);
    $client = scriptedClient([200, 413]);
    $log = tempnam(sys_get_temp_dir(), 'axiom-log-');
    $previous = ini_set('error_log', $log);

    try {
        $result = (new SpoolShipper($dir, $client))->ship();
        $again = (new SpoolShipper($dir, $client))->ship();
    } finally {
        ini_set('error_log', $previous);
    }

    $warnings = array_values(array_filter(explode("\n", file_get_contents($log))));
    @unlink($log);

    expect($result)->toMatchArray(['shipped' => 1500, 'rejected' => 1000, 'failed' => 0])
        ->and($again)->toMatchArray(['shipped' => 0, 'rejected' => 0])
        ->and($client->received)->toHaveCount(3)
        ->and($client->accepted)->toBe([...messageRange(0, 999), ...messageRange(2000, 2499)])
        ->and($warnings)->toHaveCount(1)
        ->and($warnings[0])->toContain('HTTP 413')->toContain('dropped 1000 record(s)')
        ->and(glob($dir.'/*'))->toBeEmpty();
});

test('400 and 422 are dropped as rejected too', function (int $status) {
    $dir = spoolDir();
    spoolLines($dir, 3);

    $result = (new SpoolShipper($dir, scriptedClient([$status])))->ship();

    expect($result)->toMatchArray(['shipped' => 0, 'rejected' => 3, 'failed' => 0])
        ->and(glob($dir.'/*'))->toBeEmpty();
})->with([400, 422]);

test('401 and 403 are retried, not dropped', function (int $status) {
    $dir = spoolDir();
    spoolLines($dir, 3);
    $client = scriptedClient([$status]);
    $shipper = new SpoolShipper($dir, $client);

    $first = $shipper->ship();
    $second = $shipper->ship();

    expect($first)->toMatchArray(['shipped' => 0, 'failed' => 3, 'rejected' => 0])
        ->and($second)->toMatchArray(['shipped' => 3])
        ->and($client->accepted)->toBe(messageRange(0, 2));
})->with([401, 403]);

test('a retryable failure stops the file for the pass and resumes from the same batch', function () {
    $dir = spoolDir();
    spoolLines($dir, 2500);
    $client = scriptedClient([200, 503]);
    $shipper = new SpoolShipper($dir, $client);

    $first = $shipper->ship();
    $sentInFirstPass = count($client->received);
    $shipper->ship();

    expect($first)->toMatchArray(['shipped' => 1000, 'failed' => 1500])
        ->and($sentInFirstPass)->toBe(2)
        ->and($client->received[2])->toBe(messageRange(1000, 1999))
        ->and($client->accepted)->toBe(messageRange(0, 2499));
});

test('a retryable failure moves on to the next file in the same pass', function () {
    $dir = spoolDir();
    spoolLines($dir, 2, 'a.ndjson.1.shipping');
    spoolLines($dir, 2, 'b.ndjson.1.shipping', from: 100);
    $client = scriptedClient([500]);

    $result = (new SpoolShipper($dir, $client))->ship();

    expect($result)->toMatchArray(['shipped' => 2, 'failed' => 2])
        ->and($client->accepted)->toBe(['m100', 'm101'])
        ->and(glob($dir.'/*.shipping'))->toBe([$dir.'/a.ndjson.1.shipping']);
});

test('a shipping file left by an older shipper without progress is shipped from its start', function () {
    $dir = spoolDir();
    spoolLines($dir, 3, 'ds.ndjson.65f1a2b3c4d5e.shipping');
    $client = scriptedClient();

    $result = (new SpoolShipper($dir, $client))->ship();

    expect($result['shipped'])->toBe(3)
        ->and($client->accepted)->toBe(messageRange(0, 2))
        ->and(glob($dir.'/*'))->toBeEmpty();
});

test('unreadable progress is treated as the start of the file', function (string $saved) {
    $dir = spoolDir();
    $file = spoolLines($dir, 3, 'ds.ndjson.1.shipping');
    file_put_contents($file.'.offset', $saved);
    $client = scriptedClient();

    (new SpoolShipper($dir, $client))->ship();

    expect($client->accepted)->toBe(messageRange(0, 2))
        ->and(glob($dir.'/*'))->toBeEmpty();
})->with(['empty' => '', 'not a number' => 'abc', 'past the end' => '999999']);

test('progress left for a file that no longer exists is removed', function () {
    $dir = spoolDir();
    file_put_contents($dir.'/gone.ndjson.1.shipping.offset', '120');
    file_put_contents($dir.'/gone.ndjson.1.shipping.offset.tmp', '240');

    (new SpoolShipper($dir, scriptedClient()))->ship();

    expect(glob($dir.'/*'))->toBeEmpty();
});

test('progress survives a new shipper, as after a restart', function () {
    $dir = spoolDir();
    spoolLines($dir, 2500);
    $before = scriptedClient([200, 500]);
    (new SpoolShipper($dir, $before))->ship();

    $after = scriptedClient();
    $result = (new SpoolShipper($dir, $after))->ship();

    expect($result['shipped'])->toBe(1500)
        ->and($after->received[0][0])->toBe('m1000')
        ->and([...$before->accepted, ...$after->accepted])->toBe(messageRange(0, 2499));
});

test('a torn last line is skipped and the file is still finished', function () {
    $dir = spoolDir();
    file_put_contents($dir.'/ds.ndjson', json_encode(['message' => 'a'])."\n".json_encode(['message' => 'b'])."\n".'{"message":"tor');
    $client = scriptedClient();

    $result = (new SpoolShipper($dir, $client))->ship();

    expect($result['shipped'])->toBe(2)
        ->and($client->accepted)->toBe(['a', 'b'])
        ->and(glob($dir.'/*'))->toBeEmpty();
});

test('evicting a partly shipped file removes its progress too', function () {
    $dir = spoolDir();
    $file = spoolLines($dir, 1500, 'old.ndjson.1.shipping');
    (new SpoolShipper($dir, scriptedClient([200, 500])))->ship();
    touch($file, time() - 100);

    $result = (new SpoolShipper($dir, scriptedClient(), maxSpoolBytes: 1000))->ship();

    expect($result['dropped'])->toBe(1)
        ->and(glob($dir.'/*'))->toBeEmpty();
});

test('the ship command prints rejected records', function () {
    $dir = spoolDir();
    spoolLines($dir, 3);
    $router = sys_get_temp_dir().'/axiom-fake-'.uniqid().'.php';
    file_put_contents($router, '<?php http_response_code(400); echo "{}";');
    $port = random_int(20000, 40000);
    $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:'.$port, $router], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);

    try {
        for ($i = 0; $i < 50 && ! @fsockopen('127.0.0.1', $port); $i++) {
            usleep(100_000);
        }
        config()->set('logging.channels', [
            'axiom' => ['handler_with' => ['transport' => 'spool', 'apiToken' => 't', 'dataset' => 'ds', 'host' => 'http://127.0.0.1:'.$port, 'spoolPath' => $dir]],
        ]);

        $this->artisan('axiom-log:ship')
            ->expectsOutput('[axiom] shipped=0 failed=0 dropped-files=0 rejected=3')
            ->assertExitCode(0);
    } finally {
        proc_terminate($server);
        proc_close($server);
        @unlink($router);
    }
});

test('ingest client builds the legacy URL by default', function () {
    expect((new IngestClient('t', 'ds'))->url())
        ->toBe('https://api.axiom.co/v1/datasets/ds/ingest');
});

test('ingest client uses a custom host with the legacy path when no edge is set', function () {
    expect((new IngestClient('t', 'ds', host: 'https://axiom.example.test/'))->url())
        ->toBe('https://axiom.example.test/v1/datasets/ds/ingest');
});

test('ingest client uses the edge ingest endpoint when edge is set', function () {
    expect((new IngestClient('t', 'ds', host: 'https://axiom.example.test', edge: 'eu-central-1.aws.edge.axiom.co'))->url())
        ->toBe('https://eu-central-1.aws.edge.axiom.co/v1/ingest/ds');
});

test('spool shippers resolved from channel config carry host and edge through', function () {
    config()->set('logging.channels', [
        'axiom-default' => ['handler_with' => ['transport' => 'spool', 'apiToken' => 't', 'dataset' => 'plain']],
        'axiom-host' => ['handler_with' => ['transport' => 'spool', 'apiToken' => 't', 'dataset' => 'hosted', 'host' => 'https://axiom.example.test']],
        'axiom-eu' => ['handler_with' => ['transport' => 'spool', 'apiToken' => 't', 'dataset' => 'eu', 'edge' => 'eu-central-1.aws.edge.axiom.co']],
        'axiom-http' => ['handler_with' => ['apiToken' => 't', 'dataset' => 'direct', 'edge' => 'eu-central-1.aws.edge.axiom.co']],
    ]);

    $resolver = new class
    {
        use ResolvesSpoolShippers;

        public function resolve(): array
        {
            return $this->spoolShippers();
        }
    };

    $client = new ReflectionProperty(SpoolShipper::class, 'client');
    $urls = array_map(fn (SpoolShipper $shipper) => $client->getValue($shipper)->url(), $resolver->resolve());

    expect($urls)->toBe([
        'axiom-default' => 'https://api.axiom.co/v1/datasets/plain/ingest',
        'axiom-host' => 'https://axiom.example.test/v1/datasets/hosted/ingest',
        'axiom-eu' => 'https://eu-central-1.aws.edge.axiom.co/v1/ingest/eu',
    ]);
});
