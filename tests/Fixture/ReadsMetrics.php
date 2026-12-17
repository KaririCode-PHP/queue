<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Fixture;

use KaririCode\AsyncPrimitives\Core\Monitor\InMemoryMetricsCollector;

trait ReadsMetrics
{
    private static function counter(InMemoryMetricsCollector $metrics, string $name): int
    {
        return (int) ($metrics->snapshot()->counters[$name] ?? 0);
    }
}
