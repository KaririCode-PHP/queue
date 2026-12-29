<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Integration;

use KaririCode\Queue\Core\Driver\RedisDriver;
use KaririCode\Queue\Core\Driver\RedisDriverOptions;
use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Core\JobIdentifier;
use KaririCode\Queue\Core\JobQueue;
use KaririCode\Queue\Core\Serializer\JsonJobSerializer;
use KaririCode\Queue\Core\Serializer\SignedJobSerializer;
use KaririCode\Queue\Enum\DriverCapability;
use KaririCode\Queue\Exception\AcknowledgeFailedException;
use KaririCode\Queue\Exception\DriverFailureException;
use KaririCode\Queue\Exception\InvalidConfigurationException;
use KaririCode\Queue\Exception\PushFailedException;
use KaririCode\Queue\Exception\ScriptFailedException;
use KaririCode\Queue\Exception\SerializerMisuseException;
use KaririCode\Queue\Exception\TransactionFailedException;
use KaririCode\Queue\Tests\Fixture\RecordingEvents;
use KaririCode\Queue\Tests\Fixture\RequiresProgress;
use KaririCode\Queue\Tests\Fixture\SampleJob;
use KaririCode\Queue\Tests\Fixture\ScriptedHandler;
use KaririCode\Queue\Tests\Fixture\ScriptedRedis;
use KaririCode\Queue\Tests\Fixture\UnencodableJob;
use KaririCode\Queue\ValueObject\QueueTelemetry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What RedisDriver does when Redis or the payloads let it down: failures are
 * reported, never taken for success, and a transaction that fails leaves
 * the connection usable.
 */
#[CoversClass(RedisDriver::class)]
final class RedisDriverFailureTest extends TestCase
{
    use RequiresProgress;

    private ScriptedRedis $redis;

    private string $prefix;

    protected function setUp(): void
    {
        if (!\extension_loaded('redis')) {
            self::markTestSkipped('ext-redis is not installed');
        }

        $this->redis = new ScriptedRedis();

        try {
            $this->redis->connect((string) (getenv('REDIS_HOST') ?: '127.0.0.1'), (int) (getenv('REDIS_PORT') ?: 6379), 1.0);
        } catch (\RedisException $exception) {
            self::markTestSkipped('Redis is not reachable: ' . $exception->getMessage());
        }

        $this->prefix = 'kc_fail_' . bin2hex(random_bytes(4)) . ':';
    }

    protected function tearDown(): void
    {
        if (isset($this->redis) && $this->redis->isConnected()) {
            $this->redis->failEnqueue = false;
            $this->redis->queueBadCommand = false;
            $this->redis->abortExec = false;
            $this->redis->failEval = false;
            $keys = $this->redis->keys($this->prefix . '*');

            if (\is_array($keys) && $keys !== []) {
                $this->redis->del($keys);
            }
        }
    }

    #[Test]
    public function aLostAckResponseIsUncertainEvenAfterRedisSettledTheBatch(): void
    {
        $driver = $this->driver();
        $events = new RecordingEvents();
        $queue = new JobQueue($driver, telemetry: new QueueTelemetry(events: $events));
        $handler = new ScriptedHandler(onHandle: function (): void {
            $this->redis->loseNextEvalReply = true;
        });
        $queue->registerHandler(SampleJob::class, $handler);
        $batch = $queue->dispatchBatch([new SampleJob()]);
        $result = $queue->processNext();
        self::assertNotNull($result);
        self::assertTrue($result->handlerSucceeded);
        self::assertFalse($result->success);
        self::assertSame('ack_uncertain', $result->ackStatus);
        self::assertInstanceOf(AcknowledgeFailedException::class, $result->exception);
        self::assertNotContains('processed', $events->calls);
        self::assertSame(1, $queue->batch($batch->id)?->completed);
        self::assertSame(0, $queue->status()->total);
        self::assertNull($queue->processNext());
        self::assertSame(1, $handler->calls);
    }

    #[Test]
    public function aBrokenReadyIndexIsNotAnEmptyQueue(): void
    {
        $driver = $this->driver();
        $key = $this->prefix . '{q}:ready';
        $this->redis->set($key, 'wrong type');
        try {
            $driver->pop('q');
            self::fail('pop must surface the script error');
        } catch (ScriptFailedException $error) {
            self::assertSame('pop', $error->operation);
            self::assertSame('q', $error->queueName);
            self::assertStringContainsString('WRONGTYPE', $error->redisError);
        }
        self::assertNull($this->redis->getLastError());
        $this->redis->del($key);
        self::assertNull($driver->pop('q'));
    }

    #[Test]
    public function luaArgumentsAreStringsBeforeAnyClientCoercion(): void
    {
        $driver = $this->driver();
        $later = self::envelope()->withDelay(3600);
        $driver->pushBatch('q', [$later, self::envelope()]);
        self::assertSame([], $driver->reconcile('q')['ids']);
        self::assertTrue($driver->remove('q', $later->id->value));
        $first = $driver->pop('q');
        self::assertNotNull($first);
        $driver->renew('q', $first);
        $driver->fail('q', $first, 'terminal');
        self::assertTrue($driver->retryFailed('q', $first->id->value));
        $second = $driver->pop('q');
        self::assertNotNull($second);
        self::assertNotSame($first->leaseReceipt, $second->leaseReceipt);
        $driver->acknowledge('q', $second);
        self::assertSame([], $this->redis->nonStringArgumentTypes);
    }

    #[Test]
    public function malformedScriptRepliesCannotConfirmRemovalOrInventOrphanIds(): void
    {
        $driver = $this->driver();
        $job = self::envelope();
        $driver->push('q', $job);
        $this->redis->evalReply = [1];
        self::assertFalse($driver->remove('q', $job->id->value));
        self::assertSame(1, $driver->size('q'));
        $this->redis->evalReply = ['42', false, 'a', 1, 'b'];
        self::assertSame(['cursor' => '42', 'ids' => ['a', 'b']], $driver->reconcile('q'));
    }

    #[Test]
    public function reconciliationRejectsANonNumericCursorBeforeIssuingAnyCommand(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->driver()->reconcile('q', 'jobs', '-1');
    }

    #[Test]
    #[Group('fail-closed')]
    public function aMalformedReservationNeverBecomesAJob(): void
    {
        $driver = $this->driver();
        $job = self::envelope();
        $payload = (new JsonJobSerializer())->serialize($job);
        $delivery = [$job->id->value, $payload, 1, 'receipt'];
        foreach ([0, 1, 2, 3] as $field) {
            $invalid = $delivery;
            $invalid[$field] = $field === 2 ? '1' : 123;
            $this->redis->evalReply = $invalid;
            self::assertNull($driver->pop('q'));
            $missing = $delivery;
            unset($missing[$field]);
            $this->redis->evalReply = $missing;
            self::assertNull($driver->pop('q'));
        }
        $this->redis->evalReply = $delivery;
        self::assertSame('receipt', $this->driver()->pop('q')?->leaseReceipt);
    }

    #[Test]
    public function anUnexpectedExecCodeIsNotAnEnqueueConfirmation(): void
    {
        $driver = $this->driver();
        foreach ([0, 2, -1, 'ERR test'] as $unexpected) {
            $this->redis->execReply = [$unexpected];
            try {
                $driver->push('q', self::envelope());
                self::fail('unexpected result');
            } catch (TransactionFailedException $failure) {
                self::assertSame(0, $failure->failedReply);
            }
        }
        $this->redis->execReply = [1, -1];
        try {
            $driver->size('q');
            self::fail('negative count');
        } catch (TransactionFailedException $failure) {
            self::assertSame(1, $failure->failedReply);
        }
    }

    #[Test]
    public function recordsWithoutASeparatorAreNotPayloads(): void
    {
        $driver = $this->driver();
        $job = self::envelope();
        $this->redis->hSet($this->prefix . '{q}:jobs', $job->id->value, 'x' . (new JsonJobSerializer())->serialize($job));
        self::assertNull($driver->find('q', $job->id->value));
    }

    #[Test]
    public function aFailureInsideTheTransactionDiscardsItAndKeepsTheConnectionUsable(): void
    {
        $driver = $this->driver();
        $this->redis->failEnqueue = true;

        try {
            $driver->push('q', self::envelope());
            self::fail('the push failed');
        } catch (DriverFailureException $e) {
            self::assertSame(4010, $e->getCode());
            self::assertInstanceOf(\RedisException::class, $e->getPrevious());
        }

        self::assertSame(1, $this->redis->discards);
        $this->redis->failEnqueue = false;
        $driver->push('q', self::envelope());
        self::assertSame(1, $driver->size('q'), 'out of MULTI: the next commands run at once');
    }

    #[Test]
    public function aJobThatDoesNotEncodeLeavesTheConnectionUsable(): void
    {
        $driver = $this->driver();

        try {
            $driver->push('q', self::envelope(new UnencodableJob()));
            self::fail('the job does not encode');
        } catch (SerializerMisuseException $e) {
            self::assertSame(4040, $e->getCode());
        }

        self::assertSame(0, $driver->size('q'));
        self::assertTrue($this->redis->ping(), 'not left in MULTI');
    }

    #[Test]
    public function anAbortedTransactionIsReportedNotTakenForSuccess(): void
    {
        $driver = $this->driver();
        $this->redis->abortExec = true;

        try {
            $driver->push('q', self::envelope());
            self::fail('Redis aborted the transaction');
        } catch (DriverFailureException $e) {
            self::assertInstanceOf(TransactionFailedException::class, $e);
            self::assertSame(4017, $e->getCode());
            self::assertSame('EXEC returned no replies', $e->redisError);
            self::assertStringNotContainsString('EXEC returned', $e->getMessage(), 'what Redis reported is data (E-047)');
        }

        $this->expectException(DriverFailureException::class);
        $this->expectExceptionCode(4017);
        $driver->size('q');
    }

    #[Test]
    public function theReasonRedisGivesForAnAbortedTransactionIsReportedThenCleared(): void
    {
        $driver = $this->driver();
        $this->redis->queueBadCommand = true;

        try {
            $driver->push('q', self::envelope());
            self::fail('Redis refused the transaction');
        } catch (DriverFailureException $e) {
            self::assertInstanceOf(TransactionFailedException::class, $e);
            self::assertSame(4017, $e->getCode());
            self::assertStringContainsString('wrong number of arguments', $e->redisError);
        }

        self::assertNull($this->redis->getLastError(), 'the next failure will not inherit this reason');
    }

    #[Test]
    public function aScriptThatRedisRejectsIsReported(): void
    {
        $driver = $this->driver();
        $envelope = self::envelope();
        $driver->push('q', $envelope);
        $reserved = $driver->pop('q');
        self::assertNotNull($reserved);
        // The record hash replaced by a string: the settle script's HDEL fails with WRONGTYPE
        $this->redis->del($this->prefix . '{q}:jobs');
        $this->redis->set($this->prefix . '{q}:jobs', 'not a hash');

        try {
            $driver->acknowledge('q', $reserved);
            self::fail('the script failed');
        } catch (DriverFailureException $e) {
            self::assertInstanceOf(ScriptFailedException::class, $e);
            self::assertSame(4015, $e->getCode());
            self::assertStringContainsString('WRONGTYPE', $e->redisError);
            self::assertStringNotContainsString('WRONGTYPE', $e->getMessage(), 'what Redis reported is data (E-047)');
        }

        self::assertNull($this->redis->getLastError(), 'the error was cleared');
    }

    #[Test]
    public function everyOperationReportsALostConnection(): void
    {
        $lost = new \Redis();

        try {
            $lost->connect('127.0.0.1', 1, 0.2); // nothing listens there: every later command throws RedisException
        } catch (\RedisException) {
        }

        $driver = new RedisDriver($lost, options: new RedisDriverOptions(prefix: $this->prefix));
        $envelope = self::envelope();
        $operations = [
            'push' => static fn() => $driver->push('q', $envelope),
            'pop' => static fn() => $driver->pop('q'),
            'acknowledge' => static fn() => $driver->acknowledge('q', $envelope),
            'fail' => static fn() => $driver->fail('q', $envelope, 'boom'),
            'size' => static fn() => $driver->size('q'),
            'flush' => static fn() => $driver->flush('q'),
            'failed' => static fn() => $driver->failed('q'),
            'peek' => static fn() => $driver->peek('q'),
            'find' => static fn() => $driver->find('q', $envelope->id->value),
            'move' => static fn() => $driver->move($envelope->id->value, 'q', 'other'),
            'remove' => static fn() => $driver->remove('q', $envelope->id->value),
            'retryFailed' => static fn() => $driver->retryFailed('q', $envelope->id->value),
            'status' => static fn() => $driver->status('q'),
            'batch' => static fn() => $driver->batch('q', 'b-1'),
        ];
        $codes = [];
        $failures = [];

        foreach ($operations as $name => $operation) {
            try {
                $operation();
                $codes[$name] = 'no failure';
            } catch (DriverFailureException $e) {
                $codes[$name] = $e->getCode();
                $failures[$name] = $e;
            }
        }

        self::assertSame(
            ['push' => 4010, 'pop' => 4011, 'acknowledge' => 4012, 'fail' => 4010, 'size' => 4014, 'flush' => 4014, 'failed' => 4014, 'peek' => 4014, 'find' => 4014, 'move' => 4014, 'remove' => 4014, 'retryFailed' => 4014, 'status' => 4014, 'batch' => 4014],
            $codes,
        );
        $acknowledge = $failures['acknowledge'] ?? null;
        self::assertInstanceOf(AcknowledgeFailedException::class, $acknowledge);
        self::assertSame($envelope->id->value, $acknowledge->jobId);
        self::assertStringNotContainsString($envelope->id->value, $acknowledge->getMessage(), 'an identifier is data (E-047)');
        $deadLetter = $failures['fail'] ?? null;
        self::assertInstanceOf(PushFailedException::class, $deadLetter);
        self::assertSame('q:failed', $deadLetter->queueName, 'the dead-letter list');
    }

    #[Test]
    public function aScriptThatLosesTheConnectionNamesItsOperation(): void
    {
        $driver = $this->driver();
        $dead = self::envelope();
        $waiting = self::envelope();
        $driver->push('q', $dead);
        $driver->fail('q', $driver->pop('q') ?? $dead, 'boom');
        $driver->push('q', $waiting);
        $this->redis->failEval = true; // the reads before each script succeed; the script call fails
        $failures = [];

        foreach ([
            'remove' => static fn() => $driver->remove('q', $waiting->id->value),
            'move' => static fn() => $driver->move($waiting->id->value, 'q', 'other'),
            'retryFailed' => static fn() => $driver->retryFailed('q', $dead->id->value),
        ] as $operation => $call) {
            try {
                $call();
                $failures[$operation] = 'no failure';
            } catch (DriverFailureException $e) {
                $failures[$operation] = [$e->getCode(), str_contains($e->getMessage(), "The \"{$operation}\" operation failed"), $e->getPrevious() instanceof \RedisException];
            }
        }

        self::assertSame(['remove' => [4014, true, true], 'move' => [4014, true, true], 'retryFailed' => [4014, true, true]], $failures);
    }

    #[Test]
    #[Group('fail-closed')]
    public function aPoisonPayloadThatCannotBeQuarantinedStaysReserved(): void
    {
        $signed = new SignedJobSerializer(new JsonJobSerializer(), str_repeat('k', 32));
        $driver = new RedisDriver($this->redis, $signed, new RedisDriverOptions(prefix: $this->prefix));
        $other = new RedisDriver($this->redis, new SignedJobSerializer(new JsonJobSerializer(), str_repeat('x', 32)), new RedisDriverOptions(prefix: $this->prefix));
        $other->push('q', self::envelope()); // signed with another key: poison for $driver
        $this->redis->abortExec = true; // the quarantine transaction fails

        try {
            $driver->pop('q');
            self::fail('the payload does not decode');
        } catch (DriverFailureException $e) {
            self::assertSame(4011, $e->getCode());
        }

        $this->redis->abortExec = false;
        self::assertSame(1, $this->redis->zCard($this->prefix . '{q}:reserved'), 'left reserved: the lease brings it back');
        self::assertSame(0, $this->redis->lLen($this->prefix . '{q}:poison'));
    }

    #[Test]
    public function undecodableRecordsAreLeftOutOfListings(): void
    {
        $driver = $this->driver();
        $envelope = self::envelope();
        $driver->push('q', $envelope);
        $this->redis->hSet($this->prefix . '{q}:jobs', $envelope->id->value, '0|not json');
        $this->redis->lPush($this->prefix . '{q}:failed', 'not json either');

        self::assertSame([], $driver->peek('q'));
        self::assertNull($driver->find('q', $envelope->id->value));
        self::assertSame([], $driver->failed('q'));
    }

    #[Test]
    public function pagesStartAtZeroAndHoldAJob(): void
    {
        $driver = $this->driver();

        foreach ([[0, 0], [1, -1]] as [$limit, $offset]) {
            try {
                $driver->peek('q', $limit, $offset);
                self::fail('refused');
            } catch (InvalidConfigurationException $e) {
                self::assertSame(4001, $e->getCode());
            }
        }
    }

    #[Test]
    public function declaresItsCapabilitiesAndName(): void
    {
        $driver = $this->driver();
        $supported = array_values(array_filter(DriverCapability::cases(), $driver->supports(...)));

        self::assertSame([DriverCapability::Priority, DriverCapability::DelayedDispatch, DriverCapability::AtomicBatch, DriverCapability::DeadLetterQueue, DriverCapability::Acknowledgment], $supported);
        self::assertSame('redis', $driver->name);
    }

    #[Test]
    public function wrongTypeRejectsTheWholeBatchBeforeWritingAnyRecord(): void
    {
        $driver = $this->driver();
        $this->redis->set($this->prefix . '{q}:ready', 'bad');
        try {
            $driver->pushBatch('q', [self::envelope(), self::envelope()]);
            self::fail('wrong key type');
        } catch (TransactionFailedException $e) {
            self::assertStringContainsString('WRONGTYPE', $e->redisError);
            self::assertSame(0, $e->failedReply);
        }
        self::assertSame(0, $this->redis->hLen($this->prefix . '{q}:jobs'));
    }

    #[Test]
    public function reconciliationReportsBothDirectionsWithoutRepairing(): void
    {
        $driver = $this->driver();
        $driver->push('q', self::envelope());
        $this->redis->hSet($this->prefix . '{q}:jobs', 'orphan', 'not indexed');
        $this->redis->zAdd($this->prefix . '{q}:ready', 1, 'dangling');
        self::assertSame(['orphan'], $driver->reconcile('q')['ids']);
        self::assertSame(['dangling'], $driver->reconcile('q', 'ready')['ids']);
        self::assertSame(2, $driver->size('q'));
    }

    #[Test]
    public function aFalseExecReplyAfterAValidZeroIsReported(): void
    {
        $this->redis->partialExec = true;
        try {
            $this->driver()->size('q');
            self::fail('failed command inside EXEC');
        } catch (TransactionFailedException $failure) {
            self::assertSame(1, $failure->failedReply);
        }
    }

    #[Test]
    public function replayChecksDestinationBeforeRemovingTheDeadLetter(): void
    {
        $driver = $this->driver();
        $driver->push('q', self::envelope());
        $envelope = $driver->pop('q');
        self::assertNotNull($envelope);
        $driver->fail('q', $envelope, 'boom');
        $this->redis->set($this->prefix . '{q}:ready', 'bad');
        try {
            $driver->retryFailed('q', $envelope->id->value);
            self::fail('invalid destination');
        } catch (ScriptFailedException $error) {
            self::assertStringContainsString('WRONGTYPE', $error->redisError);
        }
        self::assertCount(1, $driver->failed('q'));
        $this->redis->del($this->prefix . '{q}:ready');
        self::assertTrue($driver->retryFailed('q', $envelope->id->value));
        self::assertFalse($driver->retryFailed('q', $envelope->id->value));
        self::assertSame(1, $driver->size('q'));
        self::assertSame([], $driver->failed('q'));
    }

    private function driver(): RedisDriver
    {
        return new RedisDriver($this->redis, options: new RedisDriverOptions(prefix: $this->prefix));
    }

    private static function envelope(?\KaririCode\Queue\Contract\Job $job = null): JobEnvelope
    {
        $now = new \DateTimeImmutable();

        return new JobEnvelope(job: $job ?? new SampleJob(), id: JobIdentifier::at($now), createdAt: $now);
    }
}
