<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Unit\Core\Middleware;

use KaririCode\AsyncPrimitives\Contract\MetricsCollector;
use KaririCode\AsyncPrimitives\Core\Monitor\InMemoryMetricsCollector;
use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Core\JobIdentifier;
use KaririCode\Queue\Core\Middleware\DeduplicationMiddleware;
use KaririCode\Queue\Tests\Fixture\ManualClock;
use KaririCode\Queue\Tests\Fixture\ReadsMetrics;
use KaririCode\Queue\Tests\Fixture\SampleJob;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(DeduplicationMiddleware::class)]
final class DeduplicationMiddlewareTest extends TestCase
{
    use ReadsMetrics;

    #[Test]
    public function collectorFailurePreservesTheDeduplicationDecision(): void
    {
        $metrics = $this->createMock(MetricsCollector::class);
        $metrics->expects(self::once())->method('increment')->with('queue.job.deduplicated')->willThrowException(new \RuntimeException());
        $middleware = new DeduplicationMiddleware(metrics: $metrics);
        $envelope = $this->envelope();
        $calls = 0;
        $job = static function () use (&$calls): void {
            ++$calls;
        };
        $middleware->process($envelope, $job);
        $middleware->process($envelope, $job);
        self::assertSame(1, $calls);
    }

    #[Test]
    public function failedAttemptDoesNotBlockTheRetryOfTheSameJob(): void
    {
        $middleware = new DeduplicationMiddleware();
        $envelope = $this->envelope();
        $runs = 0;

        try {
            $middleware->process($envelope, static function () use (&$runs): void {
                ++$runs;

                throw new \RuntimeException('transient');
            });
        } catch (\RuntimeException) {
        }

        $middleware->process($envelope, static function () use (&$runs): void {
            ++$runs;
        });

        self::assertSame(2, $runs);
    }

    #[Test]
    public function completedJobIsSkippedWithinTheTtl(): void
    {
        $metrics = new InMemoryMetricsCollector();
        $middleware = new DeduplicationMiddleware(metrics: $metrics);
        $envelope = $this->envelope();
        $runs = 0;
        $job = static function () use (&$runs): void {
            ++$runs;
        };

        $middleware->process($envelope, $job);
        $middleware->process($envelope, $job);

        self::assertSame(1, $runs);
        self::assertSame(1, self::counter($metrics, 'queue.job.deduplicated'));
    }

    #[Test]
    public function dedupKeyCollapsesLogicalDuplicates(): void
    {
        $middleware = new DeduplicationMiddleware();
        $runs = 0;
        $job = static function () use (&$runs): void {
            ++$runs;
        };

        $middleware->process($this->envelope()->withStamp('dedup_key', 'welcome:42'), $job);
        $middleware->process($this->envelope()->withStamp('dedup_key', 'welcome:42'), $job);

        self::assertSame(1, $runs);
    }

    #[Test]
    public function entriesExpireAfterTheTtl(): void
    {
        $middleware = new DeduplicationMiddleware(ttlSeconds: 0.05, clock: $clock = new ManualClock());
        $envelope = $this->envelope();
        $runs = 0;
        $job = static function () use (&$runs): void {
            ++$runs;
        };

        $middleware->process($envelope, $job);
        $clock->advance(0.08);
        $middleware->process($envelope, $job);

        self::assertSame(2, $runs);
    }

    #[Test]
    public function duplicateArrivingWhileTheOriginalRunsIsSkipped(): void
    {
        $middleware = new DeduplicationMiddleware();
        $envelope = $this->envelope();
        $innerRuns = 0;

        $middleware->process($envelope, static function (JobEnvelope $running) use ($middleware, &$innerRuns): void {
            $middleware->process($running, static function () use (&$innerRuns): void {
                ++$innerRuns;
            });
        });

        self::assertSame(0, $innerRuns);
    }

    #[Test]
    public function distinctJobsWithoutAKeyAreNotDuplicates(): void
    {
        $middleware = new DeduplicationMiddleware();
        $runs = 0;

        foreach ([$this->envelope(), $this->envelope(), $this->envelope()->withStamp('dedup_key', ''), $this->envelope()->withStamp('dedup_key', '')] as $envelope) {
            $middleware->process($envelope, static function () use (&$runs): void {
                ++$runs;
            });
        }

        self::assertSame(4, $runs, 'without a key, or with an empty one, the job ID is the key');
    }

    #[Test]
    public function anEntryExpiresExactlyAtTheTtl(): void
    {
        $middleware = new DeduplicationMiddleware(ttlSeconds: 10.0, clock: $clock = new ManualClock('2026-11-27 12:00:00.000000'));
        $envelope = $this->envelope();
        $runs = 0;
        $run = static function () use (&$runs): void {
            ++$runs;
        };

        $middleware->process($envelope, $run);
        $clock->advance(9.999);
        $middleware->process($envelope, $run);
        $clock->advance(0.001);
        $middleware->process($envelope, $run);

        self::assertSame(2, $runs, 'skipped before ten seconds, run again at ten');
    }

    private function envelope(): JobEnvelope
    {
        return new JobEnvelope(job: new SampleJob(), id: JobIdentifier::at(new \DateTimeImmutable()), createdAt: new \DateTimeImmutable());
    }
}
