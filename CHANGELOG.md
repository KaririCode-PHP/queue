# Changelog

All notable changes to this package are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the package
follows [Semantic Versioning](https://semver.org/).

## [Unreleased]

## [6.4.2] — 2027-01-02

### Fixed

- **A batch with a refused payload finishes on Redis too.** The job whose payload
  cannot be read stayed in `pending` for ever; now it counts as failed, in the same
  step that moves the payload to the poison list, as on PostgreSQL. `status()->failed`
  counts these payloads too. `RedisDriver` keeps the batch of each job beside its
  record, so this holds for jobs that this version stored.
- **After PostgreSQL has ended a session, every call names the loss.** Only the first
  one did. The later calls said that the session was in a transaction (4001), because
  PDO reports that of a lost session, and the operator looked for the wrong fault. Now
  they fail with 4014 and the cause.

## [6.4.1] — 2027-01-02

### Fixed

- **A payload that cannot be read no longer puts the worker to sleep.** The driver
  sets it aside, but the worker took the failed `pop()` for an empty queue and
  backed off: 14 of them held the first good job for 31 seconds. `tryPop()` now
  polls again at once, up to 32 times in a row, and counts each failure in
  `queue.driver.pop_error` as before. Any other failure of the driver still backs off.
- A stamp with a decimal name, such as `2026`, survives `JsonJobSerializer` and
  `JobEnvelope::withStamp()`. The job was refused as malformed after the round trip,
  or the stamp got another name. The JSON of a job without stamps now has `{}` for
  them in place of `[]`; earlier versions read both.
- **A failure whose message is not UTF-8 reaches the dead letters.**
  `JsonJobSerializer` refused to encode it, such as the Latin-1 text of a database
  or a string cut inside a character, so neither the retry nor the dead letter was
  stored: a permanent failure ran again after each lease until the budget ended,
  and its reason was lost. The reason is now stored with U+FFFD in place of the
  bytes that are not UTF-8.

## [6.4.0] — 2026-12-29

### Fixed

- **`DeduplicationMiddleware` no longer loses a job whose lease expires while it
  runs.** The redelivery was skipped and acknowledged, which removed the job from
  the store: if the first run then failed, there was nothing to retry or
  dead-letter. The redelivery now goes back to the queue, counted as
  `queue.job.redelivery_deferred`. Its `JobResult` is a failure (`STALE_LEASE`), so
  the worker's `failedCount` includes it, and it counts towards `maxJobs`. It comes
  back after each backoff until the first run ends: keep `leaseSeconds` above the
  longest job, or turn the heartbeat on. Give each `JobQueue` its own
  `DeduplicationMiddleware`: with one instance in two queues the job is still lost.
- **A stored job that PHP cannot restore no longer comes back for ever.** An object
  of a class outside `allowedClasses` in `PhpJobSerializer`, or a value that does
  not fit a typed property of the job, raised a `TypeError` that the drivers did
  not expect. It is now a `MalformedPayloadException` (4041), and the payload goes
  to the poison list on Redis, or is marked poison on PostgreSQL. The same happens
  when the job's own `__unserialize()` or `__wakeup()` throws, when an envelope of
  `PhpJobSerializer` lacks a field, and when a payload in Redis names another job
  than the record that holds it. `DecodeFailedException::ofAnotherRecord()` is new.
  6.3.0 tried such a job again after each lease, and one whose trouble had passed
  then ran. Now its payload stays in the poison list until you queue it again by
  hand ([Limits](README.md#limits)). **Open connections in the handler, not in
  `__wakeup()`, and deploy a new job class, and its entry in `allowedClasses`, to
  every worker before the first job of that class is dispatched**:
  `PhpJobSerializer` now also refuses a class that the worker does not have yet, as
  `JsonJobSerializer` did before.
- **A `stop()` before `run()` or `start()` is no longer forgotten.** The next run
  ends without taking a job, and the one after it works as usual. A
  `CancellationBridge` bound to a token that is already cancelled now stops the
  worker. **Check code that calls `stop()` or `WorkerPool::stopAll()` after a run
  that ended by itself**, at `maxJobs` or the memory limit: that call did nothing
  before, and now the next `run()` or `start()` of the same worker takes no job.
- `queue:work` keeps a SIGTERM or SIGINT that comes while the container builds the
  worker: it ends without taking a job.
- `JobIdentifier` refuses a UUID with a line break after it.

Some of these entries refuse what 6.3.0 accepted, and `stop()` now has an effect
where it had none. They are exceptions to the compatibility promise of 6.x, to
correct wrong results: [Compatibility](README.md#compatibility) lists them with
their decision records. All other jobs that 6.3 stored are read as before, and
workers of 6.3 and 6.4 can share a queue.

### Changed

- **`kariricode/exception` ^3.0 is required.** 2.x is no longer accepted, because its support ends.
  Exception 3.0 changes no class, family, code or message of the exceptions of this package. Only code that
  uses `InvalidCodeBlockException`, `InvalidErrorCodeTableException` or `InvalidFailureException` of
  `kariricode/exception` may have to change: 3.0 replaces the last two by six classes, and every one is
  built by a named constructor. See its
  [upgrade guide](https://github.com/KaririCode-PHP/exception/blob/main/UPGRADE.md#upgrading-from-2x-to-30).
- `kariricode/async-primitives` ^5.2 is required. The optional packages go with this version from
  `kariricode/async` 6.2, `kariricode/console` 7.1, `kariricode/eventloop` 6.1, `kariricode/rate-limiter` 4.3
  and, for the outbox, `kariricode/orm` 8.3: their earlier versions need Exception 2.x. **Update them
  together: `composer update "kariricode/*"`.** `composer update kariricode/queue` alone, or another package
  that still needs 2.x, leaves queue 6.3.0 in place, without the corrections above. An application with
  `kariricode/console` 6 has to allow ^7.1 first.
- For the development of this package only: `composer security` also runs the tests that
  put a fault into a security control and expect a refusal
  (`kcode test --group=fail-closed`); the cognitive complexity check of KaririCode DevKit
  replaces an abandoned dependency, with the same limits; and the instruction baseline of
  the dispatch lane was measured again on PHP 8.4.28.
- The package declares KaririCode Specification 4.11.0 (`extra.kariricode.spec`), and its quality
  record is [QD-V4110-COMPLIANCE](docs/quality/QD-V4110-COMPLIANCE.md). CI runs the gates with
  KaririCode DevKit 1.15.0, pinned by version and SHA-256.

### Documentation

- The README opens with what the library is for, its use cases and its feature
  families (Specification 4.11.0 §17.2, E-101).
- SECURITY.md sets the time in which a confirmed vulnerability is corrected: 7, 30, 90
  or 180 days, by its severity (ASVS 5.0 V15.1.1). It no longer says that every worker
  stops at the memory limit: `EventLoopWorker` has none.

## [6.3.0] — 2026-12-23

### Security

- **The recipe of `kcli add queue` signs its jobs with `QUEUE_KEY`.** It wrote and
  read them with the default serializer, without a signature or a list of
  classes: who could write to that Redis could have any class of the application
  unserialized (CWE-502, ADR-010). The variable has no default, and the first job
  or worker stops with QU_4001 without it.

  **An application that has `config/packages/queue.php` keeps its file.** Give its
  `RedisDriver` a `SignedJobSerializer`, as `recipe/queue.php` does, when the queue
  is empty: the jobs already there have no signature, and a worker refuses them
  (ADR-021).

### Fixed

- `queue:work` says why it could not start: after the service that the container
  could not build, the setting that stopped it, such as `QUEUE_KEY`. The text of
  an exception of another library is still not shown.
- **The recipe of `kcli add queue` refuses a `REDIS_PORT` that is not a port.**
  It cast the value: `many` became the port 0, and the first job failed with a
  connection error that did not name the variable; `0` became 6379. The
  application now stops when it boots, with QU_4001.
  `InvalidConfigurationException::notAPort()` is new. An application that has
  `config/packages/queue.php` keeps its file: copy the lines of
  `recipe/queue.php` that read the port (ADR-021).
- **The same recipe connects to Redis on the first command.** It connected as
  soon as `JobQueue` was resolved: an application that registered its handlers
  in `boot()` opened a connection on every HTTP request, and did not start with
  the server away (ADR-021).

## [6.2.0] — 2026-12-22

PostgreSQL becomes a backend, the transactional outbox of kariricode/orm
feeds the queue, and a Redis reservation belongs to one delivery.

**Upgrading with Redis.** Stop the producers, let the 6.1 workers finish and
stop them before the first 6.2 worker starts. Each reservation now carries a
receipt that a 6.1 worker neither writes nor checks, so the two versions side
by side cannot tell which delivery owns a job. Waiting, delayed and
dead-lettered jobs stay where they are and are read by 6.2; a job that a 6.1
worker left reserved comes back when its lease expires. Replaying dead
letters needs Redis 6.0.6 or later (`LPOS`).

### Added

- `PostgresDriver` and `PostgresDriverOptions`, on ext-pdo_pgsql and the
  tables of `resources/postgresql.sql` (ADR-023). A claim skips the rows
  another worker has locked, database time decides leases and delays, and
  `pop()` can wait for a notification. It declares
  `DriverCapability::BlockingPop`; the other drivers still do not.
- `OutboxPublisher`, `OutboxJob` and `OutboxConsumer` relay the
  transactional outbox of kariricode/orm to `RedisDriver` or
  `PostgresDriver` and consume each event once per key (ADR-022). `Contract\Inbox`, with `InboxKey`, is the
  transactional receipt the application implements.
- `Contract\LeaseHeartbeat`, implemented by `RedisDriver`, `PostgresDriver`
  and `RateLimitedDriver`: `heartbeat()` renews the lease of a long job once
  a third of it has passed. Turn it on with the `heartbeat` option of the
  driver; the fiber worker calls it whenever a job resumes.
- `RedisDriver::renew()`, `release()` and `reconcile()`: extend a delivery,
  give it back without spending an attempt, and list the identifiers that
  have a payload without an index entry, or the reverse.
- `QueueConfiguration(multiTenant: true)` refuses to run a queue whose
  context is not one `FiberContext`, the new storage that keeps the context
  of each fiber apart (4001).
- `JobResult::uncertain()`, `$handlerSucceeded` and `$ackStatus`, and the
  counters `queue.job.handler_succeeded`, `queue.job.ack_confirmed` and
  `queue.job.ack_uncertain`.
- `QueueServiceProvider` and `queue:work` work with kariricode/console 7 as
  with 6.

### Changed

- **A handler that succeeded and whose acknowledgement failed is no longer
  reported as a success.** `JobResult::$success` is false,
  `$handlerSucceeded` is true and `$ackStatus` is `ack_uncertain`; workers
  count the run as failed. The driver may deliver that job again, and 6.1
  said it was done. Code that takes `!$success` for "the handler threw"
  should read `$handlerSucceeded`.
- `RedisDriver` refuses to acknowledge, fail, renew, release or retry a
  delivery whose lease expired or passed to another worker, with
  `ScriptFailedException` (4015) and `STALE_LEASE`. A late acknowledgement
  used to remove the job while its second delivery was running.
- `QueueServiceProvider` refuses a container entry of another type under
  `QueueDriver`, `QueueConfiguration`, `QueueTelemetry` or
  `BackoffStrategy` with `InvalidConfigurationException::bindingOfAnotherType()`
  (4001). It used to fall back to the default without a word: a driver bound
  or built with the wrong type left the jobs in `MemoryDriver`, in the process
  that dispatched them. An entry that is absent still takes the default.

### Fixed

- `RedisDriver::push()` and `pushBatch()` check the key types, the batch
  totals and the ownership of the whole input before the first write. A
  command that fails inside a transaction raises
  `TransactionFailedException`, with the position of its reply in
  `$failedReply`; the failure used to go unnoticed.
- An exception of the metrics collector no longer interrupts dispatch,
  settlement or the worker. One thrown after a retry had been written also
  sent that job to the dead letters. The queue now acknowledges a job before
  it reports metrics.
- `FiberQueueWorker` starts at most as many jobs per cycle as it has free
  places and checks its memory limit before each one. Jobs that finished
  without suspending used to keep one cycle running, with the suspended jobs
  waiting, for as long as the queue had work.

## [6.1.1] — 2026-12-19

### Changed

- SECURITY.md says how to report a vulnerability and which versions are
  supported. The code is that of 6.1.0.

## [6.1.0] — 2026-12-18

### Added

- `queue:work`, a command of kariricode/console that runs the worker until
  SIGINT, SIGTERM or `--max-jobs`; `QueueServiceProvider` takes a closure
  for the driver and binds the command when the console is installed; and
  `extra.kariricode.recipe` for `kcli add queue`, on `RedisDriver`
  (ADR-021).

## [6.0.0] — 2026-12-18

Conformance with KaririCode Specification 4.8.1: each failure has its own
final class (ADR-019), its family says who must act (ADR-012, amendment),
an instruction lane keeps the work of dispatching a job (ADR-020), and the
service provider is declared for the framework's discovery. Dispatching,
workers, drivers, serializers and their payloads behave as before. The
README's "Upgrading from 5.x" maps every 5.x named constructor.

### Changed

- **Breaking:** one final class per code (§8.4, E-073, E-074; ADR-019):
  seventeen classes, such as `PushFailedException` (4010),
  `DecodeFailedException` (4041) and `InvalidDispatchOptionException`
  (4025), built by thirty-four named constructors, one per rule, that take
  no text from their callers. `DriverFailureException`,
  `InvalidInputException`, `MalformedPayloadException`,
  `SerializerMisuseException` and `UnprocessableJobException` become
  interfaces of their codes, so a `catch` of them keeps working;
  `QueueException` takes every failure.
- **Breaking:** the family follows who must act (E-075, E-076): 4016, 4041
  and 4042, data from the store, are `Runtime` (were `Protocol`), and
  4025, options the application's code builds, is `Configuration` (was
  `Validation`).
- **Breaking:** `invalidValue($field, $rule)`,
  `invalidDispatchOption($field, $rule)` and `decodeFailed($reason)`, which
  took their text from the caller, give way to one named constructor per
  rule; a missing signature is apart from a wrong one.
- **Breaking:** messages no longer repeat a job or batch identifier, a
  rejected value or what Redis reported (E-047); they are typed data
  (`$jobId`, `$batchId`, `$value`, `$redisError`).
- **Breaking:** the optional integrations move to kariricode/async ^6.0 and
  kariricode/eventloop ^6.0.
- Tests carry `#[Test]` and no `test` prefix (§19.8).
- Declares KaririCode Specification 4.8.1; the toolchain is kcode 1.9.0.
- The lock moves to kariricode/async 6.1.0, kariricode/async-primitives
  5.1.1, kariricode/contract 2.17.1, kariricode/eventloop 6.0.0 and
  kariricode/exception 2.2.1.

### Added

- `QueueServiceProvider` is declared under `extra.kariricode.providers` of
  composer.json, so kariricode/framework 6.1 boots it when the package is
  installed; an application that builds it with its own configuration
  passes that instance, which takes the place of the declared class.
- An instruction lane (§13.4, E-078; ADR-020): `queue-dispatch` dispatches
  100 jobs to the in-memory driver and encodes each as the Redis driver
  stores it, JSON signed with HMAC-SHA256, in the `opcache` and `jit`
  modes, through `composer perf-cachegrind`.
- `tests/Conformance/ExceptionShapeTest.php` and `TestNamesTest.php` keep
  the exceptions to §8.4 and the test names to §19.8 on every run;
  `tests/Unit/Exception/NamedConstructorsTest.php` checks the code, the
  family, the message and the data of every named constructor.

## [5.0.0] — 2026-12-17

The folders of `src/` follow the project structure of the KaririCode
Specification (§31). No behaviour changes: the moved classes keep their
names and their code, and only their namespaces change.

### Changed

- **Breaking:** only the roles of §31 stay at the top of `src/`
  (`Contract`, `ValueObject`, `Core`, `Configuration`, `Exception`,
  `Event`, `Integration`, `Provider`, plus `Enum` and `Attribute`); the
  folders of the domain move under `Core/`. Update the imports:

  | 4.x | 5.0 |
  |---|---|
  | `KaririCode\Queue\Driver\` | `KaririCode\Queue\Core\Driver\` |
  | `KaririCode\Queue\Middleware\` | `KaririCode\Queue\Core\Middleware\` |
  | `KaririCode\Queue\Serializer\` | `KaririCode\Queue\Core\Serializer\` |
  | `KaririCode\Queue\Worker\` | `KaririCode\Queue\Core\Worker\` |

- The tests mirror the new folders.
- Every method call, static call and `new` with three or more arguments
  in `src/` names them (§30): 55 calls.
- Requires kariricode/async-primitives ^5.0, which moved its folders the
  same way.
- Requires kariricode/async ^5.0, which moved its folders the same way.
- Requires kariricode/eventloop ^5.0, which moved its folders the same
  way.
- **Breaking for implementations:** a class that implements an interface
  of the package keeps the parameter names the interface declares. The
  package calls `KaririCode\Queue\Contract\QueueDriver::fail()`,
  `KaririCode\Queue\Contract\QueueInspector::peek()` and
  `KaririCode\Queue\Contract\QueueInspector::move()` with named arguments
  (§30), and PHP binds a named argument by the name the implementation
  gives.
  So does a container given to the provider, for
  `KaririCode\Contract\DI\BindableContainer::bind()`. The calls to
  phpredis in `RedisDriver` stay positional: the extension does not
  promise the names of its parameters.
- The lock moves to kariricode/async 5.0.0, kariricode/async-primitives
  5.0.0, kariricode/contract 2.16.1, kariricode/eventloop 5.0.0 and
  kariricode/exception 2.1.12.

### Added

- `tests/Conformance/ProjectStructureTest.php` keeps the folders of
  `src/` and `tests/` to §31, and `NamedArgumentsTest.php` keeps the calls
  to §30, on every run.

## [4.1.0] — 2026-12-12

### Changed

- A retry waits the backoff's delay or the failure's own when that is
  longer: a rate limit's `ResourceExhausted::$retryAfterSeconds` or a
  circuit breaker's rejection, as kariricode/exception's `Failure` reads
  them (ADR-018).
- The default classification of `RetryMiddleware` reads the category
  kariricode/exception gives a failure, through kariricode/async-primitives
  4.2 (KaririCode Specification ADR-001, decision 4).
- Requires kariricode/async-primitives `^4.2`, kariricode/exception `^2.1`
  and kariricode/contract `^2.14.1`.

## [4.0.0] — 2026-11-27

First published release. The code is the reviewed 4.0.0 (2026-09-30,
amended through 2026-10-01), which was delivered but never published,
brought to KaririCode Spec V4.3.3 before publication; the changes below are
relative to it. The earlier history is summarised under "Before
publication".

### Fixed

- **A failed Redis transaction left the connection in `MULTI`.** When a
  command failed inside a transaction, or the payload failed to encode
  (it was encoded inside the transaction), the error propagated without
  `DISCARD`, so the connection's next commands were queued instead of run.
  Payloads are now encoded before `MULTI`, and a failure inside it discards
  the transaction.
- **An aborted transaction was taken for success.** phpredis returns `false`
  from `exec()` when Redis aborts a transaction; that was ignored, so a push
  that stored nothing returned normally. It now throws
  `DriverFailureException` 4017 with the reason Redis gave, which is then
  cleared.
- **`RedisDriver::failed()` broke on a dead letter that no longer decoded.**
  It leaves such an entry out, as `peek()` and `find()` already did.
- **`RedisDriver::status()` mixed moments.** Its counts came from three
  round trips; they are read in one transaction now.
- **`JobEnvelope::withStamp()` dropped the context headers** carried for
  trace propagation.
- **`EventLoopWorker` could not run a job that awaits the loop.** It polled
  inside the timer callback, outside any fiber, so a job could not suspend
  on an event-loop `Suspension`; each poll now runs in a fiber. A `stop()`
  and a `start()` while a job waited also left two poll chains running; only
  the chain of the latest `start()` schedules polls now.
- **Workers were throttled by their poll interval.** `QueueWorker` slept,
  and `EventLoopWorker` scheduled its next poll, `workerMinSleepMs` after
  every job, which capped a worker at 1000 / `workerMinSleepMs` jobs per
  second (10 by default). Both poll again at once while there is work and
  back off only while the queue is empty, as `FiberQueueWorker` already did.
- **`maxJobs` counted across runs.** A second `run(maxJobs: N)` of the same
  worker stopped after one job, or took none; it now counts the jobs of the
  run, or of the `start()` for `EventLoopWorker`.
- **A listener could stop `QueueWorker`.** A `WorkerEventHandler` that threw
  in `onWorkerStarted()`, `onQueueEmpty()` or `onWorkerStopped()` ended the
  run; those callbacks are fail-open now, as `JobQueue`'s are
  (`queue.events.listener_error`).
- **`LoggingMiddleware` wrote to `error_log()`** when no logger was given,
  and `QueueServiceProvider::create()` added it by default. It requires the
  application's logger now, and `create()` adds only the timeout and the
  failure classification.

### Changed

These break code written against the reviewed 4.0.0, which was never
published:

- Exceptions extend the kariricode/exception bases with codes from
  `QuCode` (block 4000–4099, prefix QU, ADR-012): `InvalidConfigurationException`,
  `UnprocessableJobException`, `SerializerMisuseException`,
  `WorkerMisuseException` (Configuration), `DriverFailureException`
  (Runtime), `MalformedPayloadException` (Protocol) and the new
  `InvalidInputException` (Validation), for invalid identifiers (4024) and
  dispatch options (4025), which were `UnprocessableJobException`. The
  abstract `QueueException`, `DriverException`, `JobException`,
  `SerializationException` and `WorkerException`, and
  `JobFailedException`, `ShutdownTimeoutException` and
  `UnsupportedCapabilityException`, are gone; a permanent failure is an
  `UnprocessableJobException` instead of `JobException::isPermanent()`.
  Messages start with `[QU_<code>]`, quote what the caller passed and chain
  what a backend or decoder reported instead of repeating it.
  kariricode/exception ^2.0.2 is a runtime dependency.
- Codes: 4017 is new (an aborted transaction). The factories nothing threw
  (4013, 4021, 4022, 4030, 4031 and 4032) are removed; no code is assigned
  to them.
- `JobIdentifier` is no longer `Stringable`: read `->value`.
- `JobQueue::setDefaultQueue()` is removed: the default queue is
  `QueueConfiguration::$name`.
- `LoggingMiddleware` takes a required logger callable.
- `EventLoopWorker::start()` polls on the next loop tick instead of after
  `workerMinSleepMs`.
- kariricode/async ^4.2 and kariricode/eventloop ^4.2 for the integrations;
  `php` is `^8.4`.

### Removed

- `psalm-baseline.xml`: its 43 issues were fixed.
- `infection.json.dist` and the tools in `require-dev`: the toolchain comes
  from `devkit.php` (ADR-017).

### Added

- Quality gates through KaririCode Devkit (ADR-017): PHPStan max over src,
  tests and tools, Psalm level 1 with no baseline, complexity budgets,
  mutation testing in `composer check`, and CI with a Redis service on PHP
  8.4 and on PHP 8.5 with the lowest dependencies, actions pinned by commit
  SHA.
- Tests for the failures: a scripted `\Redis` drives lost connections,
  failed and aborted transactions and rejected scripts against a real
  server; signals; the exact bit layout of the identifiers.
- ADR-017, SECURITY.md, CONTRIBUTING.md and a quality report. SPEC-001 is
  rewritten, and the ADRs follow the canonical form with their amendments
  folded in.

### Before publication

Delivered as tarballs and never published:

- **Reviewed 4.0.0 (2026-09-30, amended through 2026-10-01).** `RedisDriver`
  with lease-based at-least-once delivery: an atomic Lua pop, reclaim of
  expired leases, crash accounting and quarantine of payloads that do not
  decode (ADR-009); inspection and batch progress in every driver (ADR-014);
  context propagation through the envelope (ADR-016); monotonic UUIDv7
  identifiers, so jobs of one priority keep dispatch order within a
  millisecond (ADR-015); the driver's PSR-20 clock as the queue's only clock
  (ADR-013); `FiberQueueWorker` with cooperative scheduling and per-worker
  `JobFibers` (ADR-005); Parameter Objects for the §13 budgets (ADR-011);
  `RateLimitedDriver` in place of an in-memory rate-limiting middleware
  (ADR-007); `SignedJobSerializer`, class allow-lists and `UnserializeGuard`
  (ADR-010); exceptions classified by contract family (ADR-012).
  `maxRetries` came to count retries after the first run; `RetryMiddleware`
  came to classify only, and `TimeoutMiddleware` to interrupt in hard mode
  and to report overruns in soft mode (ADR-008). Fixed then: a compile
  error in `RetryMiddleware`; a failed acknowledgement that re-ran a
  successful job; dead-letter write failures that stopped the worker;
  `RedisDriver` losing jobs on a worker crash and promoting delayed jobs
  twice; jobs without a handler being retried; `FiberQueueWorker` sleeping
  after every cycle and resuming fibers other schedulers had suspended;
  `fail()` overwriting the `DeadLetter` status; malformed JSON surfacing as
  `TypeError`.
- **Earlier V4 work.** `QueueManager` became `JobQueue`; accessors became
  properties; workers gained `Stoppable` and `ObservableWorker`; the
  dependency on kariricode/async-helper became kariricode/async-primitives.

[Unreleased]: https://github.com/KaririCode-PHP/queue/compare/v6.4.2...HEAD
[6.4.2]: https://github.com/KaririCode-PHP/queue/compare/v6.4.1...v6.4.2
[6.4.1]: https://github.com/KaririCode-PHP/queue/compare/v6.4.0...v6.4.1
[6.4.0]: https://github.com/KaririCode-PHP/queue/compare/v6.3.0...v6.4.0
[6.3.0]: https://github.com/KaririCode-PHP/queue/compare/v6.2.0...v6.3.0
[6.2.0]: https://github.com/KaririCode-PHP/queue/compare/v6.1.1...v6.2.0
[6.1.1]: https://github.com/KaririCode-PHP/queue/compare/v6.1.0...v6.1.1
[6.1.0]: https://github.com/KaririCode-PHP/queue/compare/v6.0.0...v6.1.0
[6.0.0]: https://github.com/KaririCode-PHP/queue/compare/v5.0.0...v6.0.0
[5.0.0]: https://github.com/KaririCode-PHP/queue/compare/v4.1.0...v5.0.0
[4.1.0]: https://github.com/KaririCode-PHP/queue/compare/v4.0.0...v4.1.0
[4.0.0]: https://github.com/KaririCode-PHP/queue/releases/tag/v4.0.0
