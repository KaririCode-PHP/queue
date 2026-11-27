<?php

declare(strict_types=1);

namespace KaririCode\Queue\Integration;

use KaririCode\EventLoop\Cancellation\CancellationToken;
use KaririCode\Queue\Contract\Stoppable;

/**
 * Stops a worker when an EventLoop CancellationToken is cancelled.
 *
 * Works with every worker type through the Stoppable contract —
 * QueueWorker, FiberQueueWorker and EventLoopWorker — so several
 * subsystems can share one CancellationSource for coordinated shutdown:
 *
 * Example:
 *
 *     use KaririCode\EventLoop\Cancellation\CancellationSource;
 *     use KaririCode\Queue\Integration\CancellationBridge;
 *
 *     $source = new CancellationSource();
 *     CancellationBridge::bind($worker, $source->token);
 *     // later, from a signal handler or a deadline:
 *     $source->cancel(); // the worker finishes the current job, then stops
 *
 * Bridge: Queue → EventLoop (suggest dependency).
 *
 * References: ADR-003 (Optional Ecosystem Bridges via suggest); ADR-006
 * (Worker Resilience to Driver Faults).
 *
 * @since 4.0.0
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
