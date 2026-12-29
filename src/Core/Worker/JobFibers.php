<?php

declare(strict_types=1);

namespace KaririCode\Queue\Core\Worker;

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
 * ```php
 * use KaririCode\Queue\Core\Worker\JobFibers;
 *
 * $fibers = new JobFibers();
 * $job = new Fiber(function () use ($fibers): void {
 *     $fibers->cooperate();   // suspends an adopted fiber only
 * });
 * $fibers->adopt($job);
 *
 * $signal = $job->start();
 * assert($job->isSuspended() && $fibers->isCooperation($signal));
 *
 * $job->resume();
 * assert($job->isTerminated());
 * $fibers->cooperate();   // outside a job fiber: does nothing
 * ```
 *
 * @see https://www.php.net/manual/en/class.fiber.php
 *
 * @since 4.0.0
 *
 * @api
 */
final class JobFibers
{
    private const string COOPERATION = self::class . '::cooperate';

    /** @var \WeakMap<\Fiber<mixed, mixed, mixed, mixed>, true> */
    private \WeakMap $owned;

    /** @var \WeakMap<\Fiber<mixed, mixed, mixed, mixed>, \Closure(): void> */
    private \WeakMap $heartbeats;

    public function __construct()
    {
        /** @var \WeakMap<\Fiber<mixed, mixed, mixed, mixed>, true> $owned */
        $owned = new \WeakMap();
        $this->owned = $owned;
        /** @var \WeakMap<\Fiber<mixed, mixed, mixed, mixed>, \Closure(): void> $heartbeats */
        $heartbeats = new \WeakMap();
        $this->heartbeats = $heartbeats;
    }

    public function cooperate(): void
    {
        $fiber = \Fiber::getCurrent();

        if ($fiber !== null && isset($this->owned[$fiber])) {
            \Fiber::suspend(self::COOPERATION);
            $heartbeat = $this->heartbeats[$fiber] ?? null;
            if ($heartbeat !== null) {
                $heartbeat();
            }
        }
    }

    /**
     * @internal FiberQueueWorker registers each job fiber it starts
     *
     * @param \Fiber<mixed, mixed, mixed, mixed> $fiber
     */
    public function adopt(\Fiber $fiber): void
    {
        $this->owned[$fiber] = true;
    }

    /**
     * @internal Check ownership before returning control to the handler.
     * @param \Fiber<mixed, mixed, mixed, mixed> $fiber
     * @param \Closure(): void $heartbeat
     */
    public function onResume(\Fiber $fiber, \Closure $heartbeat): void
    {
        $this->heartbeats[$fiber] = $heartbeat;
    }

    /** @internal whether a fiber suspended itself through cooperate() */
    public function isCooperation(mixed $suspendedWith): bool
    {
        return $suspendedWith === self::COOPERATION;
    }
}
