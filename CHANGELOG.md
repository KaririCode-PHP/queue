# Changelog

All notable changes to this package are documented here. The format
follows Keep a Changelog 1.1 and the package uses Semantic Versioning.

## [4.0.0] — 2026-09-30

First release of the V4 line. Everything under *Fixed* was found by running
the package on PHP 8.4.23 and Redis 7.0.15 before release.

### Added
- Context propagation (ARFA P5): `ContextPropagator` captures the dispatching context as string headers
  on `JobEnvelope::$context` and restores it before the job runs; workers clear the contract's
  `ContextStorage` after every job, so nothing one job stored reaches the next. Both travel in
  `QueueTelemetry`; `JobQueue::clearContext()` ends a job's scope (ADR-016).
- `QueueInspector`, a port every driver provides (`QueueDriver` extends it): `peek()`, `find()`, `remove()`,
  `move()`, `failed()`, `retryFailed()`, `status()` and `batch()` — the inspection operations of V3.1
  (`range`, `findInQueue`, `removeFromQueue`, `moveJob`, `processingCount`, `failedCount`) — with a contract
  test run against `MemoryDriver` and a real Redis (ADR-014).
- Batch progress, as V3.1 had: `BatchProgress` (total, completed, failed, cancelled, pending, finished),
  `JobQueue::batch()`, and `dispatchBatch()` returning a `DispatchedBatch`. Counts change in the same atomic
  step that settles a job and only once per job; Redis batch records expire after
  `RedisDriverOptions::$batchTtlSeconds` (7 days). New codes: 4015 `scriptFailed`, 4016 `inconsistentBatch`.
- `RedisDriver` lease-based at-least-once delivery: atomic Lua pop, lease
  reclaim, crash accounting, poison quarantine, dead-letter listing with `failed()` (ADR-009, ADR-014).
- `Integration\RateLimitedDriver`, typed against the `Resilience\RateLimiter` port of
  `kariricode/contract` 2.10 and implemented by `kariricode/rate-limiter` 4.0 (ADR-007).
- `SignedJobSerializer` (HMAC-SHA256), `allowedClasses` on both serializers,
  `UnserializeGuard` (ADR-010).
- `Contract\Stoppable`, implemented by the three workers.
- `FiberQueueWorker::cooperate()`, `drainTimeoutSeconds`, `WorkerException::foreignSuspension()`
  (4033) and metrics `queue.fiber_worker.foreign_suspension`, `.abandoned`, `.fiber_error`.
- `JobException::permanentFailure()` (4023) and `isPermanent()`;
  `DriverException::operationFailed()` (4014);
  `SerializationException::signatureMismatch()` (4042) and `weakSigningKey()` (4043).
- `WorkerEventHandler::onJobDispatched()` and `onJobRetried()`; JobQueue
  emits every per-job callback, fail-open (`queue.events.listener_error`).
- Metrics `queue.dispatch.duration`, `queue.job.permanent_failure`,
  `queue.job.timeout_overrun`, `queue.job.deduplicated`, `queue.rate_limited`,
  `queue.driver.ack_error`, `queue.driver.push_error`, `queue.driver.dead_letter_error`.
- Test suite: unit, integration (EventLoop, Async, PSR-14, live Redis with
  4 concurrent processes) and Spec V4.0 conformance.

### Changed
- **Breaking:** `QueueDriver::acknowledge()` takes the envelope, like `fail()`; `QueueDriver` extends
  `QueueInspector`; `failedJobs()` becomes `failed()` (newest first, 50 by default) and `MemoryDriver::processingCount()`
  gives way to `status()`. A batch job cannot be moved to another queue: its progress lives in its queue's
  Redis Cluster slot.
- `JobQueue::status()` reports processing and dead-lettered jobs from the store; it filled both with 0.
- The drivers' millisecond clock uses integers, as `JobIdentifier::at()` now does.
- Redis runs the jobs of one priority in dispatch order even within a millisecond, batches included:
  `JobQueue` issues monotonic UUIDv7 IDs through `JobIdentifierSequence` (RFC 9562, §6.2, Method 1;
  ADR-015). Redis breaks score ties by job ID, and IDs were random below the millisecond; the FIFO test
  advanced a fake clock between pushes and never exercised the tie.
- `JobIdentifier::at()` computes the timestamp with integers: the float conversion lost the last millisecond
  for distant instants (year ~2500), breaking the UUIDv7 promise that the first 48 bits are the instant. Present-
  day instants were unaffected (0 of 100,000 sampled); the property test found it.
- Property-based tests (Spec V4.3.3 §19.3) run on Eris (`giorgiosironi/eris`, require-dev only, §19.6);
  each property runs over generated inputs, shrinks a failure to its smallest counterexample, and
  `ERIS_SEED` reproduces a run. Properties: identifiers are version-7 UUIDs that encode their instant, sort by it and
  round-trip; a job runs `maxRetries + 1` times; `DispatchOptions`, `QueueConfiguration` and
  `RedisDriverOptions` exist only with legal values.
- `TimeoutMiddleware`'s documentation and the README no longer promise to interrupt jobs under
  `FiberQueueWorker`: inside a fiber `TimeoutExecutor` cannot arm the process-wide alarm, so an overrun is
  only reported when the job returns.
- Contract interfaces and stateful classes state their non-obvious preconditions and their thread-safety
  (Spec V4.3.3 §17, C2), read from the code: drivers ignore `pop()`'s timeout (no `BlockingPop`), handlers
  must be idempotent (at-least-once), a Redis connection must not serve two coroutines at once, and
  deduplication does not see duplicates delivered to another process. `DocumentationConformanceTest`
  checks that both paragraphs are present.
- Every public class and interface carries an `Example:` (Spec V4.3.3 §17, C4). `ExampleConformanceTest`
  checks that each example parses and that every class it imports exists, so a rename cannot leave a stale
  example; the four older samples were rewritten to that form (PromiseDispatcher's used `log()`, PHP's
  logarithm, where a logger was meant).
- The public API is everything not marked `@internal`; internal types are implementation details outside the
  semantic-versioning promise. Types an accepted ADR discusses reference it (Spec V4.3.3 §17, C5), checked by
  `DocumentationConformanceTest`.
- Every type whose code writes, publishes events or metrics, schedules work, blocks or touches process
  state, and every contract interface with operations, documents it in a "Side effects:" paragraph
  (Spec V4.3.3 §17, criterion C3); `DocumentationConformanceTest` enforces it.
- **Breaking:** value objects no longer read the clock behind the caller's back: `JobEnvelope::$createdAt`
  (now third, after `$id`) and `QueueStatus::$capturedAt` are required, and `new JobIdentifier($value)` only
  validates — a new identifier comes from `JobIdentifier::at($instant)`, which `JobQueue` feeds from the
  driver's clock (batch identifiers included). Worker identifiers come from `Random\Randomizer`.
- `ClockAndRandomnessConformanceTest` (Spec V4.3.3 §19.2): code reads "now" only through an injected
  PSR-20 clock and randomness only through `Random\Randomizer`; `hrtime()` stays for durations, deadlines
  and timers, which need a monotonic clock that PSR-20 does not provide.
- **Breaking:** the driver owns the clock (ADR-013): `QueueDriver::$clock` (PSR-20);
  `JobEnvelope::withProcessedAt()` and `withFailed($reason, $at)` take the instant;
  `JobIdentifier::at($time)`; `RedisDriver($redis, $serializer, RedisDriverOptions, $clock)`.
  The delay, lease and TTL tests move a manual clock instead of sleeping.
- **Breaking:** the static `FiberQueueWorker::cooperate()`, backed by a process-wide `WeakMap`,
  becomes the worker's `JobFibers` instance: handlers receive `$worker->jobFibers` (or one passed to
  the worker) and call `cooperate()`; a worker never suspends another worker's fibers (§12).
- **Breaking:** accessors became properties: `QueueDriver::$name`, `ObservableWorker::$workerId` /
  `$processedCount` / `$failedCount`, `JobQueue::$driver`, `QueueStatus::$total`, `NullDriver::$pushCount`,
  `FiberQueueWorker::$activeFiberCount` and the `WorkerPool` totals.
- `kariricode/async-helper` is now `kariricode/async-primitives`.
- `QueueManager` is `JobQueue`, and the workers' `$manager` argument is `$queue` (Spec V4.3.3:
  no Manager/Helper/Util names; a specific noun instead).
- Every exception implements one `kariricode/contract` 2.11 family (ADR-012): the base and
  the mixed categories are abstract, factories and codes are unchanged.
- `RetryMiddleware` without a predicate retries only Runtime failures; other families are
  dead-lettered on the first attempt.
- `QueueServiceProvider` implements `Contract\DI\ServiceProvider`. `kariricode/contract`
  ^2.11 moves from `suggest` to `require`.
- API reshaped around Parameter Objects to meet the §13 budget (ADR-011): `dispatch()` and
  `dispatchBatch()` take `?DispatchOptions` (batches now honour a delay); `JobQueue`,
  `QueueWorker`, `FiberQueueWorker` and `EventLoopWorker` take `?QueueConfiguration` and
  `?QueueTelemetry`; `EventLoopWorker::start(int $maxJobs = 0)`; `QueueServiceProvider::create()`
  drops the `withDefaultMiddleware` flag.
- `QueueConfiguration` gains `workerBackoffMultiplier`, `workerConcurrency` and
  `workerDrainTimeoutSeconds`; `FiberQueueWorker` backs off between idle polls like `QueueWorker`.
- `JobException::invalidOption()` (4025) for invalid `DispatchOptions`.
- `composer complexity` exempts constructors of readonly DPO/VO classes from the parameter
  budget and counts a flat `switch`/`match` once (Spec V4.3.3 §5.1, §13, E-025).
- Tooling follows Spec V4.3.3 §29.1, §31 and §32, replacing the Devkit-only setup of
  the previous delivery: root configuration (PHPUnit, PHPStan `max`, Psalm level 1,
  Infection, PHP CS Fixer), quality-gate Composer scripts, `tools/complexity.php`
  (§13 budgets), `tools/sbom.php` (CycloneDX 1.5), CI with SHA-pinned actions,
  `composer.lock` versioned and export-ignored, `extra.asvs` declared (G4).
- PER Coding Style 2.0 applied; `#[\Override]` on every overriding method.
- `Contract\ObservableWorker` (identity and counters), implemented by the three workers;
  `WorkerPool` no longer probes methods with `method_exists()`.
- `RedisDriver::pop()` split into `reserve()` and crash accounting (complexity budget).
- `TimeoutMiddleware` delegates to AsyncPrimitives's `TimeoutExecutor` (requires
  `kariricode/async-primitives` ^4.1) and keeps the queue policy: a late-finished job is an
  overrun, a `TimeoutException` thrown by the job is a failure.
- `JobIdentifier` generates RFC 9562 UUIDv7 values and rejects anything that is not an
  RFC 9562 UUID (`JobException::invalidIdentifier()`, 4024).
- `QueueConfiguration` validates its values (`QueueException::invalidConfiguration()`,
  4001), and its default queue, priority and retry budget apply to `dispatch()`,
  `dispatchBatch()` and `PromiseDispatcher` unless overridden.
- `DriverCapability` is a pure enum (E-003); `JobRemoval` was removed because no driver
  contract method can remove a job.
- `WorkerPool` groups the `Stoppable` workers of one process (`attach()`, `stopAll()`,
  signals, counters) instead of building blocking workers it could not run;
  `QueueServiceProvider::createPool()` takes no arguments; `Stoppable` declares `isRunning()`.
- `MemoryDriver` measures delays in milliseconds and selects in O(n) without sorting on push.
- `maxRetries` counts retries after the first run (runs = maxRetries + 1).
- `RetryMiddleware` only classifies failures; JobQueue owns retries (ADR-008).
- `TimeoutMiddleware` interrupts the job in hard mode; soft mode records an
  overrun instead of failing a finished job (ADR-008).
- `DeduplicationMiddleware` remembers only successful runs; pruning is amortised O(1).
- `CancellationBridge::bind()` accepts any `Stoppable`; `bindFiber()` removed.
- `WorkerEventHandler::onWorkerStarted()` receives the queue name.
- `RedisDriver` keys carry a `{queue}` hash tag; `BlockingPop` and
  `JobRemoval` are no longer claimed.
- Tooling through `kariricode/devkit`; no tool configuration at the root.

### Fixed
- `RetryMiddleware` compile error (`?callable` property) that broke the
  default provider setup.
- `TimeoutMiddleware` built `TimeoutException` through its private constructor.
- A failed acknowledgement re-ran a successful job; dead-letter write
  failures stopped the worker.
- `DeduplicationMiddleware` discarded retries of the same job ID.
- `RedisDriver` lost jobs on worker crash, promoted delayed jobs twice under
  concurrency and ignored priority and delay in batches.
- Jobs without a handler were retried instead of dead-lettered.
- `EventLoopWorker` ignored `stop()` requested by the running job.
- `LoggingMiddleware` reported the first run as attempt 2.
- `FiberQueueWorker` slept after every cycle (40 jobs took 2.0 s at concurrency 4), resumed
  fibers suspended by other schedulers with `null`, counted jobs as processed when they
  started, and had no guard around `Fiber::start()` / `resume()`.
- `fail()` overwrote `DeadLetter` status in both drivers.
- Malformed JSON payloads raised `TypeError` / `ValueError`.
- `MemoryDriver` ordered by creation time, so a retry jumped ahead of newer jobs; a retry
  push now also releases the reservation.

### Removed
- `RateLimitMiddleware` (duplicated `kariricode/rate-limiter`; code 4050 retired).
- `MetricsBridge` (double-counted JobQueue metrics) and `ArfaQueueProcessor`.
- `ext-pdo` suggestion (no database driver exists).

### Security
- Payload signing and class allow-lists against PHP object injection (CWE-502).
