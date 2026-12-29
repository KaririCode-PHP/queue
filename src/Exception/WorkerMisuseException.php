<?php

declare(strict_types=1);

namespace KaririCode\Queue\Exception;

use KaririCode\Exception\ConfigurationException;

// ── Exception: WorkerMisuseException ─────────────────────────────────
// A job that suspended its fiber outside the worker's control (code 4033).
// ─────────────────────────────────────────────────────────────────────

/**
 * A job suspended its fiber outside JobFibers::cooperate() in a worker
 * with no event loop to resume it. Only a change of the job, or a worker
 * with an event loop, fixes it (E-076); FiberQueueWorker chains it to the
 * job's PermanentFailureException.
 *
 * One final class per failure (KaririCode Specification 4.8.1 §8.4,
 * ADR-019): a kariricode/contract Configuration failure, code QU_4033
 * (QuCode::ForeignSuspension). Its private constructor fixes the code;
 * each named constructor states one rule.
 *
 * Preconditions: built only by its named constructors; a message states
 * the rule and never repeats a value a client supplied (E-047).
 *
 * Thread-safety: an exception, created per failure.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Queue\Contract\Job;
 * use KaririCode\Queue\Contract\JobHandler;
 * use KaririCode\Queue\Core\Driver\MemoryDriver;
 * use KaririCode\Queue\Core\JobEnvelope;
 * use KaririCode\Queue\Core\JobQueue;
 * use KaririCode\Queue\Core\Worker\FiberQueueWorker;
 * use KaririCode\Queue\Exception\PermanentFailureException;
 * use KaririCode\Queue\Exception\WorkerMisuseException;
 *
 * final readonly class SendInvoice implements Job
 * {
 *     public function __construct(public int $invoiceId) {}
 * }
 *
 * $seen = new ArrayObject();
 * $queue = new JobQueue(new MemoryDriver());
 * $queue->registerHandler(SendInvoice::class, new class ($seen) implements JobHandler {
 *     public function __construct(private ArrayObject $seen) {}
 *     public function handle(Job $job, JobEnvelope $envelope): void
 *     {
 *         try {
 *             Fiber::suspend();   // not JobFibers::cooperate(): nothing would resume it
 *         } catch (PermanentFailureException $e) {
 *             $this->seen[] = $e->getPrevious();
 *             throw $e;
 *         }
 *     }
 * });
 * $queue->dispatch(new SendInvoice(42));
 * (new FiberQueueWorker($queue))->run(maxJobs: 1);
 *
 * assert($seen[0] instanceof WorkerMisuseException);
 * ```
 *
 * References: ADR-005 (fiber-native workers); KaririCode Specification
 * 4.8.1 §8.4; ADR-012, ADR-019.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
 *
 * @api
 */
final class WorkerMisuseException extends ConfigurationException implements QueueException
{
    private function __construct(string $message)
    {
        parent::__construct(errorCode: QuCode::ForeignSuspension, message: $message);
    }

    public static function foreignSuspension(): self
    {
        return new self('The job suspended its fiber outside JobFibers::cooperate(); no event loop runs in this worker to resume it. Use EventLoopWorker for event-loop I/O.');
    }
}
