<?php

declare(strict_types=1);

namespace KaririCode\Queue\Exception;

use KaririCode\Exception\ConfigurationException;

// ── Exception: HandlerNotFoundException ──────────────────────────────
// A job class without a handler (code 4020).
// ─────────────────────────────────────────────────────────────────────

/**
 * No handler is registered for the class of a job. The application
 * registers handlers, so only a change of its code fixes this (E-076); the
 * class is the application's and is named.
 *
 * One final class per failure (KaririCode Specification 4.8.1 §8.4,
 * ADR-019): a kariricode/contract Configuration failure, code QU_4020
 * (QuCode::HandlerNotFound). Its private constructor fixes the code; each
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
 * ```php
 * use KaririCode\Queue\Contract\Job;
 * use KaririCode\Queue\Core\Driver\MemoryDriver;
 * use KaririCode\Queue\Core\JobQueue;
 * use KaririCode\Queue\Exception\HandlerNotFoundException;
 *
 * final readonly class SendInvoice implements Job
 * {
 *     public function __construct(public int $invoiceId) {}
 * }
 *
 * $queue = new JobQueue(new MemoryDriver());
 * $queue->dispatch(new SendInvoice(42));
 *
 * // processNext() and processEnvelope() do not throw it: the result carries it
 * $refused = $queue->processNext()?->exception;
 *
 * assert($refused instanceof HandlerNotFoundException);
 * assert($refused->jobClass === SendInvoice::class);
 * ```
 *
 * References: ADR-008 (failure classification); KaririCode Specification
 * 4.8.1 §8.4; ADR-012, ADR-019.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
 *
 * @api
 */
final class HandlerNotFoundException extends ConfigurationException implements UnprocessableJobException
{
    /** The class of the job, named by the application. */
    public private(set) string $jobClass = '';

    private function __construct(string $message)
    {
        parent::__construct(errorCode: QuCode::HandlerNotFound, message: $message);
    }

    public static function forJobClass(string $jobClass): self
    {
        $failure = new self('No handler is registered for job class ' . self::quote($jobClass) . '.');
        $failure->jobClass = $jobClass;

        return $failure;
    }
}
