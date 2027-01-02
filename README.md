# KaririCode Queue

[![CI](https://github.com/KaririCode-PHP/queue/actions/workflows/ci.yml/badge.svg)](https://github.com/KaririCode-PHP/queue/actions/workflows/ci.yml)
[![Packagist](https://img.shields.io/packagist/v/kariricode/queue)](https://packagist.org/packages/kariricode/queue)
[![PHP](https://img.shields.io/badge/PHP-%5E8.4-777BB4)](composer.json)
[![License](https://img.shields.io/badge/license-MIT-green)](LICENSE)
[![ARFA](https://img.shields.io/badge/ARFA-1.3%20level%201-blue)](#conformance)
[![ASVS](https://img.shields.io/badge/ASVS-5.0%20level%201-blue)](SECURITY.md)
[![Spec](https://img.shields.io/badge/Spec-4.11.0-blue)](https://github.com/KaririCode-PHP/specification/releases/tag/v4.11.0)

Job queue with memory, Redis and PostgreSQL drivers, a middleware pipeline, fiber workers, batches and dead letters.

A web request should not wait for a mail server, a PDF or a partner's API. This
library puts that work on a queue and runs it in a worker process, with delays,
priorities and retries, and keeps the jobs that failed for good so that you can
read why and run them again. Use it to send e-mail after a sign-up, import a
large feed in batches, retry calls to an API that is sometimes down, or post
the ledger entry of a payment from a transactional outbox.

It works in any PHP 8.4 project, without a framework. Jobs shared between
processes need Redis or PostgreSQL; tests and single-process tools keep them in
memory, with no service.

## Contents

- [Overview](#overview)
- [Features](#features)
- [Requirements](#requirements)
- [Installation](#installation)
- [Usage](#usage)
- [Dispatching](#dispatching)
- [Failures, retries and dead letters](#failures-retries-and-dead-letters)
- [Transactional Outbox and Inbox](#transactional-outbox-and-inbox)
- [Middleware](#middleware)
- [Workers](#workers)
- [Drivers](#drivers)
- [Payload security](#payload-security)
- [Observability](#observability)
- [From the console](#from-the-console)
- [Service provider](#service-provider)
- [Limits](#limits)
- [Errors](#errors)
- [Upgrading from 5.x](#upgrading-from-5x)
- [Conformance](#conformance)
- [Compatibility](#compatibility)
- [Development](#development)
- [Documentation](#documentation)
- [Security](#security)
- [Contributing](#contributing)
- [Changelog](#changelog)
- [License](#license)

## Overview

A job is a plain object that carries data. A handler, registered for its class,
does the work. You dispatch the job; a worker takes it from the store, runs the
handler through the middleware and then settles it: acknowledged, pushed again
with a delay, or dead-lettered. The store is a driver, so the same jobs and
handlers run in memory, on Redis and on PostgreSQL.

| You want to | Use | See |
|---|---|---|
| answer a request before slow work ends | `dispatch()` and a worker on Redis or PostgreSQL | [Usage](#usage) |
| send a reminder later, or urgent mail first | a delay or a priority for each dispatch | [Dispatching](#dispatching) |
| import thousands of rows and show the progress | a batch | [Dispatching](#dispatching) |
| survive an API that is sometimes down | retries with backoff, then dead letters you can replay | [Failures, retries and dead letters](#failures-retries-and-dead-letters) |
| publish an event only if the database commit happened | the outbox relay and a consumer with an inbox | [Transactional Outbox and Inbox](#transactional-outbox-and-inbox) |
| interleave jobs in one process | the fiber worker | [Workers](#workers) |
| consume jobs inside a server that already has an event loop | the event-loop worker | [Workers](#workers) |
| stay under a partner's rate limit | the rate-limited driver | [Drivers](#drivers) |

**Boundaries.** On Redis and PostgreSQL a job is delivered at least once, so it
can run again: the application makes its handlers idempotent. It also runs the
store, starts the worker processes under a process manager and decides what to do
with dead letters. The queue has no scheduler for recurring jobs. For listeners
that run in the same request, use
[`kariricode/event-dispatcher`](https://github.com/KaririCode-PHP/event-dispatcher);
the outbox table and its relay belong to
[`kariricode/orm`](https://github.com/KaririCode-PHP/orm).

## Features

**Store**

| Driver | Choose it for | What to know |
|---|---|---|
| Redis | jobs shared by processes and servers | ext-redis; workers poll |
| PostgreSQL | a queue without another service, when you already run the database | ext-pdo_pgsql and one migration; a consumer of your own can wait for a notification instead of polling |
| Memory | tests and single-process tools | jobs end with the process |
| Null | code that dispatches, when no job should be kept | every job is dropped |

Redis and PostgreSQL reserve a job with a lease. If the worker dies, the job
comes back when the lease expires; an optional heartbeat renews the lease of a
long job at the points where its handler cooperates. [Drivers](#drivers)

**Jobs and failures**

- **Dispatch.** Queue, priority, delay and number of retries for each job; time-ordered
  UUIDv7 identifiers. [Dispatching](#dispatching)
- **Batches.** Many jobs pushed in one atomic step, with counts of pending,
  completed, failed and cancelled jobs. [Dispatching](#dispatching)
- **Retries.** The backoff strategy sets the delay, and a failure that says when
  to come back waits at least that long. With `RetryMiddleware`, which
  `QueueServiceProvider::create()` adds, an error that a retry cannot fix goes
  straight to the dead letters. [Failures](#failures-retries-and-dead-letters)
- **Inspection.** Read the counts, look at waiting and failed jobs, and find,
  remove, move or replay one. [Inspection](#inspection)
- **Middleware.** Time limit, failure classification, deduplication and logging,
  or your own class around the handler. [Middleware](#middleware)

**Workers**

- **One job at a time**, for blocking code; **fibers**, for several jobs that
  give way to each other in one process; or **an event loop** shared with
  servers and timers. [Workers](#workers)
- **Shutdown.** Stop a worker yourself, on a cancellation token or after a number of
  jobs; `QueueWorker` and the fiber worker also stop above a memory limit. A pool
  stops the workers of one process together, on SIGTERM, SIGINT or SIGQUIT once you
  register its signal handlers (ext-pcntl), and adds up their counters. The fiber
  worker waits up to `workerDrainTimeoutSeconds` (30 by default) for the jobs in
  flight, then abandons them.
  [Workers](#workers)
- **Console.** `queue:work` runs a worker in a `kariricode/console` application.
  [From the console](#from-the-console)

**Safety and operation**

- **Signed payloads.** HMAC-SHA256 checked before a payload is decoded, and a
  list of the job classes that may be rebuilt. Both are your choice, and off by
  default in the drivers. JSON payloads keep the metadata readable; native
  PHP serialization is the alternative. [Payload security](#payload-security)
- **Outbox and inbox.** Relay events of `kariricode/orm` to the queue and apply
  each effect once in your database. The package has the consumer and the
  `Inbox` contract; the application writes the inbox on its own table.
  [Transactional Outbox and Inbox](#transactional-outbox-and-inbox)
- **Context.** A propagator carries headers, such as the trace, from the dispatch
  to the job, and a context storage is cleared after each job. The included
  `FiberContext` keeps tenants apart between fibers and refuses a job that
  arrives without a tenant and a correlation identifier.
  [Observability](#observability)
- **Metrics and events.** Counters and latencies, lifecycle callbacks and PSR-14
  events. [Observability](#observability)

**Integrations**, each optional and with its own package

- **Rate limits.** Any `RateLimiter` of `kariricode/contract`, such as
  `kariricode/rate-limiter`, can slow the consumption of a queue.
  [Drivers](#drivers)
- **Promises.** `PromiseDispatcher` returns a `kariricode/async` promise that
  settles when the job is stored, not when it has run.
  [ADR-003](docs/adr/ADR-003-optional-ecosystem-bridges.md)
- **Containers.** A service provider for a `kariricode/contract` container, and
  a recipe for applications created by `kcli`. [Service provider](#service-provider)
- **Extension points.** Another store, payload format, middleware or worker is a
  class that implements the matching interface of `src/Contract`.
  [SPEC-001](docs/spec/SPEC-001-queue-component.md)

## Requirements

Requires PHP 8.4. Runtime dependencies: kariricode/async-primitives,
kariricode/contract, kariricode/exception and psr/clock. The optional parts
need their own package, and fail with PHP's class-not-found error without
it:

| Package | Enables |
|---|---|
| ext-pdo_pgsql | `Core\Driver\PostgresDriver` |
| ext-redis | `Core\Driver\RedisDriver` |
| kariricode/eventloop ^6.1 | `Integration\EventLoopWorker`, `Integration\CancellationBridge` |
| kariricode/async ^6.2 | `Integration\PromiseDispatcher` |
| kariricode/console ^7.1 | `queue:work` |
| kariricode/rate-limiter ^4.3 | a limiter for `Integration\RateLimitedDriver` |
| psr/event-dispatcher | `Integration\EventDispatchBridge` (PSR-14 events) |

## Installation

```bash
composer require kariricode/queue
```

## Usage

Save this file as `queue.php` in the root of a Composer project and run
`php queue.php`. It keeps the job in memory, so it needs no service, and prints
`welcome mail for user 42, attempt 1`.

```php
<?php

declare(strict_types=1);

require 'vendor/autoload.php';

use KaririCode\Queue\Contract\Job;
use KaririCode\Queue\Contract\JobHandler;
use KaririCode\Queue\Core\Driver\MemoryDriver;
use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Provider\QueueServiceProvider;

final readonly class SendWelcomeEmail implements Job
{
    public function __construct(public int $userId) {}
}

final class SendWelcomeEmailHandler implements JobHandler
{
    public function handle(Job $job, JobEnvelope $envelope): void
    {
        assert($job instanceof SendWelcomeEmail);
        echo "welcome mail for user {$job->userId}, attempt {$envelope->attempts}\n";
    }
}

$queue = QueueServiceProvider::create(driver: new MemoryDriver());
$queue->registerHandler(SendWelcomeEmail::class, new SendWelcomeEmailHandler());

$queue->dispatch(new SendWelcomeEmail(userId: 42));

$worker = QueueServiceProvider::createWorker($queue);
$worker->run(maxJobs: 1);

assert($worker->processedCount === 1 && $worker->failedCount === 0);
assert($queue->status()->isEmpty());
```

To share the jobs between a web process and a worker process, change the driver.
The job, the handler and the calls stay the same:

```php
// illustrative — needs a Redis server
use KaririCode\Queue\Core\Driver\RedisDriver;
use KaririCode\Queue\Core\Serializer\JsonJobSerializer;
use KaririCode\Queue\Core\Serializer\SignedJobSerializer;
use KaririCode\Queue\Provider\QueueServiceProvider;

$redis = new \Redis();
$redis->connect('127.0.0.1');

// Signed payloads and an allow-list: only these classes are ever unserialized
$serializer = new SignedJobSerializer(new JsonJobSerializer([SendWelcomeEmail::class]), $signingKey); // 32 bytes or more
$queue = QueueServiceProvider::create(driver: new RedisDriver($redis, $serializer));
$queue->registerHandler(SendWelcomeEmail::class, new SendWelcomeEmailHandler());

$queue->dispatch(new SendWelcomeEmail(userId: 42));

// In the worker process, with the same handlers registered:
QueueServiceProvider::createWorker($queue)->run();
```

`create()` adds the default middleware: a 60-second job timeout and the
classification of failures as retriable or permanent. Handlers MUST be
idempotent: on Redis and PostgreSQL a job runs again if its worker dies before
acknowledging it.

## Dispatching

```php
// illustrative — $queue comes from your application or an earlier example
use KaririCode\Queue\Enum\JobPriority;
use KaririCode\Queue\ValueObject\DispatchOptions;

$queue->dispatch(new SendWelcomeEmail(7), new DispatchOptions(queue: 'mail', priority: JobPriority::High, delaySeconds: 30, maxRetries: 5));

$batch = $queue->dispatchBatch([new SendWelcomeEmail(1), new SendWelcomeEmail(2)], new DispatchOptions(queue: 'mail'));
$progress = $queue->batch($batch->id, $batch->queue);
echo "{$progress->total} jobs, {$progress->pending} pending\n";
// 2 jobs, 2 pending
```

Defaults come from `QueueConfiguration` (queue `default`, priority
`Normal`, 3 retries). `maxRetries` counts retries after the first run:
`maxRetries: 3` means at most 4 runs. Higher priority runs first, then
dispatch order, even within one millisecond. A batch is pushed atomically
by the built-in drivers, and its progress is counted once per job.

## Failures, retries and dead letters

```php
// illustrative — SendWelcomeEmail is a class of your application
use KaririCode\AsyncPrimitives\Core\Retry\FixedBackoff;
use KaririCode\Queue\Contract\Job;
use KaririCode\Queue\Contract\JobHandler;
use KaririCode\Queue\Core\Driver\MemoryDriver;
use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Core\JobQueue;
use KaririCode\Queue\Core\Middleware\RetryMiddleware;
use KaririCode\Queue\ValueObject\DispatchOptions;

$queue = new JobQueue(new MemoryDriver(), backoff: new FixedBackoff(0));
$queue->addMiddleware(new RetryMiddleware()); // a LogicException, or any non-Runtime contract failure, is permanent
$queue->registerHandler(SendWelcomeEmail::class, new class implements JobHandler {
    public function handle(Job $job, JobEnvelope $envelope): void
    {
        throw new \RuntimeException('SMTP timeout'); // may pass: retried
    }
});
$queue->dispatch(new SendWelcomeEmail(42), new DispatchOptions(maxRetries: 1));

$queue->processNext(); // fails, retried after the backoff
$queue->processNext(); // fails again: no retry left, dead-lettered

[$dead] = $queue->driver->failed('default');
echo "{$dead->failReason} after {$dead->attempts} runs\n";
// SMTP timeout after 2 runs
$queue->driver->retryFailed('default', $dead->id->value); // back in line, attempts reset
```

Retry delays come from kariricode/async-primitives' `BackoffStrategy`
(`ExponentialBackoff` by default), rounded up to whole seconds. A job with
no registered handler, or one whose failure `RetryMiddleware` classifies as
permanent, goes straight to the dead-letter queue with its root cause as
the reason; bytes of it that are not UTF-8 become U+FFFD. Backend faults
during pop, acknowledgement, retry or dead-lettering are counted as
`queue.driver.*` metrics and never stop a worker. After one the worker waits,
except when the payload could not be read: the driver has set that one aside,
so the worker polls again at once, up to 32 times in a row.

On ACK failure `JobResult::$handlerSucceeded` is true, `success` is false and
`ackStatus` is `ack_uncertain`. No completion event is emitted. Do not
repeat the effect blindly. Use an inbox keyed by business identity.

After the handler succeeds, JobQueue attempts the ACK before reporting
handler success and duration. If a metrics collector throws, the queue
drops that sample and preserves the delivery outcome. Collectors still
run synchronously. Bound their I/O so they cannot stall a worker.

The Redis driver uses a fresh receipt on each delivery. When updating from
6.1, stop the producers and let the old workers finish before the first new
one starts: mixed generations cannot enforce ownership. Waiting, delayed and
dead-lettered jobs carry over. Use `RedisDriverOptions(heartbeat: true)` to check renewal on
each cooperative resume. Sequential handlers can call
`$driver->heartbeat($queueName, $envelope)` between chunks. Checks renew
when one third of the lease has elapsed. A blocked thread cannot renew.
For diagnosis, iterate `reconcile()` over jobs, ready, delayed and reserved
until each cursor returns to zero. It reports orphans without changing data.

Use the optional Inbox contract for transactional consumers. Run
`php tools/quality/bench-queue-inbox.php` with pdo_sqlite for a working
example of a rollback and a redelivery. PostgreSQL uses the same composite
unique key and INSERT ON CONFLICT DO NOTHING. Bind the business repository
to that same transaction. A duplicate is safe to acknowledge only after
the original transaction committed. Do not expire keys before the last
possible replay. Redis DLQ replay uses LPOS (Redis 6.0.6 or later).

For strict tenant separation, pass `multiTenant: true` in QueueConfiguration.
Create a single `KaririCode\Queue\Core\Worker\FiberContext` and pass it
as both `propagator` and `context` in the queue's QueueTelemetry. Set both
`tenant_id` and `correlation_id` with `restore()` before dispatch. A Fiber
worker rejects other storage in this mode. Each job starts with empty
service slots. Authenticate the tenant independently. This does not isolate
mutable singletons, transactions or globals outside that storage.

## Transactional Outbox and Inbox

A payment and its event commit together in the ORM (`kariricode/orm` ^8.3). A
separate relay publishes the event. If that relay dies after the destination
accepts a job, the next poll can enqueue another copy. The consumer deduplicates
by event identity across both transport IDs.

```php
// illustrative — the application supplies a dedicated relay connection,
// a RedisDriver or PostgresDriver, a consuming JobQueue and a transactional Inbox.
use KaririCode\ORM\Core\Outbox\OutboxRelay;
use KaririCode\Queue\Integration\OutboxConsumer;
use KaririCode\Queue\Integration\OutboxJob;
use KaririCode\Queue\Integration\OutboxPublisher;
use KaririCode\Queue\ValueObject\DispatchOptions;

$publisher = new OutboxPublisher($redisDriver, [
    'payment.recorded' => new DispatchOptions(queue: 'ledger'),
]);
$outcome = (new OutboxRelay($relayConnection))->poll($publisher->publish(...));

// In the worker, $postEntry and $inbox share a database transaction.
$consumer = new OutboxConsumer($inbox, 'ledger', [
    'payment.recorded' => $postEntry, // Closure(OutboxJob): void
]);
$queue->registerHandler(OutboxJob::class, $consumer);
```

Use a trusted producer. This adapter expects top-level nonblank strings
`eventId`, `eventType`, `tenantId` and `correlationId` in the event JSON.
The two identity fields must match the database row. The adapter maps the
other two to `tenant_id` and `correlation_id`. Configure both sides with a
serializer allowing `OutboxJob::class` and protect payload integrity
(ADR-010). Set finite backend timeouts and use separate relay and queue connections. The relay holds a row
lock during publication. Monitor the ORM's retry and dead states separately
from the queue's DLQ. The published state means the destination accepted the push.
Durability after a broker failure depends on the backend deployment.

The Inbox key combines tenant, stable consumer name, event type and event ID.
Two separate events for one business operation need an additional business
constraint. For external APIs use a provider idempotency key. See
[ADR-022](docs/adr/ADR-022-orm-outbox.md) and the
[executable crash test](tools/quality/bench-queue-outbox.php).

To run the lab on Linux, use a disposable PostgreSQL database with permission
to create a schema, a private Redis on loopback, and PHP with pcntl, posix,
redis and pdo_pgsql. Set the standard libpq PG variables. Point
ORM_SRC at a checkout of KaririCode-PHP/orm at f16740b695f9f859b2fbbbf5f2c1038e643299b5.

```bash
composer install --no-dev --no-plugins --no-scripts
QUEUE_OUTBOX_LAB=1 QUEUE_BENCH_PORT=6379 ORM_SRC=../orm/src \
  php -d memory_limit=64M -d opcache.enable_cli=0 tools/quality/bench-queue-outbox.php
```

## Middleware

Middleware wraps the handler; the first one added is the outermost.

| Middleware | What it does |
|---|---|
| `TimeoutMiddleware` | With ext-pcntl, outside a fiber, interrupts a job after its limit (one-second resolution); elsewhere counts the overrun without failing the job |
| `RetryMiddleware` | Classifies failures: with your predicate, or by category. `Runtime` and its subfamilies are retried, and so are exceptions from outside the contract; an `\Error`, a `\LogicException` and the other families are not |
| `DeduplicationMiddleware` | Skips a job whose id, or `dedup_key` stamp, succeeded within a TTL or is running, in one process. If the lease of the running job expires, its redelivery goes back to the queue. Give each `JobQueue` its own instance |
| `LoggingMiddleware` | Start, completion and failure lines through your logger callable |

```php
// illustrative — $queue comes from your application or an earlier example
use KaririCode\Queue\Core\Middleware\LoggingMiddleware;

$queue->addMiddleware(new LoggingMiddleware(static fn (string $message, array $context) => $logger->info($message, $context)));
```

## Workers

`QueueWorker` runs one job at a time and suits blocking code. After a job it
polls again at once; while the queue is empty it sleeps from
`workerMinSleepMs` up to `workerMaxSleepMs`. It stops on `stop()`, after
`maxJobs` jobs of the run, or when the process memory passes
`workerMemoryLimitMb`.

`FiberQueueWorker` runs up to `workerConcurrency` jobs in one process, each
in a fiber. Scheduling is cooperative: jobs overlap only where a handler
calls `cooperate()` on the worker's `JobFibers`.

```php
// illustrative — SendWelcomeEmail is a class of your application
use KaririCode\Queue\Contract\Job;
use KaririCode\Queue\Contract\JobHandler;
use KaririCode\Queue\Core\Driver\MemoryDriver;
use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Core\JobQueue;
use KaririCode\Queue\Core\Worker\FiberQueueWorker;
use KaririCode\Queue\Core\Worker\JobFibers;
use KaririCode\Queue\ValueObject\QueueConfiguration;

final class ImportFeedHandler implements JobHandler
{
    public function __construct(private readonly JobFibers $fibers) {}

    public function handle(Job $job, JobEnvelope $envelope): void
    {
        foreach (['a', 'b'] as $chunk) {
            echo "{$job->userId}{$chunk} ";
            $this->fibers->cooperate(); // let the other jobs run
        }
    }
}

$queue = new JobQueue(new MemoryDriver());
$worker = new FiberQueueWorker($queue, new QueueConfiguration(workerConcurrency: 2));
$queue->registerHandler(SendWelcomeEmail::class, new ImportFeedHandler($worker->jobFibers));
$queue->dispatch(new SendWelcomeEmail(1));
$queue->dispatch(new SendWelcomeEmail(2));
$worker->run(maxJobs: 2);
// 1a 2a 1b 2b
```

A job that suspends its fiber any other way (an event-loop `Suspension`,
say) fails permanently (4023, caused by 4033): no event loop runs inside
this worker. Measured with PHP 8.4.23, a suspended fiber adds about 9 KB of
RSS and 17 KB of heap to a 31 MB worker process (ADR-005).

`EventLoopWorker` polls on a kariricode/eventloop loop it shares with
servers and timers, and never runs the loop itself. Each poll runs in a
fiber, so a job may await the loop.

```php
// illustrative — $queue comes from your application or an earlier example
use KaririCode\EventLoop\LoopFactory;
use KaririCode\Queue\Integration\EventLoopWorker;
use KaririCode\Queue\ValueObject\DispatchOptions;
use KaririCode\Queue\ValueObject\QueueConfiguration;

$loop = LoopFactory::create();
$queue->dispatch(new SendWelcomeEmail(3), new DispatchOptions(queue: 'mail'));
(new EventLoopWorker($loop, $queue, new QueueConfiguration(name: 'mail')))->start(maxJobs: 1);
$loop->run(); // returns once the worker has stopped and nothing else is scheduled
```

A blocking worker occupies its process: run one process per worker under a
process manager. `WorkerPool` groups the workers of one process to stop them
together, on demand or on SIGTERM, SIGINT and SIGQUIT (`GracefulShutdown`,
through async-primitives' `SignalHandler`), and sums their counters.
`CancellationBridge::bind($worker, $token)` stops a worker when an event-loop
cancellation token is cancelled.

One `stop()` ends one run: the run in progress or, when there is none, the next
`run()` or `start()`, which then takes no job. This holds also after a run that
ended by itself, at `maxJobs` or the memory limit: a `stop()` then ends the next
one. Repeating a `stop()` that ended a run changes nothing, so a stopped worker
can run again.

## Drivers

| Capability | `MemoryDriver` | `RedisDriver` | `PostgresDriver` | `NullDriver` |
|---|---|---|---|---|
| Priority, delays, atomic batches, dead letters, acknowledgement | yes | yes | yes | no |
| Blocking pop | no | no | yes | no |

`RedisDriver` takes a `\Redis` connection of ext-redis, not a `\RedisCluster`,
and keeps a queue's keys under one hash tag. Pop is one Lua script that reserves the next job
with a lease (`leaseSeconds`, 300 by default); a job whose lease expires is
delivered again, and each such redelivery spends an attempt, so a job that
keeps killing its worker ends up dead-lettered. Keep `leaseSeconds` above
the longest job runtime unless heartbeat is enabled. With heartbeat, allow
for the longest gap between renewals. Redis TIME governs lease expiry. A payload that does not
decode, or that names another job than its record, is moved to a `poison` list. `MemoryDriver` keeps jobs in the
process: tests and single-process tools.

### PostgreSQL

Install ext-pdo_pgsql. Use a dedicated session with a trusted search path.
Apply the migration once from the package directory with an owner role.

```bash
psql -v ON_ERROR_STOP=1 -f resources/postgresql.sql
```

```php
// illustrative — same signed serializer and handler as in Usage, credentials via libpq
use KaririCode\Queue\Core\Driver\PostgresDriver;
use KaririCode\Queue\Core\Driver\PostgresDriverOptions;
use KaririCode\Queue\Provider\QueueServiceProvider;

$db = Pdo\Pgsql::connect('pgsql:dbname=app');
$db->exec("SET statement_timeout TO '5s'");
$driver = new PostgresDriver(
    connection: $db,
    serializer: $serializer,
    options: new PostgresDriverOptions(leaseSeconds: 60, heartbeat: true),
);
$queue = QueueServiceProvider::create(driver: $driver);
$queue->registerHandler(SendWelcomeEmail::class, new SendWelcomeEmailHandler());
$queue->dispatch(new SendWelcomeEmail(userId: 42));
$queue->processNext();
```

A claim skips locked rows. Database time and a new receipt fence each delivery.
Call `pop('default', timeoutSeconds: 2)` in a synchronous consumer to wait for
notifications. This reserves the job and requires settlement. Stock workers
poll without a blocking wait. PDO calls are synchronous and a heartbeat runs
only when execution cooperates. Keep the lease above the longest blocking gap.
Use session affinity for LISTEN and a separate connection for business writes.
Size retention for dead letters, quarantined rows and batch history explicitly.

Run the crash and wake-up lab against a disposable PostgreSQL database with
libpq PG variables, pcntl, posix and permission to create a schema.

```bash
QUEUE_TEST_PG=1 php -d memory_limit=64M -d opcache.enable_cli=0 tools/quality/bench-queue-pgsql.php
```

### Inspection

Every driver is also a `QueueInspector`:

```php
// illustrative — $queue comes from your application or an earlier example
$queue->status('mail');                       // pending, processing, failed
$queue->driver->peek('mail', limit: 20);      // waiting jobs, in pop order
$queue->driver->find('mail', $jobId);
$queue->driver->move($jobId, 'mail', 'mail-slow');
$queue->driver->remove('mail', $jobId);
```

`RateLimitedDriver` asks a kariricode/contract `RateLimiter` before each
pop. A denied attempt looks like an empty queue, so the job keeps its place
and its attempts; give a throttled queue its own worker.

```php
// illustrative — $redis comes from your application or an earlier example
use KaririCode\Queue\Core\Driver\RedisDriver;
use KaririCode\Queue\Integration\RateLimitedDriver;

$driver = new RateLimitedDriver(new RedisDriver($redis, $serializer), $rateLimiter, keyPrefix: 'queue:');
```

## Payload security

Both serializers rebuild the job with `unserialize()`, always passing
`allowed_classes`: the envelope's classes plus the job classes you list,
or any class when you list none, which is the default. When anything other
than your application can write to the backend, sign the payloads
(HMAC-SHA256, verified before decoding) and list the job classes. A forged or altered payload fails with
`SignatureMismatchException` 4042, a `MalformedPayloadException`, before any object is created.

A worker that cannot restore a job moves its payload to the poison list (on
PostgreSQL its row is marked `poison`) and does not try again, even when the cause
would pass: a class that the worker does not have or does not list, a signature
of another key, or an exception of the autoloader or of the job's own
`__wakeup()`. Deploy a new job class, and its entry in the list, to every worker
before the first job of that class is dispatched, and open connections in the
handler, not in the job.

## Observability

Metrics go to an async-primitives `MetricsCollector` (counters, gauges and
latencies in milliseconds: `queue.dispatched`, `queue.job.duration`,
`queue.job.failed`, `queue.driver.pop_error` and more, listed in SPEC-001
§12). Lifecycle callbacks go to a `WorkerEventHandler`; `EventDispatchBridge`
turns them into PSR-14 events: a job dispatched, processed, failed or retried,
and a `QueueWorker` started. The other two workers report through metrics. A
listener that throws is counted and never affects a job.

```php
// illustrative — $driver comes from your application or an earlier example
use KaririCode\AsyncPrimitives\Core\Monitor\InMemoryMetricsCollector;
use KaririCode\Queue\Integration\EventDispatchBridge;
use KaririCode\Queue\Provider\QueueServiceProvider;
use KaririCode\Queue\ValueObject\QueueTelemetry;

$queue = QueueServiceProvider::create(driver: $driver, telemetry: new QueueTelemetry(
    metrics: new InMemoryMetricsCollector(),
    events: new EventDispatchBridge($psr14Dispatcher),
));
```

With a `ContextPropagator`, the dispatching request's context (a W3C
`traceparent`, say) travels in the envelope as string headers and is
restored before the job runs. With kariricode/contract's `ContextStorage`,
workers clear it after every job, so nothing one job stored reaches the next
(ADR-016).

## From the console

In an application created by `kcli new`, `kcli add queue` installs the
package and writes `config/packages/queue.php`: the queue `QUEUE_NAME` on
`RedisDriver` at `REDIS_HOST` and `REDIS_PORT` (ext-redis), and
`queue:work` in `bin/console`:

```bash
php bin/console queue:work                  # until SIGINT or SIGTERM
php bin/console queue:work --max-jobs=100   # then stops
#   stopped  100 processed, 0 failed
```

`QUEUE_KEY` signs the jobs, with 32 bytes or more
(`php -r 'echo bin2hex(random_bytes(32));'`), and has no default: without it the
first job or worker stops with `QU_4001`. Reading a job unserializes it, and the
signature is checked before.

A `REDIS_PORT` that is not a port stops the application when it boots. The
connection waits for the first command, so a provider can register handlers in
`boot()` without a server.

The handlers of the jobs stay the application's: register them on
`JobQueue` in a provider of yours ([ADR-021](docs/adr/ADR-021-queue-work-and-recipe.md)).

## Service provider

```php
// illustrative — $container comes from your application or an earlier example
use KaririCode\Queue\Contract\QueueDriver;
use KaririCode\Queue\Core\Driver\RedisDriver;
use KaririCode\Queue\Core\JobQueue;
use KaririCode\Queue\Core\Worker\QueueWorker;
use KaririCode\Queue\Provider\QueueServiceProvider;
use KaririCode\Queue\ValueObject\QueueConfiguration;

// $container: a KaririCode\Contract\DI\BindableContainer
$container->instance(QueueDriver::class, new RedisDriver($redis, $serializer));
(new QueueServiceProvider(new QueueConfiguration(name: 'mail')))->register($container);

$queue = $container->get(JobQueue::class);       // a singleton, with the default middleware
$worker = $container->get(QueueWorker::class);   // a new worker on that queue
```

The provider also binds a `WorkerPool` singleton and the `QueueInspector`
(the queue's driver), and takes `QueueTelemetry` and `BackoffStrategy` from
the container when they are bound.

## Limits

- On Redis and PostgreSQL, delivery is at least once: a job can run more than once, and each redelivery spends an attempt, so handlers must be idempotent ([ADR-009](docs/adr/ADR-009-redis-at-least-once-delivery.md)).
- Payloads are not signed and any job class is accepted until you choose otherwise: a driver without a serializer uses `JsonJobSerializer` with no list. Whoever can write to that store can then have any class of the application unserialized. Signing does not hide the data, and changing the key means draining the queue ([Payload security](#payload-security), [ADR-010](docs/adr/ADR-010-payload-integrity.md)).
- A time limit interrupts a job only with ext-pcntl and outside a fiber. Under the fiber and event-loop workers, or without ext-pcntl, a job that never returns holds its worker: give its I/O a timeout ([ADR-008](docs/adr/ADR-008-failure-classification-and-timeouts.md)).
- `DeduplicationMiddleware` remembers jobs in one process: another worker does not see them. Dispatching has no option for the `dedup_key` and `timeout` stamps; only an envelope pushed through the driver carries them.
- The package has no recurring schedule, no job chain and no callback at the end of a batch: read the batch's progress, or listen to the job events.
- A job is as durable as its store. Redis without persistence, or with an eviction policy that may remove any key, can lose waiting jobs; the jobs of `MemoryDriver` end with the process.
- Dead letters and payloads that do not decode stay in the store: nothing trims them. You can replay a dead letter. No method lists or replays a refused payload: on Redis, once its cause is gone, read it from the `poison` list and call `$driver->push($queue, $serializer->deserialize($payload))`. To delete either, use the store's own commands.
- Under `RateLimitedDriver`, a poll of an empty queue spends quota too ([ADR-007](docs/adr/ADR-007-rate-limiting-delegation.md)).
- Signal handlers are process-wide: registering one replaces any other pcntl handler for that signal ([ADR-001](docs/adr/ADR-001-signal-handler-composition.md)).
- A bridge used without its package fails with PHP's class-not-found error: a plain installation pulls no event loop, promise library or PSR-14 dispatcher ([ADR-003](docs/adr/ADR-003-optional-ecosystem-bridges.md)).

## Errors

Each failure is a final class on the base of its family in
kariricode/exception, built only by its named constructors, one per rule
(ADR-019). The family says who must act (KaririCode Specification 4.11.0
§8.4): `Validation` for input the request's caller corrects, `Runtime` for
a backend or for data from the store, which a later call may get past,
`Configuration` for what only a change of the application's code or
configuration fixes. Codes are in block 4000–4099 (prefix QU, ADR-012), and
messages start with `[QU_<code>]`.

| Code | Class | Family | Named constructors |
|---|---|---|---|
| 4001 | `InvalidConfigurationException` | Configuration | `blank()`, `negative()`, `notPositive()`, `belowOne()`, `notAPort()`, `postgresRange()` (each names the setting), `sleepRangeInverted()`, `invalidContext()`, `dedicatedPostgresSession()`, `postgresText()`, `bindingOfAnotherType()` (names the container entry) |
| 4010 | `PushFailedException` | Runtime | `onQueue()`: a push, or a dead-letter write |
| 4011 | `PopFailedException` | Runtime | `onQueue()`: a pop, or a payload that does not decode |
| 4012 | `AcknowledgeFailedException` | Runtime | `forJob()` |
| 4014 | `OperationFailedException` | Runtime | `onQueue()`: a count, flush, inspection, move or batch; `staleLease()`: a delivery whose lease ended, also a redelivery that went back to the queue |
| 4015 | `ScriptFailedException` | Runtime | `errorReply()`: a Lua script Redis rejected |
| 4016 | `InconsistentBatchException` | Runtime | `countsDoNotAddUp()` |
| 4017 | `TransactionFailedException` | Runtime | `aborted()` for a missing EXEC result, `partial()` for a failed command |
| 4020 | `HandlerNotFoundException` | Configuration | `forJobClass()` |
| 4023 | `PermanentFailureException` | Configuration | `ofJob()`: a failure no retry helps |
| 4024 | `InvalidIdentifierException` | Validation | `notUuid()` |
| 4025 | `InvalidDispatchOptionException` | Configuration | `blank()`, `negative()` (each names the option) |
| 4033 | `WorkerMisuseException` | Configuration | `foreignSuspension()` (the cause of 4023) |
| 4040 | `EncodeFailedException` | Configuration | `ofJob()` |
| 4041 | `DecodeFailedException` | Runtime | one per rule a payload breaks: `notJson()`, `notAnObject()`, `fieldNotString()`, … |
| 4042 | `SignatureMismatchException` | Runtime | `missing()`, `invalid()` |
| 4043 | `WeakSigningKeyException` | Configuration | `belowMinimum()`: a key under 32 bytes |

A message names a queue, an operation, a setting or a job class, which the
application or this package defines; it never repeats a job or batch
identifier, a rejected value or what Redis reported (E-047). Those are
typed data: `$jobId`, `$batchId`, `$value`, `$redisError`, and so on. A
cause is chained, never repeated. `QueueException` takes every failure, and
`DriverFailureException` (4010–4017), `InvalidInputException` (4024, 4025),
`MalformedPayloadException` (4016, 4041, 4042), `SerializerMisuseException`
(4040, 4043) and `UnprocessableJobException` (4020, 4023) are interfaces of
their codes.

## Upgrading from 5.x

The codes keep their numbers. A `catch` of a 5.x class keeps working: each
became an interface of the codes it carried. Four codes change family
(ADR-012, amendment): 4016, 4041 and 4042 are `Runtime` (were `Protocol`),
and 4025 is `Configuration` (was `Validation`).

| 5.x | 6.0.0 |
|---|---|
| `InvalidConfigurationException::invalidValue($field, $rule)` | `InvalidConfigurationException::blank($setting)`, `::negative($setting)`, `::notPositive($setting)`, `::belowOne($setting)`, `::sleepRangeInverted()` |
| `DriverFailureException::pushFailed()`, `popFailed()`, `acknowledgeFailed()`, `operationFailed()` | `PushFailedException::onQueue()`, `PopFailedException::onQueue()`, `AcknowledgeFailedException::forJob()`, `OperationFailedException::onQueue()` |
| `DriverFailureException::scriptFailed($operation, $queue, $error)`, `transactionFailed(...)` | `ScriptFailedException::errorReply(..., $redisError)`, `TransactionFailedException::aborted(..., $redisError)`; `$redisError` is data, not text |
| `MalformedPayloadException::inconsistentBatch()` | `InconsistentBatchException::countsDoNotAddUp()` |
| `MalformedPayloadException::decodeFailed($reason)` | a named constructor of `DecodeFailedException` per rule |
| `MalformedPayloadException::signatureMismatch()` | `SignatureMismatchException::missing()` or `::invalid()` |
| `UnprocessableJobException::handlerNotFound()`, `permanentFailure()` | `HandlerNotFoundException::forJobClass()`, `PermanentFailureException::ofJob()` |
| `InvalidInputException::invalidIdentifier()`, `invalidDispatchOption($field, $rule)` | `InvalidIdentifierException::notUuid()`, `InvalidDispatchOptionException::blank($option)` or `::negative($option)` |
| `SerializerMisuseException::encodeFailed()`, `weakSigningKey()` | `EncodeFailedException::ofJob()`, `WeakSigningKeyException::belowMinimum()` |

Code that read an identifier, a rule or Redis's text out of a message reads
the typed data instead.

## Conformance

This revision declares KaririCode Specification 4.11.0, ARFA 1.3 level 1 and ASVS 5.0 level 1 (`composer.json`, `extra.kariricode`). Its quality record is [QD-V4110-COMPLIANCE](docs/quality/QD-V4110-COMPLIANCE.md).

The records of earlier versions stay in [docs/quality](docs/quality), and [SECURITY.md](SECURITY.md) has the ASVS requirement map.

| Standard | Declared in `composer.json` |
|---|---|
| KaririCode Specification | 4.11.0 |
| ARFA | 1.3, level 1 |
| OWASP ASVS | 5.0, level 1 |
| Error codes | QU 4000–4099 |

## Compatibility

The 86 public types tagged `@api` are covered: within 6.x, a release does not remove or rename a type, a public method, a public property, a constant or an enum case, and does not change a signature in a way that breaks a caller (KaririCode Specification 4.11.0 §32.3). The 5 types tagged `@internal` are implementation: other packages do not use them, and they may change in any release. Message texts, performance and cache or serialized formats are not part of the promise.

6.4.0 makes three exceptions, to correct wrong results:

- `JobIdentifier` refuses a UUID with a line break after it ([ADR-015](docs/adr/ADR-015-monotonic-identifiers.md)).
- Three kinds of stored jobs are refused with `MalformedPayloadException` and go to the poison list: an envelope of `PhpJobSerializer` with a field missing or with an identifier that is no lowercase UUID, a payload in Redis that names another job than its record, and a job that throws while PHP restores it ([Payload security](#payload-security), [ADR-010](docs/adr/ADR-010-payload-integrity.md)).
- A `stop()` that comes while no run is in progress is kept for the next run, also after a run that ended by itself; it was lost before ([Workers](#workers), [ADR-006](docs/adr/ADR-006-worker-resilience.md)).

All other jobs that 6.3 stored are read as before, and workers of 6.3 and 6.4 can share a queue.

## Development

The tools come from
[KaririCode Devkit](https://github.com/KaririCode-PHP/devkit) (`kcode`), with
the configs committed at the root. Install once the release that
[ci.yml](.github/workflows/ci.yml) pins by version and SHA-256, then run the
commands below. `require-dev` holds only the optional integrations
(kariricode/async, kariricode/console, kariricode/eventloop,
psr/event-dispatcher), and there is no Docker or Makefile.

```bash
composer install     # the runtime dependencies, from composer.lock
kcode init           # the toolchain pinned in devkit.php, into .kcode/
composer check       # style, PHPStan, Psalm, complexity, the suites, mutation
composer security    # validate, audit of both locks, secret scan, the fail-closed tests
composer sbom        # CycloneDX 1.5 to sbom.cdx.json
composer perf-cachegrind  # the queue-dispatch lane against its baseline (Valgrind; ADR-020)
```

## Documentation

- [SPEC-001](docs/spec/SPEC-001-queue-component.md): the normative behaviour.
- [ADRs](docs/adr/): the decisions behind it.
- [QD-V4110-COMPLIANCE: kariricode/queue 6.4.2](docs/quality/QD-V4110-COMPLIANCE.md)
- [QD-V480-COMPLIANCE: kariricode/queue](docs/quality/QD-V480-COMPLIANCE.md)
- [QD-V460-COMPLIANCE: kariricode/queue](docs/quality/QD-V460-COMPLIANCE.md)
- [Quality report](docs/quality/QD-V433-COMPLIANCE.md): the gates and their numbers.
- [CHANGELOG](CHANGELOG.md), [SECURITY](SECURITY.md), [CONTRIBUTING](CONTRIBUTING.md).

## Security

Report a vulnerability privately, as [SECURITY.md](SECURITY.md) describes;
please do not open a public issue.

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md) for the setup and the code rules.
Questions and bug reports go to
[GitHub issues](https://github.com/KaririCode-PHP/queue/issues); pull requests
must pass `composer check`.

## Changelog

See [CHANGELOG.md](CHANGELOG.md).

## License

[MIT](https://github.com/KaririCode-PHP/devkit/blob/main/LICENSE) © Walmir Silva / KaririCode Framework
