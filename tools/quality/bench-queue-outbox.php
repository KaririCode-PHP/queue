#!/usr/bin/env php
<?php

declare(strict_types=1);

use KaririCode\ORM\Contract\DomainEvent;
use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\Outbox\{OutboxDelivery, OutboxRelay, OutboxWriter};
use KaririCode\Queue\Core\Driver\{RedisDriver, RedisDriverOptions};
use KaririCode\Queue\Core\JobQueue;
use KaririCode\Queue\Core\Serializer\JsonJobSerializer;
use KaririCode\Queue\Core\Worker\{FiberContext, FiberQueueWorker};
use KaririCode\Queue\Integration\{OutboxConsumer, OutboxJob, OutboxPublisher};
use KaririCode\Queue\ValueObject\{DispatchOptions, QueueConfiguration, QueueTelemetry};

require_once __DIR__ . '/bench-queue-common.php';
check(getenv('QUEUE_OUTBOX_LAB') === '1', 'Use a disposable Postgres database and local Redis. Set QUEUE_OUTBOX_LAB=1.');
check(extension_loaded('pdo_pgsql') && extension_loaded('pcntl') && extension_loaded('posix'), 'extensions');
$source = getenv('ORM_SRC');
if ($source) {
    $loader = require dirname(__DIR__, 2) . '/vendor/autoload.php';
    $loader->setPsr4('KaririCode\\ORM\\', $source);
}
check(class_exists(OutboxRelay::class), 'Install the ORM or point ORM_SRC to its src directory');
require_once __DIR__ . '/bench-queue-inbox.php';

final readonly class PaymentRecorded implements DomainEvent
{
    public function __construct(
        public string $eventId,
        public string $eventType,
        public DateTimeImmutable $occurredAt,
        public string $tenantId,
        public string $correlationId,
    ) {}
}

function pgLab(string $schema): PDO
{
    $db = new PDO('pgsql:dbname=' . (getenv('PGDATABASE') ?: 'postgres'), options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec("SET search_path TO $schema");
    $db->exec("SET statement_timeout TO '5s'");
    return $db;
}

function connectionLab(string $schema): Connection
{
    return new Connection(static fn() => pgLab($schema));
}

function stageLab(string $schema, string $id, bool $rollback = false): void
{
    $db = connectionLab($schema);
    $event = new PaymentRecorded($id, 'payment.recorded', new DateTimeImmutable(), 'shop', 'trace-' . $id);
    $db->beginTransaction();
    $db->execute('INSERT INTO payments(id) VALUES (:id)', ['id' => $id]);
    (new OutboxWriter())->writeAll($db, [$event]);
    if ($rollback) {
        $db->rollBack();
    } else {
        $db->commit();
    }
}

function transportLab(string $prefix): RedisDriver
{
    return new RedisDriver(broker(), new JsonJobSerializer([OutboxJob::class]), new RedisDriverOptions(prefix: $prefix, leaseSeconds: 2));
}

function publisherLab(string $prefix): OutboxPublisher
{
    return new OutboxPublisher(transportLab($prefix), ['payment.recorded' => new DispatchOptions(queue: 'ledger', maxRetries: 0)]);
}

function consumeLab(string $schema, string $prefix, int $count, bool $rollback = false): void
{
    $db = pgLab($schema);
    $context = new FiberContext();
    $effect = static function (OutboxJob $event) use ($db, $context, &$rollback): void {
        check($context->capture() === $event->context(), 'cross-tenant state');
        // Deliberately no unique constraint on the effect. Only the Inbox suppresses duplicates.
        $db->prepare('INSERT INTO ledger(id) VALUES (?)')->execute([$event->eventId]);
        if ($rollback) {
            $rollback = false;
            throw new RuntimeException('simulate a failed projection before commit');
        }
    };
    $cfg = new QueueConfiguration(name: 'ledger', multiTenant: true);
    $queue = new JobQueue(transportLab($prefix), $cfg, new QueueTelemetry(propagator: $context, context: $context));
    $queue->registerHandler(OutboxJob::class, new OutboxConsumer(new SqlInbox($db), 'ledger', ['payment.recorded' => $effect]));
    check($queue->driver->size('ledger') === $count, 'missing publication');
    if ($rollback) {
        $probe = new FiberQueueWorker($queue, $cfg);
        $probe->run(1);
        check($probe->failedCount === 1 && !$rollback, 'rollback window missed');
        check((int) $db->query('SELECT (SELECT count(*) FROM inbox)+(SELECT count(*) FROM ledger)')->fetchColumn() === 0, 'partial effect');
        $failed = $queue->driver->failed('ledger');
        check(count($failed) === 1 && $queue->driver->retryFailed('ledger', $failed[0]->id->value), 'replay');
    }
    $worker = new FiberQueueWorker($queue, $cfg);
    $worker->run($count);
    check($worker->processedCount === $count && !$worker->failedCount && $queue->status()->total === 0, 'failed delivery');
}

function crashLab(string $schema, string $prefix, string $id, bool $after): array
{
    stageLab($schema, $id);
    [$pid, $pipe] = spawnTest(static function ($pipe) use ($schema, $prefix, $after) {
        $publisher = publisherLab($prefix);
        (new OutboxRelay(connectionLab($schema)))->poll(static function (...$event) use ($publisher, $pipe, $after): void {
            if ($after) {
                $publisher->publish(...$event);
            }
            fwrite($pipe, "locked\n");
            sleep(15);
            throw new LogicException('SIGKILL did not arrive');
        });
        throw new LogicException('crash window missed');
    });
    try {
        check(fgets($pipe) === "locked\n", 'worker barrier');
        $other = new OutboxRelay(connectionLab($schema));
        $publish = publisherLab($prefix)->publish(...);
        check($other->poll($publish) === OutboxDelivery::Idle, 'locked row leaked');
        check(transportLab($prefix)->size('ledger') === (int) $after, 'incorrect fault window');
    } finally {
        check(posix_kill($pid, SIGKILL), 'kill');
        check(pcntl_waitpid($pid, $status) === $pid && pcntl_wifsignaled($status) && pcntl_wtermsig($status) === SIGKILL, 'signal');
        fclose($pipe);
    }
    $db = pgLab($schema);
    $statement = $db->prepare("SELECT count(*) FROM orm_outbox WHERE event_id=? AND delivery_state='pending' AND attempts=0");
    $statement->execute([$id]);
    check((int) $statement->fetchColumn() === 1, 'SQL rollback');
    $timeout = hrtime(true) + 5_000_000_000;
    do {
        $outcome = $other->poll($publish);
        if ($outcome !== OutboxDelivery::Idle) {
            break;
        }
        usleep(1000);
    } while (hrtime(true) < $timeout);
    check($outcome === OutboxDelivery::Published && $other->poll($publish) === OutboxDelivery::Idle, 'relay recovery');
    $pending = transportLab($prefix)->peek('ledger');
    $ids = array_map(static fn($entry) => $entry->id->value, $pending);
    check(count(array_unique($ids)) === 1 + (int) $after, 'transport identities');
    consumeLab($schema, $prefix, count($ids));
    $statement = $db->prepare('SELECT count(*) FROM ledger WHERE id=?');
    $statement->execute([$id]);
    check((int) $statement->fetchColumn() === 1, 'effect missing or repeated');
    return ['event' => $id, 'jobs' => $ids, 'effects' => 1, 'signal' => 9, 'skipLocked' => true];
}

function outboxLab(string $schema, string $prefix): array
{
    $db = pgLab($schema);
    $db->exec('CREATE TABLE payments(id text PRIMARY KEY);
        CREATE TABLE orm_outbox(event_id text PRIMARY KEY, event_type text NOT NULL, payload jsonb NOT NULL,
          occurred_at timestamp NOT NULL, delivery_state text NOT NULL DEFAULT \'pending\',
          attempts integer NOT NULL DEFAULT 0, available_at bigint NOT NULL DEFAULT 0);
        CREATE INDEX orm_outbox_due ON orm_outbox(delivery_state,available_at,occurred_at,event_id);
        CREATE TABLE inbox(tenant_id text, consumer text, operation text, business_id text,
          PRIMARY KEY(tenant_id,consumer,operation,business_id));
        CREATE TABLE ledger(id text NOT NULL)');
    stageLab($schema, 'rolled-back', true);
    check((int) $db->query('SELECT (SELECT count(*) FROM payments)+(SELECT count(*) FROM orm_outbox)')->fetchColumn() === 0, 'dual write');
    stageLab($schema, 'retry');
    $bad = $prefix . '{ledger}:ready';
    broker()->set($bad, 'wrong type');
    $relay = new OutboxRelay(connectionLab($schema), maxAttempts: 2);
    $publish = publisherLab($prefix)->publish(...);
    check($relay->poll($publish) === OutboxDelivery::Retry, 'broker error hidden');
    check((int) $db->query("SELECT count(*) FROM orm_outbox WHERE delivery_state='pending' AND attempts=1 AND available_at>0")->fetchColumn() === 1, 'retry metadata');
    broker()->del($bad);
    $db->exec('UPDATE orm_outbox SET available_at=0');
    check($relay->poll($publish) === OutboxDelivery::Published, 'retry failed');
    consumeLab($schema, $prefix, 1, rollback: true);
    stageLab($schema, 'dead');
    $unknown = new OutboxPublisher(transportLab($prefix), ['refund' => new DispatchOptions(queue: 'refunds')]);
    check((new OutboxRelay(connectionLab($schema), maxAttempts: 1))->poll($unknown->publish(...)) === OutboxDelivery::Dead, 'unrouted');
    check(transportLab($prefix)->size('ledger') === 0, 'unrouted job leaked');
    unset($db, $relay, $publish, $unknown);
    echo json_encode(['controls' => ['sourceRollback', 'retryOnWrongType', 'consumerRollback', 'dlqReplay', 'unroutedDead']]), "\n";
    $counts = ['before' => 0, 'after' => 0];
    for ($i = 0; $i <= 12; ++$i) {
        foreach ($i % 2 ? ['before','after'] : ['after','before'] as $window) {
            $row = crashLab($schema, $prefix, "$window-$i", $window === 'after');
            echo json_encode(['warmup' => !$i, 'window' => $window] + $row, JSON_THROW_ON_ERROR), "\n";
            if ($i) {
                $counts[$window] += count($row['jobs']);
            }
        }
    }
    $db = pgLab($schema);
    $state = $db->query("SELECT (SELECT count(*) FROM payments) payments,
        (SELECT count(*) FROM orm_outbox WHERE delivery_state='published') published,
        (SELECT count(*) FROM orm_outbox WHERE delivery_state='dead') dead,
        (SELECT count(*) FROM inbox) receipts, count(*) effects, count(DISTINCT id) unique_effects FROM ledger")->fetch(PDO::FETCH_ASSOC);
    check(array_map('intval', array_values($state)) === [28,27,1,27,27,27], 'final accounting');
    return ['measuredJobs' => $counts, 'measuredEffects' => 24, 'includingWarmupAndControls' => $state];
}

$schema = 'queue_orm_' . bin2hex(random_bytes(8));
$db = pgLab($schema);
echo json_encode(['php'=>PHP_VERSION, 'memory'=>ini_get('memory_limit'), 'opcache'=>ini_get('opcache.enable_cli'),
    'pgsql'=>$db->getAttribute(PDO::ATTR_SERVER_VERSION), 'redis'=>broker()->info('server')['redis_version'],
    'extensions'=>get_loaded_extensions()], JSON_THROW_ON_ERROR), "\n";
$db->exec("CREATE SCHEMA $schema");
unset($db);
try {
    echo json_encode(isolatedKeys(static fn($prefix) => outboxLab($schema, $prefix)), JSON_THROW_ON_ERROR), "\n";
} finally {
    pgLab($schema)->exec("DROP SCHEMA $schema CASCADE");
}
