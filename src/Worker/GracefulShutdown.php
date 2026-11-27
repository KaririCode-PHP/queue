<?php

declare(strict_types=1);

namespace KaririCode\Queue\Worker;

use KaririCode\AsyncPrimitives\Process\SignalHandler;

/**
 * Coordinates graceful worker shutdown via POSIX signals.
 *
 * Delegates to AsyncPrimitives' SignalHandler for actual signal
 * registration, adding queue-specific lifecycle hooks.
 * Degrades silently when ext-pcntl is unavailable.
 *
 * Bridge: Queue → AsyncPrimitives (required dependency).
 *
 * Preconditions: call register() once per process, before the workers run
 * (it needs ext-pcntl); callbacks added with onShutdown() run when SIGTERM,
 * SIGINT or SIGQUIT arrives.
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
 *     use KaririCode\Queue\Worker\GracefulShutdown;
 *
 *     $shutdown = new GracefulShutdown();
 *     $shutdown->onShutdown(static fn () => $worker->stop()); // SIGTERM, SIGINT or SIGQUIT
 *     $shutdown->register();
 *     $worker->run();
 *
 * @since 4.0.0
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
     * If ext-pcntl is unavailable, this is a no-op — workers
     * will stop only via explicit stop() or memory limit.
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

        try {
            $this->signalHandler
                ->on(SIGTERM, $handler)
                ->on(SIGINT, $handler)
                ->on(SIGQUIT, $handler);
        } catch (\Throwable) {
            // ext-pcntl unavailable — degrade silently
        }
    }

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
