<?php

declare(strict_types=1);

namespace KaririCode\Queue\Core\Middleware;

use KaririCode\AsyncPrimitives\Contract\MetricsCollector;
use KaririCode\AsyncPrimitives\Core\Timeout\TimeoutConfiguration;
use KaririCode\AsyncPrimitives\Core\Timeout\TimeoutExecutor;
use KaririCode\AsyncPrimitives\Exception\TimeoutException;
use KaririCode\Queue\Contract\JobMiddleware;
use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Core\QueueMetrics;

/**
 * Per-job wall-clock timeout.
 *
 * The mechanism is AsyncPrimitives' TimeoutExecutor (ADR-008): with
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
 * Preconditions: the limit is the 'timeout' stamp in seconds when the
 * envelope has one, else the constructor's; a limit of 0 or below disables
 * the middleware.
 *
 * Thread-safety: SIGALRM is process-wide: one job is interrupted per process
 * at a time, which is why fibers run in soft mode.
 *
 * References: ADR-004 (Middleware Pipeline over Stamp and Trait Patterns);
 * ADR-008 (Failure Classification and Timeout Semantics); ADR-009
 * (At-Least-Once Delivery in RedisDriver).
 *
 * Example:
 *
 * ```php
 * use KaririCode\AsyncPrimitives\Core\Monitor\InMemoryMetricsCollector;
 * use KaririCode\Queue\Contract\Job;
 * use KaririCode\Queue\Core\JobEnvelope;
 * use KaririCode\Queue\Core\JobIdentifier;
 * use KaririCode\Queue\Core\Middleware\TimeoutMiddleware;
 *
 * final readonly class SendInvoice implements Job
 * {
 *     public function __construct(public int $invoiceId) {}
 * }
 *
 * $now = new DateTimeImmutable('2026-03-01 12:00:00');
 * $envelope = new JobEnvelope(new SendInvoice(42), JobIdentifier::at($now), $now);
 * $metrics = new InMemoryMetricsCollector();
 * $middleware = new TimeoutMiddleware(timeoutSeconds: 0.01, metrics: $metrics);
 *
 * // The alarm of ext-pcntl counts whole seconds: this late job finishes and is only counted
 * $middleware->process($envelope, fn (JobEnvelope $envelope) => usleep(20_000));
 *
 * assert($metrics->snapshot()->counters['queue.job.timeout_overrun'] === 1);
 * ```
 *
 * @see https://www.php.net/manual/en/function.pcntl-alarm.php
 *
 * @since 4.0.0
 *
 * @api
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
        /** @var mixed $stamp a stamp holds any value the dispatcher set */
        $stamp = $envelope->stamp('timeout');
        $timeout = \is_int($stamp) || \is_float($stamp) ? (float) $stamp : $this->timeoutSeconds;

        if ($timeout <= 0.0) {
            $next($envelope);

            return;
        }

        $executor = new TimeoutExecutor(new TimeoutConfiguration(defaultSeconds: $timeout, message: "job {$envelope->id->value}"));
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

            QueueMetrics::wrap($this->metrics)?->increment('queue.job.timeout_overrun');
        }
    }
}
