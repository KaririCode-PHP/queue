<?php

declare(strict_types=1);

namespace KaririCode\Queue\Exception;

use KaririCode\Exception\ConfigurationException;

/**
 * A job used its worker in a way the worker cannot serve: under
 * FiberQueueWorker, it suspended its fiber outside JobFibers::cooperate(),
 * where no event loop will resume it. The worker records it as the cause
 * of a permanent failure.
 *
 * ARFA 1.3: P5. Spec V4.3.3: final, a kariricode/contract Configuration
 * failure, built by named constructors.
 *
 * Preconditions: none.
 *
 * Thread-safety: an exception belongs to the call that threw it.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     // a job that calls \Fiber::suspend() under FiberQueueWorker
 *     // fails permanently with WorkerMisuseException 4033 as its cause
 *
 * References: KaririCode Spec V4.3.3 §8.4; ADR-005; ADR-012.
 *
 * @see https://www.php.net/manual/en/class.fiber.php
 *
 * @api
 */
final class WorkerMisuseException extends ConfigurationException
{
    public static function foreignSuspension(): self
    {
        return new self(
            QuCode::ForeignSuspension,
            'The job suspended its fiber outside JobFibers::cooperate(); no event loop runs in this worker to resume it. Use EventLoopWorker for event-loop I/O.',
        );
    }
}
