<?php

declare(strict_types=1);

namespace KaririCode\Queue\Exception;

use KaririCode\Exception\RuntimeException;

// ── Exception: InconsistentBatchException ────────────────────────────
// A batch whose stored counts do not add up (code 4016).
// ─────────────────────────────────────────────────────────────────────

/**
 * The progress counts of a batch are negative or settle more jobs than the
 * batch holds. The counts come from the store, a dependency, so the
 * failure is Runtime and not the caller's (E-075); the batch's identifier
 * is typed data.
 *
 * One final class per failure (KaririCode Specification 4.8.1 §8.4,
 * ADR-019): a kariricode/contract Runtime failure, code QU_4016
 * (QuCode::InconsistentBatch). Its private constructor fixes the code;
 * each named constructor states one rule. It implements
 * MalformedPayloadException, so a catch of that name takes it with the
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
 * use KaririCode\Queue\Core\BatchProgress;
 * use KaririCode\Queue\Exception\InconsistentBatchException;
 *
 * try {
 *     new BatchProgress(id: 'batch-7', total: 2, completed: 3);
 * } catch (InconsistentBatchException $e) {
 *     $refused = $e;
 * }
 *
 * assert(isset($refused));
 * assert($refused->batchId === 'batch-7');
 * ```
 *
 * References: ADR-014 (inspection and batch progress); KaririCode
 * Specification 4.8.1 §8.4; ADR-012, ADR-019.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
 *
 * @api
 */
final class InconsistentBatchException extends RuntimeException implements MalformedPayloadException
{
    /** The batch, by its identifier; never in the message (E-047). */
    public private(set) string $batchId = '';

    private function __construct(string $message)
    {
        parent::__construct(errorCode: QuCode::InconsistentBatch, message: $message);
    }

    public static function countsDoNotAddUp(string $batchId): self
    {
        $failure = new self('The progress counts of a batch are negative or settle more jobs than it holds.');
        $failure->batchId = $batchId;

        return $failure;
    }
}
