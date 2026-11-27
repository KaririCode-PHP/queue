<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Unit\Middleware;

use KaririCode\Contract\Exception\Configuration;
use KaririCode\Contract\Exception\Runtime;
use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Core\JobIdentifier;
use KaririCode\Queue\Exception\JobException;
use KaririCode\Queue\Middleware\RetryMiddleware;
use KaririCode\Queue\Tests\Fixture\SampleJob;
use PHPUnit\Framework\TestCase;

final class RetryMiddlewareTest extends TestCase
{
    public function testRejectedFailureBecomesPermanentAndKeepsItsCause(): void
    {
        $cause = new \DomainException('invalid payload');
        $middleware = new RetryMiddleware(static fn(\Throwable $e): bool => !$e instanceof \DomainException);

        try {
            $middleware->process($this->envelope(), static fn() => throw $cause);
            self::fail('JobException expected');
        } catch (JobException $exception) {
            self::assertTrue($exception->isPermanent());
            self::assertSame($cause, $exception->getPrevious());
        }
    }

    public function testRetriableFailureIsRethrownUnchanged(): void
    {
        $cause = new \RuntimeException('timeout talking to SMTP');
        $middleware = new RetryMiddleware(static fn(\Throwable $e): bool => true);

        try {
            $middleware->process($this->envelope(), static fn() => throw $cause);
            self::fail('RuntimeException expected');
        } catch (\RuntimeException $exception) {
            self::assertSame($cause, $exception);
        }
    }

    public function testAcceptsAnyCallableAsPredicate(): void
    {
        $middleware = new RetryMiddleware('is_object');

        $this->expectException(\LogicException::class);
        $middleware->process($this->envelope(), static fn() => throw new \LogicException('retriable'));
    }

    public function testPermanentFailureIsNotWrappedTwice(): void
    {
        $permanent = JobException::permanentFailure('job-1', new \RuntimeException('bad'));
        $middleware = new RetryMiddleware(static fn(\Throwable $e): bool => false);

        try {
            $middleware->process($this->envelope(), static fn() => throw $permanent);
            self::fail('JobException expected');
        } catch (JobException $exception) {
            self::assertSame($permanent, $exception);
        }
    }

    private function envelope(): JobEnvelope
    {
        return new JobEnvelope(job: new SampleJob(), id: JobIdentifier::at(new \DateTimeImmutable()), createdAt: new \DateTimeImmutable());
    }

    public function testWithoutPredicateANonRuntimeFamilyIsNotRetried(): void
    {
        $cause = new class ('misconfigured') extends \LogicException implements Configuration {};

        try {
            (new RetryMiddleware())->process($this->envelope(), static fn() => throw $cause);
            self::fail('Expected a permanent failure.');
        } catch (JobException $exception) {
            self::assertTrue($exception->isPermanent());
            self::assertSame($cause, $exception->getPrevious());
        }
    }

    public function testWithoutPredicateARuntimeFamilyIsRethrownForRetry(): void
    {
        $cause = new class ('store unavailable') extends \RuntimeException implements Runtime {};

        try {
            (new RetryMiddleware())->process($this->envelope(), static fn() => throw $cause);
            self::fail('Expected the failure to propagate.');
        } catch (\Throwable $exception) {
            self::assertSame($cause, $exception);
        }
    }
}
