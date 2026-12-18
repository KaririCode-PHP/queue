<?php

declare(strict_types=1);

namespace KaririCode\Queue\Exception;

use KaririCode\Exception\ErrorCode;
use Throwable;

// ── Exception: QueueException ────────────────────────────────────────
// What every exception of the package has in common.
// ─────────────────────────────────────────────────────────────────────

/**
 * Catches every failure of the package in one place. Each exception also
 * belongs to one kariricode/contract family through its kariricode/exception
 * base: Validation for a job identifier that is not a UUID, Runtime for a
 * backend or data from the store that failed, Configuration for a setting,
 * an option, a job or a key the application got wrong.
 *
 * Preconditions: none.
 *
 * Thread-safety: an interface.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     try {
 *         $queue->dispatch($job);
 *     } catch (QueueException $e) {
 *         // $e->errorCode is a QuCode
 *     }
 *
 * References: ADR-012, ADR-019.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
 *
 * @api
 */
interface QueueException extends Throwable
{
    public ErrorCode $errorCode { get; }
}
