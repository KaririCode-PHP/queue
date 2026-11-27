<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Integration;

use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Core\JobIdentifier;
use KaririCode\Queue\Driver\RedisDriver;
use KaririCode\Queue\Driver\RedisDriverOptions;
use KaririCode\Queue\Enum\JobPriority;
use KaririCode\Queue\Enum\JobStatus;
use KaririCode\Queue\Exception\DriverException;
use KaririCode\Queue\Exception\SerializationException;
use KaririCode\Queue\Tests\Fixture\ManualClock;
use KaririCode\Queue\Tests\Fixture\SampleJob;
use PHPUnit\Framework\Attributes\RequiresFunction;
use PHPUnit\Framework\TestCase;

/**
 * Runs against a real Redis (REDIS_HOST / REDIS_PORT, default 127.0.0.1:6379).
 */
final class RedisDriverTest extends TestCase
{
    private \Redis $redis;
    private string $prefix;

    private ManualClock $clock;

    protected function setUp(): void
    {
        $this->clock = new ManualClock();
        if (!\extension_loaded('redis')) {
            self::markTestSkipped('ext-redis is not installed');
        }

        $this->redis = new \Redis();

        try {
            $this->redis->connect(self::host(), self::port(), 1.0);
        } catch (\RedisException $exception) {
            self::markTestSkipped('Redis is not reachable: ' . $exception->getMessage());
        }

        $this->prefix = 'kc_test_' . bin2hex(random_bytes(4)) . ':';
    }

    protected function tearDown(): void
    {
        if (isset($this->redis) && $this->redis->isConnected()) {
            $keys = $this->redis->keys($this->prefix . '*');

            if (\is_array($keys) && $keys !== []) {
                $this->redis->del($keys);
            }
        }
    }

    public function testHigherPriorityFirstThenFifoWithinAPriority(): void
    {
        $driver = $this->driver();

        foreach (['normal-1' => JobPriority::Normal, 'critical' => JobPriority::Critical, 'normal-2' => JobPriority::Normal, 'low' => JobPriority::Low] as $payload => $priority) {
            $driver->push('q', $this->envelope($payload, $priority));
            $this->clock->advance(0.002);
        }

        self::assertSame(['critical', 'normal-1', 'normal-2', 'low'], $this->drain($driver));
    }

    public function testDelayedJobIsNotDeliveredEarly(): void
    {
        $driver = $this->driver();
        $driver->push('q', $this->envelope('later', delay: 1));

        self::assertNull($driver->pop('q'));
        self::assertSame(1, $driver->size('q'));

        $this->clock->advance(1.1);
        self::assertSame('later', self::payload($driver->pop('q')));
    }

    public function testUnacknowledgedJobIsRedeliveredAfterTheLease(): void
    {
        $driver = $this->driver(leaseSeconds: 1);
        $driver->push('q', $this->envelope('work', maxRetries: 3));

        $first = $driver->pop('q');
        self::assertNotNull($first);
        self::assertNull($driver->pop('q'), 'a reserved job must not be handed out twice');

        $this->clock->advance(1.1);
        $again = $driver->pop('q');

        self::assertSame((string) $first->id, (string) $again?->id);
        self::assertSame(1, $again?->attempts, 'the crashed delivery counts as a spent attempt');
    }

    public function testAcknowledgedJobLeavesNoResidue(): void
    {
        $driver = $this->driver(leaseSeconds: 1);
        $driver->push('q', $this->envelope('work'));
        $job = $driver->pop('q');
        self::assertNotNull($job);

        $driver->acknowledge('q', $job);
        $this->clock->advance(1.1);

        self::assertNull($driver->pop('q'));
        self::assertSame([], $this->redis->keys($this->prefix . '*'));
    }

    public function testRetryPushReleasesTheReservation(): void
    {
        $driver = $this->driver(leaseSeconds: 1);
        $driver->push('q', $this->envelope('work'));
        $job = $driver->pop('q');
        self::assertNotNull($job);

        $driver->push('q', $job->withAttemptIncremented()->withFailed('boom', new \DateTimeImmutable()));
        $retry = $driver->pop('q');
        self::assertSame((string) $job->id, (string) $retry?->id);

        $driver->acknowledge('q', $job);
        $this->clock->advance(1.1);
        self::assertNull($driver->pop('q'), 'the first reservation must not resurface');
    }

    public function testCrashLoopingJobIsDeadLetteredWithoutRunningAgain(): void
    {
        $driver = $this->driver(leaseSeconds: 1);
        $driver->push('q', $this->envelope('poison-pill', maxRetries: 0));
        self::assertNotNull($driver->pop('q'));

        $this->clock->advance(1.1);

        self::assertNull($driver->pop('q'));
        $failed = $driver->failed('q');
        self::assertCount(1, $failed);
        self::assertSame(JobStatus::DeadLetter, $failed[0]->status);
    }

    public function testUndecodablePayloadIsQuarantinedAndDoesNotBlockTheQueue(): void
    {
        $driver = $this->driver();
        $this->redis->hSet($this->prefix . '{q}:jobs', 'broken', '0|not-a-payload');
        $this->redis->zAdd($this->prefix . '{q}:ready', -9_000_000_000_000_000, 'broken');
        $driver->push('q', $this->envelope('healthy'));

        try {
            $driver->pop('q');
            self::fail('DriverException expected');
        } catch (DriverException $exception) {
            self::assertInstanceOf(SerializationException::class, $exception->getPrevious());
        }

        self::assertSame(1, $this->redis->lLen($this->prefix . '{q}:poison'));
        self::assertSame('healthy', self::payload($driver->pop('q')));
    }

    public function testFailKeepsDeadLetterStatusAndOriginalReason(): void
    {
        $driver = $this->driver();
        $driver->push('q', $this->envelope('work'));
        $job = $driver->pop('q');
        self::assertNotNull($job);

        $driver->fail('q', $job->withFailed('SMTP rejected', new \DateTimeImmutable())->withStatus(JobStatus::DeadLetter), 'fallback');
        [$dead] = $driver->failed('q');

        self::assertSame(JobStatus::DeadLetter, $dead->status);
        self::assertSame('SMTP rejected', $dead->failReason);
        self::assertSame(0, $driver->size('q'));
    }

    public function testBatchKeepsPriorityAndDelay(): void
    {
        $driver = $this->driver();
        $driver->pushBatch('q', [
            $this->envelope('normal'),
            $this->envelope('high', JobPriority::High),
            $this->envelope('delayed', delay: 60),
        ]);

        self::assertSame(3, $driver->size('q'));
        self::assertSame(['high', 'normal'], $this->drain($driver));
        self::assertSame(1, $driver->size('q'));
    }

    public function testFlushReportsAndRemovesWaitingJobs(): void
    {
        $driver = $this->driver();
        $driver->push('q', $this->envelope('now'));
        $driver->push('q', $this->envelope('later', delay: 60));

        self::assertSame(2, $driver->flush('q'));
        self::assertSame(0, $driver->size('q'));
        self::assertNull($driver->pop('q'));
    }

    #[RequiresFunction('pcntl_fork')]
    public function testConcurrentConsumersNeverReceiveTheSameJob(): void
    {
        $total = 60;
        $driver = $this->driver();

        for ($i = 0; $i < $total; ++$i) {
            $driver->push('q', $this->envelope("job-{$i}", delay: $i % 2));
        }

        $this->clock->advance(1.1); // half of the jobs go through delayed promotion
        $children = [];

        for ($worker = 0; $worker < 4; ++$worker) {
            $pid = pcntl_fork();

            if ($pid === 0) {
                $this->consumeInChild();
            }

            $children[] = $pid;
        }

        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
        }

        $seen = $this->redis->lRange($this->prefix . 'seen', 0, -1);
        self::assertIsArray($seen);
        self::assertCount($total, $seen);
        self::assertCount($total, array_unique($seen));
    }

    private function consumeInChild(): never
    {
        try {
            $redis = new \Redis();
            $redis->connect(self::host(), self::port(), 1.0);
            $driver = new RedisDriver($redis, options: new RedisDriverOptions(prefix: $this->prefix), clock: $this->clock);

            while (($job = $driver->pop('q')) !== null) {
                $redis->rPush($this->prefix . 'seen', (string) $job->id);
                $driver->acknowledge('q', $job);
            }
        } finally {
            posix_kill(getmypid(), \SIGKILL); // skip PHPUnit shutdown handlers in the child
        }

        exit(0);
    }

    private function driver(int $leaseSeconds = 300): RedisDriver
    {
        return new RedisDriver($this->redis, options: new RedisDriverOptions(prefix: $this->prefix, leaseSeconds: $leaseSeconds), clock: $this->clock);
    }

    private function envelope(string $payload, JobPriority $priority = JobPriority::Normal, int $delay = 0, int $maxRetries = 3): JobEnvelope
    {
        return new JobEnvelope(
            job: new SampleJob($payload),
            id: JobIdentifier::at(new \DateTimeImmutable()),
            createdAt: new \DateTimeImmutable(),
            priority: $priority,
            maxRetries: $maxRetries,
            delaySeconds: $delay,
        );
    }

    /** @return list<string> */
    private function drain(RedisDriver $driver): array
    {
        $payloads = [];

        while (($envelope = $driver->pop('q')) !== null) {
            $payloads[] = (string) self::payload($envelope);
            $driver->acknowledge('q', $envelope);
        }

        return $payloads;
    }

    private static function payload(?JobEnvelope $envelope): ?string
    {
        $job = $envelope?->job;

        return $job instanceof SampleJob ? $job->payload : null;
    }

    private static function host(): string
    {
        return (string) (getenv('REDIS_HOST') ?: '127.0.0.1');
    }

    private static function port(): int
    {
        return (int) (getenv('REDIS_PORT') ?: 6379);
    }
}
