<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Fixture;

use KaririCode\Contract\Resilience\RateLimitDecision;

final readonly class StubDecision implements RateLimitDecision
{
    public function __construct(
        public bool $allowed,
        public int $limit,
        public int $remaining,
        public int $retryAfter,
        public int $resetAfter,
    ) {}
}
