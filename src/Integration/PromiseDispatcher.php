<?php

declare(strict_types=1);

namespace KaririCode\Queue\Integration;

use KaririCode\Async\Contract\Promise;
use KaririCode\Async\Core\Deferred;
use KaririCode\EventLoop\Contract\EventLoop;
use KaririCode\Queue\Contract\Job;
use KaririCode\Queue\Core\DispatchedBatch;
use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Core\JobQueue;
use KaririCode\Queue\ValueObject\DispatchOptions;

/**
 * Promise-based queue dispatcher for reactive pipelines.
 *
 * Wraps JobQueue::dispatch() to return a Promise<JobEnvelope> that resolves
 * when the job is enqueued, not when it completes (that would need a channel
 * back from the worker), so a pipeline can chain on the enqueueing without
 * waiting for the job.
 *
 * Preconditions: the loop must run for the promise to settle; the promise
 * reports the enqueueing, never the job's own outcome.
 *
 * Thread-safety: one loop: call it from that loop's code or fibers.
 *
 * Example:
 *
 *     use KaririCode\Queue\Core\JobEnvelope;
 *     use KaririCode\Queue\Integration\PromiseDispatcher;
 *
 *     $dispatcher = new PromiseDispatcher($queue, $loop);
 *     $dispatcher->dispatch(new SendInvoice(42))
 *         ->then(static fn (JobEnvelope $envelope) => $logger->info('queued', ['id' => $envelope->id->value]))
 *         ->catch(static fn (\Throwable $error) => $logger->error('not queued', ['exception' => $error]));
 *
 * For job completion tracking, use the PSR-14 event bridge
 * (EventDispatchBridge) which emits JobProcessed/JobFailed events.
 *
 * Bridge: Queue → Async + EventLoop (suggest dependencies).
 *
 * Side effects: dispatches on the loop's next tick; the promise settles with
 * the envelope or the failure.
 *
 * References: ADR-003 (Optional Ecosystem Bridges via suggest).
 *
 * @see https://promisesaplus.com/
 *
 * @since 4.0.0
 *
 * @api
 */
final class PromiseDispatcher
{
    public function __construct(
        private readonly JobQueue $queue,
        private readonly EventLoop $loop,
    ) {}

    /**
     * @return Promise<JobEnvelope> resolves once the job is enqueued
     */
    public function dispatch(Job $job, ?DispatchOptions $options = null): Promise
    {
        /** @var Deferred<JobEnvelope> $deferred */
        $deferred = new Deferred($this->loop);

        $this->loop->defer(function () use ($deferred, $job, $options): void {
            try {
                $deferred->resolve($this->queue->dispatch($job, $options));
            } catch (\Throwable $error) {
                $deferred->reject($error);
            }
        });

        return $deferred->promise;
    }

    /**
     * @param list<Job> $jobs
     * @return Promise<DispatchedBatch> resolves once the batch is enqueued
     */
    public function dispatchBatch(array $jobs, ?DispatchOptions $options = null): Promise
    {
        /** @var Deferred<DispatchedBatch> $deferred */
        $deferred = new Deferred($this->loop);

        $this->loop->defer(function () use ($deferred, $jobs, $options): void {
            try {
                $deferred->resolve($this->queue->dispatchBatch($jobs, $options));
            } catch (\Throwable $error) {
                $deferred->reject($error);
            }
        });

        return $deferred->promise;
    }
}
