<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Fixture;

use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;

/** Keep shutdown signal tests independent of the runner and of one another. */
trait IsolatesShutdownSignals
{
    /** @var array<int, callable|int> */
    private array $previousListeners = [];
    private bool $wasAsync = false;

    // Capture before the progress alarm enables asynchronous signal delivery.
    #[Before(10)]
    protected function saveShutdownListeners(): void
    {
        if (!\function_exists('pcntl_signal_get_handler')) {
            return;
        }
        $this->wasAsync = pcntl_async_signals();
        foreach ([\SIGTERM, \SIGINT, \SIGQUIT] as $signal) {
            $this->previousListeners[$signal] = pcntl_signal_get_handler($signal);
        }
    }

    #[After(-10)]
    protected function restoreShutdownListeners(): void
    {
        if ($this->previousListeners === []) {
            return;
        }
        foreach ($this->previousListeners as $signal => $handler) {
            pcntl_signal($signal, $handler);
        }
        pcntl_async_signals($this->wasAsync);
    }

    private function signalSelf(int $signal): void
    {
        // A missing handler must fail an assertion before the OS can kill PHPUnit.
        $handler = pcntl_signal_get_handler($signal);
        Assert::assertIsCallable($handler);
        Assert::assertNotSame($this->previousListeners[$signal], $handler);
        Assert::assertTrue(posix_kill(posix_getpid(), $signal));
    }
}
