<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Unit\Core\Driver;

use KaririCode\Queue\Core\Driver\MemoryDriver;
use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Core\JobIdentifier;
use KaririCode\Queue\Enum\DriverCapability;
use KaririCode\Queue\Enum\JobPriority;
use KaririCode\Queue\Enum\JobStatus;
use KaririCode\Queue\Tests\Fixture\ManualClock;
use KaririCode\Queue\Tests\Fixture\SampleJob;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(MemoryDriver::class)]
final class MemoryDriverTest extends TestCase
{
    #[Test]
    public function higherPriorityPopsFirstAndFifoWithinAPriority(): void
    {
        $driver = new MemoryDriver();
        $driver->push('q', $this->envelope('first-normal'));
        $driver->push('q', $this->envelope('high', JobPriority::High));
        $driver->push('q', $this->envelope('second-normal'));

        self::assertSame('high', $this->payloadOf($driver->pop('q')));
        self::assertSame('first-normal', $this->payloadOf($driver->pop('q')));
        self::assertSame('second-normal', $this->payloadOf($driver->pop('q')));
        self::assertNull($driver->pop('q'));
    }

    #[Test]
    public function delayIsMeasuredFromPushTimeNotFromCreation(): void
    {
        $driver = new MemoryDriver();
        $driver->push('q', new JobEnvelope(
            job: new SampleJob('retry'),
            id: JobIdentifier::at(new \DateTimeImmutable()),
            delaySeconds: 60,
            createdAt: new \DateTimeImmutable('-1 hour'),
        ));

        self::assertNull($driver->pop('q'), 'a job re-enqueued with a 60s backoff must wait 60s');
        self::assertSame(1, $driver->size('q'));
    }

    #[Test]
    public function delayedJobBecomesAvailableAfterItsDelay(): void
    {
        $clock = new ManualClock();
        $driver = new MemoryDriver($clock);
        $driver->push('q', $this->envelope('later', delay: 1));

        self::assertNull($driver->pop('q'));
        $clock->advance(1.1);
        self::assertSame('later', $this->payloadOf($driver->pop('q')));
    }

    #[Test]
    public function flushClearsPendingAndDelayedJobs(): void
    {
        $driver = new MemoryDriver();
        $driver->push('q', $this->envelope('now'));
        $driver->push('q', $this->envelope('later', delay: 3600));

        self::assertSame(2, $driver->flush('q'));
        self::assertSame(0, $driver->size('q'));
        self::assertNull($driver->pop('q'));
    }

    #[Test]
    public function retryGoesBehindJobsAlreadyWaiting(): void
    {
        $driver = new MemoryDriver();
        $driver->push('q', $this->envelope('a'));
        $driver->push('q', $this->envelope('b'));

        $first = $driver->pop('q');
        self::assertNotNull($first);
        $driver->push('q', $first->withAttemptIncremented()->withFailed('boom', new \DateTimeImmutable()));

        self::assertSame('b', $this->payloadOf($driver->pop('q')));
        self::assertSame('a', $this->payloadOf($driver->pop('q')));
    }

    #[Test]
    public function retryPushReleasesTheReservation(): void
    {
        $driver = new MemoryDriver();
        $driver->push('q', $this->envelope('a'));
        $job = $driver->pop('q');
        self::assertNotNull($job);
        self::assertSame(1, $driver->status('q')->processing);

        $driver->push('q', $job->withAttemptIncremented()->withFailed('boom', new \DateTimeImmutable()));

        self::assertSame(0, $driver->status('q')->processing);
        self::assertSame(1, $driver->size('q'));
    }

    #[Test]
    public function aDeadLetterKeepsTheReasonItWasFailedWith(): void
    {
        $driver = new MemoryDriver();
        $driver->push('q', $this->envelope('a'));
        $driver->push('q', $this->envelope('b'));
        $first = $driver->pop('q');
        $second = $driver->pop('q');
        self::assertNotNull($first);
        self::assertNotNull($second);

        $driver->fail('q', $first, 'boom');
        $alreadyDead = $second->withFailed('handler missing', new \DateTimeImmutable())->withStatus(JobStatus::DeadLetter);
        $driver->fail('q', $alreadyDead, 'boom');

        $failed = $driver->failed('q');
        self::assertCount(2, $failed);
        self::assertSame($alreadyDead, $failed[0], 'newest first, stored as given');
        self::assertSame(['handler missing', 'boom'], array_map(static fn(JobEnvelope $dead): ?string => $dead->failReason, $failed));
        self::assertSame([JobStatus::DeadLetter, JobStatus::DeadLetter], array_map(static fn(JobEnvelope $dead): JobStatus => $dead->status, $failed));
        self::assertSame(0, $driver->status('q')->processing, 'both reservations settled');
    }

    #[Test]
    public function declaresItsCapabilities(): void
    {
        $driver = new MemoryDriver();
        $supported = array_values(array_filter(DriverCapability::cases(), $driver->supports(...)));

        self::assertSame([DriverCapability::Priority, DriverCapability::DelayedDispatch, DriverCapability::AtomicBatch, DriverCapability::DeadLetterQueue, DriverCapability::Acknowledgment], $supported);
        self::assertSame('memory', $driver->name);
    }

    #[Test]
    public function aDelayEndsOnItsMillisecond(): void
    {
        $clock = new ManualClock('2026-11-27 12:00:00.000');
        $driver = new MemoryDriver($clock);
        $driver->push('q', $this->envelope('later', delay: 2));

        $clock->advance(1.999);
        self::assertNull($driver->pop('q'));
        $clock->advance(0.001);
        self::assertSame('later', $this->payloadOf($driver->pop('q')));
    }

    private function envelope(string $payload, JobPriority $priority = JobPriority::Normal, int $delay = 0): JobEnvelope
    {
        return new JobEnvelope(
            job: new SampleJob($payload),
            id: JobIdentifier::at(new \DateTimeImmutable()),
            createdAt: new \DateTimeImmutable(),
            priority: $priority,
            delaySeconds: $delay,
        );
    }

    private function payloadOf(?JobEnvelope $envelope): ?string
    {
        $job = $envelope?->job;

        return $job instanceof SampleJob ? $job->payload : null;
    }
}
