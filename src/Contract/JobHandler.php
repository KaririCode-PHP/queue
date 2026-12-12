<?php

declare(strict_types=1);

namespace KaririCode\Queue\Contract;

use KaririCode\Queue\Core\JobEnvelope;

/**
 * Processes a specific job type.
 *
 * Handlers are registered per job FQCN in the JobQueue.
 * The envelope provides metadata (attempts, priority, timestamps)
 * alongside the job payload.
 *
 * Preconditions: delivery is at-least-once — a crashed or timed-out attempt
 * runs again — so handle() must be idempotent: key its side effects on
 * $envelope->id or a stamp. Throwing fails the attempt, and the exception's
 * family decides between retry and dead-letter.
 *
 * Thread-safety: one handler instance serves every job of its class; under
 * FiberQueueWorker several jobs can be inside handle() at once, interleaved
 * at cooperate(), so per-job state belongs in locals, not properties.
 *
 * Side effects: the job's own work happens here — its writes and outbound
 * calls; the queue only invokes the handler and classifies what it throws.
 *
 * Example:
 *
 *     use KaririCode\Queue\Contract\Job;
 *     use KaririCode\Queue\Contract\JobHandler;
 *     use KaririCode\Queue\Core\JobEnvelope;
 *
 *     final class SendInvoiceHandler implements JobHandler
 *     {
 *         public function handle(Job $job, JobEnvelope $envelope): void
 *         {
 *             // send the invoice; throwing here fails this attempt ($envelope->attempts)
 *         }
 *     }
 *
 *     $queue->registerHandler(SendInvoice::class, new SendInvoiceHandler());
 *
 * References: ADR-004 (Middleware Pipeline over Stamp and Trait Patterns);
 * ADR-008 (Failure Classification and Timeout Semantics).
 *
 * @see https://www.enterpriseintegrationpatterns.com/patterns/messaging/MessageEndpoint.html
 *
 * @since 4.0.0
 *
 * @api
 */
interface JobHandler
{
    public function handle(Job $job, JobEnvelope $envelope): void;
}
