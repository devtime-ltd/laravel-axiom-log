# Laravel Axiom Log

Batched log handler for [Axiom](https://axiom.co) in Laravel. Buffers log records in memory and flushes them as a single POST to Axiom's ingest API at end of request (or when batch size threshold is reached).

> **Looking for request logging?** The request-logging middleware (now `RequestSensor`) moved to [devtime-ltd/laravel-observability-log](https://github.com/devtime-ltd/laravel-observability-log) as of v0.4.0. It is provider-agnostic and works alongside this handler, Better Stack, stderr, or any other Laravel log channel.

## Installation

```bash
composer require devtime-ltd/laravel-axiom-log
```

## Configuration

Add a log channel to your `config/logging.php`:

```php
'axiom' => [
    'driver' => 'monolog',
    'level' => env('LOG_LEVEL', 'debug'),
    'handler' => \DevtimeLtd\LaravelAxiomLog\AxiomHandler::class,
    'handler_with' => [
        'apiToken' => env('AXIOM_LOG_TOKEN'),
        'dataset'  => env('AXIOM_LOG_DATASET'),
    ],
    'processors' => [PsrLogMessageProcessor::class],
],
```

`host` (default: `https://api.axiom.co`), `batchSize` (default: `50`), `timeout` (default: `5` seconds, applied to ingest cURL calls) and `shutdownTimeout` (default: `2` seconds, applied when flushing during PHP shutdown so an Axiom outage cannot stall the request) can be added to `handler_with` if you need non-default values.

For a dataset on a non-US edge deployment, set `edge` as well (see [Edge deployments](#edge-deployments-eu)).

Then add `axiom` to your `LOG_STACK`, or use it directly:

```php
Log::channel('axiom')->info('something happened', ['key' => 'value']);
```

Need multiple Axiom channels with different datasets? Just define more entries:

```php
'axiom-requests' => [
    'driver' => 'monolog',
    'level' => env('LOG_LEVEL', 'debug'),
    'handler' => \DevtimeLtd\LaravelAxiomLog\AxiomHandler::class,
    'handler_with' => [
        'apiToken' => env('AXIOM_LOG_TOKEN'),
        'dataset'  => 'acme_requests_log',
    ],
    'processors' => [PsrLogMessageProcessor::class],
],
'axiom-activity' => [
    'driver' => 'monolog',
    'level' => env('LOG_LEVEL', 'debug'),
    'handler' => \DevtimeLtd\LaravelAxiomLog\AxiomHandler::class,
    'handler_with' => [
        'apiToken' => env('AXIOM_LOG_TOKEN'),
        'dataset'  => 'acme_activity_log',
    ],
    'processors' => [PsrLogMessageProcessor::class],
],
```

## Edge deployments (EU)

By default the handler posts to Axiom's legacy ingest endpoint (`https://api.axiom.co/v1/datasets/{dataset}/ingest`), which only writes to datasets on the US East 1 edge deployment. For a dataset on another edge deployment, such as EU Central 1, set `edge` to that deployment's base domain:

```php
'handler_with' => [
    'apiToken' => env('AXIOM_LOG_TOKEN'),
    'dataset'  => env('AXIOM_LOG_DATASET'),
    'edge'     => env('AXIOM_LOG_EDGE'), // e.g. eu-central-1.aws.edge.axiom.co
],
```

With `edge` set, records go to `https://{edge}/v1/ingest/{dataset}` and `host` is not used. `edge` takes a bare domain or a full base URL (`https://eu-central-1.aws.edge.axiom.co`); an empty value is treated as unset. It applies to both transports. The Artisan commands take it from the channel, and `vendor/bin/axiom-log` from `AXIOM_LOG_EDGE` or `--edge`. Axiom lists the base domains in its [edge deployments reference](https://axiom.co/docs/reference/edge-deployments). The edge endpoint accepts API tokens only, not personal access tokens.

## Spool transport

By default each request POSTs its log batch to Axiom synchronously, holding the PHP worker for the round-trip. The `spool` transport appends batches to a local NDJSON file, and a separate process sends them:

```php
'handler_with' => [
    // ...
    'transport' => 'spool',
    'spoolPath' => storage_path('logs/axiom-spool'),
],
```

Run the sender alongside your web server, from the application's root, one per container:

```bash
php vendor/bin/axiom-log daemon --interval=5
```

It does not start Laravel, so it holds little more memory than PHP itself. It reads `AXIOM_LOG_TOKEN`, `AXIOM_LOG_DATASET` and `AXIOM_LOG_EDGE` from the environment, or from `.env`, and sends the spool in `storage/logs/axiom-spool`. A value in the environment wins over the same name in `.env`.

| Option | Default | |
| --- | --- | --- |
| `--spool` | `storage/logs/axiom-spool` | The channel's `spoolPath`, absolute or relative to where it is run. |
| `--dataset` | `AXIOM_LOG_DATASET` | |
| `--edge` | `AXIOM_LOG_EDGE` | |
| `--host` | `https://api.axiom.co` | Used when no edge is set. |
| `--max-bytes` | `67108864` | The channel's `spoolMaxBytes`. |
| `--env-file` | `.env` | |

The token is read only from `AXIOM_LOG_TOKEN`. One sender sends one spool folder, so an application with several spool channels runs one for each, or uses the Artisan commands below.

On a single host you can schedule one pass at a time instead:

```php
Schedule::exec('php vendor/bin/axiom-log ship')
    ->everyFifteenSeconds()
    ->withoutOverlapping();
```

Corrupt lines are skipped, and past `spoolMaxBytes` (default 64 MB) the oldest spool files are evicted and new batches dropped with a warning. Unshipped records are lost on container replacement (a few seconds' worth with a healthy shipper). A socket transport for Octane runtimes is tracked in [#18](https://github.com/devtime-ltd/laravel-axiom-log/issues/18).

Each spool file is sent in batches of 1,000 records, and after every batch Axiom accepts the shipper notes its place in a small `.offset` file beside it, so a later failure or a restart resumes at the first unsent batch rather than sending the file again. A batch Axiom refuses outright (HTTP 400, 413 or 422) is dropped with one warning and counted as `rejected`, and the rest of the file still ships. Any other failure, 401 and 403 included, stops that file at the failed batch until the next pass, while the other spool files carry on. If the reply has a `Retry-After` header, the pass ends there and the daemon waits at least that long before the next one, up to five minutes. On SIGTERM or SIGINT the daemon finishes the batch in flight and exits, where the `pcntl` extension is loaded.

### Through Artisan

`php artisan axiom-log:daemon --interval=5` and `php artisan axiom-log:ship` do the same job with Laravel started. They read their settings from the channels in `config/logging.php` and send every channel that uses the spool transport from one process. Use them if you have several spool channels, or settings that are only in that file.

### Laravel Cloud

Add the sender as a custom background process on the **App** compute cluster (Background processes → New background process → Custom worker), command `php vendor/bin/axiom-log daemon --interval=5`, one process. Cloud spawns it once per replica, on the same instances that write the spool, restarts it if it exits, and bills it as part of the app compute already running.

## When records are sent

Records are buffered and flushed in any of the following situations:

- The buffer reaches `batchSize` (default 50).
- The handler is destructed at end of a synchronous request (PHP shutdown).
- A queue worker finishes a job (`JobProcessed`, `JobExceptionOccurred`), checks for the next one (`Looping`) or stops (`WorkerStopping`).
- An Octane request, task, or tick terminates (auto-detected if `laravel/octane` is installed).

The queue and Octane hooks are registered automatically by `LaravelAxiomLogServiceProvider` (auto-discovered — no manual setup needed). If you have another long-lived process boundary (custom long-running command, scheduled job, etc.) where you want to flush eagerly, call `$handler->flush()` directly or hook into your own event.

## Testing

```bash
composer test
```

## License

MIT
