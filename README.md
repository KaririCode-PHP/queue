# KaririCode\Queue

> Part of the KaririCode Framework — ARFA 1.3, Spec V4.0 (conformance level 1).

Job queue for PHP 8.4 with at-least-once delivery on Redis, a middleware
pipeline and three worker models — blocking, fiber and event loop — behind
one API. One runtime dependency: `kariricode/async-primitives`.

## Why KaririCode\Queue

- **No lost jobs on Redis.** Jobs are leased, not removed, on pop. A worker
  that crashes mid-job releases its lease and the job is redelivered;
  crash-looping jobs are dead-lettered and undecodable payloads are
  quarantined (ADR-009).
- **Failures that don't duplicate work.** A failed acknowledgement never
  re-runs a successful job; with ext-pcntl, timeouts interrupt the job instead
  of failing it after it finished (under FiberQueueWorker an overrun is
  reported when the job returns); permanent failures skip retries (ADR-008).
- **Throttling without failures.** Rate limits are enforced before pop, so a
  throttled job keeps its place and its attempts (ADR-007).
- **Signed payloads.** Opt-in HMAC-SHA256 stops forged payloads before
  `unserialize()` (ADR-010).
- **Three worker models, one manager.** `QueueWorker` (one job at a time),
  `FiberQueueWorker` (concurrent I/O-bound jobs in one process) and
  `EventLoopWorker` (shares a loop with servers and timers).

### When not to use it

No AMQP, SQS or Kafka drivers; no dashboard; no batch-completion callbacks;
deduplication is per worker process; no blocking pop. If you need these
today, Laravel Queue or Symfony Messenger cover them.

## Installation

```bash
composer require kariricode/queue
```

| Optional package | Enables |
|---|---|
| `ext-redis` | `RedisDriver` |
| `kariricode/eventloop` | `EventLoopWorker`, `CancellationBridge` |
| `kariricode/async` | `PromiseDispatcher` |
| `kariricode/rate-limiter` ^4.0 | An implementation of that port |
| `psr/event-dispatcher` | `EventDispatchBridge` (PSR-14 events) |

`kariricode/contract` ^2.11 is required: it supplies the exception families,
`DI\ServiceProvider`, and the `Resilience\RateLimiter` port of `RateLimitedDriver`.

## Quick Start

```php
use KaririCode\Queue\Contract\Job;
use KaririCode\Queue\Contract\JobHandler;
use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Driver\RedisDriver;
use KaririCode\Queue\Driver\RedisDriverOptions;
use KaririCode\Queue\Provider\QueueServiceProvider;
use KaririCode\Queue\Serializer\JsonJobSerializer;
use KaririCode\Queue\Serializer\SignedJobSerializer;
use KaririCode\Queue\ValueObject\DispatchOptions;

final readonly class SendWelcomeEmail implements Job
{
    public function __construct(public int $userId)
    {
    }
}

final class SendWelcomeEmailHandler implements JobHandler
{
    public function handle(Job $job, JobEnvelope $envelope): void
    {
        // Must be idempotent: at-least-once delivery can run it twice.
    }
}

$redis = new \Redis();
$redis->connect('127.0.0.1');

$serializer = new SignedJobSerializer(
    new JsonJobSerializer([SendWelcomeEmail::class]),
    $_ENV['QUEUE_SIGNING_KEY'], // at least 32 bytes
);

$queue = QueueServiceProvider::create(
    driver: new RedisDriver($redis, $serializer, new RedisDriverOptions(leaseSeconds: 120)),
);
$queue->registerHandler(SendWelcomeEmail::class, new SendWelcomeEmailHandler());

$queue->dispatch(new SendWelcomeEmail(userId: 42), new DispatchOptions(maxRetries: 3));

// In the worker process:
QueueServiceProvider::createWorker($queue)->run();
```

`create()` installs the default middleware (logging, a 60 s timeout,
failure classification). Keep `leaseSeconds` above the job timeout.
`QueueConfiguration` sets the default queue, priority, retry budget and the
worker settings (polling bounds, backoff, concurrency, memory, drain);
`DispatchOptions` overrides queue, priority, delay or retries per dispatch;
`QueueTelemetry` carries metrics and lifecycle callbacks. Invalid values are
rejected (4001, 4025).

## Delivery Guarantees

```
dispatch ──► ready/delayed ──► reserved (lease) ──► handler
                                   │                   │
                     lease expired │         ok ──► acknowledge ──► gone
                    (worker crash) │        fail ─┬► retry (backoff) ──► delayed
                                   ▼              └► dead-letter (budget spent
                                 ready                or permanent failure)
```

- **At-least-once** with `RedisDriver`; a job may run twice after a lease
  expires, so handlers must be idempotent. `MemoryDriver` is in-process
  only (tests, single-process tools).
- **Retries**: `maxRetries` counts retries after the first run
  (`maxRetries: 3` → up to 4 runs). Delays come from AsyncPrimitives'
  `BackoffStrategy` (exponential by default).
- **Permanent failures** go straight to the dead-letter queue: a missing
  handler, or an exception rejected by `RetryMiddleware`'s predicate.
- **Backend faults** during pop, acknowledge, retry or dead-lettering are
  counted as `queue.driver.*` metrics and never stop a worker.

## Middleware Pipeline

Middleware wrap the handler; the first one added is the outermost.

```php
use KaririCode\Queue\Middleware\RetryMiddleware;

$queue->addMiddleware(new RetryMiddleware(
    static fn (\Throwable $e): bool => !$e instanceof \DomainException, // DomainException = permanent
));
```

| Middleware | Purpose |
|---|---|
| `LoggingMiddleware` | Start, completion and failure lines through a callable logger |
| `TimeoutMiddleware` | Hard timeout via SIGALRM (ext-pcntl, outside fibers); overrun metric otherwise |
| `DeduplicationMiddleware` | Skips a job whose ID or `dedup_key` stamp completed within a TTL — per process |
| `RetryMiddleware` | Classifies failures as retriable or permanent |

## Rate Limiting

Delegated to the `KaririCode\Contract\Resilience\RateLimiter` port
(implemented by `kariricode/rate-limiter`), before the job is popped:

```php
use KaririCode\Queue\Integration\RateLimitedDriver;

$driver = new RateLimitedDriver(new RedisDriver($redis), $rateLimiter, keyPrefix: 'queue:');
```

A denied token looks like an empty queue to the worker: the job stays in
place and keeps its attempts. The limit is per queue and is never exceeded;
a throttled queue holds its worker, so give it a dedicated worker.

## Payload Security

Both serializers use `unserialize()` for the job object. When the backend
can be written by anything other than your application, sign payloads and
list the job classes:

```php
$serializer = new SignedJobSerializer(new PhpJobSerializer([SendWelcomeEmail::class]), $key);
```

Forged or altered payloads fail with `SerializationException` (4042)
before any object is created.

## Workers

```php
use KaririCode\Queue\ValueObject\QueueConfiguration;
use KaririCode\Queue\Worker\FiberQueueWorker;

$worker = new FiberQueueWorker($queue, new QueueConfiguration(workerConcurrency: 16));
$queue->registerHandler(ImportFeed::class, new ImportFeedHandler($worker->jobFibers));
$worker->run();
```

Scheduling is cooperative: jobs overlap only where their handler calls
`cooperate()` on the worker's `JobFibers`, received through its constructor —
for example between `curl_multi_exec()` rounds. Ownership lives on that
instance, never in process-wide state (Spec V4.3.3 §12), so another worker's
fibers are never suspended. A job that never calls it runs start to finish, as in `QueueWorker`.
No event loop runs inside this worker, so a job that suspends for one (an
EventLoop `Suspension`) is failed permanently with an explicit reason (4033)
instead of being resumed with a fake value. The loop sleeps only when idle.

Measured with PHP 8.4.23: an idle worker process with the queue runtime
loaded uses about 31 MB RSS; each suspended fiber adds about 9 KB RSS and
17 KB of heap (ADR-005).

```php
use KaririCode\EventLoop\LoopDriver;
use KaririCode\Queue\Integration\EventLoopWorker;

$loop = new LoopDriver();
(new EventLoopWorker(loop: $loop, queue: $queue))->start();
$loop->run(); // shares the loop with servers and other timers
```

Inside `EventLoopWorker` a job may await an EventLoop `Suspension` (covered
by the integration suite); jobs still run one at a time, while the loop keeps
serving its other callbacks during the wait.

A blocking worker occupies its process: run one process per worker under a
process manager (systemd, Supervisor, Kubernetes). `WorkerPool` groups the
workers of one process — typically one `EventLoopWorker` per queue on a
shared loop — to stop them together on SIGTERM and read their counters.

## Lifecycle Events

`JobQueue` reports every job through `WorkerEventHandler`;
`EventDispatchBridge` turns the callbacks into PSR-14 events
(`JobDispatched`, `JobProcessed`, `JobFailed`, `JobRetried`,
`WorkerStarted`). A listener that throws is counted as
`queue.events.listener_error` and never affects the job.

```php
$events = new EventDispatchBridge($psr14Dispatcher);
$queue = QueueServiceProvider::create(driver: $driver, telemetry: new QueueTelemetry(events: $events));
```

## Coordinated Shutdown

```php
use KaririCode\EventLoop\Cancellation\CancellationSource;
use KaririCode\Queue\Integration\CancellationBridge;

$source = new CancellationSource();
CancellationBridge::bind($worker, $source->token); // any QueueWorker, FiberQueueWorker or EventLoopWorker
$source->cancel(); // the worker finishes the current job, then stops
```

`GracefulShutdown` does the same for SIGTERM, SIGINT and SIGQUIT through
AsyncPrimitives' `SignalHandler`.

## Drivers

| Capability | MemoryDriver | RedisDriver | NullDriver |
|---|---|---|---|
| Priority | yes | yes | — |
| DelayedDispatch | yes | yes | — |
| AtomicBatch | yes | yes | — |
| BlockingPop | — | — | — |
| DeadLetterQueue | yes | yes | — |
| Acknowledgment | yes | yes | — |
`RedisDriver` has no blocking pop: its pop is a Lua script, which cannot
block, so workers poll with adaptive backoff.

## Inspection and Batch Progress

Every driver is also a `QueueInspector`: list what waits, find, remove or move a job, browse and
retry dead letters, and read real counts (ADR-014).

```php
$status = $queue->status('emails');           // pending, processing and failed, from the store
$waiting = $queue->driver->peek('emails', limit: 20);
foreach ($queue->driver->failed('emails') as $deadLetter) {
    $queue->driver->retryFailed('emails', (string) $deadLetter->id);
}

$batch = $queue->dispatchBatch($jobs);
$progress = $queue->batch($batch->id, $batch->queue);
// $progress->completed, ->failed, ->cancelled, ->pending, ->finished
```

A job is counted once, in the same atomic step that acknowledges or dead-letters it, so a
redelivered job is not counted twice. Batch jobs stay in their queue (`move()` refuses them),
and Redis keeps batch records for `batchTtlSeconds` (7 days by default). Jobs of one priority run in
dispatch order, batches included, even within one millisecond: `JobQueue` issues monotonic UUIDv7 IDs
and Redis breaks score ties by ID (ADR-015).

## Context and Trace Propagation

A worker runs jobs long after the request that dispatched them, in another process. Give the queue
a `ContextPropagator` and the dispatching context travels with each job as string headers (W3C
`traceparent`/`tracestate` with KaririCode Observability), restored right before the job runs; give it
the contract's `ContextStorage` and workers clear it after every job, so no trace, tenant or identity
reaches the next one (ADR-016).

```php
$queue = new JobQueue($driver, telemetry: new QueueTelemetry(
    propagator: new TracePropagator($contextStorage), // a small bridge to your tracer
    context: $contextStorage,
));
```

Workers own the scope: `JobQueue` restores but never clears, so a job run inline keeps the
caller's context. Jobs running concurrently under `FiberQueueWorker` need a storage that keeps one
context per fiber.

## Comparison

Scope of each project as documented by it; KaririCode entries are
verified by this package's test suite.

| Topic | KaririCode\Queue 4.0 | Laravel Queue | Symfony Messenger |
|---|---|---|---|
| Rate limiting | Before pop; job keeps its attempts | `RateLimited` job middleware releases the job; the release counts as an attempt [1] | Per transport; blocks the whole worker when the limit is hit [4] |
| Deduplication | Per worker process, at consume time | `ShouldBeUnique` lock at dispatch [2] | `DeduplicateStamp` lock at dispatch, since 7.3 [5] |
| Redis crash safety | Lease + reclaim in one Lua script | Reserved set + `retry_after` [3] | Streams consumer group, reclaim after `redeliver_timeout` [6] |
| Skip retries | `JobException::permanentFailure()` | `$job->fail()` / `failOnTimeout` [1] | `UnrecoverableMessageHandlingException` [6] |
| Payload protection | HMAC signing (integrity) | `ShouldBeEncrypted` (encryption) [1] | Serializer choice |
| Concurrency in one worker | Fibers (I/O-bound) | One job per process | One message per process |

[1] https://laravel.com/docs/12.x/queues ·
[2] https://laravel.com/docs/12.x/queues#unique-jobs ·
[3] https://github.com/laravel/framework/blob/12.x/src/Illuminate/Queue/RedisQueue.php ·
[4] https://github.com/symfony/symfony/pull/41171 ·
[5] https://symfony.com/blog/new-in-symfony-8-1-messenger-improvements ·
[6] https://symfony.com/doc/current/messenger.html

## Ecosystem Position

```
kariricode/async-primitives (required) ── backoff, metrics, signals, timeouts
        ▲
kariricode/queue ──► kariricode/eventloop   (suggest) EventLoopWorker, CancellationBridge
                 ──► kariricode/async       (suggest) PromiseDispatcher
                 ──► kariricode/contract    (require) exception families, DI provider, RateLimiter port
                 ──► psr/event-dispatcher   (suggest) EventDispatchBridge
```

## Architecture

```
src/
├── Contract/     ContextPropagator, Job, JobHandler, JobMiddleware, JobSerializer, ObservableWorker, QueueDriver, QueueInspector, Stoppable, Worker, WorkerEventHandler
├── Core/         BatchProgress, DispatchedBatch, JobEnvelope, JobIdentifier, JobIdentifierSequence, JobQueue, JobResult, QueueStatus
├── Driver/       MemoryDriver, NullDriver, RedisDriver, RedisDriverOptions
├── Enum/         DriverCapability, JobPriority, JobStatus
├── Event/        JobDispatched, JobFailed, JobProcessed, JobRetried, WorkerStarted
├── Exception/    DriverException, DriverFailureException, InvalidConfigurationException, JobException, JobFailedException, MalformedPayloadException, QueueException, SerializationException, SerializerMisuseException, ShutdownTimeoutException, UnprocessableJobException, UnsupportedCapabilityException, WorkerException, WorkerMisuseException
├── Integration/  CancellationBridge, EventDispatchBridge, EventLoopWorker, PromiseDispatcher, RateLimitedDriver
├── Middleware/   DeduplicationMiddleware, LoggingMiddleware, RetryMiddleware, TimeoutMiddleware
├── Provider/     QueueServiceProvider
├── Serializer/   JsonJobSerializer, PhpJobSerializer, SignedJobSerializer, UnserializeGuard
├── ValueObject/  DispatchOptions, QueueConfiguration, QueueTelemetry
├── Worker/       FiberQueueWorker, GracefulShutdown, JobFibers, MemoryGuard, QueueWorker, WorkerPool
```

Design decisions: `docs/adr/ADR-001` … `ADR-010`. Specification:
`docs/spec/SPEC-001-queue-component.md`.

### Through a container

`QueueServiceProvider` implements `KaririCode\Contract\DI\ServiceProvider`:
`register()` binds a `JobQueue` singleton (default middleware), a
`QueueWorker` factory and a `WorkerPool`, taking `QueueDriver`,
`QueueTelemetry` and `BackoffStrategy` from the container when bound.

```php
$container->instance(QueueDriver::class, new RedisDriver($redis, $serializer));
(new QueueServiceProvider(new QueueConfiguration(name: 'mail')))->register($container);
```

### Time and randomness

Each driver owns the queue's clock (`QueueDriver::$clock`, PSR-20): delays and
leases are measured against it, and `JobQueue` stamps envelopes and UUIDv7
identifiers on the same timeline. Pass a clock you control in tests instead
of sleeping — `new MemoryDriver($clock)`, or `RedisDriver`'s fourth argument.

## Errors

Every exception implements exactly one family of `kariricode/contract`
(Spec V4.3.3 §8.4): `Configuration` (11), `Runtime` (7), `Protocol` (2); codes stay in 4000–4099. Catch the family to
decide a response or a retry: only `Runtime` failures may succeed when
repeated, and the default retry predicate repeats nothing else.

## Development

Tool configuration lives at the repository root (Spec V4.3.3 §31), and every
quality-gate check is a Composer script (§29.1):

```bash
composer install
composer check       # PER-CS, PHPStan max, Psalm level 1, complexity, tests, conformance
composer infection   # mutation testing, MSI >= 80% (needs pcov or xdebug)
composer security    # composer audit --locked
composer sbom        # CycloneDX 1.5 SBOM from composer.lock
```

- `composer.lock` is committed once `kariricode/async-primitives`, `kariricode/eventloop`, `kariricode/async` and `kariricode/contract` 2.11 are published; until then Composer cannot resolve them.
- Psalm runs at level 1 against a baseline of 59 known issues
  (`psalm-baseline.xml`); the gate is met when the baseline is empty.
- Types marked `@internal` are implementation details, outside the SemVer promise.
- CI pins every action to a full commit SHA (`.github/workflows/ci.yml`).

The Redis integration tests use `REDIS_HOST` / `REDIS_PORT` (default
`127.0.0.1:6379`) and are skipped when no server is reachable.

## Metrics

Measured on 2026-09-30 (PHP 8.4.23, Redis 7.0.15):

| Item | Value |
|---|---|
| Source | 61 files, 3,559 non-blank lines |
| Tests | 1468 tests, about 10,000 assertions — property-based runs vary (Unit, Integration, Conformance) |
| Static analysis | PHPStan level max: 0 errors · Psalm level 1: 59 baseline issues |
| Runtime dependencies | 1 (`kariricode/async-primitives`) |
| Error codes | 20, range 4000–4099 |

## License

MIT
