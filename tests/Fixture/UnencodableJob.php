<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Fixture;

use KaririCode\Queue\Contract\Job;

/** A job no serializer can encode: it holds a closure. */
final readonly class UnencodableJob implements Job
{
    public \Closure $callback;

    public function __construct()
    {
        $this->callback = static fn(): null => null;
    }
}
