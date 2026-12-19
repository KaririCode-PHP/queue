<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Fixture;

use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;

/**
 * These tests use finite inputs and require the loop to terminate. Guard
 * against a stuck poll or drain even when running PHPUnit without Infection.
 * Only own a free alarm slot. Never replace a runner's existing watchdog.
 */
trait RequiresProgress
{
    private ?bool $previousAsyncMode = null;

    #[Before]
    protected function startProgressCheck(): void
    {
        if (!\function_exists('pcntl_alarm') || pcntl_signal_get_handler(\SIGALRM) !== \SIG_DFL) {
            return;
        }
        $remaining = pcntl_alarm(0);
        if ($remaining !== 0) {
            pcntl_alarm($remaining);
            return;
        }
        $this->previousAsyncMode = pcntl_async_signals(true);
        pcntl_signal(\SIGALRM, static function (): void {
            Assert::fail('Finite workload did not terminate within three seconds.');
        });
        pcntl_alarm(3);
    }

    #[After]
    protected function stopProgressCheck(): void
    {
        if ($this->previousAsyncMode !== null) {
            pcntl_alarm(0);
            pcntl_signal(\SIGALRM, \SIG_DFL);
            pcntl_async_signals($this->previousAsyncMode);
            $this->previousAsyncMode = null;
        }
    }
}
