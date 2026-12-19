<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Integration;

use KaririCode\Queue\Contract\QueueDriver;
use KaririCode\Queue\Core\Driver\PostgresDriver;
use KaririCode\Queue\Core\Driver\PostgresDriverOptions;
use KaririCode\Queue\Core\Driver\PostgresSession;
use KaririCode\Queue\Core\JobQueue;
use KaririCode\Queue\Enum\DriverCapability;
use KaririCode\Queue\Exception\InvalidConfigurationException;
use KaririCode\Queue\Exception\OperationFailedException;
use KaririCode\Queue\Exception\PopFailedException;
use KaririCode\Queue\Integration\OutboxPublisher;
use KaririCode\Queue\Tests\Fixture\SampleJob;
use KaririCode\Queue\Tests\Unit\Core\Driver\QueueInspectorContractTestCase;
use KaririCode\Queue\ValueObject\DispatchOptions;
use Pdo\Pgsql;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

#[CoversClass(PostgresDriver::class)]
#[CoversClass(PostgresSession::class)]
#[CoversClass(PostgresDriverOptions::class)]
final class PostgresDriverTest extends QueueInspectorContractTestCase
{
    private Pgsql $db;
    private string $schema;

    protected function setUp(): void
    {
        if (getenv('QUEUE_TEST_PG') !== '1') {
            self::markTestSkipped('Set QUEUE_TEST_PG=1 with disposable PostgreSQL and libpq PG* settings.');
        }
        $this->schema = 'kc_test_' . bin2hex(random_bytes(10));
        $this->db = $this->connect();
        $this->db->exec('CREATE SCHEMA ' . $this->schema);
        $this->db->exec((string) file_get_contents(__DIR__ . '/../../resources/postgresql.sql'));
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            $this->db->exec('DROP SCHEMA ' . $this->schema . ' CASCADE');
        }
    }

    private function connect(): Pgsql
    {
        $db = Pgsql::connect('pgsql:dbname=' . (getenv('PGDATABASE') ?: 'postgres'));
        $db->exec('SET search_path TO ' . $this->schema);
        $db->exec("SET statement_timeout TO '3s'");
        return $db;
    }

    protected function newDriver(): QueueDriver
    {
        return new PostgresDriver($this->db);
    }

    #[Test]
    public function aLockedHeadDoesNotBlockAnotherConnection(): void
    {
        $driver = new PostgresDriver($this->db);
        self::assertSame('postgresql', $driver->name);
        foreach (DriverCapability::cases() as $capability) {
            self::assertTrue($driver->supports($capability));
        }
        $queue = new JobQueue($driver);
        $first = $queue->dispatch(new SampleJob('1'));
        $second = $queue->dispatch(new SampleJob('2'));
        $locker = $this->connect();
        $locker->beginTransaction();
        $locker->query('SELECT job_id FROM kc_queue_jobs ORDER BY position LIMIT 1 FOR UPDATE');
        self::assertSame($second->id->value, $driver->pop('default')?->id->value);
        self::assertNull($driver->pop('default'));
        $locker->rollBack();
        self::assertSame($first->id->value, $driver->pop('default', 1)?->id->value);
        $listeners = $this->db->query('SELECT pg_listening_channels()');
        self::assertNotFalse($listeners);
        self::assertSame([], $listeners->fetchAll());
    }

    #[Test]
    public function everyMutationRejectsAStaleDelivery(): void
    {
        $driver = new PostgresDriver($this->db);
        $queue = new JobQueue($driver);
        $batch = $queue->dispatchBatch([new SampleJob()]);
        $old = $driver->pop('default');
        self::assertNotNull($old);
        self::assertNull($driver->find('default', $old->id->value)?->leaseReceipt);
        $this->expire();
        try {
            $driver->renew('default', $old);
            self::fail('revived expired lease');
        } catch (OperationFailedException $failure) {
            self::assertSame('STALE_LEASE', $failure->reason);
        }
        $current = $driver->pop('default');
        self::assertNotNull($current);
        self::assertNotSame($old->leaseReceipt, $current->leaseReceipt);
        self::assertSame(1, $current->attempts);
        foreach ([
            fn() => $driver->acknowledge('default', $old),
            fn() => $driver->fail('default', $old, 'late'),
            fn() => $driver->renew('default', $old),
            fn() => $driver->release('default', $old),
            fn() => $driver->push('default', $old),
            fn() => $driver->pushBatch('default', [$old]),
        ] as $attempt) {
            try {
                $attempt();
                self::fail('accepted stale mutation');
            } catch (OperationFailedException $failure) {
                self::assertSame('STALE_LEASE', $failure->reason);
            }
        }
        self::assertSame(1, $queue->batch($batch->id)?->pending);
        self::assertSame(1, $queue->status()->processing);
        $driver->renew('default', $current);
        $driver->release('default', $current);
        $next = $driver->pop('default');
        self::assertNotNull($next);
        self::assertSame(1, $next->attempts);
        $driver->fail('default', $next, 'terminal');
        $driver->fail('default', $next, 'again');
        self::assertCount(1, $driver->failed('default'));
        $after = $driver->batch('default', $batch->id);
        self::assertNotNull($after);
        self::assertSame(1, $after->failed);
    }

    private function expire(): void
    {
        $this->db->exec("UPDATE kc_queue_jobs SET available_at=clock_timestamp()-interval '1 second' WHERE state='reserved'");
    }

    #[Test]
    public function exhaustedCrashBudgetEndsInDeadLetters(): void
    {
        $driver = new PostgresDriver($this->db);
        (new JobQueue($driver))->dispatch(new SampleJob(), new DispatchOptions(maxRetries: 0));
        self::assertNotNull($driver->pop('default'));
        $this->expire();
        self::assertNull($driver->pop('default'));
        self::assertSame(1, $driver->failed('default')[0]->attempts);
        self::assertNull($driver->failed('default')[0]->leaseReceipt);
    }

    #[Test]
    public function duplicateInputRollsBackTheEntireBatch(): void
    {
        $driver = new PostgresDriver($this->db);
        $batch = (new JobQueue($driver))->dispatchBatch([new SampleJob()]);
        $one = $batch->envelopes[0];
        $driver->pushBatch('q', []);
        try {
            $driver->pushBatch('q', [$one, $one]);
            self::fail('duplicate accepted');
        } catch (OperationFailedException $error) {
            self::assertInstanceOf(\PDOException::class, $error->getPrevious());
        }
        self::assertNull($driver->batch('q', $batch->id));
        self::assertSame(0, $driver->size('q'));
        self::assertFalse($this->db->inTransaction());
        $driver->push('q', $one);
        self::assertSame(1, $driver->size('q'));
    }

    #[Test]
    public function counterFailureRollsBackAcknowledgement(): void
    {
        $driver = new PostgresDriver($this->db);
        (new JobQueue($driver))->dispatchBatch([new SampleJob()]);
        $job = $driver->pop('default');
        self::assertNotNull($job);
        $this->db->exec('DELETE FROM kc_queue_batches');
        try {
            $driver->acknowledge('default', $job);
            self::fail('missing batch was silently accepted');
        } catch (OperationFailedException $error) {
            self::assertSame('batch', $error->operation);
        }
        self::assertFalse($this->db->inTransaction());
        self::assertSame(1, $driver->status('default')->processing);
        $driver->renew('default', $job);
    }

    #[Test]
    public function rejectsTruncatedQueueAndJobIdentifiers(): void
    {
        $driver = new PostgresDriver($this->db);
        $job = (new JobQueue($driver))->dispatch(new SampleJob());
        foreach ([
            fn() => $driver->flush("default\0other"),
            fn() => $driver->remove('default', $job->id->value . "\0other"),
            fn() => $driver->move($job->id->value, 'default', "other\0queue"),
        ] as $operation) {
            try {
                $operation();
                self::fail('truncated text');
            } catch (InvalidConfigurationException $error) {
                self::assertSame('parameter', $error->setting);
            }
        }
        self::assertSame(1, $driver->size('default'));
    }

    #[Test]
    public function neverCommitsAnApplicationTransaction(): void
    {
        $driver = new PostgresDriver($this->db);
        $this->db->beginTransaction();
        try {
            $driver->pop('q');
            self::fail('borrowed caller transaction');
        } catch (InvalidConfigurationException $error) {
            self::assertSame('connection', $error->setting);
        }
        self::assertTrue($this->db->inTransaction());
        $this->db->rollBack();
    }

    #[Test]
    public function corruptPayloadIsQuarantinedAndCountedOnce(): void
    {
        $driver = new PostgresDriver($this->db);
        $queue = new JobQueue($driver);
        $batch = $queue->dispatchBatch([new SampleJob()]);
        $this->db->exec("UPDATE kc_queue_jobs SET payload='!!!'");
        self::assertSame([], $driver->peek('default'));
        try {
            $driver->pop('default');
            self::fail('invalid data reached worker');
        } catch (PopFailedException $error) {
            self::assertSame('default', $error->queueName);
        }
        self::assertSame(1, $queue->batch($batch->id)?->failed);
        self::assertSame(1, $queue->status()->failed);
        self::assertNull($driver->pop('default'));
        self::assertSame([], $driver->failed('default'));
    }

    #[Test]
    public function flushPreservesFailedJobsAndBatchProgress(): void
    {
        $driver = new PostgresDriver($this->db);
        $queue = new JobQueue($driver);
        $batch = $queue->dispatchBatch([new SampleJob(),new SampleJob(),new SampleJob()]);
        $one = $driver->pop('default');
        self::assertNotNull($one);
        $driver->fail('default', $one, 'failure');
        self::assertNotNull($driver->pop('default'));
        self::assertSame(1, $driver->flush('default'));
        self::assertSame(1, $driver->status('default')->total);
        self::assertSame(2, $queue->batch($batch->id)?->pending);
    }

    #[Test]
    public function settingsMustFitPositivePostgresAndNotifyArguments(): void
    {
        foreach ([[0, 1], [1, 0], [2_147_483_648, 5], [300, 2_147_483_648]] as [$lease, $wait]) {
            try {
                new PostgresDriverOptions(leaseSeconds: $lease, recheckMs: $wait);
                self::fail('invalid option');
            } catch (InvalidConfigurationException $error) {
                self::assertSame(4001, $error->getCode());
            }
        }
    }

    #[Test]
    public function ormPublisherCanUseADedicatedPostgresDestination(): void
    {
        $driver = new PostgresDriver($this->db, options: new PostgresDriverOptions(heartbeat: true));
        $publisher = new OutboxPublisher($driver, ['paid' => new DispatchOptions(queue: 'ledger')]);
        $publisher->publish('e1', 'paid', '{"eventId":"e1","eventType":"paid","tenantId":"t","correlationId":"c"}');
        $job = $driver->pop('ledger');
        self::assertNotNull($job);
        self::assertSame(['tenant_id' => 't', 'correlation_id' => 'c'], $job->context);
        $driver->heartbeat('ledger', $job);
        $driver->acknowledge('ledger', $job);
        self::assertSame(0, $driver->status('ledger')->total);
    }
}
