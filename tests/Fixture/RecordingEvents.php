<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Fixture;

use KaririCode\Queue\Contract\WorkerEventHandler;
use KaririCode\Queue\Core\JobEnvelope;

final class RecordingEvents implements WorkerEventHandler
{
    /** @var list<string> */
    public array $calls = [];

    public function __construct(private readonly bool $explode = false) {}

    public function onJobDispatched(JobEnvelope $envelope): void
    {
        $this->record('dispatched');
    }

    public function onJobProcessed(JobEnvelope $envelope, float $durationMs): void
    {
        $this->record('processed');
    }

    public function onJobFailed(JobEnvelope $envelope, \Throwable $exception): void
    {
        $this->record('failed');
    }

    public function onJobRetried(JobEnvelope $envelope, int $delaySeconds): void
    {
        $this->record("retried:{$delaySeconds}");
    }

    public function onWorkerStarted(string $workerId, string $queueName): void
    {
        $this->record("started:{$queueName}");
    }

    public function onWorkerStopped(string $workerId): void
    {
        $this->record('stopped');
    }

    public function onQueueEmpty(string $queueName): void
    {
        $this->record('empty');
    }

    private function record(string $call): void
    {
        $this->calls[] = $call;

        if ($this->explode) {
            throw new \RuntimeException("listener failure on {$call}");
        }
    }
}
