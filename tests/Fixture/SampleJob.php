<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Fixture;

use KaririCode\Queue\Contract\Job;

final readonly class SampleJob implements Job
{
    public function __construct(public string $payload = 'payload') {}
}
