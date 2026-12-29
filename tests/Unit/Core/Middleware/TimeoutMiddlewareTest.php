<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Unit\Core\Middleware;

use KaririCode\AsyncPrimitives\Contract\MetricsCollector;
use KaririCode\AsyncPrimitives\Core\Monitor\InMemoryMetricsCollector;
use KaririCode\AsyncPrimitives\Exception\TimeoutException;
use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Core\JobIdentifier;
use KaririCode\Queue\Core\Middleware\TimeoutMiddleware;
use KaririCode\Queue\Tests\Fixture\ReadsMetrics;
use KaririCode\Queue\Tests\Fixture\SampleJob;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresFunction;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(TimeoutMiddleware::class)]
final class TimeoutMiddlewareTest extends TestCase
{
    use ReadsMetrics;

    #[RequiresFunction('pcntl_alarm')]
    #[Test]
    #[Group('fail-closed')]
    public function hardTimeoutInterruptsARunningJob(): void
    {
        $middleware = new TimeoutMiddleware();
        $start = microtime(true);

        try {
            $middleware->process($this->envelope()->withStamp('timeout', 1), static function (): void {
                $deadline = microtime(true) + 5.0;

                while (microtime(true) < $deadline) {
                    // busy work, interruptible between opcodes
                }
            });
            self::fail('TimeoutException expected');
        } catch (TimeoutException) {
            self::assertLessThan(3.0, microtime(true) - $start);
        }
    }

    #[RequiresFunction('pcntl_alarm')]
    #[Test]
    public function signalStateIsRestoredAfterTheJob(): void
    {
        $handlerBefore = pcntl_signal_get_handler(\SIGALRM);
        $asyncBefore = pcntl_async_signals();

        (new TimeoutMiddleware())->process($this->envelope(), static function (): void {});

        self::assertSame($handlerBefore, pcntl_signal_get_handler(\SIGALRM));
        self::assertSame($asyncBefore, pcntl_async_signals());
        self::assertSame(0, pcntl_alarm(0), 'no alarm may be left pending');
    }

    #[Test]
    public function collectorFailureAfterAnOverrunCannotFailACompletedJob(): void
    {
        $metrics = $this->createMock(MetricsCollector::class);
        $metrics->expects(self::once())->method('increment')->with('queue.job.timeout_overrun')->willThrowException(new \RuntimeException());
        $middleware = new TimeoutMiddleware(timeoutSeconds: 0.01, metrics: $metrics);
        $calls = 0;
        $fiber = new \Fiber(function () use ($middleware, &$calls): void {
            $middleware->process($this->envelope(), static function () use (&$calls): void {
                usleep(20_000);
                ++$calls;
            });
        });
        $fiber->start();
        self::assertTrue($fiber->isTerminated());
        self::assertSame(1, $calls);
    }

    #[Test]
    public function overrunInsideAFiberIsRecordedButDoesNotFailTheJob(): void
    {
        $metrics = new InMemoryMetricsCollector();
        $middleware = new TimeoutMiddleware(timeoutSeconds: 0.01, metrics: $metrics);
        $envelope = $this->envelope();

        $fiber = new \Fiber(static function () use ($middleware, $envelope): void {
            $middleware->process($envelope, static function (): void {
                usleep(50_000);
            });
        });
        $fiber->start();

        self::assertTrue($fiber->isTerminated());
        self::assertSame(1, self::counter($metrics, 'queue.job.timeout_overrun'));
    }

    #[Test]
    public function anOverrunWithoutMetricsIsNotAnError(): void
    {
        $middleware = new TimeoutMiddleware(timeoutSeconds: 0.01);
        $ran = false;

        $fiber = new \Fiber(function () use ($middleware, &$ran): void {
            $middleware->process($this->envelope(), static function () use (&$ran): void {
                usleep(20_000);
                $ran = true;
            });
        });
        $fiber->start();

        self::assertTrue($ran);
        self::assertTrue($fiber->isTerminated(), 'finished late, not failed');
    }

    #[Test]
    public function aTimeoutExceptionThrownByTheJobIsAFailureNotAnOverrun(): void
    {
        $metrics = new InMemoryMetricsCollector();
        $middleware = new TimeoutMiddleware(timeoutSeconds: 60.0, metrics: $metrics);
        $ownTimeout = null;

        $fiber = new \Fiber(static function () use (&$ownTimeout): void {
            try {
                (new \KaririCode\AsyncPrimitives\Core\Timeout\TimeoutExecutor(new \KaririCode\AsyncPrimitives\Core\Timeout\TimeoutConfiguration(defaultSeconds: 0.001)))
                    ->execute(static fn() => usleep(20_000));
            } catch (TimeoutException $e) {
                $ownTimeout = $e; // a late-completion report from the job's own executor
            }
        });
        $fiber->start();
        self::assertInstanceOf(TimeoutException::class, $ownTimeout);

        try {
            $middleware->process($this->envelope(), static fn() => throw $ownTimeout);
            self::fail('the job failure must propagate');
        } catch (TimeoutException $propagated) {
            self::assertSame($ownTimeout, $propagated);
            self::assertSame(0, self::counter($metrics, 'queue.job.timeout_overrun'));
        }
    }

    #[Test]
    public function nonPositiveTimeoutDisablesTheMiddleware(): void
    {
        $ran = false;

        (new TimeoutMiddleware(timeoutSeconds: 0.0))->process($this->envelope(), static function () use (&$ran): void {
            $ran = true;
        });

        self::assertTrue($ran);
    }

    private function envelope(): JobEnvelope
    {
        return new JobEnvelope(job: new SampleJob(), id: JobIdentifier::at(new \DateTimeImmutable()), createdAt: new \DateTimeImmutable());
    }
}
