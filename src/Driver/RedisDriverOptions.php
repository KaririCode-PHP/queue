<?php

declare(strict_types=1);

namespace KaririCode\Queue\Driver;

use KaririCode\Queue\Exception\QueueException;

/**
 * Where RedisDriver keeps its keys and how long a reservation lasts.
 *
 * leaseSeconds must exceed the longest job runtime, and stay above the job
 * timeout: a lease that expires while the job still runs hands it to a
 * second worker. The Parameter Object of RedisDriver (Spec V4.3.3 §13).
 *
 * References: ADR-013 (The Driver Owns the Clock).
 *
 * Example:
 *
 *     use KaririCode\Queue\Driver\RedisDriverOptions;
 *
 *     // A job reserved longer than its lease goes to another worker: keep the lease above the slowest job
 *     $options = new RedisDriverOptions(prefix: 'app:', leaseSeconds: 300);
 *
 * @since 4.0.0
 */
final readonly class RedisDriverOptions
{
    public function __construct(
        public string $prefix = 'kc_queue:',
        public int $leaseSeconds = 300,
        public int $batchTtlSeconds = 604_800,
    ) {
        match (true) {
            $prefix === '' => throw QueueException::invalidConfiguration('prefix', 'must not be empty'),
            $leaseSeconds < 1 => throw QueueException::invalidConfiguration('leaseSeconds', 'must be >= 1'),
            $batchTtlSeconds < 1 => throw QueueException::invalidConfiguration('batchTtlSeconds', 'must be >= 1'),
            default => null,
        };
    }
}
