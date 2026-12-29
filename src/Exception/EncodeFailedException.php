<?php

declare(strict_types=1);

namespace KaririCode\Queue\Exception;

use KaririCode\Exception\ConfigurationException;
use Throwable;

// ── Exception: EncodeFailedException ─────────────────────────────────
// A job the serializer cannot encode (code 4040).
// ─────────────────────────────────────────────────────────────────────

/**
 * The serializer could not encode a job, as when it holds a closure or a
 * resource. Only a change of the job fixes it (E-076); the cause is
 * chained and the job's identifier is typed data.
 *
 * One final class per failure (KaririCode Specification 4.8.1 §8.4,
 * ADR-019): a kariricode/contract Configuration failure, code QU_4040
 * (QuCode::EncodeFailed). Its private constructor fixes the code; each
 * named constructor states one rule. It implements
 * SerializerMisuseException, so a catch of that name takes it with the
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
 * ```php
 * use KaririCode\Queue\Contract\Job;
 * use KaririCode\Queue\Core\Driver\MemoryDriver;
 * use KaririCode\Queue\Core\JobQueue;
 * use KaririCode\Queue\Core\Serializer\JsonJobSerializer;
 * use KaririCode\Queue\Exception\EncodeFailedException;
 *
 * final readonly class Notify implements Job
 * {
 *     public function __construct(public Closure $callback) {}
 * }
 *
 * $envelope = (new JobQueue(new MemoryDriver()))->dispatch(new Notify(fn () => 1));
 * try {
 *     (new JsonJobSerializer())->serialize($envelope);   // a closure
 * } catch (EncodeFailedException $e) {
 *     $refused = $e;
 * }
 *
 * assert(isset($refused));
 * assert($refused->jobId === $envelope->id->value);
 * ```
 *
 * References: ADR-010 (payload integrity); KaririCode Specification 4.8.1
 * §8.4; ADR-012, ADR-019.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
 *
 * @api
 */
final class EncodeFailedException extends ConfigurationException implements SerializerMisuseException
{
    /** The job, by its identifier; never in the message (E-047). */
    public private(set) string $jobId = '';

    private function __construct(string $message, ?Throwable $previous = null)
    {
        parent::__construct(errorCode: QuCode::EncodeFailed, message: $message, previous: $previous);
    }

    public static function ofJob(string $jobId, Throwable $previous): self
    {
        $failure = new self('A job cannot be encoded; the cause is chained.', $previous);
        $failure->jobId = $jobId;

        return $failure;
    }
}
