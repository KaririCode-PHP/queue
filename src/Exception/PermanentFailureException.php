<?php

declare(strict_types=1);

namespace KaririCode\Queue\Exception;

use KaririCode\Exception\ConfigurationException;
use Throwable;

// ── Exception: PermanentFailureException ─────────────────────────────
// A job that no retry can make succeed (code 4023).
// ─────────────────────────────────────────────────────────────────────

/**
 * A job failed in a way no retry helps, so it goes to the dead-letter
 * queue: its handler threw a failure RetryMiddleware does not retry, or
 * the job suspended its fiber where no event loop resumes it. The cause is
 * chained; the job's identifier is typed data.
 *
 * One final class per failure (KaririCode Specification 4.8.1 §8.4,
 * ADR-019): a kariricode/contract Configuration failure, code QU_4023
 * (QuCode::PermanentFailure). Its private constructor fixes the code; each
 * named constructor states one rule. It implements
 * UnprocessableJobException, so a catch of that name takes it with the
 * other failures of its block.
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
 *     $retry->process($envelope, $next);   // the handler throws a Validation failure: PermanentFailureException QU_4023
 *
 * References: ADR-008; ADR-018 (retry by category); KaririCode
 * Specification 4.8.1 §8.4; ADR-012, ADR-019.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
 *
 * @api
 */
final class PermanentFailureException extends ConfigurationException implements UnprocessableJobException
{
    /** The job, by its identifier; never in the message (E-047). */
    public private(set) string $jobId = '';

    private function __construct(string $message, ?Throwable $previous = null)
    {
        parent::__construct(errorCode: QuCode::PermanentFailure, message: $message, previous: $previous);
    }

    public static function ofJob(string $jobId, Throwable $previous): self
    {
        $failure = new self('A job failed permanently; the cause is chained.', $previous);
        $failure->jobId = $jobId;

        return $failure;
    }
}
