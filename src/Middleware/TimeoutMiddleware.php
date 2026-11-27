<?php

declare(strict_types=1);

namespace KaririCode\Queue\Middleware;

use KaririCode\AsyncPrimitives\Contract\MetricsCollector;
use KaririCode\AsyncPrimitives\Exception\TimeoutException;
use KaririCode\AsyncPrimitives\Timeout\TimeoutConfiguration;
use KaririCode\AsyncPrimitives\Timeout\TimeoutExecutor;
use KaririCode\Queue\Contract\JobMiddleware;
use KaririCode\Queue\Core\JobEnvelope;

/**
 * Per-job wall-clock timeout.
 *
 * The mechanism is AsyncPrimitives' TimeoutExecutor (ADR-008 amendment): with
 * ext-pcntl, outside a Fiber, a SIGALRM interrupts the job, which then fails
 * with TimeoutException and follows the normal retry / dead-letter path.
 * Resolution is one second.
 *
 * The queue policy lives here: a job that could not be interrupted (no
 * ext-pcntl, or inside FiberQueueWorker) and finished after its limit is NOT
 * failed — its side effects already happened, and failing it would only run
 * it again on retry. The overrun is counted as queue.job.timeout_overrun.
 * A TimeoutException thrown by the job itself is never mistaken for that
 * report: it propagates as a normal failure.
 *
 * The limit comes from the 'timeout' stamp when present, otherwise from the
 * constructor default. A limit <= 0 disables the middleware.
 *
 * Side effects: arms SIGALRM through TimeoutExecutor for the job's duration —
 * except inside a fiber (FiberQueueWorker), where the job is not interrupted
 * and an overrun is only detected when it returns — and counts timeouts in
 * its metrics.
 *
 * References: ADR-009 (At-Least-Once Delivery in RedisDriver).
 *
 * Example:
 *
 *     use KaririCode\Queue\Middleware\TimeoutMiddleware;
 *
 *     // With pcntl and outside fibers, a job still running after 30 s is interrupted; under FiberQueueWorker it is only reported late
 *     $queue->addMiddleware(new TimeoutMiddleware(timeoutSeconds: 30.0));
 *
 * @since 4.0.0
 */
final class TimeoutMiddleware implements JobMiddleware
{
    public function __construct(
        private readonly float $timeoutSeconds = 60.0,
        private readonly ?MetricsCollector $metrics = null,
    ) {}

    #[\Override]
    public function process(JobEnvelope $envelope, callable $next): void
    {
        $stamp = $envelope->stamp('timeout');
        $timeout = \is_int($stamp) || \is_float($stamp) ? (float) $stamp : $this->timeoutSeconds;

        if ($timeout <= 0.0) {
            $next($envelope);

            return;
        }

        $executor = new TimeoutExecutor(new TimeoutConfiguration(defaultSeconds: $timeout, message: "job {$envelope->id}"));
        /** @var bool $completed set only once the job has returned */
        $completed = false;

        try {
            $executor->execute(static function () use ($next, $envelope, &$completed): void {
                $next($envelope);
                $completed = true;
            });
        } catch (TimeoutException $exception) {
            if (!$completed) {
                throw $exception; // interrupted, or thrown by the job: the job did not finish
            }

            $this->metrics?->increment('queue.job.timeout_overrun');
        }
    }
}
