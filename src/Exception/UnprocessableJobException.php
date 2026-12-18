<?php

declare(strict_types=1);

namespace KaririCode\Queue\Exception;

// ── Exception: UnprocessableJobException ─────────────────────────────
// A job the queue cannot process (codes 4020, 4023).
// ─────────────────────────────────────────────────────────────────────

/**
 * A job class without a handler, or a job that failed permanently. Both
 * are Configuration; RetryMiddleware lets them through unchanged, and the
 * job goes to the dead-letter queue.
 *
 * Implemented by the final failures HandlerNotFoundException (QU_4020),
 * PermanentFailureException (QU_4023). Since 6.0.0 it is an interface:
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
 *     try { $queue->processEnvelope('mail', $envelope); } catch (UnprocessableJobException $e) { $deadLetters->add($envelope); }
 *
 * References: KaririCode Specification 4.8.1 §8.4; ADR-005, ADR-008; ADR-012,
 * ADR-019.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
 *
 * @api
 */
interface UnprocessableJobException extends QueueException {}
