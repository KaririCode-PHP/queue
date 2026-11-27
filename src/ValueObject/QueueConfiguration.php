<?php

declare(strict_types=1);

namespace KaririCode\Queue\ValueObject;

use KaririCode\Queue\Enum\JobPriority;
use KaririCode\Queue\Exception\QueueException;

/**
 * Immutable configuration for a named queue.
 *
 * References: ADR-011 (Complexity Budgets and Parameter Objects).
 *
 * Example:
 *
 *     use KaririCode\Queue\ValueObject\QueueConfiguration;
 *
 *     $config = new QueueConfiguration(name: 'billing', defaultMaxRetries: 5, jobTimeoutSeconds: 30.0, workerConcurrency: 8);
 *
 * @since 4.0.0
 */
final readonly class QueueConfiguration
{
    public function __construct(
        public string $name = 'default',
        public JobPriority $defaultPriority = JobPriority::Normal,
        public int $defaultMaxRetries = 3,
        public float $workerMinSleepMs = 100.0,
        public float $workerMaxSleepMs = 5000.0,
        public int $workerMemoryLimitMb = 128,
        public float $jobTimeoutSeconds = 60.0,
        public float $workerBackoffMultiplier = 1.5,
        public int $workerConcurrency = 4,
        public float $workerDrainTimeoutSeconds = 30.0,
    ) {
        match (true) {
            $name === '' => throw QueueException::invalidConfiguration('name', 'must not be empty'),
            $defaultMaxRetries < 0 => throw QueueException::invalidConfiguration('defaultMaxRetries', 'must be >= 0'),
            $workerMinSleepMs <= 0.0 => throw QueueException::invalidConfiguration('workerMinSleepMs', 'must be > 0'),
            $workerMaxSleepMs < $workerMinSleepMs => throw QueueException::invalidConfiguration('workerMaxSleepMs', 'must be >= workerMinSleepMs'),
            $workerMemoryLimitMb <= 0 => throw QueueException::invalidConfiguration('workerMemoryLimitMb', 'must be > 0'),
            $jobTimeoutSeconds < 0.0 => throw QueueException::invalidConfiguration('jobTimeoutSeconds', 'must be >= 0 (0 disables the timeout)'),
            $workerBackoffMultiplier < 1.0 => throw QueueException::invalidConfiguration('workerBackoffMultiplier', 'must be >= 1'),
            $workerConcurrency < 1 => throw QueueException::invalidConfiguration('workerConcurrency', 'must be >= 1'),
            $workerDrainTimeoutSeconds < 0.0 => throw QueueException::invalidConfiguration('workerDrainTimeoutSeconds', 'must be >= 0'),
            default => null,
        };
    }
}
