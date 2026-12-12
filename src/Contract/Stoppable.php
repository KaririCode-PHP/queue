<?php

declare(strict_types=1);

namespace KaririCode\Queue\Contract;

/**
 * Anything that consumes jobs and can be asked to stop gracefully.
 *
 * Narrow capability shared by the blocking workers (QueueWorker,
 * FiberQueueWorker) and the non-blocking EventLoopWorker, so shutdown
 * coordination (CancellationBridge) depends on one method instead of
 * concrete worker classes.
 *
 * Contract: stop() is idempotent and never interrupts a job that is
 * already running — the worker finishes it, then stops fetching.
 *
 * Preconditions: stop() may be called at any time — from a signal handler, a
 * job or another worker — and is idempotent.
 *
 * Thread-safety: stop() only records the request; the worker acts on it
 * between jobs.
 *
 * Side effects: stop() asks the worker to stop; the job in progress finishes
 * first.
 *
 * References: ADR-003 (Optional Ecosystem Bridges via suggest).
 *
 * Example:
 *
 *     $worker->stop(); // the job in progress finishes, then run() returns
 *
 * @see https://www.php.net/manual/en/function.pcntl-signal.php
 *
 * @since 4.0.0
 *
 * @api
 */
interface Stoppable
{
    public function stop(): void;

    public function isRunning(): bool;
}
