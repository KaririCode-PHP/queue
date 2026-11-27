<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Unit\Driver;

use KaririCode\Queue\Contract\QueueDriver;
use KaririCode\Queue\Driver\MemoryDriver;

final class MemoryDriverInspectionTest extends QueueInspectorContractTestCase
{
    #[\Override]
    protected function newDriver(): QueueDriver
    {
        return new MemoryDriver();
    }
}
