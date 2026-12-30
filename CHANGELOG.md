# Changelog

## [Unreleased]

## [0.11.0] - 2026-12-30

### Added

- `vendor/bin/axiom-log`, a spool sender that does not start Laravel. `php vendor/bin/axiom-log daemon --interval=5` and `php vendor/bin/axiom-log ship` send the spool as `axiom-log:daemon` and `axiom-log:ship` do, and hold little more memory than PHP itself. It reads `AXIOM_LOG_TOKEN`, `AXIOM_LOG_DATASET` and `AXIOM_LOG_EDGE` from the environment or from `.env`, and takes `--spool`, `--dataset`, `--edge`, `--host`, `--max-bytes` and `--env-file`. One sender sends one spool folder. The Artisan commands are unchanged.
- `IngestClient::DEFAULT_HOST`, `IngestClient::DEFAULT_TIMEOUT` and `IngestClient::ingestUrl()`. The same names on `AxiomHandler` remain and return the same values.

### Fixed

- `IngestClient` no longer calls `curl_close()`, which PHP 8.5 deprecates and which has done nothing since PHP 8.0.

## [0.10.1] - 2026-12-29

### Fixed

- A record written by another listener for `JobProcessed` or `JobExceptionOccurred` no longer waits in the buffer until the next job ends, or is lost if the worker is killed first. The flush listeners are now registered once the application has booted, so they run after listeners added while other providers boot.
- Buffers are also flushed on `Looping`, before the worker looks for its next job, which sends anything written after a job's last flush.

## [0.10.0] - 2026-12-29

### Added

- `edge` option (via `handler_with`) for datasets on a non-US Axiom edge deployment, such as EU Central 1. When set to the deployment's base domain (`eu-central-1.aws.edge.axiom.co`) or a full base URL, both the `http` transport and the spool shipper post to Axiom's edge ingest endpoint, `{edge}/v1/ingest/{dataset}`, instead of the legacy `{host}/v1/datasets/{dataset}/ingest`, which only reaches US East 1. Unset by default; existing configurations are unaffected.
- PHP 8.5 in the CI matrix.
- When a failed batch's reply has a `Retry-After` header, the shipper ends that channel's pass and `axiom-log:daemon` waits at least that long before its next pass, up to five minutes. `IngestClient::send()` and the shipper's result return the wait in seconds as `retry_after`, and both commands print it as `retry-after`.
- `axiom-log:daemon` exits cleanly on SIGTERM and SIGINT when the `pcntl` extension is loaded: it finishes the batch in flight, records its place and stops.

### Changed

- `_time` is written with milliseconds (`2026-04-09T12:00:00.123+00:00`). It was whole seconds, so records from the same second had no order between them.

### Fixed

- The spool shipper no longer sends batches again that Axiom has already accepted. When any batch in a spool file failed, the whole file was kept, and on the next pass every batch in it was sent again, duplicating the records already taken. The shipper now records its place after each batch in a sidecar file (`<file>.offset`) and resumes at the first unsent batch, on the next pass or after a restart. Spool files claimed by an earlier version have no sidecar and are shipped from their start.
- A batch Axiom rejects permanently (HTTP 400, 413 or 422) no longer blocks its spool file. It was retried on every pass, holding back the batches behind it until the size cap evicted the file. It is now dropped once with a warning naming the status and the number of records, counted under a new `rejected` key in the shipper's result and in the output of `axiom-log:ship` and `axiom-log:daemon`, and the rest of the file ships. Other failures, 401 and 403 included, are retried from the same batch on the next pass.
- `failed` in the shipper's result now counts only the records still waiting to be sent, not every record in a file that had a failure.

## [0.9.0] - 2026-07-22

### Changed

- **Breaking:** the long-running mode moved from `axiom-log:ship --follow` to a dedicated `axiom-log:daemon` command (`--interval` moved with it). `axiom-log:ship` now always does a single pass.

### Added

- Writer-side spool cap: when appending a batch would push the live spool file past `spoolMaxBytes`, the handler drops the batch instead of filling the disk, warning (with the spool path) on the first drop and every 500th thereafter. Complements the shipper-side oldest-first eviction, covering the case where the shipper itself is dead.

## [0.8.0] - 2026-07-22

### Added

- **Spool transport** (`transport: 'spool'` + `spoolPath` via `handler_with`): the handler appends batches as NDJSON to a local spool file instead of POSTing to the ingest API from the request worker. Measured on a production Laravel app under load, the previous per-request synchronous ingest POST - a fresh TLS connection to api.axiom.co on every request - consumed the majority of PHP-FPM worker capacity: disabling shipping doubled request throughput on a 1-vCPU instance (~5 -> ~10-12 rps) and the same ratio held at 4 vCPU (~18 -> ~35 rps). The spool write costs a sub-millisecond locked append instead.
- `axiom-log:ship` artisan command ships the spool out-of-band: one-shot for schedulers (`->everyFifteenSeconds()->withoutOverlapping()` recommended) or `--follow --interval=5` as a long-running worker. Batches up to 1,000 events per ingest request and reuses a single connection across batches via the new `IngestClient`.
- Backpressure: the shipper claims spool files by rename (writers never block), retains files when ingest fails and retries next pass, skips corrupt lines, and evicts oldest-first past `spoolMaxBytes` (default 64 MB) so an extended Axiom outage cannot fill the disk.
- The default `http` transport is unchanged; existing configurations are unaffected.

## [0.7.1] - 2026-05-01

### Fixed

- Non-2xx responses from the Axiom ingest API are no longer silently swallowed. `AxiomHandler::send()` previously discarded `curl_exec`'s return value and never inspected the HTTP status, so a `400 invalid field`, `401 unauthorized`, `403 forbidden`, `429 rate limited`, or `5xx outage` all looked identical from the host application: the batch was gone with no observable signal. The handler now captures the status, response body, and any curl-level error, and emits a one-shot `error_log()` warning per process when an ingest request fails (mirroring the field-name sanitization warn-once pattern). Response bodies are truncated to 500 characters in the warning to keep the message bounded.

### Added

- `warnOnSendFailure` constructor option on `AxiomHandler` (default `true`). Set to `false` via `handler_with` in `config/logging.php` to suppress the failure warning while keeping the rest of the handler's resilience intact.
- `AxiomHandler::executeRequest()` (protected) extracted from `send()` so subclasses can substitute alternative HTTP clients or stub responses for testing without re-implementing the response-handling logic.

## [0.7.0] - 2026-05-01

### Fixed

- Records were silently dropped when `context` or `extra` contained an object whose class name (FQCN) included backslashes. Monolog's `NormalizerFormatter` wraps objects as `[ClassName => value]`, so a namespaced class became a field name like `extra.sigils.App\Services\SigilCollector`. Axiom's ingest API rejects field names containing `\` with a `400`, and `AxiomHandler::send()` swallowed the error, dropping the entire batch with no observable signal. This affected any Inertia/Livewire/middleware path that put a namespaced object into `Illuminate\Log\Context` or directly into log context, even though the originating object serialized fine via `json_encode()` thanks to `JsonSerializable`. The fix has two layers:
    - `ExceptionContextNormalizer` now unwraps `JsonSerializable` (non-`Throwable`) values to their `jsonSerialize()` result, matching native `json_encode()` behaviour. Throwables continue to flow through the existing structured exception path.
    - `AxiomHandler` runs a final pass over normalized `context` / `extra` keys that replaces `\` with `__` (e.g. `App\Foo` becomes `App__Foo`). Probing the ingest API confirmed `\` is the only character Axiom hard-rejects in field names; everything else (dots, spaces, control chars, unicode, emoji) is accepted. Values are not modified. The first sanitization per process emits a one-shot `error_log()` warning so the underlying cause is discoverable. If sanitization causes a collision with an existing literal key in the same scope (e.g. `context` contains both `App\Foo` and `App__Foo`), PHP last-write-wins is preserved and a separate one-shot warning fires.

### Added

- `warnOnSanitization` constructor option on `AxiomHandler` (default `true`). When `true`, the first field-name sanitization per process emits a one-shot warning via `error_log()`. Set to `false` via `handler_with` in `config/logging.php` to suppress the warning while keeping the sanitization itself active. The fired-once flag is process-wide, so a quiet handler will not consume the slot from a noisy handler running alongside it.

### Changed

- `JsonSerializable` objects in `context` / `extra` are no longer wrapped under their class name on the wire. If you previously queried Axiom fields like `extra.foo.SomeClass` for a `JsonSerializable` value, the value now lives directly at `extra.foo`. Non-`JsonSerializable` objects keep the class-name wrap, with backslashes replaced by `__`.

## [0.6.0] - 2026-04-28

### Fixed

- Buffered records are now flushed when the handler is destructed, not only at batch size or on explicit `close()`. Previously, low-volume request scopes (e.g. a web/Inertia route producing a single `http.request` entry) could silently drop the buffer at PHP shutdown because Laravel never calls `close()` on Monolog handlers and `Monolog\Logger` has no `__destruct`.

### Added

- `LaravelAxiomLogServiceProvider` (auto-discovered) flushes any `AxiomHandler` buffers on `JobProcessed`, `JobExceptionOccurred`, and `WorkerStopping` events, so long-running queue workers no longer retain low-volume records across jobs until the batch threshold is hit. Handlers wrapped by Laravel/Monolog (e.g. inside `WhatFailureGroupHandler` for stack channels with `ignore_exceptions=true`) are flushed too, via a `WeakReference`-based instance registry on `AxiomHandler` rather than walking the channel handler tree.
- The same provider also flushes on Octane's `RequestTerminated`, `TaskTerminated`, and `TickTerminated` events when `laravel/octane` is installed (auto-detected).
- `AxiomHandler::flush()` is now public so it can be invoked directly (e.g. from custom listeners for Octane, scheduled tasks, or other long-lived process boundaries).
- `timeout` and `shutdownTimeout` constructor options on `AxiomHandler` (defaults: `5` and `2` seconds). The shorter shutdown timeout applies when the buffer is flushed via `__destruct`, so an Axiom outage cannot block PHP shutdown for the full request timeout.
- `ExceptionContextNormalizer` (a `NormalizerFormatter` subclass) attaches the result of `Throwable::context()` to normalized exception data when present, mirroring [laravel/framework#59756](https://github.com/laravel/framework/pull/59756) without changing the existing wire shape. Applies to nested throwables and `previous` chains via Monolog's existing recursion. Returned `context()` values are themselves normalized at the formatter's configured depth, so non-JSON-safe data (resources, closures, cyclic references) no longer drops the batch.

## [0.5.0] - 2026-04-21

### Fixed

- Throwables passed in log context (e.g. `Log::error('failed', ['exception' => $e])`) are now normalized to a structured array (`class`, `message`, `code`, `file`, `trace`, `previous`) before ingest. Previously they arrived in Axiom as `context.exception = {}` because PHP's `json_encode` drops non-public properties on `Exception`.
- Other non-encodable values in context/extra (resources, `DateTimeInterface`, `JsonSerializable`, `UnitEnum`) are now normalized instead of crashing the batch, matching the behaviour of other standard Monolog handlers.

### Changed

- `AxiomHandler` now composes `Monolog\Formatter\NormalizerFormatter` to normalize `context` and `extra` values before JSON encoding.

## [0.4.0] - 2026-04-18

### Breaking Changes

- Extracted the `LogRequest` middleware, `ObfuscateIp` helper, and `config/log-request.php` into a new package: [devtime-ltd/laravel-observability-log](https://github.com/devtime-ltd/laravel-observability-log). The middleware is provider-agnostic, so it no longer belongs here.
- Removed `AxiomLogServiceProvider` (there is no longer any config to publish from this package).
- Dropped `illuminate/database` requirement (only the middleware needed it).

### Migration

1. `composer require devtime-ltd/laravel-observability-log`
2. Update imports from `DevtimeLtd\LaravelAxiomLog\LogRequest` / `ObfuscateIp` to ~~`DevtimeLtd\LaravelObservabilityLog\LogRequest`~~ `DevtimeLtd\LaravelObservabilityLog\RequestSensor` / `ObfuscateIp` (`LogRequest` was renamed to `RequestSensor` in observability-log v0.2.0).
3. Republish the config: `php artisan vendor:publish --tag=observability-log`. The new file lives at `config/observability-log.php` with settings nested under a `requests` section. Delete the old `config/log-request.php`.
4. ~~Existing `LOG_REQUESTS_*` env vars continue to work unchanged.~~ (env vars were renamed to `OBSERVABILITY_LOG_*` in observability-log v0.2.0 — see that package's CHANGELOG for details.)

## [0.3.0] - 2026-04-13

### Breaking Changes

- Default request log message changed from `"request"` to `"http.request"` - update any Axiom queries filtering on the old value.

### Added

- Configurable log message via `message` config key / `LOG_REQUESTS_MESSAGE` env var (default: `http.request`).
- Configurable log level via `level` config key / `LOG_REQUESTS_LEVEL` env var (default: `info`).
- `LogRequest::message()` method to set the message at runtime - accepts a string, a closure `(Request, ?Response) -> string`, or null to revert to the config default.
- Logging failures are now reported to the default log channel via `Log::error()` instead of being silently swallowed.

### Fixed

- Added `level` option to channel config examples in README.

## [0.2.1] - 2026-04-13

### Fixed

- Added `PsrLogMessageProcessor` to channel config examples in README.

## [0.2.0] - 2026-04-13

### Breaking Changes

- Removed auto-registered `axiom` log channel. Users must now define their own channel in `config/logging.php`.

## [0.1.1] - 2026-04-11

### Fixed

- Added `.gitattributes` to exclude dev files from Composer installs.
- Added example screenshot to request logging section in README.

## [0.1.0] - 2026-04-10

Initial release.

- Batched Axiom log handler for Laravel (buffers records, flushes as single POST).
- Optional `LogRequest` middleware for structured request logging.
- `LogRequest::using()` and `LogRequest::extend()` callbacks for customising log entries.
- IP obfuscation via `ObfuscateIp` helper.
- Database query tracking with configurable slow query threshold.

[0.9.0]: https://github.com/devtime-ltd/laravel-axiom-log/compare/v0.8.0...v0.9.0
[0.8.0]: https://github.com/devtime-ltd/laravel-axiom-log/compare/v0.7.1...v0.8.0
[0.7.1]: https://github.com/devtime-ltd/laravel-axiom-log/compare/v0.7.0...v0.7.1
[0.7.0]: https://github.com/devtime-ltd/laravel-axiom-log/compare/v0.6.0...v0.7.0
[0.6.0]: https://github.com/devtime-ltd/laravel-axiom-log/compare/v0.5.0...v0.6.0
[0.5.0]: https://github.com/devtime-ltd/laravel-axiom-log/compare/v0.4.0...v0.5.0
[0.4.0]: https://github.com/devtime-ltd/laravel-axiom-log/compare/v0.3.0...v0.4.0
[0.3.0]: https://github.com/devtime-ltd/laravel-axiom-log/compare/v0.2.1...v0.3.0
[0.2.1]: https://github.com/devtime-ltd/laravel-axiom-log/compare/v0.2.0...v0.2.1
[0.2.0]: https://github.com/devtime-ltd/laravel-axiom-log/compare/v0.1.1...v0.2.0
[0.1.1]: https://github.com/devtime-ltd/laravel-axiom-log/compare/v0.1.0...v0.1.1
[0.1.0]: https://github.com/devtime-ltd/laravel-axiom-log/releases/tag/v0.1.0
