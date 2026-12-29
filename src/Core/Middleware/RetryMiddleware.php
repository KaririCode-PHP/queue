<?php

declare(strict_types=1);

namespace KaririCode\Queue\Core\Middleware;

use KaririCode\AsyncPrimitives\Core\Retry\RetryConfiguration;
use KaririCode\Queue\Contract\JobMiddleware;
use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Exception\PermanentFailureException;
use KaririCode\Queue\Exception\UnprocessableJobException;

/**
 * Classifies job failures as retriable or permanent.
 *
 * Retry scheduling (backoff, re-enqueue, dead-letter routing) belongs to
 * JobQueue, the only place that knows the attempt count and the
 * driver. This middleware answers a single question: should this failure
 * be retried at all? When the predicate rejects an exception, it is
 * wrapped in PermanentFailureException::ofJob() and the job goes
 * straight
 * to the dead-letter queue, keeping the original error as the previous
 * exception (ADR-008).
 *
 * Without a predicate, kariricode/async-primitives'
 * RetryConfiguration::isTransient() decides by the category
 * kariricode/exception gives the failure: Runtime, Conflict,
 * ResourceExhausted and DeadlineExceeded are retried; the other families,
 * an \Error and a \LogicException are not; exceptions from outside the
 * contract are.
 *
 * Preconditions: the predicate receives the failure and returns whether a
 * retry may help; an UnprocessableJobException passes through unchanged.
 *
 * Thread-safety: holds only the predicate.
 *
 * Side effects: none: it rethrows the failure, or throws it wrapped as
 * permanent.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Queue\Contract\Job;
 * use KaririCode\Queue\Contract\JobHandler;
 * use KaririCode\Queue\Core\Driver\MemoryDriver;
 * use KaririCode\Queue\Core\JobEnvelope;
 * use KaririCode\Queue\Core\JobQueue;
 * use KaririCode\Queue\Core\Middleware\RetryMiddleware;
 *
 * final readonly class SendInvoice implements Job
 * {
 *     public function __construct(public int $invoiceId) {}
 * }
 *
 * $queue = new JobQueue(new MemoryDriver());
 * $queue->addMiddleware(new RetryMiddleware(fn (Throwable $e) => !$e instanceof DomainException));
 * $queue->registerHandler(SendInvoice::class, new class implements JobHandler {
 *     public function handle(Job $job, JobEnvelope $envelope): void
 *     {
 *         throw new DomainException('invoice already cancelled');
 *     }
 * });
 * $queue->dispatch(new SendInvoice(42));
 * $queue->processNext();
 *
 * assert($queue->status()->failed === 1 && $queue->status()->pending === 0);   // no retry
 * ```
 *
 * References: ADR-004 (Middleware Pipeline over Stamp and Trait Patterns);
 * ADR-012 (Exceptions, the QU Code Block 4000–4099 and the Service
 * Provider); ADR-018 (Retry by Category); ADR-019 (One Final Class per
 * Failure); KaririCode Specification ADR-001 (decision 4).
 *
 * @see https://symfony.com/doc/current/messenger.html#retries-failures
 *
 * @since 4.0.0
 *
 * @api
 */
final class RetryMiddleware implements JobMiddleware
{
    /** @var (\Closure(\Throwable): bool)|null */
    private readonly ?\Closure $predicate;

    /**
     * @param (callable(\Throwable): bool)|null $isRetriable
     */
    public function __construct(?callable $isRetriable = null)
    {
        $this->predicate = $isRetriable === null ? null : $isRetriable(...);
    }

    #[\Override]
    public function process(JobEnvelope $envelope, callable $next): void
    {
        try {
            $next($envelope);
        } catch (\Throwable $throwable) {
            if ($throwable instanceof UnprocessableJobException) {
                throw $throwable;
            }

            $retriable = $this->predicate !== null
                ? ($this->predicate)($throwable)
                : RetryConfiguration::isTransient($throwable);

            if (!$retriable) {
                throw PermanentFailureException::ofJob($envelope->id->value, $throwable);
            }

            throw $throwable;
        }
    }
}
