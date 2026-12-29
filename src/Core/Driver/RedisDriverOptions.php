<?php

declare(strict_types=1);

namespace KaririCode\Queue\Core\Driver;

use KaririCode\Queue\Exception\InvalidConfigurationException;

/**
 * Where RedisDriver keeps its keys and how long a reservation lasts.
 *
 * leaseSeconds must exceed the longest job runtime, and stay above the job
 * timeout: a lease that expires while the job still runs hands it to a
 * second worker. The Parameter Object of RedisDriver (Spec V4.3.3 §13).
 *
 * Preconditions: prefix is not empty, leaseSeconds and batchTtlSeconds are 1
 * or more; anything else throws InvalidConfigurationException (4001).
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * References: ADR-012 (Exceptions, the QU Code Block 4000–4099 and the
 * Service Provider); ADR-013 (The Driver Owns the Clock).
 *
 * Example:
 *
 * ```php
 * use KaririCode\Queue\Core\Driver\RedisDriverOptions;
 *
 * // A job reserved longer than its lease goes to another worker
 * $options = new RedisDriverOptions(prefix: 'shop:', leaseSeconds: 900);
 *
 * assert($options->prefix === 'shop:' && $options->batchTtlSeconds === 604_800);
 * ```
 *
 * @see https://redis.io/docs/latest/operate/oss_and_stack/reference/cluster-spec/#hash-tags
 *
 * @since 4.0.0
 *
 * @api
 */
final readonly class RedisDriverOptions
{
    public function __construct(
        public string $prefix = 'kc_queue:',
        public int $leaseSeconds = 300,
        public int $batchTtlSeconds = 604_800,
        public bool $heartbeat = false,
    ) {
        match (true) {
            $prefix === '' => throw InvalidConfigurationException::blank('prefix'),
            $leaseSeconds < 1 => throw InvalidConfigurationException::belowOne('leaseSeconds'),
            $batchTtlSeconds < 1 => throw InvalidConfigurationException::belowOne('batchTtlSeconds'),
            default => null,
        };
    }
}
