<?php

declare(strict_types=1);

namespace KaririCode\Queue\Exception;

// ── Exception: MalformedPayloadException ─────────────────────────────
// Data from the store the queue cannot use (codes 4016, 4041, 4042).
// ─────────────────────────────────────────────────────────────────────

/**
 * A batch whose counts do not add up, a payload that does not decode, or
 * one whose signature does not match. The data comes from a dependency, so
 * all are Runtime (E-075).
 *
 * Implemented by the final failures DecodeFailedException (QU_4041),
 * InconsistentBatchException (QU_4016), SignatureMismatchException
 * (QU_4042). Since 6.0.0 it is an interface: each failure is its own final
 * class (ADR-019), and a catch of this name keeps working.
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
 * use KaririCode\Queue\Core\Serializer\JsonJobSerializer;
 * use KaririCode\Queue\Exception\MalformedPayloadException;
 * use KaririCode\Queue\Exception\QuCode;
 *
 * $payload = '[1, 2';   // damaged in the store
 * try {
 *     (new JsonJobSerializer())->deserialize($payload);
 * } catch (MalformedPayloadException $e) {
 *     $refused = $e;
 * }
 *
 * assert(isset($refused));
 * assert($refused->errorCode === QuCode::DecodeFailed);
 * ```
 *
 * References: KaririCode Specification 4.8.1 §8.4; ADR-010, ADR-014; ADR-012,
 * ADR-019.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
 *
 * @api
 */
interface MalformedPayloadException extends QueueException {}
