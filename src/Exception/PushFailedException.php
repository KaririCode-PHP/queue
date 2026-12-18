<?php

declare(strict_types=1);

namespace KaririCode\Queue\Exception;

use KaririCode\Exception\RuntimeException;
use Throwable;

// ── Exception: PushFailedException ───────────────────────────────────
// A job the driver did not take (code 4010).
// ─────────────────────────────────────────────────────────────────────

/**
 * The driver could not store a job on a queue: the backend refused or
 * could not be reached. The backend's failure is chained, and a later push
 * may succeed (E-075).
 *
 * One final class per failure (KaririCode Specification 4.8.1 §8.4,
 * ADR-019): a kariricode/contract Runtime failure, code QU_4010
 * (QuCode::PushFailed). Its private constructor fixes the code; each named
 * constructor states one rule. It implements DriverFailureException, so a
 * catch of that name takes it with the other failures of its block.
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
 *     $queue->dispatch($job);   // Redis is down: PushFailedException QU_4010
 *
 * References: ADR-009 (Redis at-least-once delivery); KaririCode
 * Specification 4.8.1 §8.4; ADR-012, ADR-019.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
 *
 * @api
 */
final class PushFailedException extends RuntimeException implements DriverFailureException
{
    /** The queue, by the name the application gave it. */
    public private(set) string $queueName = '';

    private function __construct(string $message, ?Throwable $previous = null)
    {
        parent::__construct(errorCode: QuCode::PushFailed, message: $message, previous: $previous);
    }

    public static function onQueue(string $queueName, Throwable $previous): self
    {
        $failure = new self('Pushing a job to queue ' . self::quote($queueName) . ' failed; the cause is chained.', $previous);
        $failure->queueName = $queueName;

        return $failure;
    }
}
