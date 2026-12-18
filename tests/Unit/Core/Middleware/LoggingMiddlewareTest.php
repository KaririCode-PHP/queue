<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Unit\Core\Middleware;

use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Core\JobIdentifier;
use KaririCode\Queue\Core\Middleware\LoggingMiddleware;
use KaririCode\Queue\Tests\Fixture\SampleJob;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(LoggingMiddleware::class)]
final class LoggingMiddlewareTest extends TestCase
{
    /** @var list<array{string, array<string, mixed>}> */
    private array $lines = [];

    #[Test]
    public function logsTheStartAndTheCompletionWithItsDuration(): void
    {
        $envelope = self::envelope();

        $this->middleware()->process($envelope, static fn() => usleep(2_000));

        self::assertSame(['Processing job', 'Job completed'], array_column($this->lines, 0));
        self::assertSame(
            ['job_id' => $envelope->id->value, 'job_class' => SampleJob::class, 'attempt' => 1, 'queue' => 'mail'],
            $this->lines[0][1],
        );
        self::assertSame(['job_id', 'job_class', 'attempt', 'queue', 'duration_ms'], array_keys($this->lines[1][1]));
        self::assertDuration($this->lines[1][1]['duration_ms'] ?? null);
    }

    #[Test]
    public function logsTheFailureAndRethrowsIt(): void
    {
        $error = new \RuntimeException('smtp down');

        try {
            $this->middleware()->process(self::envelope(), static fn() => throw $error);
            self::fail('rethrown');
        } catch (\RuntimeException $caught) {
            self::assertSame($error, $caught);
        }

        self::assertSame(['Processing job', 'Job failed'], array_column($this->lines, 0));
        self::assertSame('smtp down', $this->lines[1][1]['error'] ?? null);
        self::assertSame(['job_id', 'job_class', 'attempt', 'queue', 'duration_ms', 'error'], array_keys($this->lines[1][1]));
        self::assertDuration($this->lines[1][1]['duration_ms'] ?? null, atLeast: 0.0);
    }

    /** Milliseconds, rounded to two decimals */
    private static function assertDuration(mixed $duration, float $atLeast = 1.0): void
    {
        self::assertIsFloat($duration);
        self::assertGreaterThanOrEqual($atLeast, $duration);
        self::assertLessThan(1000.0, $duration);
        self::assertSame(round($duration, 2), $duration);
    }

    private function middleware(): LoggingMiddleware
    {
        return new LoggingMiddleware(function (string $message, array $context): void {
            $this->lines[] = [$message, $context];
        });
    }

    private static function envelope(): JobEnvelope
    {
        $now = new \DateTimeImmutable();

        return new JobEnvelope(job: new SampleJob(), id: JobIdentifier::at($now), createdAt: $now, attempts: 1, queueName: 'mail');
    }
}
