<?php

declare(strict_types=1);

namespace KaririCode\Queue\Exception;

// ── Exception: DriverFailureException ────────────────────────────────
// A backend that failed a driver operation (codes 4010–4017).
// ─────────────────────────────────────────────────────────────────────

/**
 * The backend of the driver failed an operation: a push, a pop, an
 * acknowledgement, another operation, a script or a transaction. All are
 * Runtime: a later call may succeed.
 *
 * Implemented by the final failures AcknowledgeFailedException (QU_4012),
 * OperationFailedException (QU_4014), PopFailedException (QU_4011),
 * PushFailedException (QU_4010), ScriptFailedException (QU_4015),
 * TransactionFailedException (QU_4017). Since 6.0.0 it is an interface:
 * each failure is its own final class (ADR-019), and a catch of this name
 * keeps working.
 *
 * Preconditions: implemented only by the final exceptions of this
 * namespace.
 *
 * Thread-safety: an interface.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Queue\Exception\DriverFailureException;
 * use KaririCode\Queue\Exception\PushFailedException;
 * use KaririCode\Queue\Exception\QuCode;
 *
 * // Every backend failure of a driver implements it, so one catch can retry later
 * try {
 *     throw PushFailedException::onQueue('billing', new RuntimeException('refused'));
 * } catch (DriverFailureException $e) {
 *     $refused = $e;
 * }
 *
 * assert(isset($refused));
 * assert($refused->errorCode === QuCode::PushFailed);
 * ```
 *
 * References: KaririCode Specification 4.8.1 §8.4; ADR-009; ADR-012, ADR-019.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
 *
 * @api
 */
interface DriverFailureException extends QueueException {}
