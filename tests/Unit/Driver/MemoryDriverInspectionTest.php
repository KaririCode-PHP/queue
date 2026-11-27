<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Unit\Driver;

use KaririCode\Queue\Contract\QueueDriver;
use KaririCode\Queue\Core\BatchProgress;
use KaririCode\Queue\Core\QueueStatus;
use KaririCode\Queue\Driver\MemoryDriver;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(MemoryDriver::class)]
#[CoversClass(BatchProgress::class)]
#[CoversClass(QueueStatus::class)]
final class MemoryDriverInspectionTest extends QueueInspectorContractTestCase
{
    #[\Override]
    protected function newDriver(): QueueDriver
    {
        return new MemoryDriver();
    }
}
