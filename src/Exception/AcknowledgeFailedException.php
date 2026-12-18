<?php

declare(strict_types=1);

namespace KaririCode\Queue\Exception;

use KaririCode\Exception\RuntimeException;
use Throwable;

// ── Exception: AcknowledgeFailedException ────────────────────────────
// A finished job the driver could not acknowledge (code 4012).
// ─────────────────────────────────────────────────────────────────────

/**
 * The driver could not acknowledge a job that finished: the backend
 * failed, and the job may be delivered again (at-least-once). The job's
 * identifier is typed data, not part of the message.
 *
 * One final class per failure (KaririCode Specification 4.8.1 §8.4,
 * ADR-019): a kariricode/contract Runtime failure, code QU_4012
 * (QuCode::AcknowledgeFailed). Its private constructor fixes the code;
 * each named constructor states one rule. It implements
 * DriverFailureException, so a catch of that name takes it with the other
 * failures of its block.
 *
 * Preconditions: built only by its named constructors; a message states
 * the rule and never repeats a value a client supplied (E-047).
 *
 * Thread-safety: an exception, created per failure.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     $driver->acknowledge('mail', $envelope);   // Redis is down: AcknowledgeFailedException QU_4012
 *
 * References: ADR-009; KaririCode Specification 4.8.1 §8.4; ADR-012,
 * ADR-019.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
 *
 * @api
 */
final class AcknowledgeFailedException extends RuntimeException implements DriverFailureException
{
    /** The job, by its identifier; never in the message (E-047). */
    public private(set) string $jobId = '';

    private function __construct(string $message, ?Throwable $previous = null)
    {
        parent::__construct(errorCode: QuCode::AcknowledgeFailed, message: $message, previous: $previous);
    }

    public static function forJob(string $jobId, Throwable $previous): self
    {
        $failure = new self('Acknowledging a job failed; the cause is chained.', $previous);
        $failure->jobId = $jobId;

        return $failure;
    }
}
