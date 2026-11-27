<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Unit\ValueObject;

use KaririCode\Queue\Exception\QueueException;
use KaririCode\Queue\ValueObject\QueueConfiguration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class QueueConfigurationTest extends TestCase
{
    public function testDefaultsAreValid(): void
    {
        $config = new QueueConfiguration();

        self::assertSame('default', $config->name);
        self::assertSame(3, $config->defaultMaxRetries);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('invalidConfigurations')]
    public function testRejectsInvalidValues(array $arguments, string $field): void
    {
        $this->expectException(QueueException::class);
        $this->expectExceptionCode(4001);
        $this->expectExceptionMessageMatches("/{$field}/");

        new QueueConfiguration(...$arguments);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidConfigurations(): iterable
    {
        yield 'empty name' => [['name' => ''], 'name'];
        yield 'negative retries' => [['defaultMaxRetries' => -1], 'defaultMaxRetries'];
        yield 'zero min sleep' => [['workerMinSleepMs' => 0.0], 'workerMinSleepMs'];
        yield 'max below min' => [['workerMinSleepMs' => 500.0, 'workerMaxSleepMs' => 100.0], 'workerMaxSleepMs'];
        yield 'zero memory' => [['workerMemoryLimitMb' => 0], 'workerMemoryLimitMb'];
        yield 'negative timeout' => [['jobTimeoutSeconds' => -1.0], 'jobTimeoutSeconds'];
    }
}
