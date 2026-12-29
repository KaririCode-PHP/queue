<?php

declare(strict_types=1);

namespace KaririCode\Queue\ValueObject;

use KaririCode\Queue\Exception\InvalidConfigurationException;

/**
 * Stable identity of one business effect across different transport jobs.
 *
 * Preconditions: all four components must be nonblank. Use a trusted tenant.
 * Thread-safety: immutable.
 * Side effects: none.
 * References: Idempotent Receiver, Enterprise Integration Patterns.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Queue\ValueObject\InboxKey;
 *
 * $key = new InboxKey('shop', 'billing', 'capture', 'payment-42');
 *
 * assert($key->tenantId === 'shop' && $key->businessId === 'payment-42');
 * ```
 *
 * @see https://www.enterpriseintegrationpatterns.com/patterns/messaging/IdempotentReceiver.html
 * @api
 */
final readonly class InboxKey
{
    public function __construct(
        public string $tenantId,
        public string $consumer,
        public string $operation,
        public string $businessId,
    ) {
        foreach ([$tenantId, $consumer, $operation, $businessId] as $component) {
            if (trim($component) === '') {
                throw InvalidConfigurationException::blank('inbox identity');
            }
        }
    }
}
