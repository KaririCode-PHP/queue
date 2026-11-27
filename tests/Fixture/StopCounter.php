<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Fixture;

use KaririCode\Queue\Contract\Stoppable;

/** A Stoppable that counts stop() calls and stops running at the first. */
final class StopCounter implements Stoppable
{
    public int $stops = 0;

    #[\Override]
    public function stop(): void
    {
        ++$this->stops;
    }

    #[\Override]
    public function isRunning(): bool
    {
        return $this->stops === 0;
    }
}
