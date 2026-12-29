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
 *
 * Example:
 *
 * ```php
 * use KaririCode\Queue\Contract\Job;
 * use KaririCode\Queue\Contract\LeaseHeartbeat;
 * use KaririCode\Queue\Core\Driver\MemoryDriver;
 * use KaririCode\Queue\Core\JobEnvelope;
 * use KaririCode\Queue\Core\JobQueue;
 *
 * final readonly class SendInvoice implements Job
 * {
 *     public function __construct(public int $invoiceId) {}
 * }
 *
 * $lease = new class implements LeaseHeartbeat {
 *     public int $beats = 0;
 *     public function heartbeat(string $queueName, JobEnvelope $envelope): void
 *     {
 *         ++$this->beats;   // a real driver extends the lease, or throws when it is lost
 *     }
 * };
 * $envelope = (new JobQueue(new MemoryDriver()))->dispatch(new SendInvoice(42));
 * foreach (['page 1', 'page 2', 'page 3'] as $page) {
 *     $lease->heartbeat('billing', $envelope);   // call it between steps of a long job
 * }
 *
 * assert($lease->beats === 3);
 * ```
 *
 * References: ADR-009 (At-Least-Once Delivery in RedisDriver).
 *
 * @see https://redis.io/docs/latest/commands/time/
 * @api
 */
interface LeaseHeartbeat
{
    public function heartbeat(string $queueName, JobEnvelope $envelope): void;
}
