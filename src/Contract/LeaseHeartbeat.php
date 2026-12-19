<?php

declare(strict_types=1);

namespace KaririCode\Queue\Contract;

use KaririCode\Queue\Core\JobEnvelope;

/**
 * Optional cooperative lease check for one live delivery.
 *
 * Preconditions: call frequently with the envelope returned by pop().
 * Thread-safety: each reservation owns its own timer.
 * Side effects: extends a due lease or throws on loss of ownership.
 * Example:
 *
 *     $driver->heartbeat('billing', $envelope);
 * References: ADR-009 (At-Least-Once Delivery in RedisDriver).
 *
 * @see https://redis.io/docs/latest/commands/time/
 * @api
 */
interface LeaseHeartbeat
{
    public function heartbeat(string $queueName, JobEnvelope $envelope): void;
}
