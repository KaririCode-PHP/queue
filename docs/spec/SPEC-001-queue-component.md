# SPEC-001 — Queue Component

**Version:** 6.4.2
**Date:** 2027-01-02 (6.4.0: 2026-12-29)
**Status:** Normative
**Implements:** ARFA 1.3 P1 (Immutable State), P2 (Reactive Flow), P3
(Adaptive Context), P4 (Protocol Agnosticism), P5 (Observability); ADR-001
to ADR-023

This specification replaces the 2026-09-30 draft. The key words MUST, MUST
NOT, SHOULD and MAY are used as in RFC 2119.

## 1. Scope

kariricode/queue moves jobs from the code that dispatches them to workers
that run them later: a `JobQueue` dispatches and processes, drivers keep the
jobs (in memory, in Redis, in PostgreSQL, or nowhere), a middleware pipeline wraps each
run, and three workers poll: one job at a time, several in fibers, or on an
event loop. Delivery on Redis and PostgreSQL is at least once. Failed jobs are retried with
a backoff, and jobs that cannot succeed go to a dead-letter queue.

The package holds no static state. Envelope timestamps come from the driver's
PSR-20 clock. Redis TIME controls Redis scheduling and lease expiry. Local
durations use `hrtime()`. Each Redis reservation uses 16 bytes from `Random\Randomizer`.

## 2. Types

| Namespace | Type | Role |
|---|---|---|
| `Contract` | `Job` | Marker of a job: a readonly object with the job's data (§3.1) |
| `Contract` | `JobHandler` | `handle(Job, JobEnvelope)`: runs one job class (§3.1) |
| `Contract` | `JobMiddleware` | `process(JobEnvelope, callable $next)` (§6) |
| `Contract` | `JobSerializer` | `serialize()`, `deserialize()` (§8) |
| `Contract` | `QueueDriver` | Push, pop, settle, count; extends `QueueInspector`; `$name`, `$clock` (§7) |
| `Contract` | `QueueInspector` | `peek()`, `find()`, `remove()`, `move()`, `failed()`, `retryFailed()`, `status()`, `batch()` (§7.4) |
| `Contract` | `Stoppable` | `stop()`, `isRunning()` |
| `Contract` | `ObservableWorker` | `Stoppable` plus `$workerId`, `$processedCount`, `$failedCount` |
| `Contract` | `Worker` | `ObservableWorker` plus a blocking `run(int $maxJobs = 0)` (§9) |
| `Contract` | `WorkerEventHandler` | Lifecycle callbacks (§12.2) |
| `Contract` | `Inbox` | Transactional receipt and business effect |
| `ValueObject` | `InboxKey` | Tenant, consumer, operation and business identity |
| `Contract` | `LeaseHeartbeat` | Cooperative ownership checks (§7.3) |
| `Contract` | `ContextPropagator` | `capture()` and `restore()` of context headers (§10) |
| `Core\Worker` | `FiberContext` | Per-Fiber headers and typed values in strict mode |
| `Core` | `JobQueue` | Dispatch, processing, retries, dead letters (§4, §5) |
| `Core` | `JobEnvelope` | A job with its identity, schedule and history (§3.2) |
| `Core` | `JobIdentifier` | An RFC 9562 UUIDv7 (§3.3) |
| `Core` | `JobIdentifierSequence` | Monotonic UUIDv7 issuance, one per `JobQueue` (§3.3) |
| `Core` | `QueueMetrics` | Internal adapter for best-effort metric writes (§12) |
| `Core` | `JobResult` | Outcome of one run: success, duration, error |
| `Core` | `DispatchedBatch` | Batch id, queue and envelopes of `dispatchBatch()` |
| `Core` | `BatchProgress` | Total, completed, failed, cancelled, pending, finished (§7.4) |
| `Core` | `QueueStatus` | Pending, processing, failed and total at an instant |
| `Core\Driver` | `MemoryDriver` | Jobs in process memory (§7.2) |
| `Core\Driver` | `NullDriver` | Accepts and counts pushes, keeps nothing (§7.2) |
| `Core\Driver` | `PostgresDriver`, `PostgresDriverOptions`, internal `PostgresSession` | PostgreSQL claims and lease policy (§7.6) |
| `Core\Driver` | `RedisDriver` | Lease-based at-least-once delivery on ext-redis (§7.3) |
| `Core\Driver` | `RedisDriverOptions` | Key prefix, lease, batch lifetime, optional heartbeat |
| `Core\Middleware` | `TimeoutMiddleware`, `RetryMiddleware`, `DeduplicationMiddleware`, `LoggingMiddleware` | §6 |
| `Core\Serializer` | `JsonJobSerializer`, `PhpJobSerializer`, `SignedJobSerializer`, `UnserializeGuard` | §8 |
| `Core\Worker` | `QueueWorker`, `FiberQueueWorker` | §9.2, §9.3 |
| `Core\Worker` | `JobFibers` | The fibers a `FiberQueueWorker` owns; `cooperate()` (§9.3) |
| `Core\Worker` | `WorkerPool`, `GracefulShutdown` | §9.5 |
| `Core\Worker` | `MemoryGuard` | The memory check the blocking workers share |
| `Core\Worker` | `StopRequest` | Internal state of a stop request, shared by the three workers (§9.1) |
| `Enum` | `DriverCapability` | `Priority`, `DelayedDispatch`, `AtomicBatch`, `BlockingPop`, `DeadLetterQueue`, `Acknowledgment` |
| `Enum` | `JobPriority` | `Low` (10), `Normal` (50), `High` (80), `Critical` (100) |
| `Enum` | `JobStatus` | `Pending`, `Processing`, `Completed`, `Failed`, `Retrying`, `DeadLetter` |
| `Event` | `JobDispatched`, `JobProcessed`, `JobFailed`, `JobRetried`, `WorkerStarted` | PSR-14 events (§12.3) |
| `Exception` | `QuCode` | The codes of block 4000–4099, prefix QU (§14) |
| `Exception` | `QueueException` and five interfaces that keep the 5.x names of the failures | §14 |
| `Exception` | seventeen final exceptions, one per code | §14 |
| `Integration` | `OutboxPublisher`, `OutboxJob`, `OutboxConsumer` | ORM relay to Redis or PostgreSQL and transactional inbox (§11) |
| `Integration` | `EventLoopWorker` | Polling on event-loop timers (§9.4) |
| `Integration` | `CancellationBridge` | Stops a `Stoppable` when a token is cancelled (§11) |
| `Integration` | `PromiseDispatcher` | Dispatch that returns a promise (§11) |
| `Integration` | `RateLimitedDriver` | A driver that asks a rate limiter before each pop (§7.5) |
| `Integration` | `EventDispatchBridge` | `WorkerEventHandler` to PSR-14 (§12.3) |
| `Provider` | `QueueServiceProvider` | Container bindings and static factories (§13) |
| `ValueObject` | `DispatchOptions` | Queue, priority, delay, retries of one dispatch (§4) |
| `ValueObject` | `QueueConfiguration` | Queue defaults and worker settings (§9.1) |
| `ValueObject` | `QueueTelemetry` | Metrics, lifecycle handler, context propagator and storage |

## 3. Jobs and envelopes

### 3.1 Jobs and handlers

A job is an object implementing `Job` that carries its data; its handler,
registered with `JobQueue::registerHandler(class-string, JobHandler)`, runs
it. A handler MUST be registered in every process that processes the job.
A job MUST survive serialization by the configured serializer (§8): no
closures, resources or connections.

### 3.2 The envelope

`JobEnvelope` is readonly; each `with…()` returns a new instance.

| Field | Meaning | Default |
|---|---|---|
| `job`, `id`, `createdAt` | The job, its identifier, its creation instant | required |
| `priority` | `JobPriority` | `Normal` |
| `status` | `JobStatus` | `Pending` |
| `attempts` | Runs started so far | 0 |
| `maxRetries` | Retries allowed after the first run | 3 |
| `delaySeconds` | Whole seconds before the job may run | 0 |
| `queueName`, `batchId` | Where it was dispatched, its batch | null |
| `processedAt`, `failedAt`, `failReason` | Its history | null |
| `stamps` | `array<array-key, mixed>` for middleware (`timeout`, `dedup_key`); PHP turns a decimal name into an integer key | `[]` |
| `context` | `array<string, string>` headers (§10) | `[]` |
| `leaseReceipt` | Opaque reservation identity, cleared before backend serialization | null |

`canRetry()` is true for a `Failed` envelope whose `attempts` is at most
`maxRetries`: a job runs at most `maxRetries + 1` times.

### 3.3 Identifiers (ADR-015)

`JobIdentifier` holds a lowercase RFC 9562 UUID; any other value throws
`InvalidInputException` 4024. `JobIdentifier::at($time)` makes a version 7
identifier whose 74 bits after the timestamp are random. `JobQueue` issues
identifiers through its own `JobIdentifierSequence` (RFC 9562 §6.2,
Method 1): a 42-bit counter after the timestamp, seeded with 41 random bits
at each new millisecond and raised by one per identifier, then 32 random
bits. Identifiers of one `JobQueue` therefore sort in dispatch order, within
a millisecond and when the clock steps back. Identifiers of different
producers in the same millisecond interleave arbitrarily.

### 3.4 Lifecycle

```
Pending ──pop──► Processing ──success──► acknowledged (removed)
   ▲                 │
   │                 └─failure─► Failed ─┬─ retry left ──► Retrying ──(delay)──► Pending
   │                                     └─ none left, or permanent ──► DeadLetter
   └────────── lease expired (RedisDriver, worker crash) ────────────┘
```

`retryFailed()` returns a dead letter to `Pending` with its attempts, delay
and failure cleared.

## 4. Dispatch

- `dispatch(Job, ?DispatchOptions)` builds an envelope on the options'
  queue, priority and retries, falling back to `QueueConfiguration`'s
  `name`, `defaultPriority` and `defaultMaxRetries`, with the options' delay
  (0 without options) and the context the propagator captures (§10). It
  pushes the envelope and returns it.
- `dispatchBatch(list<Job>, ?DispatchOptions)` gives every envelope one
  batch id and the same options, pushes them with one `pushBatch()` and
  returns a `DispatchedBatch`. The push is atomic only where the driver
  supports `AtomicBatch`.
- `DispatchOptions` refuses an empty queue name, a negative delay and a
  negative `maxRetries` (`InvalidInputException` 4025).
- A failed push throws `DriverFailureException` 4010 with the backend's
  error chained; a `DriverFailureException` from the driver passes through
  unwrapped.
- Each dispatched envelope is announced (`onJobDispatched`) after the push.

## 5. Processing (ADR-006, ADR-008)

### 5.1 One job

`processNext(?queue)` pops through `tryPop()` and runs
`processEnvelope()`; it returns `null` when there was no job. A job runs as
follows:

1. The propagator restores the envelope's context.
2. The envelope becomes `Processing` with `attempts` raised by one.
3. The middleware chain runs, the first added outermost, around the handler
   registered for the job's class. No handler throws
   `UnprocessableJobException` 4020.
4. On success the driver acknowledges the job and `processEnvelope()`
   returns `JobResult::success()` only after a confirmed ACK.
5. A handler or middleware failure returns `JobResult::failure()` (§5.2).
   An ACK exception after a successful handler returns `JobResult::uncertain()`
   and MUST NOT emit the normal completion event.
6. When a lease expires, a job can be delivered again while its first run is
   still in progress in the same `JobQueue`. If a middleware skips that
   redelivery without calling the handler, it MUST NOT be acknowledged: it is
   pushed back with the attempts it arrived with, after the backoff's delay
   and at least one second, and counted as `queue.job.redelivery_deferred`.
   `processEnvelope()` returns `JobResult::failure()` with
   `OperationFailedException` (reason `STALE_LEASE`) and `ackStatus`
   `not_attempted`; no lifecycle callback is called. When the push fails the
   reservation stays, and the job returns after its lease expires.

Workers clear the context storage after each job (§10).

### 5.2 Failures, retries and dead letters

- The failure is recorded with the message of its root cause:
  `UnprocessableJobException`'s chained cause when there is one.
  `JsonJobSerializer` stores a message that is not UTF-8 with U+FFFD in place
  of the bytes that are not, so it never keeps a job from its dead letter.
- An `UnprocessableJobException` (4020, 4023) is permanent: the job goes to
  the dead-letter queue at once.
- Otherwise, if `canRetry()`, the job is pushed back as `Retrying` with a
  delay of `ceil(BackoffStrategy::calculateDelay($attempts) / 1000)`
  seconds (`ExponentialBackoff` by default; ADR-002).
- Otherwise it goes to the dead-letter queue as `DeadLetter`.
- `RetryMiddleware` decides what is permanent (§6).

### 5.3 Backend faults

No backend fault escapes `processNext()`:

| Fault | Effect | Metric |
|---|---|---|
| `pop()` throws | `tryPop()` returns `null`: the worker backs off | `queue.driver.pop_error` |
| `acknowledge()` throws | handlerSucceeded=true, success=false, ack_uncertain | `queue.driver.ack_error` |
| the retry push throws | the job goes to the dead-letter queue | `queue.driver.push_error` |
| the push of a skipped redelivery throws | its lease stays and brings the job back | `queue.driver.push_error` |
| the dead-letter write throws | counted | `queue.driver.dead_letter_error` |
| a lifecycle listener throws | ignored | `queue.events.listener_error` |

An unconfirmed write may already have taken effect. If the Redis reservation
remains live, the job can return after its lease expires. Consumers SHOULD
use a transactional Inbox for non-idempotent effects.

## 6. Middleware (ADR-004)

A middleware MAY proceed (`$next($envelope)`), short-circuit, pass a
changed envelope, or catch and rethrow.

- **`TimeoutMiddleware(timeoutSeconds = 60.0, ?metrics)`.** The limit is
  the `timeout` stamp, else the constructor's; 0 or less disables it. With
  ext-pcntl, outside a fiber, a SIGALRM through async-primitives'
  `TimeoutExecutor` interrupts the job, which fails with `TimeoutException`;
  resolution is one second. Otherwise the job cannot be interrupted: a job
  that returns after its limit is counted as `queue.job.timeout_overrun` and
  is not failed. A `TimeoutException` thrown by the job itself fails it.
- **`RetryMiddleware(?isRetriable)`.** Rethrows an
  `UnprocessableJobException` as it is. Otherwise, with a predicate, a
  failure the predicate rejects becomes
  `PermanentFailureException::ofJob()` (4023) with the failure
  chained; without one, async-primitives'
  `RetryConfiguration::isTransient()` decides: a contract `Runtime` failure
  and any exception outside the contract are retried; another contract
  family, an `\Error` or a `\LogicException` is permanent.
- **`DeduplicationMiddleware(ttlSeconds = 300.0, ?metrics, clock)`.** The
  key is the `dedup_key` stamp when it is a non-empty string, else the job
  id. A key that succeeded less than `ttlSeconds` ago, or is running, is
  skipped: the job is acknowledged without running and counted as
  `queue.job.deduplicated`. Only successes are remembered, in the memory of
  one process. A redelivery of the running job itself is skipped but not
  acknowledged (§5.1). An instance MUST serve one `JobQueue` only.
- **`LoggingMiddleware(callable $logger)`.** Calls the logger with
  `Processing job`, then `Job completed` or `Job failed`, with the job id,
  class, attempt, queue and the duration in milliseconds (two decimals), and
  the error message on failure, which it rethrows.

`QueueServiceProvider::create()` adds `TimeoutMiddleware` with
`jobTimeoutSeconds`, then `RetryMiddleware`.

## 7. Drivers

### 7.1 The contract

Every driver exposes `$name`, `$clock` (PSR-20, the system clock by default)
and `supports(DriverCapability)`. A driver that lacks a capability still
accepts the call and degrades (a delay runs at once, a pop does not block);
it MUST NOT throw for it. `pop()` returns the next job or `null`;
`acknowledge()` and `fail()` settle a popped job; `size()` counts waiting
jobs, delayed ones included; `flush()` removes them and returns how many.
The defaults of the optional arguments are part of the contract
(`pop($queue, 0)`, `peek($queue, 50, 0)`, `failed($queue, 50)`) and every
built-in driver keeps them.

| Capability | `MemoryDriver` | `RedisDriver` | `PostgresDriver` | `NullDriver` |
|---|---|---|---|---|
| `Priority`, `DelayedDispatch`, `AtomicBatch`, `DeadLetterQueue`, `Acknowledgment` | yes | yes | yes | no |
| `BlockingPop` | no | no | yes | no |

### 7.2 MemoryDriver and NullDriver

`MemoryDriver` keeps jobs in the process: higher priority first, then FIFO;
a delayed job becomes available on the millisecond its delay ends. It
suits tests and single-process use; its jobs end with the process.
`NullDriver` counts pushes in `$pushCount` and answers every query with
nothing.

### 7.3 RedisDriver (ADR-009)

- Keys share the hash tag `{queue}` under the prefix (`kc_queue:` by
  default), so a queue lives in one Redis Cluster slot: `jobs` (hash of
  `"<readyScore>|<payload>"`), `ready`, `delayed`, `reserved` (sorted sets),
  `deliveries` (hash: reservations, `@id` the receipt, `#id` the batch),
  `failed` and `poison` (lists), `batch:{id}` (hash, expiring after
  `batchTtlSeconds`, 7 days by default).
- Order: higher priority first, then enqueue time (score
  `−priority·10¹³ + enqueuedAtMs`), ties broken by job id (§3.3).
- `pop()` is one Lua script: due delayed jobs and expired leases return to
  `ready`, the next job is reserved until now + `leaseSeconds` (300 by
  default) and its delivery is counted. Each redelivery after an expired
  lease counts as a spent attempt; the first delivery never does. A job
  whose budget is spent that way is dead-lettered without running.
- A retry through `push()` MUST present the current unexpired receipt.
  A successful push indexes the job in exactly one of `ready` and `delayed`
  and resets its delivery count.
- `push()` and `pushBatch()` encode all payloads before MULTI. One Lua
  command validates key types, batch totals and ownership before writing.
  `flush()`, `size()` and `status()` also use MULTI/EXEC. A local error while
  queueing commands triggers DISCARD. A failed EXEC reply raises 4017.
  Redis cannot roll back earlier writes on execution errors. Use
  `reconcile()` to scan both directions between payloads and indices.
- Quarantine, release and renewal verify the receipt and deadline in Lua.
- `acknowledge()`, `fail()`, `remove()`, `move()` and `retryFailed()` are
  Lua scripts; a script Redis rejects throws 4015.
- A payload that does not decode, or that names another job than its
  record, moves to `poison`, and `pop()` throws 4011
  with the decoding failure chained; if the quarantine fails, the payload
  stays reserved until its lease expires. Listings leave such records out.
- Lost connections throw 4010 (push, and the dead-letter write of
  `fail()`), 4011 (pop), 4012 (acknowledge) or 4014 (everything else), with
  the `RedisException` chained.
- The `\Redis` connection MUST be connected and authenticated before the
  first call. Redis TIME governs delay and lease expiry. The client clock
  supplies envelope timestamps. Each pop binds a fresh opaque receipt.
  A stale ACK, fail, release, renewal or retry MUST NOT change state.
  If heartbeat is enabled, the first cooperative resume at or after each
  third of the lease extends it. Keep blocking sections shorter than the lease.
  A worker older than 6.2.0 writes and checks no receipt: stop the producers and
  let such workers finish before the first newer one starts.

### 7.4 Inspection and batch progress (ADR-014)

- `peek($queue, $limit, $offset)` lists waiting jobs in pop order, delayed
  ones excluded; `failed($queue, $limit)` lists dead letters newest first.
  A limit below 1 or an offset below 0 throws `InvalidConfigurationException`
  4001.
- `find()` sees waiting and reserved jobs; `remove()` removes a waiting job
  and counts a batch member as cancelled; `move()` moves a waiting job to
  another queue and refuses batch members; `retryFailed()` atomically transfers the exact dead letter to ready and decrements the failed batch count on Redis.
- Batch progress is counted by the driver, once per job, in the same atomic
  step that settles it. A job whose payload cannot be read counts as failed
  in its batch and in `status()`. `BatchProgress` refuses counts that do not add up
  (`MalformedPayloadException` 4016).

### 7.5 Rate limiting (ADR-007)

`RateLimitedDriver($inner, RateLimiter $limiter, $keyPrefix = 'queue:',
?metrics)` calls `attempt($keyPrefix . $queue)` before each pop. A denied
attempt returns `null` without touching the inner driver and is counted as
`queue.rate_limited`; the job keeps its place and its attempts. Every other
operation and the clock go to the inner driver; the name is the inner name
plus `+rate-limited`.

### 7.6 PostgreSQL (ADR-023)

Use resources/postgresql.sql and a dedicated session outside application
transactions. A batch of fresh jobs MUST commit together with its counters.
A duplicate live identifier within a queue rejects the insert. A retry of a
reserved job goes through push with its receipt. A claim MUST skip locked rows,
choose by priority and position among eligible rows and issue a fresh receipt.
Database time controls delays and expiry. Redelivery spends an attempt. The
driver checks ownership and the deadline after acquiring the lock. Settlement,
DLQ replay and their counter changes MUST commit together. Unreadable rows
enter quarantine, included in status failures and excluded from replay.
Flush deletes waiting and reserved jobs, returns the waiting count and leaves
historical counters, dead letters and quarantine intact.

Timed pop subscribes before checking the table. Notifications only wake
consumers. Recheck periodically even without notifications (default 250 ms).
A timeout limits waiting for notifications. Bound SQL and network time
separately. The optional heartbeat runs cooperatively at one third of the
lease (default lease 300 seconds). A blocked thread cannot renew.

## 8. Serialization (ADR-010)

- `JsonJobSerializer(?allowedClasses)` writes a JSON object with every
  envelope field; the job is PHP-serialized inside a base64 field.
  Decoding checks the type of every field, allows at most the JSON nesting
  depth of 64 levels that `json_decode()` counts, requires context headers
  that map strings to strings and stamp names that are strings.
- `PhpJobSerializer(?allowedClasses)` uses `serialize()`; the payload MUST
  decode to a `JobEnvelope` with every field set and a UUID in lowercase as
  identifier. Only `leaseReceipt` may be missing: payloads written before it
  existed are read.
- Both pass `allowed_classes` explicitly: the envelope's own classes plus
  the list, or any class when the list is `null`. `UnserializeGuard` turns
  an `unserialize()` warning into `MalformedPayloadException` 4041 with the
  warning chained as an `\ErrorException`, does the same with an exception or
  error raised while PHP restores the object, and refuses a `false` result
  unless the payload was `serialize(false)`.
- `SignedJobSerializer($inner, $key)` prefixes 64 hexadecimal characters of
  HMAC-SHA256 and a dot, and verifies them with `hash_equals()` before the
  inner serializer sees the payload (4042). Keys MUST have 32 bytes or more
  (4043).
- A job that cannot be encoded throws `SerializerMisuseException` 4040 with
  PHP's error chained. Messages never contain payload bytes.

## 9. Workers (ADR-001, ADR-005, ADR-006)

### 9.1 Configuration

| `QueueConfiguration` field | Default | Rule (4001 otherwise) |
|---|---|---|
| `name` | `'default'` | not empty |
| `defaultPriority` | `Normal` | — |
| `defaultMaxRetries` | 3 | ≥ 0 |
| `workerMinSleepMs` | 100.0 | > 0 |
| `workerMaxSleepMs` | 5000.0 | ≥ `workerMinSleepMs` |
| `workerMemoryLimitMb` | 128 | ≥ 1 |
| `jobTimeoutSeconds` | 60.0 | ≥ 0 (0 disables) |
| `workerBackoffMultiplier` | 1.5 | ≥ 1 |
| `workerConcurrency` | 4 | ≥ 1 |
| `workerDrainTimeoutSeconds` | 30.0 | ≥ 0 |
| `multiTenant` | false | strict FiberContext validation when true |

All workers poll the same way: after a job they poll again at once; while
the queue is empty they wait `workerMinSleepMs`, multiplied by
`workerBackoffMultiplier` after each empty poll, up to `workerMaxSleepMs`.
`maxJobs` counts the jobs of one `run()` or `start()`; 0 means no limit.
`processedCount` and `failedCount` keep the totals.

`stop()` MAY be called at any time and ends one run: the run in progress,
or the next one when none is. In the second case the run takes no job, and
reports its start and its stop as usual. Until another run begins, a `stop()` repeated after one that
ended a run changes nothing; the next `run()` or `start()` is an ordinary one.

### 9.2 QueueWorker

`run()` blocks and processes one job at a time. It stops when `stop()` is
called (from a job or a signal handler), after `maxJobs`, or when the
process memory reaches `workerMemoryLimitMb` after a job. It reports
`onWorkerStarted`, `onQueueEmpty` and `onWorkerStopped`.

### 9.3 FiberQueueWorker

`run()` blocks and runs up to `workerConcurrency` jobs, each in its own
fiber. A job yields to the others only through `JobFibers::cooperate()` on
the worker's own `JobFibers` (`$worker->jobFibers`, or one given to the
constructor); `cooperate()` does nothing in any other fiber. A job that
suspends its fiber any other way fails permanently: 4023 with
`WorkerMisuseException` 4033 as its cause; one that swallows that failure
and suspends again is abandoned. After `stop()`, `maxJobs` or the memory
limit, running jobs get `workerDrainTimeoutSeconds` to finish and the rest
are abandoned (`queue.fiber_worker.abandoned`); abandoned jobs stay
reserved. Hard timeouts do not apply inside fibers (§6).

### 9.4 EventLoopWorker

`start(int $maxJobs = 0)` schedules polling on the caller's
kariricode/eventloop loop, one timer per poll, and returns; it never runs
the loop. Each poll runs in a fiber, so a job MAY await an event-loop
`Suspension`. `start()` and `stop()` are idempotent; `stop()` cancels the
pending timer; a `stop()` from inside a job ends the chain; only the chain
of the latest `start()` schedules polls.

### 9.5 WorkerPool and GracefulShutdown

`WorkerPool` groups `ObservableWorker`s of one process: `attach()`,
`stopAll()`, `registerSignalHandlers()` and the sums `runningCount`,
`totalProcessed`, `totalFailed`, `workerCount`, `workerIds`. It runs no
worker: blocking workers need one process each. `GracefulShutdown`, given a
`SignalHandler` or building one when ext-pcntl is loaded, listens to
SIGTERM, SIGINT and SIGQUIT and runs its callbacks in order; without
ext-pcntl and without a handler, `register()` does nothing. `wasSignaled()`
dispatches pending signals first.

## 10. Context propagation (ADR-016)

With multiTenant enabled on the queue or Fiber worker, construction MUST
reject missing, shared or mismatched storage and propagation. Use the same
FiberContext instance for both. Missing tenant_id or correlation_id prevents
execution and sends that job to the dead letter queue. The worker MUST
check the PHP heap before every reservation and admit at most the number
of slots free at the beginning of that cycle.

With a `ContextPropagator` in `QueueTelemetry`, `dispatch()` and
`dispatchBatch()` store `capture()`'s headers in the envelope, and
`processEnvelope()` calls `restore()` with them before the job runs. With a
`ContextStorage`, workers call `JobQueue::clearContext()` after every job;
`JobQueue` never clears on its own, so a job run inline keeps its caller's
context. Jobs running together under `FiberQueueWorker` need a storage that
keeps one context per fiber.

## 11. Integrations (ADR-003)

| Class | Needs | Behaviour |
|---|---|---|
| `EventLoopWorker` | kariricode/eventloop | §9.4 |
| `CancellationBridge::bind($worker, $token)` | kariricode/eventloop | stops the worker at once if the token is cancelled, else on cancellation; a worker that is not running yet ends its next run without taking a job (§9.1) |
| `PromiseDispatcher($queue, $loop)` | kariricode/async | `dispatch()` and `dispatchBatch()` on the loop's next tick; the promise resolves with what was dispatched, or rejects with the failure; it reports the enqueueing, never the job's outcome |
| `RateLimitedDriver` | a `Resilience\RateLimiter` (kariricode/rate-limiter) | §7.5 |
| `EventDispatchBridge($dispatcher)` | psr/event-dispatcher | §12.3 |
| `PostgresDriver` | ext-pdo_pgsql | §7.6 |
| `RedisDriver` | ext-redis | §7.3 |

Using a class without its package fails with PHP's class-not-found error.

### 11.1 ORM relay (ADR-022)

The optional publisher MUST reject unknown event types, malformed events and
inconsistent row identities before writing. Nonblank eventId, eventType,
tenantId and correlationId are required. Only configured routes determine
the destination. The publisher MUST propagate dispatch failures to the relay.
The ORM controls source retries and publication state.

Each publication has its own transport ID. The consumer MUST match both
context headers and the configured event type before invoking Inbox::once.
The receipt key is (tenantId, consumer, eventType, eventId). Failed business
transactions MUST roll back the receipt and propagate the error to the queue.
A previously committed receipt is a successful no-op.

## 12. Observability

### 12.1 Metrics

Metric writes are best-effort. A collector exception MUST NOT change the
outcome of a push, retry, dead letter or ACK. After a successful handler,
JobQueue samples the elapsed time before attempting the ACK and reports
handler success and duration after the ACK attempt, including when the
outcome is uncertain. A failed sample is dropped independently.

Through async-primitives' `MetricsCollector`, latencies in milliseconds:

| Metric | Type | Recorded by |
|---|---|---|
| `queue.dispatched`, `queue.batch_dispatched` | counter | `JobQueue` |
| `queue.batch_size` | gauge | `JobQueue` |
| `queue.dispatch.duration`, `queue.job.duration` | latency | `JobQueue` |
| `queue.job.completed`, `queue.job.failed`, `queue.job.retried`, `queue.job.dead_letter`, `queue.job.permanent_failure`, `queue.job.redelivery_deferred` | counter | `JobQueue` |
| `queue.driver.pop_error`, `queue.driver.ack_error`, `queue.driver.push_error`, `queue.driver.dead_letter_error`, `queue.events.listener_error` | counter | `JobQueue` |
| `queue.job.handler_succeeded`, `queue.job.ack_confirmed`, `queue.job.ack_uncertain` | counter | `JobQueue` |
| `queue.job.timeout_overrun` | counter | `TimeoutMiddleware` |
| `queue.job.deduplicated` | counter | `DeduplicationMiddleware` |
| `queue.rate_limited` | counter | `RateLimitedDriver` |
| `queue.worker.started`, `queue.worker.stopped` | counter | `QueueWorker` |
| `queue.worker.jobs_processed` | gauge | `QueueWorker` |
| `queue.fiber_worker.started`, `.stopped`, `.foreign_suspension`, `.abandoned`, `.fiber_error` | counter | `FiberQueueWorker` |
| `queue.fiber_worker.jobs_processed` | gauge | `FiberQueueWorker` |
| `queue.evloop_worker.started`, `queue.evloop_worker.stopped` | counter | `EventLoopWorker` |
| `queue.evloop_worker.processed` | gauge | `EventLoopWorker` |

### 12.2 Lifecycle callbacks

`JobQueue` calls `onJobDispatched`, `onJobProcessed`, `onJobFailed` and
`onJobRetried`; `QueueWorker` calls `onWorkerStarted`, `onQueueEmpty` and
`onWorkerStopped`, while the other two workers report through metrics only.
Callbacks from `JobQueue` are fail-open (§5.3).

### 12.3 PSR-14

`EventDispatchBridge` dispatches `JobDispatched` (id, class, queue),
`JobProcessed` (id, class, duration), `JobFailed` (id, class, error
message, attempt), `JobRetried` (id, attempt, delay) and `WorkerStarted`
(worker id, queue). Worker stops and empty queues dispatch nothing.

## 13. Service provider (ADR-012)

`QueueServiceProvider(QueueConfiguration)` implements kariricode/contract's
`DI\ServiceProvider`. `register()` binds the configuration; a `JobQueue`
singleton built by `create()` from the container's `QueueDriver`,
`QueueTelemetry` and `BackoffStrategy` when bound; a `QueueWorker` factory
on that queue; a `WorkerPool` singleton; and `QueueInspector` as the
queue's driver. A bound entry that is not of the type that names it raises
`InvalidConfigurationException` 4001 when a service that needs it is
resolved; it never falls back to a default. `register()` resolves nothing;
`boot()` does nothing. Without a
container: `create(?driver, ?config, ?telemetry, ?backoff)` (a
`MemoryDriver`, an in-memory metrics collector and `ExponentialBackoff` by
default, plus the middleware of §6), `createWorker()` and `createPool()`.

## 14. Exceptions (ADR-012, ADR-019)

Every failure is a final class on the kariricode/exception base of its
family, built only by its named constructors, one per rule; the private
constructor fixes the code (Specification 4.11.0 §8.4). The family says who
must act. Messages are fixed text prefixed `[QU_<code>]`: queue names,
operations, settings, options, fields and job classes are quoted; job and
batch identifiers, rejected values and what Redis reported are typed data
only; a cause is chained, never repeated (E-047).

| Code | Case | Exception | Family |
|---|---|---|---|
| 4001 | `InvalidConfiguration` | `InvalidConfigurationException` | Configuration |
| 4010 | `PushFailed` | `PushFailedException` | Runtime |
| 4011 | `PopFailed` | `PopFailedException` | Runtime |
| 4012 | `AcknowledgeFailed` | `AcknowledgeFailedException` | Runtime |
| 4014 | `OperationFailed` | `OperationFailedException` | Runtime |
| 4015 | `ScriptFailed` | `ScriptFailedException` | Runtime |
| 4016 | `InconsistentBatch` | `InconsistentBatchException` | Runtime |
| 4017 | `TransactionFailed` | `TransactionFailedException` | Runtime |
| 4020 | `HandlerNotFound` | `HandlerNotFoundException` | Configuration |
| 4023 | `PermanentFailure` | `PermanentFailureException` | Configuration |
| 4024 | `InvalidIdentifier` | `InvalidIdentifierException` | Validation |
| 4025 | `InvalidDispatchOption` | `InvalidDispatchOptionException` | Configuration |
| 4033 | `ForeignSuspension` | `WorkerMisuseException` | Configuration |
| 4040 | `EncodeFailed` | `EncodeFailedException` | Configuration |
| 4041 | `DecodeFailed` | `DecodeFailedException` | Runtime |
| 4042 | `SignatureMismatch` | `SignatureMismatchException` | Runtime |
| 4043 | `WeakSigningKey` | `WeakSigningKeyException` | Configuration |

`QueueException` is the interface of every failure. The 5.x names stay as
interfaces of their codes: `DriverFailureException` (4010–4015, 4017),
`InvalidInputException` (4024, 4025), `MalformedPayloadException` (4016,
4041, 4042), `SerializerMisuseException` (4040, 4043) and
`UnprocessableJobException` (4020, 4023).

The block is 4000–4099: 4000–4009 configuration, 4010–4019 drivers,
4020–4029 jobs and dispatch input, 4030–4039 workers, 4040–4049
serialization. From 4.0.0 on a code MUST NOT be renumbered or reused; a new
one takes the next free number in its range. Failures from other packages
keep their codes, async-primitives' `TimeoutException` and
`ProcessSignalException` among them.

## 15. Limits

- **At least once.** On Redis or PostgreSQL a job can run twice after its lease expires;
  handlers SHOULD be idempotent.
- **Polling.** Stock workers poll with backoff. Only PostgreSQL offers a timed wait.
- **Deduplication** is per process; across processes it needs a lock at
  dispatch, which this package does not provide.
- **Cooperative fibers.** A job that blocks without cooperating holds every
  fiber of its worker; hard timeouts need ext-pcntl and no fiber.
- **Brokers.** Drivers exist for memory, Redis and PostgreSQL; AMQP, SQS and Redis
  Streams are not provided.
- **Key rotation.** A signed payload verifies with one key; rotating it
  requires draining the queue.
