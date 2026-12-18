<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Unit\ValueObject;

use KaririCode\Queue\Enum\JobPriority;
use KaririCode\Queue\Exception\InvalidConfigurationException;
use KaririCode\Queue\ValueObject\QueueConfiguration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(QueueConfiguration::class)]
final class QueueConfigurationTest extends TestCase
{
    #[Test]
    public function theDefaults(): void
    {
        $config = new QueueConfiguration();

        self::assertSame(
            ['default', JobPriority::Normal, 3, 100.0, 5000.0, 128, 60.0, 1.5, 4, 30.0],
            [
                $config->name,
                $config->defaultPriority,
                $config->defaultMaxRetries,
                $config->workerMinSleepMs,
                $config->workerMaxSleepMs,
                $config->workerMemoryLimitMb,
                $config->jobTimeoutSeconds,
                $config->workerBackoffMultiplier,
                $config->workerConcurrency,
                $config->workerDrainTimeoutSeconds,
            ],
        );
    }

    #[Test]
    public function everyBoundaryIsAccepted(): void
    {
        $config = new QueueConfiguration(
            defaultMaxRetries: 0,
            workerMinSleepMs: 0.5,
            workerMaxSleepMs: 0.5,
            workerMemoryLimitMb: 1,
            jobTimeoutSeconds: 0.0,
            workerBackoffMultiplier: 1.0,
            workerConcurrency: 1,
            workerDrainTimeoutSeconds: 0.0,
        );

        self::assertSame([0, 0.5, 0.5, 1, 0.0, 1.0, 1, 0.0], [
            $config->defaultMaxRetries,
            $config->workerMinSleepMs,
            $config->workerMaxSleepMs,
            $config->workerMemoryLimitMb,
            $config->jobTimeoutSeconds,
            $config->workerBackoffMultiplier,
            $config->workerConcurrency,
            $config->workerDrainTimeoutSeconds,
        ]);
    }

    /** @param \Closure(): QueueConfiguration $build */
    #[DataProvider('invalidConfigurations')]
    #[Test]
    public function rejectsInvalidValues(\Closure $build, string $field): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionCode(4001);
        $this->expectExceptionMessageMatches('/"' . $field . '"/');

        $build();
    }

    /** @return iterable<string, array{\Closure(): QueueConfiguration, string}> */
    public static function invalidConfigurations(): iterable
    {
        yield 'empty name' => [static fn() => new QueueConfiguration(name: ''), 'name'];
        yield 'negative retries' => [static fn() => new QueueConfiguration(defaultMaxRetries: -1), 'defaultMaxRetries'];
        yield 'zero min sleep' => [static fn() => new QueueConfiguration(workerMinSleepMs: 0.0), 'workerMinSleepMs'];
        yield 'max below min' => [static fn() => new QueueConfiguration(workerMinSleepMs: 500.0, workerMaxSleepMs: 499.9), 'workerMaxSleepMs'];
        yield 'zero memory' => [static fn() => new QueueConfiguration(workerMemoryLimitMb: 0), 'workerMemoryLimitMb'];
        yield 'negative timeout' => [static fn() => new QueueConfiguration(jobTimeoutSeconds: -0.1), 'jobTimeoutSeconds'];
        yield 'multiplier below 1' => [static fn() => new QueueConfiguration(workerBackoffMultiplier: 0.9), 'workerBackoffMultiplier'];
        yield 'zero concurrency' => [static fn() => new QueueConfiguration(workerConcurrency: 0), 'workerConcurrency'];
        yield 'negative drain timeout' => [static fn() => new QueueConfiguration(workerDrainTimeoutSeconds: -0.1), 'workerDrainTimeoutSeconds'];
    }
}
