# SPEC-001 — KaririCode\Queue V4.0

| Field | Value |
|---|---|
| Version | 4.0.0 |
| Date | 2026-09-30 |
| ARFA | 1.3, conformance level 1 (`composer.json` → `extra.arfa`) |
| Spec | V4.3.3; ASVS 5.0 level 1 (`extra.asvs`) |
| Error range | 4000–4099 |

## 1. Purpose

Job queue with at-least-once delivery on Redis, a middleware pipeline, and
blocking, fiber and event-loop workers behind one `JobQueue`.

## 2. ARFA 1.3 Compliance

| Principle | Implementation |
|-----------|----------------|
| P1 Immutable State | `JobEnvelope` is `readonly`; `withX()` returns new instances |
| P2 Reactive Flow | Middleware pipeline (Chain of Responsibility); PromiseDispatcher bridge |
| P3 Adaptive Context | Adaptive polling: exponential backoff on empty queue; EventLoopWorker adaptive timer |
| P4 Protocol Agnostic | `DriverCapability` detection; driver-independent contracts |
| P5 Observability | JobQueue metrics via AsyncPrimitives `MetricsCollector`; lifecycle callbacks + PSR-14 `EventDispatchBridge`; `LoopMetricsBridge` (EventLoop); dispatch context carried on the envelope and restored per job, `ContextStorage` cleared after each job (ADR-016) |

## 3. Architecture

### 3.1 Dependency Graph

```
kariricode/async-primitives  (require)  BackoffStrategy, MetricsCollector, SignalHandler, TimeoutExecutor
kariricode/eventloop     (suggest)  EventLoopWorker, CancellationBridge
kariricode/async         (suggest)  PromiseDispatcher
kariricode/contract      (require)  exception families, DI provider, Resilience\RateLimiter port
psr/event-dispatcher     (suggest)  EventDispatchBridge
```

### 3.2 Bridge Matrix

| Bridge | Direction | Contracts |
|---|---|---|
| `EventLoopWorker` | Queue → EventLoop | `Contract\EventLoop` |
| `CancellationBridge` | Queue → EventLoop | `CancellationToken`, `Queue\Contract\Stoppable` |
| `PromiseDispatcher` | Queue → Async | `Core\Deferred`, `Contract\Promise` |
| `RateLimitedDriver` | Queue → kariricode/contract | `Resilience\RateLimiter` |
| `EventDispatchBridge` | Queue → PSR-14 | `EventDispatcherInterface` |

### 3.3 Directory Structure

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
tests/
├── Unit/          Core, Driver, Middleware, Serializer, Worker, Integration
├── Integration/   EventLoop, Async, PSR-14 and live Redis
└── Conformance/   Spec V4.0 structural checks
```

### 3.4 Error Codes

| Code | Factory | Thrown as | Family |
|---|---|---|---|
| 4001 | `QueueException::invalidConfiguration()` | `InvalidConfigurationException` | `Configuration` |
| 4010 | `DriverException::pushFailed()` | `DriverFailureException` | `Runtime` |
| 4011 | `DriverException::popFailed()` | `DriverFailureException` | `Runtime` |
| 4012 | `DriverException::acknowledgeFailed()` | `DriverFailureException` | `Runtime` |
| 4013 | `DriverException::unsupportedCapability()` | `UnsupportedCapabilityException` | `Configuration` |
| 4014 | `DriverException::operationFailed()` | `DriverFailureException` | `Runtime` |
| 4015 | `DriverException::scriptFailed()` | `DriverFailureException` | `Runtime` |
| 4016 | `DriverException::inconsistentBatch()` | `MalformedPayloadException` | `Protocol` |
| 4020 | `JobException::handlerNotFound()` | `UnprocessableJobException` | `Configuration` |
| 4021 | `JobException::processingFailed()` | `JobFailedException` | `Runtime` |
| 4022 | `JobException::maxRetriesExceeded()` | `JobFailedException` | `Runtime` |
| 4023 | `JobException::permanentFailure()` | `UnprocessableJobException` | `Configuration` |
| 4024 | `JobException::invalidIdentifier()` | `UnprocessableJobException` | `Configuration` |
| 4025 | `JobException::invalidOption()` | `UnprocessableJobException` | `Configuration` |
| 4030 | `WorkerException::alreadyRunning()` | `WorkerMisuseException` | `Configuration` |
| 4031 | `WorkerException::notRunning()` | `WorkerMisuseException` | `Configuration` |
| 4032 | `WorkerException::shutdownTimeout()` | `ShutdownTimeoutException` | `Runtime` |
| 4033 | `WorkerException::foreignSuspension()` | `WorkerMisuseException` | `Configuration` |
| 4040 | `SerializationException::encodeFailed()` | `SerializerMisuseException` | `Configuration` |
| 4041 | `SerializationException::decodeFailed()` | `MalformedPayloadException` | `Protocol` |
| 4042 | `SerializationException::signatureMismatch()` | `MalformedPayloadException` | `Protocol` |
| 4043 | `SerializationException::weakSigningKey()` | `SerializerMisuseException` | `Configuration` |

Ranges: 4000–4009 lifecycle, 4010–4019 driver, 4020–4029 job,
4030–4039 worker, 4040–4049 serialization, 4050–4059 reserved (the former
middleware range; 4050 is no longer raised — ADR-007).

## 4. Delivery Semantics

| Aspect | Rule | ADR |
|---|---|---|
| Delivery (Redis) | At-least-once: lease on pop, reclaim on expiry | 009 |
| Delivery (Memory) | In-process; lost when the process exits | — |
| Retries | `maxRetries` = retries after the first run | 008 |
| Backoff | Delegated to AsyncPrimitives `BackoffStrategy` | 002 |
| Permanent failure | `JobException::isPermanent()` → dead-letter, no retry | 008 |
| Crash loop | Redeliveries count as attempts; exhausted budget → dead-letter | 009 |
| Poison payload | Quarantined in `poison`; pop reports DriverException | 009 |
| Timeout | Hard (pcntl, outside fibers) interrupts; soft records an overrun | 008 |
| Rate limiting | Before pop; no attempt spent | 007 |
| Deduplication | Per process, only successful runs remembered | — |
| Backend faults | Counted as `queue.driver.*`; never escape `processNext()` | 006 |
| Payload integrity | Optional HMAC-SHA256, allow-listed classes | 010 |
| Process model | One blocking worker per process; N processes under a process manager. `WorkerPool` groups the workers of one process (e.g. EventLoopWorkers sharing a loop) | — |
| Configuration | `QueueConfiguration` defaults (queue, priority, retries, worker settings) apply unless `DispatchOptions` overrides them; invalid values raise 4001 / 4025 | 011 |
| Fiber scheduling | Cooperative (`JobFibers::cooperate()` on the worker's instance); a foreign suspension fails the job permanently (4033) | 005 |

## 5. Job Lifecycle

```
Pending ──pop──► Processing ──ok──► (acknowledged, removed)
   ▲                 │
   │                 └─fail─► Failed ─┬─ budget left ──► Retrying ──(delay)──► Pending
   │                                  └─ exhausted / permanent ──► DeadLetter
   └──────── lease expired (worker crash, Redis) ────────┘
```

## 6. Observability

Metrics emitted through AsyncPrimitives' `MetricsCollector`:

| Metric | Type |
|---|---|
| `queue.batch_dispatched` | counter |
| `queue.batch_size` | gauge |
| `queue.dispatch.duration` | latency |
| `queue.dispatched` | counter |
| `queue.driver.ack_error` | counter |
| `queue.driver.dead_letter_error` | counter |
| `queue.driver.pop_error` | counter |
| `queue.driver.push_error` | counter |
| `queue.events.listener_error` | counter |
| `queue.evloop_worker.processed` | gauge |
| `queue.evloop_worker.started` | counter |
| `queue.evloop_worker.stopped` | counter |
| `queue.fiber_worker.abandoned` | counter |
| `queue.fiber_worker.fiber_error` | counter |
| `queue.fiber_worker.foreign_suspension` | counter |
| `queue.fiber_worker.jobs_processed` | gauge |
| `queue.fiber_worker.started` | counter |
| `queue.fiber_worker.stopped` | counter |
| `queue.job.completed` | counter |
| `queue.job.dead_letter` | counter |
| `queue.job.deduplicated` | counter |
| `queue.job.duration` | latency |
| `queue.job.failed` | counter |
| `queue.job.permanent_failure` | counter |
| `queue.job.retried` | counter |
| `queue.job.timeout_overrun` | counter |
| `queue.rate_limited` | counter |
| `queue.worker.jobs_processed` | gauge |
| `queue.worker.started` | counter |
| `queue.worker.stopped` | counter |

Lifecycle callbacks (`WorkerEventHandler`): dispatched, processed, failed,
retried (from `JobQueue`, every worker type); worker started, stopped,
queue empty (from `QueueWorker`). Delivery is fail-open.

## 7. Competitive Analysis

Verified against each project's documentation on 2026-09-30.

- **Laravel Queue** — `RateLimited` job middleware releases throttled jobs
  back to the queue and the release counts as an attempt; `ShouldBeUnique`
  takes a lock at dispatch; the Redis queue keeps reserved jobs in a sorted
  set and re-queues them after `retry_after`; `ShouldBeEncrypted` encrypts
  payloads; job timeouts need ext-pcntl.
- **Symfony Messenger** — transport rate limiter since 6.2, which blocks the
  worker when the limit is hit; `DeduplicateStamp` (7.3) locks at dispatch
  and releases after success; `UnrecoverableMessageHandlingException`
  skips retries.
- **KaririCode\Queue** — rate limiting before pop without spending
  attempts; lease-based Redis delivery in one atomic script; fiber and
  event-loop workers. Missing compared with both: broker drivers
  (AMQP/SQS), dashboards, batch callbacks, cross-process deduplication.

## 8. Cross-Library Integration

- **AsyncPrimitives (require)** — `BackoffStrategy` for retry delays,
  `MetricsCollector` for every metric, `SignalHandler` inside
  `GracefulShutdown`, `TimeoutException` for hard timeouts.
- **EventLoop (suggest)** — `EventLoopWorker` schedules polls as loop timers;
  `CancellationBridge` binds any `Stoppable` worker to a token;
  `LoopMetricsBridge` (EventLoop package) can wrap the loop given to the
  worker.
- **Async (suggest)** — `PromiseDispatcher` resolves with the envelope after
  the push, or rejects with `DriverException`.
- **Contract (suggest)** — `RateLimitedDriver` calls
  `Resilience\RateLimiter::attempt()` per pop; `kariricode/rate-limiter` 4.0
  implements the port.

## 9. Documentation

| Document | Subject |
|---|---|
| ADR-001 | GracefulShutdown composes AsyncPrimitives' SignalHandler |
| ADR-002 | Retry delays delegated to BackoffStrategy |
| ADR-003 | Optional ecosystem bridges via `suggest` |
| ADR-004 | Middleware pipeline |
| ADR-005 | Fiber-native workers (measured memory) |
| ADR-006 | Worker resilience to backend faults |
| ADR-007 | Rate limiting delegated to KaririCode\RateLimiter |
| ADR-008 | Failure classification and timeout semantics |
| ADR-009 | At-least-once delivery in RedisDriver |
| ADR-010 | Payload integrity for serialized jobs |
| ADR-011 | Complexity budgets and Parameter Objects |
| ADR-012 | Contract exception families and service provider |

## 10. Conformance Checklist

Every item is enforced by an automated check (E-006).

| Rule | Enforced by |
|---|---|
| `declare(strict_types=1)` everywhere | `SpecV4ConformanceTest` |
| Section markers are 72 characters | `SpecV4ConformanceTest` |
| No `toArray()` / `fromArray()` / `jsonSerialize()` (E-001) | `SpecV4ConformanceTest` |
| Value objects are readonly (E-002) | `SpecV4ConformanceTest` |
| No redundant `readonly` inside readonly classes | `SpecV4ConformanceTest` |
| Exceptions only through semantic factories | `SpecV4ConformanceTest` |
| Error codes unique and inside 4000–4099 | `SpecV4ConformanceTest` |
| No `@package` / `@author` / `@license` tags | `SpecV4ConformanceTest` |
| No boilerplate docblock summaries | `SpecV4ConformanceTest` |
| Runtime requires only `php` and `kariricode/async-primitives` | `SpecV4ConformanceTest` |
| Optional integrations declared in `suggest` | `SpecV4ConformanceTest` |
| Quality-gate scripts, root configs, SHA-pinned CI, versioned lock (§29.1, §31, §32) | `ToolingConformanceTest` |
| `arfa.level` and `asvs.level` declared (G4) | `ToolingConformanceTest` |
| One contract exception family per thrown class (§8.4) | `ExceptionFamilyConformanceTest` |
| Provider implements `Contract\DI\ServiceProvider`; `register()` only binds | `ServiceProviderContractTest` |
| PER Coding Style | `composer cs-check` |
| Psalm level 1 (baseline of 59 known issues) | `composer psalm` |
| No mutable static state (§12) | `StateSafetyConformanceTest` |
| Time through an injected PSR-20 clock, randomness through `Random\Randomizer` (§19.2) | `ClockAndRandomnessConformanceTest` |
| Side effects documented (§17, C3) | `DocumentationConformanceTest` |
| Examples on every public type compile and import existing classes (§17, C4) | `ExampleConformanceTest` |
| Complexity budgets §13 (readonly DPO/VO constructors exempt from the parameter budget, ADR-011) | `composer complexity` |
| `extra.arfa` level 1, version 1.3 | `SpecV4ConformanceTest` |
| PHPStan level max | `composer phpstan` |

## 11. Known Limitations

By design, not defects:

- Deduplication does not cross process boundaries; cross-process
  deduplication needs a lock at dispatch time (as Laravel's
  `ShouldBeUnique` and Symfony's `DeduplicateStamp` do).
- RedisDriver has no blocking pop: its pop is an atomic Lua script, and
  scripts cannot block (ADR-009).

## 12. References

- Laravel queues: https://laravel.com/docs/12.x/queues
- Symfony Messenger: https://symfony.com/doc/current/messenger.html
- Symfony PR #41171 (transport rate limiter): https://github.com/symfony/symfony/pull/41171
- Redis scripting: https://redis.io/docs/latest/develop/interact/programmability/eval-intro/
- OWASP Deserialization Cheat Sheet: https://cheatsheetseries.owasp.org/cheatsheets/Deserialization_Cheat_Sheet.html
