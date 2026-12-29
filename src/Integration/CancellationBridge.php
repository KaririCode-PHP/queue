<?php

declare(strict_types=1);

namespace KaririCode\Queue\Integration;

use KaririCode\EventLoop\Core\Cancellation\CancellationToken;
use KaririCode\Queue\Contract\Stoppable;

/**
 * Stops a worker when an EventLoop CancellationToken is cancelled.
 *
 * Works with every worker type through the Stoppable contract —
 * QueueWorker, FiberQueueWorker and EventLoopWorker — so several
 * subsystems can share one CancellationSource for coordinated shutdown.
 *
 * Preconditions: bind() stops the worker at once when the token is already
 * cancelled, and on cancellation otherwise; a worker stops after its current
 * job, and one that is not running yet ends its next run without taking a job.
 *
 * Thread-safety: the token's listeners run on the loop that cancels it; bind
 * workers of that process only.
 *
 * Side effects: subscribes a listener to the token, or calls stop() on the
 * worker.
 *
 * Example:
 *
 * ```php
 * use KaririCode\EventLoop\Core\Cancellation\CancellationSource;
 * use KaririCode\Queue\Contract\Job;
 * use KaririCode\Queue\Contract\JobHandler;
 * use KaririCode\Queue\Core\Driver\MemoryDriver;
 * use KaririCode\Queue\Core\JobEnvelope;
 * use KaririCode\Queue\Core\JobQueue;
 * use KaririCode\Queue\Core\Worker\QueueWorker;
 * use KaririCode\Queue\Integration\CancellationBridge;
 *
 * final readonly class SendInvoice implements Job
 * {
 *     public function __construct(public int $invoiceId) {}
 * }
 *
 * $source = new CancellationSource();
 * $queue = new JobQueue(new MemoryDriver());
 * $queue->registerHandler(SendInvoice::class, new class ($source) implements JobHandler {
 *     public function __construct(private CancellationSource $source) {}
 *     public function handle(Job $job, JobEnvelope $envelope): void { $this->source->cancel(); }
 * });
 * $queue->dispatch(new SendInvoice(42));
 * $queue->dispatch(new SendInvoice(43));
 *
 * $worker = new QueueWorker($queue);
 * CancellationBridge::bind($worker, $source->token);
 * $worker->run();   // returns after the job that cancelled the token
 *
 * assert($worker->processedCount === 1);
 * ```
 *
 * Bridge: Queue → EventLoop (suggest dependency).
 *
 * References: ADR-003 (Optional Ecosystem Bridges via suggest); ADR-006
 * (Worker Resilience to Driver Faults).
 *
 * @see https://github.com/KaririCode-PHP/eventloop
 *
 * @since 4.0.0
 *
 * @api
 */
final class CancellationBridge
{
    public static function bind(Stoppable $worker, CancellationToken $token): void
    {
        if ($token->isCancelled()) {
            $worker->stop();

            return;
        }

        $token->onCancel(static function () use ($worker): void {
            $worker->stop();
        });
    }
}
