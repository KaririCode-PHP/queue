<?php

declare(strict_types=1);

namespace KaririCode\Queue\Exception;

// ── Exception: SerializerMisuseException ─────────────────────────────
// A serializer given a job or a key it cannot use (codes 4040, 4043).
// ─────────────────────────────────────────────────────────────────────

/**
 * A job the serializer cannot encode, or a signing key shorter than the
 * minimum. Both are Configuration.
 *
 * Implemented by the final failures EncodeFailedException (QU_4040),
 * WeakSigningKeyException (QU_4043). Since 6.0.0 it is an interface: each
 * failure is its own final class (ADR-019), and a catch of this name keeps
 * working.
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
 *     try { $queue->dispatch($job); } catch (SerializerMisuseException $e) { throw $e; }
 *
 * References: KaririCode Specification 4.8.1 §8.4; ADR-010; ADR-012, ADR-019.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
 *
 * @api
 */
interface SerializerMisuseException extends QueueException {}
