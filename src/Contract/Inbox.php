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
 * Example:
 *
 *     $applied = $inbox->once($key, $updateBalance);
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
