<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Integration;

use KaririCode\Queue\Core\Driver\RedisDriver;
use KaririCode\Queue\Core\Driver\RedisDriverOptions;
use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Core\JobIdentifier;
use KaririCode\Queue\Core\JobQueue;
use KaririCode\Queue\Enum\JobPriority;
use KaririCode\Queue\Enum\JobStatus;
use KaririCode\Queue\Exception\DriverFailureException;
use KaririCode\Queue\Exception\MalformedPayloadException;
use KaririCode\Queue\Exception\ScriptFailedException;
use KaririCode\Queue\Exception\TransactionFailedException;
use KaririCode\Queue\Tests\Fixture\ManualClock;
use KaririCode\Queue\Tests\Fixture\RequiresProgress;
use KaririCode\Queue\Tests\Fixture\SampleJob;
use KaririCode\Queue\ValueObject\DispatchOptions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresFunction;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Runs against a real Redis (REDIS_HOST / REDIS_PORT, default 127.0.0.1:6379).
 */
#[CoversClass(RedisDriver::class)]
#[CoversClass(RedisDriverOptions::class)]
final class RedisDriverTest extends TestCase
{
    use RequiresProgress;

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

    #[Test]
    public function longDelayAndLeaseUseServerMillisecondsThroughoutDelivery(): void
    {
        // A long interval exposes unit conversion drift without sleeping for a deadline.
        $driver = $this->driver(leaseSeconds: 3600);
        $job = $this->envelope('delayed', delay: 7200);
        $id = $job->id->value;
        $before = $this->serverMs();
        $driver->push('q', $job);
        $this->assertDeadline('delayed', $id, $before, 7_200_000);
        self::assertNull($this->driver()->pop('q'));

        $this->makeDue('q', 'delayed');
        $before = $this->serverMs();
        $delivery = $driver->pop('q');
        self::assertNotNull($delivery);
        self::assertSame($id, $delivery->id->value);
        $this->assertDeadline('reserved', $id, $before, 3_600_000);

        // Shorten a still-live reservation so that a no-op renewal cannot pass.
        $this->redis->zAdd($this->prefix . '{q}:reserved', $this->serverMs() + 60_000, $id);
        $before = $this->serverMs();
        $driver->renew('q', $delivery);
        $this->assertDeadline('reserved', $id, $before, 3_600_000);
        $driver->acknowledge('q', $delivery);
        self::assertFalse($this->score('reserved', $id));
        self::assertNull($driver->find('q', $id));
    }

    private function assertDeadline(string $set, string $id, int $before, int $durationMs): void
    {
        $after = $this->serverMs();
        $score = $this->score($set, $id);
        self::assertIsFloat($score);
        self::assertGreaterThanOrEqual($before + $durationMs, $score);
        self::assertLessThanOrEqual($after + $durationMs, $score);
    }

    #[Test]
    public function heartbeatRearmsAndRenewalUsesTheConfiguredServerDeadline(): void
    {
        $driver = new RedisDriver($this->redis, options: new RedisDriverOptions(prefix: $this->prefix, leaseSeconds: 1, heartbeat: true));
        $driver->push('q', $this->envelope('heartbeat'));
        $job = $driver->pop('q');
        self::assertNotNull($job);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/D', (string) $job->leaseReceipt);
        $id = $job->id->value;
        $reserved = $this->score('reserved', $id);
        self::assertIsFloat($reserved);
        usleep(10_000);
        $driver->heartbeat('q', $job);
        self::assertSame($reserved, $this->score('reserved', $id));
        usleep(380_000);
        $before = $this->serverMs();
        $driver->heartbeat('q', $job);
        $after = $this->serverMs();
        $renewed = $this->score('reserved', $id);
        self::assertGreaterThanOrEqual($before + 1000, $renewed);
        self::assertLessThanOrEqual($after + 1000, $renewed);
        usleep(10_000);
        $driver->heartbeat('q', $job);
        self::assertSame($renewed, $this->score('reserved', $id));
        $driver->acknowledge('q', $job);
    }

    #[Test]
    public function aReplayedHighPriorityJobPrecedesOrdinaryWork(): void
    {
        $driver = $this->driver();
        $driver->push('q', $this->envelope('important', JobPriority::High));
        $first = $driver->pop('q');
        self::assertNotNull($first);
        $driver->fail('q', $first, 'terminal');
        $driver->push('q', $this->envelope('normal'));
        self::assertTrue($driver->retryFailed('q', $first->id->value));
        self::assertSame('important', self::payload($driver->pop('q')));
        self::assertSame('normal', self::payload($driver->pop('q')));
    }

    #[Test]
    public function higherPriorityFirstThenFifoWithinAPriority(): void
    {
        $driver = $this->driver();

        foreach (['normal-1' => JobPriority::Normal, 'critical' => JobPriority::Critical, 'normal-2' => JobPriority::Normal, 'low' => JobPriority::Low] as $payload => $priority) {
            $driver->push('q', $this->envelope($payload, $priority));
            usleep(2_000);
        }

        self::assertSame(['critical', 'normal-1', 'normal-2', 'low'], $this->drain($driver));
    }

    #[Test]
    public function delayedJobIsNotDeliveredEarly(): void
    {
        $driver = $this->driver();
        $driver->push('q', $this->envelope('later', delay: 1));

        self::assertNull($driver->pop('q'));
        self::assertSame(1, $driver->size('q'));

        $this->makeDue('q', 'delayed');
        self::assertSame('later', self::payload($driver->pop('q')));
    }

    #[Test]
    public function unacknowledgedJobIsRedeliveredAfterTheLease(): void
    {
        $driver = $this->driver(leaseSeconds: 1);
        $driver->push('q', $this->envelope('work', maxRetries: 3));

        $first = $driver->pop('q');
        self::assertNotNull($first);
        $none = $driver->pop('q');
        self::assertNull($none, 'a reserved job must not be handed out twice');

        $this->makeDue('q', 'reserved');
        $again = $driver->pop('q');

        self::assertSame($first->id->value, $again?->id->value);
        self::assertSame(1, $again->attempts, 'the crashed delivery counts as a spent attempt');
    }

    #[Test]
    public function acknowledgedJobLeavesNoResidue(): void
    {
        $driver = $this->driver(leaseSeconds: 1);
        $driver->push('q', $this->envelope('work'));
        $job = $driver->pop('q');
        self::assertNotNull($job);

        $driver->acknowledge('q', $job);
        self::assertFalse($this->score('reserved', $job->id->value));

        self::assertNull($driver->pop('q'));
        self::assertSame([], $this->redis->keys($this->prefix . '*'));
    }

    #[Test]
    public function retryPushReleasesTheReservation(): void
    {
        $driver = $this->driver(leaseSeconds: 1);
        $driver->push('q', $this->envelope('work'));
        $job = $driver->pop('q');
        self::assertNotNull($job);

        $driver->push('q', $job->withAttemptIncremented()->withFailed('boom', new \DateTimeImmutable()));
        $retry = $driver->pop('q');
        self::assertSame($job->id->value, $retry?->id->value);

        try {
            $driver->acknowledge('q', $job);
            self::fail('earlier delivery must be fenced');
        } catch (ScriptFailedException $failure) {
            self::assertSame('STALE_LEASE', $failure->redisError);
        }
        $driver->acknowledge('q', $retry);
        self::assertFalse($this->score('reserved', $job->id->value));
        self::assertNull($driver->pop('q'), 'the first reservation must not resurface');
    }

    #[Test]
    #[Group('fail-closed')]
    public function crashLoopingJobIsDeadLetteredWithoutRunningAgain(): void
    {
        $driver = $this->driver(leaseSeconds: 1);
        $driver->push('q', $this->envelope('poison-pill', maxRetries: 0));
        self::assertNotNull($driver->pop('q'));

        $this->makeDue('q', 'reserved');

        self::assertNull($driver->pop('q'));
        $failed = $driver->failed('q');
        self::assertCount(1, $failed);
        self::assertSame(JobStatus::DeadLetter, $failed[0]->status);
    }

    #[Test]
    #[Group('fail-closed')]
    public function undecodablePayloadIsQuarantinedAndDoesNotBlockTheQueue(): void
    {
        $driver = $this->driver();
        $this->redis->hSet($this->prefix . '{q}:jobs', 'broken', '0|not-a-payload');
        $this->redis->zAdd($this->prefix . '{q}:ready', -9_000_000_000_000_000, 'broken');
        $driver->push('q', $this->envelope('healthy'));

        try {
            $driver->pop('q');
            self::fail('DriverFailureException expected');
        } catch (DriverFailureException $exception) {
            self::assertInstanceOf(MalformedPayloadException::class, $exception->getPrevious());
        }

        self::assertSame(1, $this->redis->lLen($this->prefix . '{q}:poison'));
        self::assertFalse($this->score('reserved', 'broken'), 'nothing of the poison is left behind');
        self::assertFalse($this->redis->hGet($this->prefix . '{q}:jobs', 'broken'));
        self::assertFalse($this->redis->hGet($this->prefix . '{q}:deliveries', 'broken'));
        self::assertSame('healthy', self::payload($driver->pop('q')));
    }

    /** The batch of a payload that cannot be read is kept beside its record. */
    #[Test]
    #[Group('fail-closed')]
    public function aRefusedJobCountsAsFailedInItsBatch(): void
    {
        $driver = $this->driver();
        $queue = new JobQueue($driver);
        $batch = $queue->dispatchBatch([new SampleJob('refused'), new SampleJob('good')], new DispatchOptions(queue: 'q'));
        $first = $driver->peek('q', 1)[0]->id->value;
        $this->redis->hSet($this->prefix . '{q}:jobs', $first, '0|not-a-payload');

        try {
            $driver->pop('q');
            self::fail('DriverFailureException expected');
        } catch (DriverFailureException $exception) {
            self::assertInstanceOf(MalformedPayloadException::class, $exception->getPrevious());
        }

        $job = $driver->pop('q');
        self::assertNotNull($job);
        $driver->acknowledge('q', $job);

        $progress = $driver->batch('q', $batch->id);
        self::assertSame([2, 1, 1, 0], [$progress?->total, $progress?->completed, $progress?->failed, $progress?->pending]);
        self::assertSame(1, $driver->status('q')->failed);
        self::assertSame(0, $this->redis->hLen($this->prefix . '{q}:deliveries'), 'nothing is left beside the records');
    }

    /** @return iterable<string, array{?string}> what the batch has in place of its failed counter, or null when it has expired */
    public static function batchesThatCannotCount(): iterable
    {
        yield 'expired' => [null];
        yield 'a counter that is no number' => ['many'];
    }

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('batchesThatCannotCount')]
    public function aBatchThatCannotCountDoesNotKeepARefusedPayloadInTheQueue(?string $counter): void
    {
        $driver = $this->driver();
        $batch = (new JobQueue($driver))->dispatchBatch([new SampleJob('refused')], new DispatchOptions(queue: 'q'));
        $key = $this->prefix . '{q}:batch:' . $batch->id;
        $this->redis->hSet($this->prefix . '{q}:jobs', $driver->peek('q', 1)[0]->id->value, '0|not-a-payload');
        $counter === null ? $this->redis->del($key) : $this->redis->hSet($key, 'failed', $counter);

        try {
            $driver->pop('q');
            self::fail('DriverFailureException expected');
        } catch (DriverFailureException $exception) {
            self::assertInstanceOf(MalformedPayloadException::class, $exception->getPrevious());
        }

        self::assertSame(1, $this->redis->lLen($this->prefix . '{q}:poison'));
        self::assertSame($counter ?? false, $this->redis->hGet($key, 'failed'), 'the batch is as it was');
        self::assertNull($driver->pop('q'));
    }

    #[Test]
    #[Group('fail-closed')]
    public function aPayloadThatNamesAnotherJobIsQuarantined(): void
    {
        $driver = $this->driver();
        $record = '0192f3a4-7b1c-7def-8a12-3456789abcde';
        $envelope = $this->envelope('named by the payload');
        $driver->push('q', $envelope);
        $stored = $this->redis->hGet($this->prefix . '{q}:jobs', $envelope->id->value);
        self::assertIsString($stored);
        $this->redis->hSet($this->prefix . '{q}:jobs', $record, $stored);
        $this->redis->zAdd($this->prefix . '{q}:ready', -9_000_000_000_000_000, $record);

        try {
            $driver->pop('q');
            self::fail('DriverFailureException expected');
        } catch (DriverFailureException $exception) {
            self::assertInstanceOf(MalformedPayloadException::class, $exception->getPrevious());
        }

        self::assertSame(1, $this->redis->lLen($this->prefix . '{q}:poison'));
        self::assertFalse($this->redis->hGet($this->prefix . '{q}:jobs', $record));
        self::assertSame('named by the payload', self::payload($driver->pop('q')));
    }

    #[Test]
    public function failKeepsDeadLetterStatusAndOriginalReason(): void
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

    #[Test]
    public function batchKeepsPriorityAndDelay(): void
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

    #[Test]
    public function flushReportsAndRemovesWaitingJobs(): void
    {
        $driver = $this->driver();
        $driver->push('q', $this->envelope('now'));
        $driver->push('q', $this->envelope('later', delay: 60));

        self::assertSame(2, $driver->flush('q'));
        self::assertSame(0, $driver->size('q'));
        self::assertNull($driver->pop('q'));
    }

    #[RequiresFunction('pcntl_fork')]
    #[Test]
    public function concurrentConsumersNeverReceiveTheSameJob(): void
    {
        $total = 60;
        $driver = $this->driver();

        for ($i = 0; $i < $total; ++$i) {
            $driver->push('q', $this->envelope("job-{$i}", delay: $i % 2));
        }

        $this->makeDue('q', 'delayed'); // half of the jobs go through delayed promotion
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
        self::assertCount($total, array_unique(array_filter($seen, \is_string(...))));
    }

    #[Test]
    public function aPushLeavesTheJobInExactlyOnePlace(): void
    {
        $driver = $this->driver(leaseSeconds: 30);
        $envelope = $this->envelope('work');
        $id = $envelope->id->value;
        $now = $this->serverMs();

        $driver->push('q', $envelope);
        self::assertNotFalse($this->score('ready', $id));
        self::assertFalse($this->score('delayed', $id));

        $driver->push('q', $envelope->withDelay(10));
        self::assertFalse($this->score('ready', $id), 'a delayed push leaves the ready set');
        self::assertGreaterThanOrEqual($now + 10_000, $this->score('delayed', $id));
        self::assertLessThanOrEqual($this->serverMs() + 10_000, $this->score('delayed', $id));

        $driver->push('q', $envelope);
        self::assertFalse($this->score('delayed', $id), 'a push without delay leaves the delayed set');

        $reserved = $driver->pop('q');
        self::assertNotNull($reserved);
        self::assertGreaterThanOrEqual($now + 30_000, $this->score('reserved', $id));
        self::assertLessThanOrEqual($this->serverMs() + 30_000, $this->score('reserved', $id));
        self::assertSame('1', $this->redis->hGet($this->prefix . '{q}:deliveries', $id));

        $driver->push('q', $reserved->withAttemptIncremented());
        self::assertFalse($this->score('reserved', $id), 'a retry push ends the reservation');
        self::assertFalse($this->redis->hGet($this->prefix . '{q}:deliveries', $id), 'and starts the delivery count again');
    }

    #[Test]
    public function theFirstDeliveryIsNeverTakenForACrashLoop(): void
    {
        $driver = $this->driver(leaseSeconds: 1);
        $now = new \DateTimeImmutable();
        $driver->push('q', new JobEnvelope(job: new SampleJob('tired'), id: JobIdentifier::at($now), createdAt: $now, attempts: 4, maxRetries: 3));

        self::assertSame('tired', self::payload($driver->pop('q')), 'redeliveries mark a crash loop, attempts alone do not');
    }

    #[Test]
    #[Group('fail-closed')]
    public function aRedeliveryWithinTheBudgetRunsAndTheOneAfterIsDeadLettered(): void
    {
        $driver = $this->driver(leaseSeconds: 1);
        $envelope = $this->envelope('flaky', maxRetries: 1);
        $driver->push('q', $envelope);
        $first = $driver->pop('q');
        self::assertNotNull($first);
        $this->makeDue('q', 'reserved');

        $second = $driver->pop('q');
        self::assertNotNull($second);
        self::assertSame([1, 'flaky'], [$second->attempts, self::payload($second)], 'the crashed delivery spent the one retry allowed');

        $this->makeDue('q', 'reserved');
        self::assertNull($driver->pop('q'));
        self::assertCount(1, $driver->failed('q'));
        self::assertFalse($this->score('reserved', $envelope->id->value));
        self::assertFalse($this->redis->hGet($this->prefix . '{q}:jobs', $envelope->id->value));
    }

    #[Test]
    public function aMovedJobKeepsItsPlaceWhenItsLeaseExpires(): void
    {
        $driver = $this->driver(leaseSeconds: 1);
        $envelope = $this->envelope('moved');
        $driver->push('q', $envelope);
        self::assertTrue($driver->move($envelope->id->value, 'q', 'other'));

        self::assertSame('moved', self::payload($driver->pop('other')));
        $this->makeDue('other', 'reserved'); // the worker died: the lease expires

        self::assertSame('moved', self::payload($driver->pop('other')), 'requeued with the score it was moved with');
    }

    #[Test]
    public function cooperativeHeartbeatsKeepLongJobsReservedPastTheirFirstDeadline(): void
    {
        $driver = new RedisDriver($this->redis, options: new RedisDriverOptions(prefix: $this->prefix, leaseSeconds: 1, heartbeat: true));
        $queue = new \KaririCode\Queue\Core\JobQueue($driver);
        $worker = new \KaririCode\Queue\Core\Worker\FiberQueueWorker($queue);
        $observer = $this->driver(1);
        $queue->registerHandler(SampleJob::class, new \KaririCode\Queue\Tests\Fixture\ScriptedHandler(onHandle: static function () use ($worker, $observer): void {
            for ($step = 0; $step < 3; ++$step) {
                usleep(380_000);
                $worker->jobFibers->cooperate();
                self::assertNull($observer->pop('default'));
            }
        }));
        $queue->dispatch(new SampleJob());
        $worker->run(1);
        self::assertSame(1, $worker->processedCount);
        self::assertSame(0, $worker->failedCount);
        self::assertSame(0, $queue->status()->total);
    }

    /**
     * Advance only the test keys to a due score. Real Redis TIME still decides
     * when to reclaim them. The heartbeat and SIGKILL suites cover wall time.
     */
    private function makeDue(string $queue, string $set): void
    {
        $key = $this->prefix . '{' . $queue . '}:' . $set;
        $ids = $this->redis->zRange($key, 0, -1);
        self::assertIsArray($ids);
        self::assertNotEmpty($ids);
        foreach ($ids as $id) {
            self::assertIsString($id);
            $this->redis->zAdd($key, 0, $id);
        }
    }

    private function serverMs(): int
    {
        $time = $this->redis->time();
        self::assertIsArray($time);
        return 1000 * (int) $time[0] + intdiv((int) $time[1], 1000);
    }

    #[Test]
    public function expiredOwnerCannotSettleReleaseRetryOrExtendANewerReservation(): void
    {
        $driver = $this->driver(1);
        $job = $this->envelope('owned');
        $driver->push('q', $job);
        $first = $driver->pop('q');
        self::assertNotNull($first);
        $this->clock->advance(3600);
        self::assertNull($this->driver(1)->pop('q'), 'client skew cannot expire the server lease');
        $this->redis->zAdd($this->prefix . '{q}:reserved', 0, $job->id->value);
        $this->assertStale(static fn() => $driver->renew('q', $first));
        $next = $driver->pop('q');
        self::assertNotNull($next);
        self::assertNotSame($next->leaseReceipt, $first->leaseReceipt);
        $this->assertStale(static fn() => $driver->release('q', $first));
        $this->assertStale(static fn() => $driver->renew('q', $first));
        $this->assertStale(static fn() => $driver->fail('q', $first, 'late'));
        $this->assertStale(static fn() => $driver->push('q', $first));
        $this->assertStale(static fn() => $driver->push('q', $job));
        $this->assertStale(static fn() => $driver->acknowledge('q', $first));
        self::assertSame(1, $driver->status('q')->processing);
        $driver->renew('q', $next);
        $driver->release('q', $next);
        $current = $driver->pop('q');
        self::assertNotNull($current);
        $driver->fail('q', $current, 'terminal');
        self::assertCount(1, $driver->failed('q'));
        self::assertNull($driver->failed('q')[0]->leaseReceipt);
    }

    private function assertStale(\Closure $call): void
    {
        try {
            $call();
            self::fail('stale receipt accepted');
        } catch (ScriptFailedException|TransactionFailedException $failure) {
            self::assertSame('STALE_LEASE', $failure->redisError);
        }
    }

    private function consumeInChild(): never
    {
        try {
            $redis = new \Redis();
            $redis->connect(self::host(), self::port(), 1.0);
            $driver = new RedisDriver($redis, options: new RedisDriverOptions(prefix: $this->prefix), clock: $this->clock);

            while (($job = $driver->pop('q')) !== null) {
                $redis->rPush($this->prefix . 'seen', $job->id->value);
                $driver->acknowledge('q', $job);
            }
        } finally {
            posix_kill(posix_getpid(), \SIGKILL); // skip PHPUnit shutdown handlers in the child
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

    private function score(string $set, string $id): float|false
    {
        $score = $this->redis->zScore($this->prefix . '{q}:' . $set, $id);

        return \is_float($score) ? $score : false;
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
