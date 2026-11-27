<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Fixture;

use KaririCode\AsyncPrimitives\Contract\BackoffStrategy;

/** Deterministic backoff: retries are immediately available. */
final class ZeroBackoff implements BackoffStrategy
{
    public int $maxDelayMs = 0;

    public int $baseDelayMs = 0;

    public function calculateDelay(int $attempt): int
    {
        return 0;
    }

    public function hasJitter(): bool
    {
        return false;
    }
}
