<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Unit\Property;

use Eris\Generators;
use Eris\TestTrait;
use KaririCode\Queue\Core\BatchProgress;
use KaririCode\Queue\Core\Driver\RedisDriverOptions;
use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Core\JobIdentifier;
use KaririCode\Queue\Core\JobIdentifierSequence;
use KaririCode\Queue\Enum\JobStatus;
use KaririCode\Queue\Exception\InvalidConfigurationException;
use KaririCode\Queue\Exception\InvalidInputException;
use KaririCode\Queue\Exception\MalformedPayloadException;
use KaririCode\Queue\Tests\Fixture\SampleJob;
use KaririCode\Queue\ValueObject\DispatchOptions;
use KaririCode\Queue\ValueObject\QueueConfiguration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Queue value objects keep the invariants they claim: UUIDv7 identifiers, the retry budget, legal options.
 *
 * Property-based (Spec V4.3.3 §19.3): each property runs over generated
 * inputs; a failure is shrunk to the smallest counterexample, and ERIS_SEED
 * reproduces a run.
 */
#[CoversClass(JobIdentifier::class)]
#[CoversClass(JobIdentifierSequence::class)]
#[CoversClass(BatchProgress::class)]
#[CoversClass(QueueConfiguration::class)]
#[CoversClass(DispatchOptions::class)]
final class ValueObjectPropertiesTest extends TestCase
{
    use TestTrait;

    #[Test]
    public function anIdentifierMintedAtAnyInstantIsAVersion7UuidThatEncodesIt(): void
    {
        $this->forAll(Generators::choose(0, 2 ** 47))
            ->then(function (int $ms): void {
                $id = JobIdentifier::at(self::instant($ms));

                self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $id->value);
                self::assertSame($ms, hexdec(substr(str_replace('-', '', $id->value), 0, 12)), 'the first 48 bits are the instant in ms');
                self::assertTrue($id->equals(new JobIdentifier($id->value)), 'it round-trips through the constructor');
            });
    }

    #[Test]
    public function identifiersSortLikeTheirInstants(): void
    {
        $this->forAll(Generators::choose(0, 2 ** 46), Generators::choose(1, 2 ** 20))
            ->then(function (int $ms, int $gap): void {
                self::assertLessThan(0, strcmp(JobIdentifier::at(self::instant($ms))->value, JobIdentifier::at(self::instant($ms + $gap))->value));
            });
    }

    #[Test]
    public function aJobRunsMaxRetriesPlusOneTimes(): void
    {
        $this->forAll(Generators::choose(0, 10), Generators::choose(0, 15))
            ->then(function (int $maxRetries, int $failedRuns): void {
                $now = new \DateTimeImmutable();
                $envelope = (new JobEnvelope(job: new SampleJob(), id: JobIdentifier::at($now), createdAt: $now, maxRetries: $maxRetries))->withStatus(JobStatus::Failed);
                for ($run = 0; $run < $failedRuns; ++$run) {
                    $envelope = $envelope->withAttemptIncremented();
                }

                self::assertSame($failedRuns <= $maxRetries, $envelope->canRetry());
            });
    }

    #[Test]
    public function dispatchOptionsExistOnlyWithLegalValues(): void
    {
        $this->forAll(Generators::choose(-5, 5), Generators::elements(null, -2, -1, 0, 1, 5))
            ->then(function (int $delay, ?int $maxRetries): void {
                $legal = $delay >= 0 && ($maxRetries === null || $maxRetries >= 0);

                self::assertSame($legal, self::constructs(static fn() => new DispatchOptions(delaySeconds: $delay, maxRetries: $maxRetries)));
            });
    }

    #[Test]
    public function aQueueConfigurationExistsOnlyWithLegalWorkerSettings(): void
    {
        $this->forAll(Generators::choose(-5, 50), Generators::choose(-5, 50), Generators::choose(0, 30), Generators::choose(-2, 5))
            ->then(function (int $minSleep, int $maxSleep, int $tenths, int $concurrency): void {
                $legal = $minSleep > 0 && $maxSleep >= $minSleep && $tenths >= 10 && $concurrency >= 1;
                $build = static fn() => new QueueConfiguration(
                    workerMinSleepMs: (float) $minSleep,
                    workerMaxSleepMs: (float) $maxSleep,
                    workerBackoffMultiplier: $tenths / 10,
                    workerConcurrency: $concurrency,
                );

                self::assertSame($legal, self::constructs($build));
            });
    }

    #[Test]
    public function aRedisLeaseLastsAtLeastOneSecond(): void
    {
        $this->forAll(Generators::choose(-5, 600))
            ->then(function (int $lease): void {
                self::assertSame($lease >= 1, self::constructs(static fn() => new RedisDriverOptions(leaseSeconds: $lease)));
            });
    }

    #[Test]
    public function batchProgressAddsUp(): void
    {
        $this->forAll(Generators::choose(0, 20), Generators::choose(0, 20), Generators::choose(0, 20), Generators::choose(0, 20))
            ->then(function (int $total, int $completed, int $failed, int $cancelled): void {
                $settled = $completed + $failed + $cancelled;
                $build = static fn() => new BatchProgress('b', $total, $completed, $failed, $cancelled);
                if ($settled > $total) {
                    self::assertFalse(self::constructs($build), 'more settled jobs than the batch holds');

                    return;
                }
                $progress = $build();

                self::assertSame($total - $settled, $progress->pending);
                self::assertSame($progress->pending === 0, $progress->finished);
            });
    }

    #[Test]
    public function sequenceKeepsIssueOrderWhateverTheClockDoes(): void
    {
        $this->forAll(Generators::seq(Generators::choose(-3, 3)))
            ->then(function (array $steps): void {
                $sequence = new JobIdentifierSequence();
                $ms = 1_759_320_000_000;
                $latest = PHP_INT_MIN;
                $previous = '';
                foreach ($steps as $step) {
                    self::assertIsInt($step);
                    $ms += $step; // the clock may stand still or step back
                    $latest = max($latest, $ms);
                    $id = $sequence->next(self::instant($ms))->value;

                    self::assertLessThan(0, strcmp($previous, $id), 'each ID sorts after the one before');
                    self::assertSame(\sprintf('%012x', $latest), str_replace('-', '', substr($id, 0, 13)), 'stamped with the latest millisecond');
                    $previous = $id;
                }
            });
    }

    private static function instant(int $ms): \DateTimeImmutable
    {
        return (new \DateTimeImmutable('@' . intdiv($ms, 1000)))->modify('+' . ($ms % 1000) . ' milliseconds');
    }

    private static function constructs(\Closure $build): bool
    {
        try {
            $build();

            return true;
        } catch (InvalidConfigurationException|InvalidInputException|MalformedPayloadException) {
            return false;
        }
    }
}
