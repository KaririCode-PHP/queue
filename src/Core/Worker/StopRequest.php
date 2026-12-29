<?php

declare(strict_types=1);

namespace KaririCode\Queue\Core\Worker;

/**
 * Remembers that a worker was asked to stop, also while it is not running.
 *
 * One request ends one run: the run in progress, or the next one when none is.
 * Until another run begins, repeating a request that already ended a run
 * changes nothing, so a stopped worker can run again.
 *
 * Preconditions: the worker calls begin() when a run starts and looks at
 * $running before each job; it calls end() when the run ends for another
 * reason, such as its job limit.
 *
 * Thread-safety: belongs to one worker; request() may come from a signal
 * handler or from the job in progress.
 *
 * Side effects: none; it only keeps the state of the request.
 *
 * Example:
 *
 *     $stop->request();
 *     $stop->begin();   // $stop->running is false: this run takes no job
 *     $stop->begin();   // $stop->running is true
 *
 * References: ADR-006 (Worker Resilience to Driver Faults).
 *
 * @see https://www.php.net/manual/en/function.pcntl-signal.php
 *
 * @internal Implementation detail (shared by the workers only); not covered by semantic versioning.
 */
final class StopRequest
{
    public private(set) bool $running = false;

    /** Asked while no run was in progress: the next run ends at once */
    private bool $pending = false;

    /** The last run was ended by a request, which later ones repeat */
    private bool $served = false;

    public function begin(): void
    {
        $this->running = !$this->pending;
        $this->served = $this->pending;
        $this->pending = false;
    }

    public function end(): void
    {
        $this->running = false;
    }

    public function request(): void
    {
        if ($this->running) {
            $this->running = false;
            $this->served = true;
        }

        $this->pending = !$this->served;
    }
}
