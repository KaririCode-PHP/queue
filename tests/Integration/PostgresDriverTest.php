<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Integration;

use KaririCode\Queue\Contract\QueueDriver;
use KaririCode\Queue\Core\Driver\PostgresDriver;
use KaririCode\Queue\Core\Driver\PostgresDriverOptions;
use KaririCode\Queue\Core\Driver\PostgresSession;
use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Core\JobQueue;
use KaririCode\Queue\Enum\DriverCapability;
use KaririCode\Queue\Exception\InvalidConfigurationException;
use KaririCode\Queue\Exception\OperationFailedException;
use KaririCode\Queue\Exception\PopFailedException;
use KaririCode\Queue\Integration\OutboxPublisher;
use KaririCode\Queue\Tests\Fixture\SampleJob;
use KaririCode\Queue\Tests\Fixture\ScriptedHandler;
use KaririCode\Queue\Tests\Unit\Core\Driver\QueueInspectorContractTestCase;
use KaririCode\Queue\ValueObject\DispatchOptions;
use Pdo\Pgsql;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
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
    #[Group('fail-closed')]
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
    #[Group('fail-closed')]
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
    #[Group('fail-closed')]
    public function anApplicationTransactionThatHasFailedIsRefusedToo(): void
    {
        $driver = new PostgresDriver($this->db);
        $this->db->beginTransaction();

        try {
            $this->db->exec('SELECT 1/0');
            self::fail('the statement ran');
        } catch (\PDOException $error) {
            self::assertSame('22012', $error->getCode());
        }

        $this->expectException(InvalidConfigurationException::class);
        $driver->pop('q');
    }

    /** PDO says that a lost session is in a transaction, which sent the operator after the wrong fault. */
    #[Test]
    #[Group('fail-closed')]
    public function everyCallAfterALostSessionNamesTheLoss(): void
    {
        $lost = $this->connect();
        $driver = new PostgresDriver($lost);
        $process = $lost->query('SELECT pg_backend_pid()');
        self::assertInstanceOf(\PDOStatement::class, $process);
        $this->db->exec('SELECT pg_terminate_backend(' . (int) $process->fetchColumn() . ')');

        foreach (['pop', 'pop', 'size', 'status', 'pop'] as $call) {
            try {
                $driver->{$call}('q');
                self::fail($call . '() did not fail');
            } catch (OperationFailedException $error) {
                $cause = $error->getPrevious();
                self::assertInstanceOf(\PDOException::class, $cause);
                self::assertMatchesRegularExpression('/terminating connection|no connection|closed the connection/', $cause->getMessage(), $call);
            }
        }
    }

    #[Test]
    #[Group('fail-closed')]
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
        $defaults = new PostgresDriverOptions();
        self::assertSame([300, false, 250], [$defaults->leaseSeconds, $defaults->heartbeat, $defaults->recheckMs]);
        foreach ([1, 2_147_483_647] as $boundary) {
            $options = new PostgresDriverOptions(leaseSeconds: $boundary, recheckMs: $boundary);
            self::assertSame([$boundary, $boundary], [$options->leaseSeconds, $options->recheckMs]);
        }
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

    #[Test]
    public function leasesAndRetryBudgetHaveExactBoundaries(): void
    {
        $driver = new PostgresDriver($this->db);
        $queue = new JobQueue($driver);
        $queue->dispatch(new SampleJob(), new DispatchOptions(maxRetries: 1));
        $first = $driver->pop('default');
        self::assertNotNull($first);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/D', (string) $first->leaseReceipt);
        $this->expire();
        $last = $driver->pop('default');
        self::assertNotNull($last);
        self::assertSame(1, $last->attempts);
        self::assertSame(0, $driver->status('default')->failed);
        $this->expire();
        self::assertNull($driver->pop('default'));
        self::assertSame(2, $driver->failed('default')[0]->attempts);
        self::assertSame(1, $driver->status('default')->total);
    }

    #[Test]
    public function heartbeatExtendsOnlyWhenDueAndRearmsAfterRenewal(): void
    {
        $driver = new PostgresDriver($this->db, options: new PostgresDriverOptions(leaseSeconds: 1, heartbeat: true));
        (new JobQueue($driver))->dispatch(new SampleJob());
        $job = $driver->pop('default');
        self::assertNotNull($job);
        $reserved = $this->deadline();
        $driver->heartbeat('default', $job);
        self::assertSame($reserved, $this->deadline());
        usleep(400_000);
        $driver->heartbeat('default', $job);
        $renewed = $this->deadline();
        self::assertGreaterThan($reserved, $renewed);
        $driver->heartbeat('default', $job);
        self::assertSame($renewed, $this->deadline());
    }

    private function deadline(): string
    {
        $statement = $this->db->query('SELECT available_at FROM kc_queue_jobs');
        self::assertNotFalse($statement);
        $value = $statement->fetchColumn();
        self::assertIsString($value);
        return $value;
    }

    #[Test]
    public function aDeferredCommitFailureDoesNotFinishTheBatch(): void
    {
        $driver = new PostgresDriver($this->db);
        $queue = new JobQueue($driver);
        $handler = new ScriptedHandler();
        $queue->registerHandler(SampleJob::class, $handler);
        $batch = $queue->dispatchBatch([new SampleJob()]);
        $this->db->exec('CREATE TABLE hold_ack (q text, id text, FOREIGN KEY(q,id)
            REFERENCES kc_queue_jobs(queue_name,job_id) DEFERRABLE INITIALLY DEFERRED)');
        $this->db->exec('INSERT INTO hold_ack SELECT queue_name,job_id FROM kc_queue_jobs');
        $result = $queue->processNext();
        self::assertNotNull($result);
        self::assertTrue($result->handlerSucceeded);
        self::assertFalse($result->success);
        self::assertSame('ack_uncertain', $result->ackStatus);
        self::assertInstanceOf(OperationFailedException::class, $result->exception);
        self::assertSame('23503', $result->exception->getPrevious()?->getCode());
        self::assertFalse($this->db->inTransaction());
        self::assertSame(1, $queue->status()->processing);
        self::assertSame(1, $queue->batch($batch->id)?->pending);
        $this->db->exec('DROP TABLE hold_ack');
        $this->expire();
        self::assertSame('ack_confirmed', $queue->processNext()?->ackStatus);
        self::assertSame(2, $handler->calls);
        self::assertSame(1, $queue->batch($batch->id)->completed);
        self::assertSame(0, $queue->status()->total);
    }

    #[Test]
    public function nonBlockingClaimNeverInstallsAListener(): void
    {
        $session = new PostgresSession($this->db, 10);
        $calls = 0;
        $result = $session->wait('orders', 0, function () use (&$calls): array {
            ++$calls;
            $statement = $this->db->query('SELECT pg_listening_channels()');
            self::assertNotFalse($statement);
            self::assertSame([], $statement->fetchAll());
            return ['found'];
        });
        self::assertSame(['found'], $result);
        self::assertSame(1, $calls);
    }

    #[Test]
    public function notificationWaitIsBoundedByTheRemainingClaimBudget(): void
    {
        // Observe the timeout passed to libpq without blocking the suite for two minutes.
        $db = $this->createMock(Pgsql::class);
        $db->expects(self::once())->method('getNotify')->with(
            \PDO::FETCH_ASSOC,
            self::logicalAnd(self::greaterThan(119_000), self::lessThanOrEqual(120_000)),
        )->willReturn(false);
        $session = new PostgresSession($db, 180_000);
        $calls = 0;
        $result = $session->wait('orders', 120, static function () use (&$calls): ?array {
            return ++$calls === 1 ? null : ['found'];
        });
        self::assertSame(['found'], $result);
    }

    #[Test]
    public function waitSubscribesBeforeTheFirstClaimAndRechecksWithoutANotification(): void
    {
        $session = new PostgresSession($this->db, 10);
        $calls = 0;
        $result = $session->wait('orders', 1, function () use (&$calls): ?array {
            $statement = $this->db->query('SELECT pg_listening_channels()');
            self::assertNotFalse($statement);
            self::assertCount(1, $statement->fetchAll());
            return ++$calls === 1 ? null : ['found'];
        });
        self::assertSame(['found'], $result);
        self::assertSame(2, $calls);
        $statement = $this->db->query('SELECT pg_listening_channels()');
        self::assertNotFalse($statement);
        self::assertSame([], $statement->fetchAll());
    }

    #[Test]
    public function allPathsMakingWorkAvailableWakeTheWaitingSession(): void
    {
        $listener = $this->connect();
        $queueName = $this->schema;
        $channel = 'kcq_' . substr(hash('sha256', $queueName), 0, 48);
        $listener->exec('LISTEN ' . $channel);
        $driver = new PostgresDriver($this->db);
        $queue = new JobQueue($driver);
        $driver->pushBatch($queueName, []);
        self::assertFalse($listener->getNotify(\PDO::FETCH_ASSOC, 10));
        $queue->dispatch(new SampleJob(), new DispatchOptions(queue: $queueName));
        $this->expectWake($listener, $channel);
        $first = $driver->pop($queueName);
        self::assertNotNull($first);
        $driver->release($queueName, $first);
        $this->expectWake($listener, $channel);
        $second = $driver->pop($queueName);
        self::assertNotNull($second);
        $driver->push($queueName, $second->withAttemptIncremented());
        $this->expectWake($listener, $channel);
        $retry = $driver->pop($queueName);
        self::assertNotNull($retry);
        self::assertSame(1, $retry->attempts);
        self::assertNotSame($second->leaseReceipt, $retry->leaseReceipt);
        $driver->fail($queueName, $retry, 'terminal');
        self::assertFalse($listener->getNotify(\PDO::FETCH_ASSOC, 10));
        self::assertTrue($driver->retryFailed($queueName, $retry->id->value));
        $this->expectWake($listener, $channel);
        $other = $queue->dispatch(new SampleJob());
        self::assertTrue($driver->move($other->id->value, 'default', $queueName));
        $this->expectWake($listener, $channel);
        self::assertSame(2, $driver->size($queueName));
    }

    private function expectWake(Pgsql $listener, string $channel): void
    {
        $notice = $listener->getNotify(\PDO::FETCH_ASSOC, 500);
        self::assertIsArray($notice);
        self::assertSame($channel, $notice['message']);
        self::assertSame('', $notice['payload'] ?? '');
    }

    #[Test]
    public function replayAndRemovalRollBackIfBatchHistoryIsMissing(): void
    {
        $driver = new PostgresDriver($this->db);
        $batch = (new JobQueue($driver))->dispatchBatch([new SampleJob(), new SampleJob()]);
        $first = $driver->pop('default');
        self::assertNotNull($first);
        $driver->fail('default', $first, 'failed');
        $waiting = $batch->envelopes[1]->id->value;
        $this->db->exec('DELETE FROM kc_queue_batches');
        foreach ([
            fn() => $driver->retryFailed('default', $first->id->value),
            fn() => $driver->remove('default', $waiting),
        ] as $op) {
            try {
                $op();
                self::fail('missing batch history');
            } catch (OperationFailedException $e) {
                self::assertSame('batch', $e->operation);
            }
            self::assertFalse($this->db->inTransaction());
            self::assertSame($first->id->value, $driver->failed('default')[0]->id->value);
            self::assertSame([$waiting], array_map(static fn(JobEnvelope $job): string => $job->id->value, $driver->peek('default')));
        }
    }

    #[Test]
    public function aValidReceiptDoesNotAuthorizeChangingTheBatch(): void
    {
        $driver = new PostgresDriver($this->db);
        $batch = (new JobQueue($driver))->dispatchBatch([new SampleJob()]);
        $job = $driver->pop('default');
        self::assertNotNull($job);
        $other = new JobEnvelope(job: $job->job, id: $job->id, createdAt: $job->createdAt, batchId: 'other', leaseReceipt: $job->leaseReceipt);
        try {
            $driver->acknowledge('default', $other);
            self::fail('wrong batch');
        } catch (OperationFailedException $error) {
            self::assertSame('STALE_LEASE', $error->reason);
        }
        self::assertSame(1, $driver->status('default')->processing);
        $driver->acknowledge('default', $job);
        $driver->acknowledge('default', $job);
        $driver->fail('default', $job, 'late');
        self::assertSame(1, $driver->batch('default', $batch->id)?->completed);
        self::assertSame(0, $driver->status('default')->total);
        $this->expectException(OperationFailedException::class);
        $driver->release('default', $job);
    }

    #[Test]
    #[Group('fail-closed')]
    public function aSubstitutedPayloadIsQuarantinedBeforeDelivery(): void
    {
        $driver = new PostgresDriver($this->db);
        $queue = new JobQueue($driver);
        $original = $queue->dispatch(new SampleJob('original'));
        $next = $queue->dispatch(new SampleJob('other'));
        $this->db->prepare('UPDATE kc_queue_jobs SET payload=(SELECT payload FROM kc_queue_jobs WHERE job_id=?) WHERE job_id=?')
            ->execute([$next->id->value, $original->id->value]);
        try {
            $driver->pop('default');
            self::fail('wrong job delivered');
        } catch (PopFailedException $e) {
            self::assertSame('default', $e->queueName);
        }
        self::assertSame(1, $queue->status()->failed);
        self::assertSame($next->id->value, $driver->pop('default')?->id->value);
    }

    #[Test]
    public function dedicatedSessionUsesNativeParametersAndExceptions(): void
    {
        $this->db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_SILENT);
        $this->db->setAttribute(\PDO::ATTR_EMULATE_PREPARES, true);
        $this->db->setAttribute(\PDO::ATTR_STRINGIFY_FETCHES, false);
        $session = new PostgresSession($this->db, 10);
        self::assertSame(\PDO::ERRMODE_EXCEPTION, $this->db->getAttribute(\PDO::ATTR_ERRMODE));
        self::assertFalse((bool) $this->db->getAttribute(\PDO::ATTR_EMULATE_PREPARES));
        self::assertSame([['n' => '42', 'absent' => null]], $session->rows('SELECT 42 AS n, NULL AS absent', []));
        $seen = [];
        $session->run('q', function () use (&$seen): void {
            $seen[] = $this->db->inTransaction();
        });
        self::assertSame([false], $seen);
    }

    #[Test]
    #[Group('fail-closed')]
    public function malformedBatchMetadataCannotReachAHandler(): void
    {
        $driver = new PostgresDriver($this->db);
        (new JobQueue($driver))->dispatchBatch([new SampleJob()]);
        $this->db->exec('UPDATE kc_queue_jobs SET batch_id=NULL');
        $this->expectException(PopFailedException::class);
        $driver->pop('default');
    }

    #[Test]
    public function notificationFailureRollsBackInsertionAndMovement(): void
    {
        $driver = new PostgresDriver($this->db);
        $queue = new JobQueue($driver);
        $batch = $queue->dispatchBatch([new SampleJob()]);
        $job = $queue->dispatch(new SampleJob(), new DispatchOptions(queue: 'source'));
        // Resolve pg_notify to a failing function only in this private test schema
        // and only on the queue connection. No server objects are changed.
        $this->db->exec('CREATE FUNCTION ' . $this->schema . <<<'SQL'
            .pg_notify(text, text) RETURNS void LANGUAGE plpgsql AS $body$
            BEGIN
                RAISE EXCEPTION 'notification unavailable' USING ERRCODE = 'P0001';
            END;
            $body$
            SQL);
        $this->db->exec('SET search_path TO ' . $this->schema . ', pg_catalog');
        foreach ([
            fn() => $driver->pushBatch('target', $batch->envelopes),
            fn() => $driver->move($job->id->value, 'source', 'target'),
        ] as $operation) {
            try {
                $operation();
                self::fail('notification error was lost');
            } catch (OperationFailedException $failure) {
                self::assertSame('P0001', $failure->getPrevious()?->getCode());
            }
            self::assertFalse($this->db->inTransaction());
            self::assertSame(0, $driver->size('target'));
            self::assertNull($driver->batch('target', $batch->id));
            self::assertSame(1, $driver->size('source'));
        }
    }

    #[Test]
    public function quarantineRollsBackIfItsBatchCounterCannotBeUpdated(): void
    {
        $driver = new PostgresDriver($this->db);
        (new JobQueue($driver))->dispatchBatch([new SampleJob()]);
        $this->db->exec("UPDATE kc_queue_jobs SET payload='!!!'");
        $this->db->exec('DELETE FROM kc_queue_batches');
        try {
            $driver->pop('default');
            self::fail('inconsistent batch');
        } catch (OperationFailedException $failure) {
            self::assertSame('batch', $failure->operation);
        }
        $status = $driver->status('default');
        self::assertSame(1, $status->processing);
        self::assertSame(0, $status->failed);
        self::assertFalse($this->db->inTransaction());
    }
}
