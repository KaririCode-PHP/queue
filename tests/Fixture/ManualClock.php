<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Fixture;

use Psr\Clock\ClockInterface;

/** A PSR-20 clock that only moves when a test moves it. */
final class ManualClock implements ClockInterface
{
    private \DateTimeImmutable $now;

    public function __construct(string $at = '2026-10-01 12:00:00.000000')
    {
        $this->now = new \DateTimeImmutable($at);
    }

    #[\Override]
    public function now(): \DateTimeImmutable
    {
        return $this->now;
    }

    public function advance(float $seconds): void
    {
        $this->now = $this->now->modify(\sprintf('%+d microseconds', (int) round($seconds * 1_000_000)));
    }
}
