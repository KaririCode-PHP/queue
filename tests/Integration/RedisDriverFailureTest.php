<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Integration;

use KaririCode\Queue\Core\Driver\RedisDriver;
use KaririCode\Queue\Core\Driver\RedisDriverOptions;
use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Core\JobIdentifier;
use KaririCode\Queue\Core\Serializer\JsonJobSerializer;
use KaririCode\Queue\Core\Serializer\SignedJobSerializer;
use KaririCode\Queue\Enum\DriverCapability;
use KaririCode\Queue\Exception\DriverFailureException;
use KaririCode\Queue\Exception\InvalidConfigurationException;
use KaririCode\Queue\Exception\SerializerMisuseException;
use KaririCode\Queue\Tests\Fixture\SampleJob;
use KaririCode\Queue\Tests\Fixture\ScriptedRedis;
use KaririCode\Queue\Tests\Fixture\UnencodableJob;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * What RedisDriver does when Redis or the payloads let it down: failures are
 * reported, never taken for success, and a transaction that fails leaves
 * the connection usable.
 */
#[CoversClass(RedisDriver::class)]
final class RedisDriverFailureTest extends TestCase
{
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
            $this->redis->failHSet = false;
            $this->redis->queueBadCommand = false;
            $this->redis->abortExec = false;
            $this->redis->failEval = false;
            $keys = $this->redis->keys($this->prefix . '*');

            if (\is_array($keys) && $keys !== []) {
                $this->redis->del($keys);
            }
        }
    }

    public function testAFailureInsideTheTransactionDiscardsItAndKeepsTheConnectionUsable(): void
    {
        $driver = $this->driver();
        $this->redis->failHSet = true;

        try {
            $driver->push('q', self::envelope());
            self::fail('the push failed');
        } catch (DriverFailureException $e) {
            self::assertSame(4010, $e->getCode());
            self::assertInstanceOf(\RedisException::class, $e->getPrevious());
        }

        self::assertSame(1, $this->redis->discards);
        $this->redis->failHSet = false;
        $driver->push('q', self::envelope());
        self::assertSame(1, $driver->size('q'), 'out of MULTI: the next commands run at once');
    }

    public function testAJobThatDoesNotEncodeLeavesTheConnectionUsable(): void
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

    public function testAnAbortedTransactionIsReportedNotTakenForSuccess(): void
    {
        $driver = $this->driver();
        $this->redis->abortExec = true;

        try {
            $driver->push('q', self::envelope());
            self::fail('Redis aborted the transaction');
        } catch (DriverFailureException $e) {
            self::assertSame(4017, $e->getCode());
            self::assertStringContainsString('EXEC returned no replies', $e->getMessage());
        }

        $this->expectException(DriverFailureException::class);
        $this->expectExceptionCode(4017);
        $driver->size('q');
    }

    public function testTheReasonRedisGivesForAnAbortedTransactionIsReportedThenCleared(): void
    {
        $driver = $this->driver();
        $this->redis->queueBadCommand = true;

        try {
            $driver->push('q', self::envelope());
            self::fail('Redis refused the transaction');
        } catch (DriverFailureException $e) {
            self::assertSame(4017, $e->getCode());
            self::assertStringContainsString('wrong number of arguments', $e->getMessage());
        }

        self::assertNull($this->redis->getLastError(), 'the next failure will not inherit this reason');
    }

    public function testAScriptThatRedisRejectsIsReported(): void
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
            self::assertSame(4015, $e->getCode());
            self::assertStringContainsString('WRONGTYPE', $e->getMessage());
        }

        self::assertNull($this->redis->getLastError(), 'the error was cleared');
    }

    public function testEveryOperationReportsALostConnection(): void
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
        $messages = [];

        foreach ($operations as $name => $operation) {
            try {
                $operation();
                $codes[$name] = 'no failure';
            } catch (DriverFailureException $e) {
                $codes[$name] = $e->getCode();
                $messages[$name] = $e->getMessage();
            }
        }

        self::assertSame(
            ['push' => 4010, 'pop' => 4011, 'acknowledge' => 4012, 'fail' => 4010, 'size' => 4014, 'flush' => 4014, 'failed' => 4014, 'peek' => 4014, 'find' => 4014, 'move' => 4014, 'remove' => 4014, 'retryFailed' => 4014, 'status' => 4014, 'batch' => 4014],
            $codes,
        );
        self::assertStringContainsString('"' . $envelope->id->value . '"', $messages['acknowledge'] ?? '');
        self::assertStringContainsString('queue "q:failed"', $messages['fail'] ?? '', 'the dead-letter list');
    }

    public function testAScriptThatLosesTheConnectionNamesItsOperation(): void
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
                $failures[$operation] = [$e->getCode(), str_contains($e->getMessage(), "The {$operation} operation failed"), $e->getPrevious() instanceof \RedisException];
            }
        }

        self::assertSame(['remove' => [4014, true, true], 'move' => [4014, true, true], 'retryFailed' => [4014, true, true]], $failures);
    }

    public function testAPoisonPayloadThatCannotBeQuarantinedStaysReserved(): void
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

    public function testUndecodableRecordsAreLeftOutOfListings(): void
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

    public function testPagesStartAtZeroAndHoldAJob(): void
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

    public function testDeclaresItsCapabilitiesAndName(): void
    {
        $driver = $this->driver();
        $supported = array_values(array_filter(DriverCapability::cases(), $driver->supports(...)));

        self::assertSame([DriverCapability::Priority, DriverCapability::DelayedDispatch, DriverCapability::AtomicBatch, DriverCapability::DeadLetterQueue, DriverCapability::Acknowledgment], $supported);
        self::assertSame('redis', $driver->name);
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
