<?php

declare(strict_types=1);

use DevtimeLtd\LaravelAxiomLog\EnvFile;
use DevtimeLtd\LaravelAxiomLog\IngestClient;
use DevtimeLtd\LaravelAxiomLog\Sender;

function senderApp(string $env = ''): string
{
    $app = sys_get_temp_dir().'/axiom-sender-test-'.uniqid();
    mkdir($app.'/storage/logs/axiom-spool', 0775, true);
    if ($env !== '') {
        file_put_contents($app.'/.env', $env);
    }

    return $app;
}

/**
 * @param  array<string, string>  $environment
 * @param  list<string>  $arguments
 * @return array{exit: int, out: string, err: string, built: list<array{token: string, url: string}>}
 */
function runSender(string $app, array $environment, array $arguments, ?IngestClient $client = null): array
{
    $out = fopen('php://memory', 'w+');
    $err = fopen('php://memory', 'w+');

    $sender = new class($app, $environment, $out, $err, $client) extends Sender
    {
        /** @var list<array{token: string, url: string}> */
        public array $built = [];

        public function __construct(string $app, array $environment, $out, $err, private ?IngestClient $fake)
        {
            parent::__construct($app, $environment, $out, $err);
        }

        protected function client(string $token, string $dataset, string $host, ?string $edge): IngestClient
        {
            $this->built[] = ['token' => $token, 'url' => IngestClient::ingestUrl($dataset, $host, $edge)];

            return $this->fake ?? scriptedClient();
        }
    };

    $exit = $sender->run($arguments);
    rewind($out);
    rewind($err);

    return ['exit' => $exit, 'out' => stream_get_contents($out), 'err' => stream_get_contents($err), 'built' => $sender->built];
}

afterEach(function () {
    foreach (glob(sys_get_temp_dir().'/axiom-sender-test-*') ?: [] as $app) {
        exec('rm -rf '.escapeshellarg($app));
    }
});

const SENDER_ENV = ['AXIOM_LOG_TOKEN' => 'env-token', 'AXIOM_LOG_DATASET' => 'ds'];

test('ship sends the spool once and prints what it sent', function () {
    $app = senderApp();
    spoolLines($app.'/storage/logs/axiom-spool', 3);
    $client = scriptedClient();

    $run = runSender($app, SENDER_ENV, ['ship'], $client);

    expect($run)->toMatchArray(['exit' => 0, 'out' => "[ds] shipped=3 failed=0 dropped-files=0 rejected=0\n", 'err' => ''])
        ->and($client->accepted)->toBe(messageRange(0, 2))
        ->and(glob($app.'/storage/logs/axiom-spool/*'))->toBeEmpty();
});

test('ship prints nothing when the spool is empty', function () {
    expect(runSender(senderApp(), SENDER_ENV, ['ship']))->toMatchArray(['exit' => 0, 'out' => '', 'err' => '']);
});

test('settings come from the environment first and then from .env', function () {
    $app = senderApp("AXIOM_LOG_TOKEN=file-token\nAXIOM_LOG_DATASET=file_ds\nAXIOM_LOG_EDGE=eu-central-1.aws.edge.axiom.co\n");

    $run = runSender($app, ['AXIOM_LOG_DATASET' => 'env_ds'], ['ship']);

    expect($run['built'])->toBe([['token' => 'file-token', 'url' => 'https://eu-central-1.aws.edge.axiom.co/v1/ingest/env_ds']]);
});

test('the legacy endpoint is used when no edge is set', function () {
    expect(runSender(senderApp(), SENDER_ENV, ['ship'])['built'][0]['url'])->toBe('https://api.axiom.co/v1/datasets/ds/ingest')
        ->and(runSender(senderApp(), SENDER_ENV + ['AXIOM_LOG_EDGE' => ''], ['ship', '--host=https://axiom.example.test'])['built'][0]['url'])
        ->toBe('https://axiom.example.test/v1/datasets/ds/ingest');
});

test('options override the dataset, the edge and the spool folder', function (array $spoolOption, string $folder) {
    $app = senderApp();
    mkdir($app.'/elsewhere');
    spoolLines($app.'/elsewhere', 2, 'other.ndjson');
    $client = scriptedClient();

    $run = runSender($app, SENDER_ENV + ['AXIOM_LOG_EDGE' => 'ignored.example.test'], ['ship', '--dataset=other', '--edge', 'edge.example.test', ...array_map(fn ($o) => str_replace('{app}', $app, $o), $spoolOption)], $client);

    expect($run['built'])->toBe([['token' => 'env-token', 'url' => 'https://edge.example.test/v1/ingest/other']])
        ->and($run['out'])->toBe("[other] shipped=2 failed=0 dropped-files=0 rejected=0\n")
        ->and($client->accepted)->toBe(messageRange(0, 1));
})->with([
    'a path relative to the application' => [['--spool=elsewhere'], 'elsewhere'],
    'an absolute path' => [['--spool={app}/elsewhere'], 'elsewhere'],
]);

test('another env file can be named', function () {
    $app = senderApp();
    file_put_contents($app.'/.env.staging', "AXIOM_LOG_TOKEN=staging-token\nAXIOM_LOG_DATASET=staging_ds\n");

    expect(runSender($app, [], ['ship', '--env-file=.env.staging'])['built'][0])
        ->toBe(['token' => 'staging-token', 'url' => 'https://api.axiom.co/v1/datasets/staging_ds/ingest'])
        ->and(runSender($app, SENDER_ENV, ['ship', '--env-file=.env.missing']))
        ->toMatchArray(['exit' => 1, 'err' => 'Env file '.$app."/.env.missing was not found.\n", 'built' => []]);
});

test('it stops before sending when the token or the dataset is missing', function (array $environment, string $error) {
    $app = senderApp();
    spoolLines($app.'/storage/logs/axiom-spool', 1);

    $run = runSender($app, $environment, ['ship']);

    expect($run['exit'])->toBe(1)
        ->and($run['err'])->toContain($error)
        ->and($run['built'])->toBe([])
        ->and(glob($app.'/storage/logs/axiom-spool/*'))->toHaveCount(1);
})->with([
    'no token' => [['AXIOM_LOG_DATASET' => 'ds'], 'AXIOM_LOG_TOKEN is not set'],
    'an empty token' => [['AXIOM_LOG_TOKEN' => '', 'AXIOM_LOG_DATASET' => 'ds'], 'AXIOM_LOG_TOKEN is not set'],
    'no dataset' => [['AXIOM_LOG_TOKEN' => 't'], 'No dataset'],
]);

test('a command or option it does not know is refused with the usage', function (array $arguments, string $error) {
    $run = runSender(senderApp(), SENDER_ENV, $arguments);

    expect($run['exit'])->toBe(2)
        ->and($run['err'])->toStartWith($error."\n\nUsage:")
        ->and($run['built'])->toBe([]);
})->with([
    'no command' => [[], 'No command given.'],
    'an unknown command' => [['send'], 'Unknown command "send".'],
    'a second command' => [['ship', 'daemon'], 'Unexpected argument "daemon".'],
    'an unknown option' => [['ship', '--token=abc'], 'Unknown option "--token".'],
    'an option with no value' => [['ship', '--spool'], 'Option "--spool" needs a value.'],
    'an option followed by another option' => [['ship', '--spool', '--dataset=ds'], 'Option "--spool" needs a value.'],
    'an interval that is not a number' => [['daemon', '--interval=soon'], 'Option "--interval" takes a whole number above zero.'],
    'a size of zero' => [['ship', '--max-bytes=0'], 'Option "--max-bytes" takes a whole number above zero.'],
]);

test('--help prints the usage', function () {
    expect(runSender(senderApp(), [], ['--help']))->toMatchArray(['exit' => 0, 'err' => ''])
        ->and(runSender(senderApp(), [], ['--help'])['out'])->toStartWith('Usage:');
});

test('--max-bytes drops the oldest spool files past that size', function () {
    $app = senderApp();
    spoolLines($app.'/storage/logs/axiom-spool', 50);
    $client = scriptedClient();

    $run = runSender($app, SENDER_ENV, ['ship', '--max-bytes=100'], $client);

    expect($run['out'])->toBe("[ds] shipped=0 failed=0 dropped-files=1 rejected=0\n")
        ->and($client->received)->toBe([]);
});

test('the daemon says what it sends and stops on SIGTERM after the batch in flight', function () {
    $app = senderApp();
    $spool = $app.'/storage/logs/axiom-spool';
    spoolLines($spool, 2500);
    $client = scriptedClient();
    $client->onSend = fn () => posix_kill(getmypid(), SIGTERM);

    $run = runSender($app, SENDER_ENV, ['daemon', '--interval=1'], $client);

    expect($run['exit'])->toBe(0)
        ->and($run['out'])->toBe('Sending '.$spool." to https://api.axiom.co/v1/datasets/ds/ingest every 1s\n[ds] shipped=1000 failed=0 dropped-files=0 rejected=0\n")
        ->and($client->received)->toHaveCount(1)
        ->and(glob($spool.'/*.shipping'))->toHaveCount(1);
})->skip(! extension_loaded('pcntl') || ! function_exists('posix_kill'), 'needs the pcntl and posix extensions');

test('the daemon waits at least the Retry-After before its next pass', function () {
    $app = senderApp();
    spoolLines($app.'/storage/logs/axiom-spool', 3);
    $client = scriptedClient([['status' => 429, 'retry_after' => 2]]);
    $sentAt = [];
    $client->onSend = function () use (&$sentAt) {
        $sentAt[] = microtime(true);
        if (count($sentAt) === 2) {
            posix_kill(getmypid(), SIGTERM);
        }
    };

    runSender($app, SENDER_ENV, ['daemon', '--interval=1'], $client);

    expect($sentAt)->toHaveCount(2)
        ->and($sentAt[1] - $sentAt[0])->toBeGreaterThanOrEqual(2.0)
        ->and($client->accepted)->toBe(messageRange(0, 2));
})->skip(! extension_loaded('pcntl') || ! function_exists('posix_kill'), 'needs the pcntl and posix extensions');

test('bin/axiom-log sends the spool without loading Laravel or the Composer autoloader', function () {
    $app = senderApp("AXIOM_LOG_TOKEN=secret-token\nAXIOM_LOG_DATASET=ds\n");
    spoolLines($app.'/storage/logs/axiom-spool', 3);
    $package = dirname(__DIR__);
    $fixture = __DIR__.'/Fixtures/report-included-files.php';
    $router = 'file_put_contents('.var_export($app.'/request.json', true).', json_encode([$_SERVER["REQUEST_URI"], $_SERVER["HTTP_AUTHORIZATION"] ?? null, json_decode(file_get_contents("php://input"), true)])); echo "{}";';

    $output = withFakeAxiom($router, function (string $host) use ($app, $package, $fixture) {
        $process = proc_open(
            [PHP_BINARY, '-d', 'auto_prepend_file='.$fixture, $package.'/bin/axiom-log', 'ship', '--edge='.$host],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $app,
            ['INCLUDED_FILES_REPORT' => $app.'/included.txt'],
        );
        $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
        proc_close($process);

        return $output;
    });

    [$uri, $authorization, $events] = json_decode(file_get_contents($app.'/request.json'), true);

    expect($output)->toBe("[ds] shipped=3 failed=0 dropped-files=0 rejected=0\n")
        ->and($uri)->toBe('/v1/ingest/ds')
        ->and($authorization)->toBe('Bearer secret-token')
        ->and(array_column($events, 'message'))->toBe(messageRange(0, 2))
        ->and(glob($app.'/storage/logs/axiom-spool/*'))->toBeEmpty()
        ->and(explode("\n", file_get_contents($app.'/included.txt')))->toBe([
            $package.'/bin/axiom-log',
            $fixture,
            $package.'/src/IngestClient.php',
            $package.'/src/SpoolShipper.php',
            $package.'/src/EnvFile.php',
            $package.'/src/Sender.php',
        ]);
});

test('an env file is read as Laravel reads one', function (string $contents, array $expected) {
    $path = senderApp($contents).'/.env';

    expect(EnvFile::read($path, ['FROM_ENVIRONMENT' => 'real']))->toBe($expected);
})->with([
    'plain pairs, comments and blank lines' => ["# a comment\n\nA=1\nB = two\n  C=three  \n", ['A' => '1', 'B' => 'two', 'C' => 'three']],
    'export and Windows line endings' => ["export A=1\r\nB=2\r\n", ['A' => '1', 'B' => '2']],
    'an inline comment ends an unquoted value' => ["A=one # two\nB=one#two\nC= # nothing\n", ['A' => 'one', 'B' => 'one#two', 'C' => '']],
    'double quotes keep spaces and hashes and take escapes' => ['A="one # two" # three'."\n".'B="say \\"hi\\"\\n"'."\n", ['A' => 'one # two', 'B' => "say \"hi\"\n"]],
    'single quotes are literal' => ["A='\${B} \\n # x'\n", ['A' => '${B} \\n # x']],
    'a double-quoted value may run over lines' => ["A=\"one\ntwo\"\nB=3\n", ['A' => "one\ntwo", 'B' => '3']],
    'references to earlier values and the environment' => ["A=one\nB=\${A}-two\nC=\"\${FROM_ENVIRONMENT}/\${A}\"\nD=\${MISSING}\nE=\"\\\${A}\"\n", ['A' => 'one', 'B' => 'one-two', 'C' => 'real/one', 'D' => '${MISSING}', 'E' => '${A}']],
    'the environment wins inside a reference' => ["FROM_ENVIRONMENT=file\nA=\${FROM_ENVIRONMENT}\n", ['FROM_ENVIRONMENT' => 'file', 'A' => 'real']],
    'lines that are not pairs are skipped' => ["not a pair\n=nothing\n1A=x\nA=1\n", ['A' => '1']],
]);

test('a missing env file reads as empty', function () {
    expect(EnvFile::read(sys_get_temp_dir().'/axiom-no-such-file.env'))->toBe([]);
});
