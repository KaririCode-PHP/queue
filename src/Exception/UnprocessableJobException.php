<?php

declare(strict_types=1);

namespace KaririCode\Queue\Exception;

use KaririCode\Exception\ConfigurationException;

/**
 * A job that retrying cannot fix: no handler is registered for its class,
 * or its failure was classified as permanent. JobQueue sends such a job
 * straight to the dead-letter queue and records the root cause.
 *
 * ARFA 1.3: P5. Spec V4.3.3: final, a kariricode/contract Configuration
 * failure — never Runtime, so a retry predicate leaves it alone — built by
 * named constructors.
 *
 * Preconditions: none.
 *
 * Thread-safety: an exception belongs to the call that threw it.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     throw UnprocessableJobException::permanentFailure($envelope->id->value, $error); // no retry
 *
 * References: KaririCode Spec V4.3.3 §8.4, E-047; ADR-005; ADR-008; ADR-012.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
 *
 * @api
 */
final class UnprocessableJobException extends ConfigurationException
{
    /**
     * @param string $jobClass the class of the job, named by the application
     */
    public static function handlerNotFound(string $jobClass): self
    {
        return new self(QuCode::HandlerNotFound, sprintf('No handler is registered for job class %s.', self::quote($jobClass)));
    }

    public static function permanentFailure(string $jobId, \Throwable $cause): self
    {
        return new self(errorCode: QuCode::PermanentFailure, message: sprintf('Job %s failed permanently; the cause is chained.', self::quote($jobId)), previous: $cause);
    }
}
