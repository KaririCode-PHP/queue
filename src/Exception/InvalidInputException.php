<?php

declare(strict_types=1);

namespace KaririCode\Queue\Exception;

// ── Exception: InvalidInputException ─────────────────────────────────
// Input the queue does not take (codes 4024, 4025).
// ─────────────────────────────────────────────────────────────────────

/**
 * A job identifier that is not a UUID (Validation) or a dispatch option
 * out of its range (Configuration).
 *
 * Implemented by the final failures InvalidDispatchOptionException
 * (QU_4025), InvalidIdentifierException (QU_4024). Since 6.0.0 it is an
 * interface: each failure is its own final class (ADR-019), and a catch of
 * this name keeps working.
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
 * use KaririCode\Queue\Core\JobIdentifier;
 * use KaririCode\Queue\Exception\InvalidInputException;
 * use KaririCode\Queue\Exception\QuCode;
 *
 * try {
 *     new JobIdentifier('not-a-uuid');
 * } catch (InvalidInputException $e) {
 *     $refused = $e;
 * }
 *
 * assert(isset($refused));
 * assert($refused->errorCode === QuCode::InvalidIdentifier);
 * ```
 *
 * References: KaririCode Specification 4.8.1 §8.4; ADR-011, ADR-015; ADR-012,
 * ADR-019.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
 *
 * @api
 */
interface InvalidInputException extends QueueException {}
