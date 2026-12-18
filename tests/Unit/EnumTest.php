<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Unit;

use KaririCode\Queue\Enum\DriverCapability;
use KaririCode\Queue\Enum\JobPriority;
use KaririCode\Queue\Enum\JobStatus;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(JobStatus::class)]
#[CoversClass(JobPriority::class)]
#[CoversClass(DriverCapability::class)]
final class EnumTest extends TestCase
{
    #[Test]
    public function onlyCompletedAndDeadLetteredJobsAreTerminalAndOnlyFailedOnesRetry(): void
    {
        $terminal = array_values(array_filter(JobStatus::cases(), static fn(JobStatus $status): bool => $status->isTerminal()));
        $retry = array_values(array_filter(JobStatus::cases(), static fn(JobStatus $status): bool => $status->allowsRetry()));

        self::assertSame([JobStatus::Completed, JobStatus::DeadLetter], $terminal);
        self::assertSame([JobStatus::Failed], $retry);
    }

    #[Test]
    public function statusesKeepTheirStoredValues(): void
    {
        self::assertSame(
            ['pending', 'processing', 'completed', 'failed', 'retrying', 'dead_letter'],
            array_map(static fn(JobStatus $status): string => $status->value, JobStatus::cases()),
        );
    }

    #[Test]
    public function aHigherPriorityHasAHigherValue(): void
    {
        self::assertSame([10, 50, 80, 100], array_map(static fn(JobPriority $priority): int => $priority->value, JobPriority::cases()));
    }

    #[Test]
    public function theCapabilitiesADriverCanDeclare(): void
    {
        self::assertSame(
            ['Priority', 'DelayedDispatch', 'AtomicBatch', 'BlockingPop', 'DeadLetterQueue', 'Acknowledgment'],
            array_map(static fn(DriverCapability $capability): string => $capability->name, DriverCapability::cases()),
        );
    }
}
