<?php

declare(strict_types=1);

namespace KaririCode\Queue\Contract;

use KaririCode\Queue\ValueObject\InboxKey;

/**
 * Commit a business effect once per durable inbox key.
 *
 * Preconditions: the effect uses the same transaction and connection. External
 * calls need their own idempotency key and reconciliation.
 * Thread-safety: one transaction owner per connection, uniqueness in storage.
 * Side effects: commit the receipt and effect together or roll back both.
 * References: ADR-022, Idempotent Receiver, Enterprise Integration Patterns.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Queue\Contract\Inbox;
 * use KaririCode\Queue\ValueObject\InboxKey;
 *
 * $inbox = new class implements Inbox {
 *     private array $seen = [];   // production: a unique row, committed with the effect
 *
 *     public function once(InboxKey $key, Closure $effect): bool
 *     {
 *         $id = implode('|', [$key->tenantId, $key->consumer, $key->operation, $key->businessId]);
 *         if (isset($this->seen[$id])) {
 *             return false;
 *         }
 *         $effect();
 *         return $this->seen[$id] = true;
 *     }
 * };
 * $balance = 0;
 * $key = new InboxKey('shop', 'billing', 'capture', 'payment-42');
 * $credit = function () use (&$balance): void { $balance += 1990; };
 *
 * assert($inbox->once($key, $credit) === true);
 * assert($inbox->once($key, $credit) === false && $balance === 1990);
 * ```
 *
 * @see https://www.enterpriseintegrationpatterns.com/patterns/messaging/IdempotentReceiver.html
 * @api
 */
interface Inbox
{
    /**
     * True after commit, false for an already committed key. Throw on failure.
     *
     * @param \Closure(): void $effect
     */
    public function once(InboxKey $key, \Closure $effect): bool;
}
