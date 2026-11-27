<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Fixture;

use KaririCode\Contract\Resilience\RateLimitDecision;
use KaririCode\Contract\Resilience\RateLimiter;

final class StubRateLimiter implements RateLimiter
{
    /** @var list<string> */
    public array $keys = [];

    public function __construct(public bool $allow = true) {}

    public function attempt(string $key, int $cost = 1): RateLimitDecision
    {
        $this->keys[] = $key;

        return $this->peek($key);
    }

    public function peek(string $key): RateLimitDecision
    {
        return $this->allow
            ? new StubDecision(allowed: true, limit: 10, remaining: 9, retryAfter: 0, resetAfter: 60)
            : new StubDecision(allowed: false, limit: 10, remaining: 0, retryAfter: 30, resetAfter: 30);
    }

    public function reset(string $key): void {}
}
