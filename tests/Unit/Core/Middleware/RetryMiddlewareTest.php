<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Unit\Core\Middleware;

use KaririCode\Contract\Exception\Configuration;
use KaririCode\Contract\Exception\Runtime;
use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Core\JobIdentifier;
use KaririCode\Queue\Core\Middleware\RetryMiddleware;
use KaririCode\Queue\Exception\PermanentFailureException;
use KaririCode\Queue\Exception\UnprocessableJobException;
use KaririCode\Queue\Tests\Fixture\SampleJob;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(RetryMiddleware::class)]
final class RetryMiddlewareTest extends TestCase
{
    #[Test]
    public function rejectedFailureBecomesPermanentAndKeepsItsCause(): void
    {
        $cause = new \DomainException('invalid payload');
        $middleware = new RetryMiddleware(static fn(\Throwable $e): bool => !$e instanceof \DomainException);

        try {
            $middleware->process($this->envelope(), static fn() => throw $cause);
            self::fail('UnprocessableJobException expected');
        } catch (UnprocessableJobException $exception) {
            self::assertSame(4023, $exception->getCode());
            self::assertSame($cause, $exception->getPrevious());
        }
    }

    #[Test]
    public function retriableFailureIsRethrownUnchanged(): void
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

    #[Test]
    public function acceptsAnyCallableAsPredicate(): void
    {
        $middleware = new RetryMiddleware('is_object');

        $this->expectException(\LogicException::class);
        $middleware->process($this->envelope(), static fn() => throw new \LogicException('retriable'));
    }

    #[Test]
    public function permanentFailureIsNotWrappedTwice(): void
    {
        $permanent = PermanentFailureException::ofJob('job-1', new \RuntimeException('bad'));
        $middleware = new RetryMiddleware(static fn(\Throwable $e): bool => false);

        try {
            $middleware->process($this->envelope(), static fn() => throw $permanent);
            self::fail('UnprocessableJobException expected');
        } catch (UnprocessableJobException $exception) {
            self::assertSame($permanent, $exception);
        }
    }

    private function envelope(): JobEnvelope
    {
        return new JobEnvelope(job: new SampleJob(), id: JobIdentifier::at(new \DateTimeImmutable()), createdAt: new \DateTimeImmutable());
    }

    #[Test]
    public function withoutPredicateANonRuntimeFamilyIsNotRetried(): void
    {
        $cause = new class ('misconfigured') extends \LogicException implements Configuration {};

        try {
            (new RetryMiddleware())->process($this->envelope(), static fn() => throw $cause);
            self::fail('Expected a permanent failure.');
        } catch (UnprocessableJobException $exception) {
            self::assertSame(4023, $exception->getCode());
            self::assertSame($cause, $exception->getPrevious());
        }
    }

    #[Test]
    public function withoutPredicateARuntimeFamilyIsRethrownForRetry(): void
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
