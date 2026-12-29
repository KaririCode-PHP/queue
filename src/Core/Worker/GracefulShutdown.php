<?php

declare(strict_types=1);

namespace KaririCode\Queue\Core\Worker;

use KaririCode\AsyncPrimitives\Core\Process\SignalHandler;

/**
 * Coordinates graceful worker shutdown via POSIX signals.
 *
 * Delegates to AsyncPrimitives' SignalHandler for actual signal
 * registration, adding queue-specific lifecycle hooks. Without ext-pcntl
 * and without a handler given, register() does nothing.
 *
 * Bridge: Queue → AsyncPrimitives (required dependency).
 *
 * Preconditions: call register() once per process, before the workers run;
 * callbacks added with onShutdown() run when SIGTERM, SIGINT or SIGQUIT
 * arrives. A SignalHandler given without ext-pcntl makes register() throw
 * its ProcessSignalException instead of failing silently.
 *
 * Thread-safety: signal handlers are process-wide: one instance per process.
 *
 * Side effects: register() installs SIGTERM, SIGINT and SIGQUIT listeners
 * (process-wide pcntl handlers) that stop the workers; wasSignaled()
 * dispatches pending signals first.
 *
 * References: ADR-001 (Signal Handler Composition over Reimplementation).
 *
 * Example:
 *
 * ```php
 * use KaririCode\Queue\Core\Driver\MemoryDriver;
 * use KaririCode\Queue\Core\JobQueue;
 * use KaririCode\Queue\Core\Worker\GracefulShutdown;
 * use KaririCode\Queue\Core\Worker\QueueWorker;
 *
 * $worker = new QueueWorker(new JobQueue(new MemoryDriver()));
 * $shutdown = new GracefulShutdown();
 * $shutdown->onShutdown(static fn () => $worker->stop());
 * $shutdown->register();   // SIGTERM, SIGINT and SIGQUIT
 *
 * posix_kill(getmypid(), SIGTERM);   // what a process manager sends on deploy
 *
 * assert($shutdown->wasSignaled());
 * ```
 *
 * @see https://www.php.net/manual/en/function.pcntl-signal.php
 *
 * @since 4.0.0
 *
 * @api
 */
final class GracefulShutdown
{
    private readonly ?SignalHandler $signalHandler;

    /** @var list<callable(): void> */
    private array $shutdownCallbacks = [];

    private bool $signalReceived = false;

    public function __construct(?SignalHandler $signalHandler = null)
    {
        $this->signalHandler = $signalHandler ?? $this->createDefaultHandler();
    }

    /**
     * Register SIGTERM, SIGINT, and SIGQUIT listeners.
     *
     * Without ext-pcntl and without a handler given, this is a no-op —
     * workers then stop only through stop() or their memory limit.
     */
    public function register(): void
    {
        if ($this->signalHandler === null) {
            return;
        }

        $handler = function (int $signal): void {
            $this->signalReceived = true;

            foreach ($this->shutdownCallbacks as $callback) {
                $callback();
            }
        };

        $this->signalHandler
            ->on(\SIGTERM, $handler)
            ->on(\SIGINT, $handler)
            ->on(\SIGQUIT, $handler);
    }

    /** @param callable(): void $callback */
    public function onShutdown(callable $callback): void
    {
        $this->shutdownCallbacks[] = $callback;
    }

    public function wasSignaled(): bool
    {
        if (\function_exists('pcntl_signal_dispatch')) {
            pcntl_signal_dispatch();
        }

        return $this->signalReceived;
    }

    private function createDefaultHandler(): ?SignalHandler
    {
        if (!\function_exists('pcntl_signal')) {
            return null;
        }

        return new SignalHandler();
    }
}
