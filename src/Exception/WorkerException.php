<?php

declare(strict_types=1);

namespace KaririCode\Queue\Exception;

/**
 * Thrown when a worker operation fails.
 *
 * References: ADR-005 (Fiber-Native Workers for In-Process Concurrency);
 * ADR-012 (Contract Exception Families and Service Provider).
 *
 * @since 4.0.0
 */
abstract class WorkerException extends QueueException
{
    public static function alreadyRunning(): WorkerMisuseException
    {
        return new WorkerMisuseException('Worker is already running.', 4030);
    }

    public static function notRunning(): WorkerMisuseException
    {
        return new WorkerMisuseException('Worker is not running.', 4031);
    }

    public static function shutdownTimeout(float $seconds): ShutdownTimeoutException
    {
        return new ShutdownTimeoutException(
            "Worker shutdown timed out after {$seconds}s.",
            4032,
        );
    }

    public static function foreignSuspension(): WorkerMisuseException
    {
        return new WorkerMisuseException(
            'The job suspended its fiber outside JobFibers::cooperate(); '
            . 'no event loop runs in this worker to resume it. Use EventLoopWorker for event-loop I/O.',
            4033,
        );
    }
}
