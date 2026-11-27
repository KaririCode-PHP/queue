<?php

declare(strict_types=1);

namespace KaririCode\Queue\Middleware;

use KaririCode\AsyncPrimitives\Retry\RetryConfiguration;
use KaririCode\Queue\Contract\JobMiddleware;
use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Exception\JobException;

/**
 * Classifies job failures as retriable or permanent.
 *
 * Retry scheduling (backoff, re-enqueue, dead-letter routing) belongs to
 * JobQueue, the only place that knows the attempt count and the
 * driver. This middleware answers a single question: should this failure
 * be retried at all? When the predicate rejects an exception, it is
 * wrapped in JobException::permanentFailure() and the job goes straight
 * to the dead-letter queue, keeping the original error as the previous
 * exception (ADR-008).
 *
 * Without a predicate every failure is retriable.
 *
 * Example:
 *
 *     use KaririCode\Queue\Middleware\RetryMiddleware;
 *
 *     // Retry everything except domain rejections, which are dead-lettered at once
 *     $queue->addMiddleware(new RetryMiddleware(
 *         static fn (\Throwable $e): bool => !$e instanceof \DomainException,
 *     ));
 *
 * References: ADR-004 (Middleware Pipeline over Stamp/Trait Patterns);
 * ADR-012 (Contract Exception Families and Service Provider).
 *
 * @since 4.0.0
 */
final class RetryMiddleware implements JobMiddleware
{
    /** @var (\Closure(\Throwable): bool)|null */
    private readonly ?\Closure $isRetriable;

    /**
     * @param (callable(\Throwable): bool)|null $isRetriable
     */
    public function __construct(?callable $isRetriable = null)
    {
        $this->isRetriable = $isRetriable === null ? null : $isRetriable(...);
    }

    #[\Override]
    public function process(JobEnvelope $envelope, callable $next): void
    {
        try {
            $next($envelope);
        } catch (\Throwable $throwable) {
            if ($throwable instanceof JobException && $throwable->isPermanent()) {
                throw $throwable;
            }

            $retriable = $this->isRetriable !== null
                ? ($this->isRetriable)($throwable)
                : RetryConfiguration::isTransient($throwable);

            if (!$retriable) {
                throw JobException::permanentFailure((string) $envelope->id, $throwable);
            }

            throw $throwable;
        }
    }
}
