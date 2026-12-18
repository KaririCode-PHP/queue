<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Unit\Core\Worker;

use KaririCode\AsyncPrimitives\Core\Process\SignalHandler;
use KaririCode\Queue\Core\Worker\GracefulShutdown;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The process signals itself: the listeners GracefulShutdown installed are
 * the ones that run, and the default handlers come back afterwards.
 */
#[CoversClass(GracefulShutdown::class)]
#[RequiresPhpExtension('pcntl')]
#[RequiresPhpExtension('posix')]
final class GracefulShutdownTest extends TestCase
{
    private bool $asyncSignals = false;

    protected function setUp(): void
    {
        $this->asyncSignals = pcntl_async_signals();
    }

    protected function tearDown(): void
    {
        foreach ([\SIGTERM, \SIGINT, \SIGQUIT] as $signal) {
            pcntl_signal($signal, \SIG_DFL);
        }

        pcntl_async_signals($this->asyncSignals);
    }

    /** @return iterable<string, array{int, bool}> */
    public static function signals(): iterable
    {
        yield 'SIGTERM, the default handler' => [\SIGTERM, false];
        yield 'SIGINT, a handler given' => [\SIGINT, true];
        yield 'SIGQUIT, the default handler' => [\SIGQUIT, false];
    }

    #[DataProvider('signals')]
    #[Test]
    public function eachShutdownSignalRunsTheCallbacksInOrder(int $signal, bool $handlerGiven): void
    {
        $shutdown = new GracefulShutdown($handlerGiven ? new SignalHandler() : null);
        $calls = [];
        $shutdown->onShutdown(static function () use (&$calls): void {
            $calls[] = 'first';
        });
        $shutdown->onShutdown(static function () use (&$calls): void {
            $calls[] = 'second';
        });
        $shutdown->register();
        self::assertFalse($shutdown->wasSignaled());

        posix_kill(posix_getpid(), $signal);

        self::assertTrue($shutdown->wasSignaled());
        self::assertSame(['first', 'second'], $calls);
    }

    #[Test]
    public function nothingRunsBeforeASignal(): void
    {
        $calls = 0;
        $shutdown = new GracefulShutdown();
        $shutdown->onShutdown(static function () use (&$calls): void {
            ++$calls;
        });

        self::assertFalse($shutdown->wasSignaled(), 'not registered yet');
        $shutdown->register();
        self::assertFalse($shutdown->wasSignaled());
        self::assertSame(0, $calls);
    }

    #[Test]
    public function theHandlerGivenIsTheOneThatListens(): void
    {
        $calls = [];
        $handler = (new SignalHandler())->on(\SIGTERM, static function () use (&$calls): void {
            $calls[] = 'the application';
        });
        $shutdown = new GracefulShutdown($handler);
        $shutdown->onShutdown(static function () use (&$calls): void {
            $calls[] = 'the shutdown';
        });
        $shutdown->register();

        posix_kill(posix_getpid(), \SIGTERM);

        self::assertTrue($shutdown->wasSignaled());
        self::assertSame(['the application', 'the shutdown'], $calls, 'one handler, both listeners');
    }

    #[Test]
    public function aSignalStillPendingIsDispatchedWhenAsked(): void
    {
        $shutdown = new GracefulShutdown();
        $shutdown->register();
        pcntl_async_signals(false); // the signal now waits for pcntl_signal_dispatch()

        posix_kill(posix_getpid(), \SIGTERM);

        self::assertTrue($shutdown->wasSignaled());
    }
}
