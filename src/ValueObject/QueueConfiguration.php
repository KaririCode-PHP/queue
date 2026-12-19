<?php

declare(strict_types=1);

namespace KaririCode\Queue\ValueObject;

use KaririCode\Queue\Enum\JobPriority;
use KaririCode\Queue\Exception\InvalidConfigurationException;

/**
 * Immutable configuration for a named queue.
 *
 * Preconditions: the name is not empty; defaultMaxRetries, jobTimeoutSeconds
 * and workerDrainTimeoutSeconds are 0 or more (a job timeout of 0 disables
 * it); workerMinSleepMs is above 0 and workerMaxSleepMs not below it;
 * workerMemoryLimitMb and workerConcurrency are 1 or more;
 * workerBackoffMultiplier is 1 or more. Anything else throws
 * InvalidConfigurationException (4001).
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * References: ADR-011 (Complexity Budgets and Parameter Objects); ADR-012
 * (Exceptions, the QU Code Block 4000–4099 and the Service Provider).
 *
 * Example:
 *
 *     use KaririCode\Queue\ValueObject\QueueConfiguration;
 *
 *     $config = new QueueConfiguration(name: 'billing', defaultMaxRetries: 5, jobTimeoutSeconds: 30.0, workerConcurrency: 8);
 *
 * @see https://refactoring.guru/introduce-parameter-object
 *
 * @since 4.0.0
 *
 * @api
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
        public bool $multiTenant = false,
    ) {
        match (true) {
            $name === '' => throw InvalidConfigurationException::blank('name'),
            $defaultMaxRetries < 0 => throw InvalidConfigurationException::negative('defaultMaxRetries'),
            $workerMinSleepMs <= 0.0 => throw InvalidConfigurationException::notPositive('workerMinSleepMs'),
            $workerMaxSleepMs < $workerMinSleepMs => throw InvalidConfigurationException::sleepRangeInverted(),
            $workerMemoryLimitMb <= 0 => throw InvalidConfigurationException::notPositive('workerMemoryLimitMb'),
            $jobTimeoutSeconds < 0.0 => throw InvalidConfigurationException::negative('jobTimeoutSeconds'),
            $workerBackoffMultiplier < 1.0 => throw InvalidConfigurationException::belowOne('workerBackoffMultiplier'),
            $workerConcurrency < 1 => throw InvalidConfigurationException::belowOne('workerConcurrency'),
            $workerDrainTimeoutSeconds < 0.0 => throw InvalidConfigurationException::negative('workerDrainTimeoutSeconds'),
            default => null,
        };
    }
}
