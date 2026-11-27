<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Fixture;

/** The trace a tracer would keep in the ContextStorage. */
final readonly class CurrentTrace
{
    public function __construct(
        public string $traceparent,
    ) {}
}
