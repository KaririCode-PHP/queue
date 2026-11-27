<?php

declare(strict_types=1);

namespace KaririCode\Queue\Worker;

/**
 * The fibers one FiberQueueWorker runs jobs on, and the point where those
 * jobs cooperate: cooperate() suspends the current job fiber so the worker
 * can run the others, and does nothing in any other fiber or outside one.
 *
 * Each worker owns its instance, so ownership is never process-wide state
 * (Spec V4.3.3 §12). A handler that cooperates receives the instance through
 * its constructor — `$worker->jobFibers`, or one created first and passed to
 * the worker — and gets no other power over the worker.
 *
 * Preconditions: cooperate() suspends only inside a fiber this worker
 * started; anywhere else it does nothing, so the same handler also runs
 * unchanged under QueueWorker.
 *
 * Thread-safety: one loop, one thread; fibers are weak keys, so a finished
 * fiber leaves no entry behind.
 *
 * Side effects: cooperate() suspends the calling fiber.
 *
 * References: ADR-005 (Fiber-Native Workers for In-Process Concurrency).
 *
 * Example:
 *
 *     use KaririCode\Queue\Contract\Job;
 *     use KaririCode\Queue\Contract\JobHandler;
 *     use KaririCode\Queue\Core\JobEnvelope;
 *     use KaririCode\Queue\Worker\JobFibers;
 *
 *     final class ImportFeedHandler implements JobHandler
 *     {
 *         public function __construct(private JobFibers $fibers) {}
 *
 *         public function handle(Job $job, JobEnvelope $envelope): void
 *         {
 *             foreach ($job->pages as $page) {
 *                 // ... fetch and store one page ...
 *                 $this->fibers->cooperate(); // the worker runs other jobs in between
 *             }
 *         }
 *     }
 *
 * @since 4.0.0
 */
final class JobFibers
{
    private const string COOPERATION = self::class . '::cooperate';

    /**
     * @phpstan-var \WeakMap<\Fiber<mixed, mixed, mixed, mixed>, true>
     * @psalm-var \WeakMap<\Fiber, true>
     */
    private \WeakMap $owned;

    public function __construct()
    {
        /**
         * @phpstan-var \WeakMap<\Fiber<mixed, mixed, mixed, mixed>, true> $owned
         * @psalm-var \WeakMap<\Fiber, true> $owned
         */
        $owned = new \WeakMap();
        $this->owned = $owned;
    }

    public function cooperate(): void
    {
        $fiber = \Fiber::getCurrent();

        if ($fiber !== null && isset($this->owned[$fiber])) {
            \Fiber::suspend(self::COOPERATION);
        }
    }

    /**
     * @internal FiberQueueWorker registers each job fiber it starts
     *
     * @phpstan-param \Fiber<mixed, mixed, mixed, mixed> $fiber
     */
    public function adopt(\Fiber $fiber): void
    {
        $this->owned[$fiber] = true;
    }

    /** @internal whether a fiber suspended itself through cooperate() */
    public function isCooperation(mixed $suspendedWith): bool
    {
        return $suspendedWith === self::COOPERATION;
    }
}
