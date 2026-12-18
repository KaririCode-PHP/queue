<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Unit\Core\Driver;

use KaririCode\Queue\Contract\QueueDriver;
use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Core\JobIdentifier;
use KaririCode\Queue\Enum\JobPriority;
use KaririCode\Queue\Enum\JobStatus;
use KaririCode\Queue\Exception\InvalidConfigurationException;
use KaririCode\Queue\Tests\Fixture\ReadsContractDefaults;
use KaririCode\Queue\Tests\Fixture\SampleJob;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The QueueInspector contract and batch accounting, run against every driver
 * that keeps jobs, so each one proves the same behaviour (ADR-014).
 */
abstract class QueueInspectorContractTestCase extends TestCase
{
    use ReadsContractDefaults;

    abstract protected function newDriver(): QueueDriver;

    #[Test]
    public function optionalArgumentsKeepTheContractsDefaults(): void
    {
        $driver = $this->newDriver();

        self::assertSame(self::optionalArguments(), self::optionalArguments($driver::class));
        self::assertNull($driver->pop('q'));
        self::assertSame([], $driver->peek('q'));
        self::assertSame([], $driver->failed('q'));
    }

    #[Test]
    public function peekListsWaitingJobsInPopOrderAndLeavesDelayedOnesOut(): void
    {
        $driver = $this->newDriver();
        $low = self::envelope(priority: JobPriority::Low);
        $normal = self::envelope();
        $high = self::envelope(priority: JobPriority::High);
        $driver->push('q', $low);
        $driver->push('q', $normal);
        $driver->push('q', $high);
        $driver->push('q', self::envelope(delaySeconds: 60));

        self::assertSame(self::ids([$high, $normal, $low]), self::ids($driver->peek('q')));
        self::assertSame(self::ids([$normal]), self::ids($driver->peek('q', limit: 1, offset: 1)));
        self::assertSame(self::ids([$normal, $low]), self::ids($driver->peek('q', limit: 5, offset: 1)));
        self::assertSame($high->id->value, $driver->pop('q')?->id->value, 'peek showed what pop takes');
    }

    #[Test]
    public function aPageHoldsAtLeastOneJobAndStartsAtZero(): void
    {
        $driver = $this->newDriver();

        foreach ([[0, 0], [1, -1]] as [$limit, $offset]) {
            try {
                $driver->peek('q', $limit, $offset);
                self::fail(sprintf('limit %d, offset %d was accepted', $limit, $offset));
            } catch (InvalidConfigurationException $e) {
                self::assertSame(4001, $e->getCode());
            }
        }

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionCode(4001);
        $driver->failed('q', 0);
    }

    #[Test]
    public function findSeesWaitingAndInFlightJobsUntilAcknowledged(): void
    {
        $driver = $this->newDriver();
        $envelope = self::envelope();
        $driver->push('q', $envelope);

        self::assertSame($envelope->id->value, $driver->find('q', $envelope->id->value)?->id->value);
        $driver->acknowledge('q', self::popped($driver));
        self::assertNull($driver->find('q', $envelope->id->value));
    }

    #[Test]
    public function onlyWaitingJobsCanBeRemoved(): void
    {
        $driver = $this->newDriver();
        $inFlight = self::envelope();
        $driver->push('q', $inFlight);
        $driver->pop('q');
        $waiting = self::envelope();
        $driver->push('q', $waiting);

        self::assertFalse($driver->remove('q', $inFlight->id->value), 'a job in flight belongs to its worker');
        self::assertNotNull($driver->find('q', $inFlight->id->value));
        self::assertTrue($driver->remove('q', $waiting->id->value));
        self::assertFalse($driver->remove('q', $waiting->id->value), 'already gone');
        self::assertSame(0, $driver->size('q'));
    }

    #[Test]
    public function moveKeepsTheJobAndItsDelayButRefusesBatchJobs(): void
    {
        $driver = $this->newDriver();
        $single = self::envelope();
        $delayed = self::envelope(delaySeconds: 60);
        $member = self::envelope(batchId: 'b-move');
        $driver->push('q', $single);
        $driver->push('q', $delayed);
        $driver->pushBatch('q', [$member]);

        self::assertTrue($driver->move($single->id->value, 'q', 'other'));
        self::assertTrue($driver->move($delayed->id->value, 'q', 'other'));
        self::assertFalse($driver->move($member->id->value, 'q', 'other'), 'batch progress is counted in its own queue');

        $moved = $driver->pop('other');
        self::assertSame($single->id->value, $moved?->id->value);
        self::assertSame('other', $moved->queueName);
        self::assertNull($driver->pop('other'), 'the moved delayed job is still delayed');
        self::assertNotNull($driver->find('other', $delayed->id->value));
    }

    #[Test]
    public function statusReportsWhatTheStoreHolds(): void
    {
        $driver = $this->newDriver();
        foreach ([self::envelope(), self::envelope(), self::envelope(), self::envelope(), self::envelope(), self::envelope(delaySeconds: 60)] as $envelope) {
            $driver->push('q', $envelope);
        }
        $driver->pop('q');
        $driver->pop('q');
        $driver->fail('q', self::popped($driver), 'boom');

        $status = $driver->status('q');

        // 2 ready and 1 delayed are pending, 2 reserved, 1 dead-lettered: each count is told apart
        self::assertSame([3, 2, 1, 6], [$status->pending, $status->processing, $status->failed, $status->total]);
        self::assertFalse($status->isEmpty());
        self::assertTrue($driver->status('another')->isEmpty());
    }

    #[Test]
    public function deadLettersAreListedNewestFirstAndCanBeRetried(): void
    {
        $driver = $this->newDriver();
        foreach ([self::envelope(), self::envelope(), self::envelope()] as $envelope) {
            $driver->push('q', $envelope);
        }
        $deadLetters = [];
        for ($i = 0; $i < 3; ++$i) { // hand-built ids share a millisecond, so pop order is not push order
            $deadLetters[] = $popped = self::popped($driver);
            $driver->fail('q', $popped, 'boom');
        }
        [$oldest, $middle, $newest] = $deadLetters; // in the order they were dead-lettered

        self::assertSame(self::ids([$newest, $middle, $oldest]), self::ids($driver->failed('q')));
        self::assertSame(self::ids([$newest]), self::ids($driver->failed('q', 1)));
        self::assertTrue($driver->retryFailed('q', $middle->id->value), 'found between two others, and only it leaves');
        self::assertFalse($driver->retryFailed('q', $middle->id->value), 'no longer dead-lettered');
        self::assertSame(self::ids([$newest, $oldest]), self::ids($driver->failed('q')));
        // A retry is an enqueue: within one millisecond the Redis driver breaks the tie by job ID (ADR-015)
        self::nextMillisecond();
        self::assertTrue($driver->retryFailed('q', $newest->id->value), 'the newest one too');
        self::assertSame(self::ids([$oldest]), self::ids($driver->failed('q')));

        $retried = self::popped($driver);
        self::assertSame($middle->id->value, $retried->id->value, 'back in line in the order retried');
        self::assertSame([0, JobStatus::Pending, null], [$retried->attempts, $retried->status, $retried->failReason]);
    }

    #[Test]
    public function failingKeepsTheReasonTheEnvelopeAlreadyCarries(): void
    {
        $driver = $this->newDriver();
        $driver->push('q', self::envelope());

        $driver->fail('q', self::popped($driver)->withFailed('the first reason', new \DateTimeImmutable()), 'the second reason');

        self::assertSame('the first reason', $driver->failed('q')[0]->failReason ?? null);
    }

    #[Test]
    public function batchProgressCountsEachJobOnce(): void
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
        self::assertTrue($driver->remove('q', $waiting[0]->id->value));
        $driver->push('q', $retry->withAttemptIncremented()); // back in line for a retry: still pending

        $progress = $driver->batch('q', 'b-1');
        self::assertNotNull($progress);
        self::assertSame([4, 1, 1, 1, 1], [$progress->total, $progress->completed, $progress->failed, $progress->cancelled, $progress->pending]);
        self::assertFalse($progress->finished);

        $driver->acknowledge('q', self::popped($driver));
        self::assertTrue($driver->batch('q', 'b-1')?->finished);
    }

    #[Test]
    public function retryingADeadLetteredBatchJobMakesItPendingAgain(): void
    {
        $driver = $this->newDriver();
        $member = self::envelope(batchId: 'b-2');
        $driver->pushBatch('q', [$member]);
        $driver->fail('q', self::popped($driver), 'boom');
        $dead = $driver->batch('q', 'b-2');
        self::assertTrue($dead?->finished);

        $driver->retryFailed('q', $member->id->value);

        $progress = $driver->batch('q', 'b-2');
        self::assertSame([0, 1, false], [$progress?->failed, $progress?->pending, $progress?->finished]);
    }

    #[Test]
    public function anUnknownBatchHasNoProgress(): void
    {
        self::assertNull($this->newDriver()->batch('q', 'never-dispatched'));
    }

    private static function envelope(JobPriority $priority = JobPriority::Normal, int $delaySeconds = 0, ?string $batchId = null): JobEnvelope
    {
        $now = new \DateTimeImmutable();

        return new JobEnvelope(job: new SampleJob(), id: JobIdentifier::at($now), createdAt: $now, priority: $priority, delaySeconds: $delaySeconds, queueName: 'q', batchId: $batchId);
    }

    /**
     * Waits until the wall clock, which the drivers read, passes the current
     * millisecond: an enqueue after it sorts after every enqueue before it.
     */
    private static function nextMillisecond(): void
    {
        $now = (int) floor(microtime(true) * 1000);

        while ((int) floor(microtime(true) * 1000) <= $now) {
            usleep(100);
        }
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
        return array_map(static fn(JobEnvelope $envelope): string => $envelope->id->value, $envelopes);
    }
}
