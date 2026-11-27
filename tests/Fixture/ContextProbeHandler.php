<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Fixture;

use KaririCode\Contract\Context\ContextStorage;
use KaririCode\Queue\Contract\Job;
use KaririCode\Queue\Contract\JobHandler;
use KaririCode\Queue\Core\JobEnvelope;

/** Records the trace each job runs in, and leaves something behind, as a careless handler would. */
final class ContextProbeHandler implements JobHandler
{
    /** @var list<string|null> */
    public array $seen = [];

    public function __construct(
        private readonly ContextStorage $context,
    ) {}

    #[\Override]
    public function handle(Job $job, JobEnvelope $envelope): void
    {
        $this->seen[] = $this->context->find(CurrentTrace::class)?->traceparent;
        $this->context->store(\ArrayObject::class, new \ArrayObject(['tenant' => 'acme']));
    }
}
