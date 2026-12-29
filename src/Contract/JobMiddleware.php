<?php

declare(strict_types=1);

namespace KaririCode\Queue\Contract;

use KaririCode\Queue\Core\JobEnvelope;

/**
 * Middleware wrapping job processing.
 *
 * Follows the Chain of Responsibility pattern: each middleware
 * receives the envelope and a $next callable. It may modify
 * the envelope, short-circuit processing, or add pre/post logic.
 *
 * This design is inspired by Symfony Messenger's middleware stack
 * and Laravel's job middleware, unified with a cleaner contract:
 * no framework coupling, pure typed callables, immutable envelopes.
 *
 * Preconditions: call $next($envelope) exactly once: skipping it ends the
 * job as a success without running it, calling it twice runs the job twice.
 * Middleware run in the order they were added, the first one outermost.
 *
 * Thread-safety: one instance wraps every job; under FiberQueueWorker the
 * calls interleave, so per-job state belongs in locals.
 *
 * Side effects: middleware may log, record metrics or stamp the envelope,
 * and calls $next to run the rest of the pipeline and the job.
 *
 * References: ADR-004 (Middleware Pipeline over Stamp and Trait Patterns).
 *
 * Example:
 *
 * ```php
 * use KaririCode\Queue\Contract\Job;
 * use KaririCode\Queue\Contract\JobHandler;
 * use KaririCode\Queue\Contract\JobMiddleware;
 * use KaririCode\Queue\Core\Driver\MemoryDriver;
 * use KaririCode\Queue\Core\JobEnvelope;
 * use KaririCode\Queue\Core\JobQueue;
 *
 * final readonly class SendInvoice implements Job
 * {
 *     public function __construct(public int $invoiceId) {}
 * }
 *
 * $trace = new class implements JobMiddleware {
 *     public array $steps = [];
 *     public function process(JobEnvelope $envelope, callable $next): void
 *     {
 *         $this->steps[] = 'before';
 *         $next($envelope);   // the rest of the pipeline, then the handler
 *         $this->steps[] = 'after';
 *     }
 * };
 * $queue = new JobQueue(new MemoryDriver());
 * $queue->addMiddleware($trace);
 * $queue->registerHandler(SendInvoice::class, new class implements JobHandler {
 *     public function handle(Job $job, JobEnvelope $envelope): void {}
 * });
 * $queue->dispatch(new SendInvoice(42));
 * $queue->processNext();
 *
 * assert($trace->steps === ['before', 'after']);
 * ```
 *
 * @see https://en.wikipedia.org/wiki/Chain-of-responsibility_pattern
 *
 * @since 4.0.0
 *
 * @api
 */
interface JobMiddleware
{
    /**
     * @param callable(JobEnvelope): void $next
     */
    public function process(JobEnvelope $envelope, callable $next): void;
}
