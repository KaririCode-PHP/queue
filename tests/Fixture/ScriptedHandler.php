<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Fixture;

use KaririCode\Queue\Contract\Job;
use KaririCode\Queue\Contract\JobHandler;
use KaririCode\Queue\Core\JobEnvelope;

/**
 * Handler that fails a scripted number of times, then succeeds.
 */
final class ScriptedHandler implements JobHandler
{
    public int $calls = 0;

    /** @var list<JobEnvelope> */
    public array $envelopes = [];

    /**
     * @param (\Closure(JobEnvelope): void)|null $onHandle
     */
    public function __construct(
        private readonly int $failuresBeforeSuccess = 0,
        private readonly ?\Closure $onHandle = null,
    ) {}

    public function handle(Job $job, JobEnvelope $envelope): void
    {
        ++$this->calls;
        $this->envelopes[] = $envelope;

        if ($this->onHandle !== null) {
            ($this->onHandle)($envelope);
        }

        if ($this->calls <= $this->failuresBeforeSuccess) {
            throw new \RuntimeException("boom #{$this->calls}");
        }
    }
}
