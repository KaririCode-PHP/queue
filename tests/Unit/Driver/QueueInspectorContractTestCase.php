<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Unit\Driver;

use KaririCode\Queue\Contract\QueueDriver;
use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Core\JobIdentifier;
use KaririCode\Queue\Enum\JobPriority;
use KaririCode\Queue\Enum\JobStatus;
use KaririCode\Queue\Exception\InvalidConfigurationException;
use KaririCode\Queue\Tests\Fixture\SampleJob;
use PHPUnit\Framework\TestCase;

/**
 * The QueueInspector contract and batch accounting, run against every driver
 * that keeps jobs, so each one proves the same behaviour (ADR-014).
 */
abstract class QueueInspectorContractTestCase extends TestCase
{
    abstract protected function newDriver(): QueueDriver;

    public function testPeekListsWaitingJobsInPopOrderAndLeavesDelayedOnesOut(): void
    {
        $driver = $this->newDriver();
        $low = self::envelope(priority: JobPriority::Low);
        $high = self::envelope(priority: JobPriority::High);
        $driver->push('q', $low);
        $driver->push('q', $high);
        $driver->push('q', self::envelope(delaySeconds: 60));

        self::assertSame(self::ids([$high, $low]), self::ids($driver->peek('q')));
        self::assertSame(self::ids([$low]), self::ids($driver->peek('q', limit: 1, offset: 1)));
        self::assertSame((string) $high->id, (string) $driver->pop('q')?->id, 'peek showed what pop takes');
    }

    public function testAPageHoldsAtLeastOneJob(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->newDriver()->peek('q', limit: 0);
    }

    public function testFindSeesWaitingAndInFlightJobsUntilAcknowledged(): void
    {
        $driver = $this->newDriver();
        $envelope = self::envelope();
        $driver->push('q', $envelope);

        self::assertSame((string) $envelope->id, (string) $driver->find('q', (string) $envelope->id)?->id);
        $driver->acknowledge('q', self::popped($driver));
        self::assertNull($driver->find('q', (string) $envelope->id));
    }

    public function testOnlyWaitingJobsCanBeRemoved(): void
    {
        $driver = $this->newDriver();
        $inFlight = self::envelope();
        $driver->push('q', $inFlight);
        $driver->pop('q');
        $waiting = self::envelope();
        $driver->push('q', $waiting);

        self::assertFalse($driver->remove('q', (string) $inFlight->id), 'a job in flight belongs to its worker');
        self::assertNotNull($driver->find('q', (string) $inFlight->id));
        self::assertTrue($driver->remove('q', (string) $waiting->id));
        self::assertFalse($driver->remove('q', (string) $waiting->id), 'already gone');
        self::assertSame(0, $driver->size('q'));
    }

    public function testMoveKeepsTheJobAndItsDelayButRefusesBatchJobs(): void
    {
        $driver = $this->newDriver();
        $single = self::envelope();
        $delayed = self::envelope(delaySeconds: 60);
        $member = self::envelope(batchId: 'b-move');
        $driver->push('q', $single);
        $driver->push('q', $delayed);
        $driver->pushBatch('q', [$member]);

        self::assertTrue($driver->move((string) $single->id, 'q', 'other'));
        self::assertTrue($driver->move((string) $delayed->id, 'q', 'other'));
        self::assertFalse($driver->move((string) $member->id, 'q', 'other'), 'batch progress is counted in its own queue');

        $moved = $driver->pop('other');
        self::assertSame((string) $single->id, (string) $moved?->id);
        self::assertSame('other', $moved?->queueName);
        self::assertNull($driver->pop('other'), 'the moved delayed job is still delayed');
        self::assertNotNull($driver->find('other', (string) $delayed->id));
    }

    public function testStatusReportsWhatTheStoreHolds(): void
    {
        $driver = $this->newDriver();
        foreach ([self::envelope(), self::envelope(), self::envelope()] as $envelope) {
            $driver->push('q', $envelope);
        }
        $driver->pop('q');
        $driver->fail('q', self::popped($driver), 'boom');

        $status = $driver->status('q');

        self::assertSame([1, 1, 1], [$status->pending, $status->processing, $status->failed]);
    }

    public function testDeadLettersAreListedNewestFirstAndCanBeRetried(): void
    {
        $driver = $this->newDriver();
        $older = self::envelope();
        $newer = self::envelope();
        $driver->push('q', $older);
        $driver->push('q', $newer);
        $driver->pop('q');
        $driver->pop('q');
        $driver->fail('q', $older, 'first');
        $driver->fail('q', $newer, 'second');

        self::assertSame(self::ids([$newer, $older]), self::ids($driver->failed('q')));
        self::assertTrue($driver->retryFailed('q', (string) $older->id));
        self::assertFalse($driver->retryFailed('q', (string) $older->id), 'no longer dead-lettered');
        self::assertSame(self::ids([$newer]), self::ids($driver->failed('q')));

        $retried = self::popped($driver);
        self::assertSame((string) $older->id, (string) $retried->id);
        self::assertSame([0, JobStatus::Pending, null], [$retried->attempts, $retried->status, $retried->failReason]);
    }

    public function testBatchProgressCountsEachJobOnce(): void
    {
        $driver = $this->newDriver();
        $driver->pushBatch('q', [self::envelope(batchId: 'b-1'), self::envelope(batchId: 'b-1'), self::envelope(batchId: 'b-1'), self::envelope(batchId: 'b-1')]);
        self::assertSame(4, $driver->batch('q', 'b-1')?->pending);

        // Pop order inside one batch is not part of the contract, so no step relies on it
        $done = self::popped($driver);
        $driver->acknowledge('q', $done);
        $driver->acknowledge('q', $done); // a repeated acknowledgement is not counted again
        $retry = self::popped($driver);
        $driver->fail('q', self::popped($driver), 'boom');
        $waiting = $driver->peek('q');
        self::assertCount(1, $waiting);
        self::assertTrue($driver->remove('q', (string) $waiting[0]->id));
        $driver->push('q', $retry->withAttemptIncremented()); // back in line for a retry: still pending

        $progress = $driver->batch('q', 'b-1');
        self::assertNotNull($progress);
        self::assertSame([4, 1, 1, 1, 1], [$progress->total, $progress->completed, $progress->failed, $progress->cancelled, $progress->pending]);
        self::assertFalse($progress->finished);

        $driver->acknowledge('q', self::popped($driver));
        self::assertTrue($driver->batch('q', 'b-1')?->finished);
    }

    public function testRetryingADeadLetteredBatchJobMakesItPendingAgain(): void
    {
        $driver = $this->newDriver();
        $member = self::envelope(batchId: 'b-2');
        $driver->pushBatch('q', [$member]);
        $driver->fail('q', self::popped($driver), 'boom');
        self::assertTrue($driver->batch('q', 'b-2')?->finished);

        $driver->retryFailed('q', (string) $member->id);

        $progress = $driver->batch('q', 'b-2');
        self::assertSame([0, 1, false], [$progress?->failed, $progress?->pending, $progress?->finished]);
    }

    public function testAnUnknownBatchHasNoProgress(): void
    {
        self::assertNull($this->newDriver()->batch('q', 'never-dispatched'));
    }

    private static function envelope(JobPriority $priority = JobPriority::Normal, int $delaySeconds = 0, ?string $batchId = null): JobEnvelope
    {
        $now = new \DateTimeImmutable();

        return new JobEnvelope(job: new SampleJob(), id: JobIdentifier::at($now), createdAt: $now, priority: $priority, delaySeconds: $delaySeconds, queueName: 'q', batchId: $batchId);
    }

    private static function popped(QueueDriver $driver): JobEnvelope
    {
        $envelope = $driver->pop('q');
        self::assertNotNull($envelope);

        return $envelope;
    }

    /**
     * @param list<JobEnvelope> $envelopes
     * @return list<string>
     */
    private static function ids(array $envelopes): array
    {
        return array_map(static fn(JobEnvelope $envelope): string => (string) $envelope->id, $envelopes);
    }
}
