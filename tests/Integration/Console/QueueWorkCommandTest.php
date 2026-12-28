<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Integration\Console;

use KaririCode\Console\Core\Input\ArrayInput;
use KaririCode\Console\Core\Output\BufferedOutput;
use KaririCode\Console\Enum\ExitCode;
use KaririCode\Console\Provider\ConsoleServiceProvider;
use KaririCode\Queue\Core\Driver\MemoryDriver;
use KaririCode\Queue\Core\JobQueue;
use KaririCode\Queue\Core\Worker\QueueWorker;
use KaririCode\Queue\Exception\InvalidConfigurationException;
use KaririCode\Queue\Exception\PermanentFailureException;
use KaririCode\Queue\Integration\Console\QueueWorkCommand;
use KaririCode\Queue\Tests\Fixture\IsolatesShutdownSignals;
use KaririCode\Queue\Tests\Fixture\RequiresProgress;
use KaririCode\Queue\Tests\Fixture\SampleJob;
use KaririCode\Queue\Tests\Fixture\ScriptedHandler;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(QueueWorkCommand::class)]
final class QueueWorkCommandTest extends TestCase
{
    use IsolatesShutdownSignals;
    use RequiresProgress;

    #[Test]
    public function runsTheJobsOfTheQueueUpToMaxJobs(): void
    {
        $queue = new JobQueue(new MemoryDriver());
        $queue->registerHandler(SampleJob::class, new ScriptedHandler());
        $queue->dispatch(new SampleJob('a'));
        $queue->dispatch(new SampleJob('b'));
        $console = ConsoleServiceProvider::buildApplication()->add(new QueueWorkCommand(static fn(): QueueWorker => new QueueWorker($queue), 'default'));
        $output  = new BufferedOutput();

        self::assertSame(ExitCode::Success, $console->run('queue:work', new ArrayInput([], ['max-jobs' => '2']), $output)->exitCode);
        $message = $output->fetch();
        self::assertStringContainsString('working', $message);
        self::assertStringContainsString('default', $message);
        self::assertStringContainsString('2 processed, 0 failed', $message);
    }

    #[Test]
    public function saysWhichSettingStoppedItAndNothingOfAnotherLibrary(): void
    {
        $foreign = new \RuntimeException('redis://:secret@host');
        $setting = PermanentFailureException::ofJob('job', InvalidConfigurationException::blank('QUEUE_KEY'));
        $library = PermanentFailureException::ofJob('job', $foreign);

        foreach ([[$setting, true], [$library, false]] as [$failure, $named]) {
            $console = ConsoleServiceProvider::buildApplication()->add(new QueueWorkCommand(static fn(): QueueWorker => throw $failure, 'default'));
            $output  = new BufferedOutput();

            self::assertSame(ExitCode::Failure, $console->run('queue:work', new ArrayInput([], ['max-jobs' => '1']), $output)->exitCode);
            $message = $output->fetch();
            self::assertStringContainsString($failure->getMessage(), $message);
            self::assertSame($named, str_contains($message, '"QUEUE_KEY"'));
            self::assertStringNotContainsString('secret', $message);
        }
    }

    #[Test]
    public function invalidLimitNeverBuildsAWorker(): void
    {
        $calls = 0;
        $factory = static function () use (&$calls): QueueWorker {
            ++$calls;
            throw new \LogicException('invalid input reached worker factory');
        };
        $command = new QueueWorkCommand($factory, 'mail');
        $console = ConsoleServiceProvider::buildApplication()->add($command);
        foreach (['-1', '1.5', '3s', '1 ', "1\n"] as $invalid) {
            $output = new BufferedOutput();
            $status = $console->run('queue:work', new ArrayInput([], ['max-jobs' => $invalid]), $output);
            self::assertSame(ExitCode::Failure, $status->exitCode);
            self::assertSame(0, $calls);
            self::assertStringContainsString('--max-jobs is a whole number', $output->fetch());
        }
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\RequiresPhpExtension('pcntl')]
    #[\PHPUnit\Framework\Attributes\RequiresPhpExtension('posix')]
    public function aSignalThatComesWhileTheWorkerIsBuiltStopsIt(): void
    {
        $queue = new JobQueue(new MemoryDriver());
        $queue->registerHandler(SampleJob::class, new ScriptedHandler());
        $queue->dispatch(new SampleJob('a'));
        $signalled = false;
        $command = new QueueWorkCommand(static function () use ($queue, &$signalled): QueueWorker {
            if (!$signalled) {
                $signalled = posix_kill((int) getmypid(), \SIGTERM);
            }

            return new QueueWorker($queue);
        }, 'default');
        $console = ConsoleServiceProvider::buildApplication()->add($command);
        $output  = new BufferedOutput();

        self::assertSame(ExitCode::Success, $console->run('queue:work', new ArrayInput([], ['max-jobs' => '1']), $output)->exitCode);
        self::assertStringContainsString('0 processed, 0 failed', $output->fetch());

        // The next run of the same command was not asked to stop
        $console->run('queue:work', new ArrayInput([], ['max-jobs' => '1']), $output);
        self::assertStringContainsString('1 processed, 0 failed', $output->fetch());
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\RequiresPhpExtension('pcntl')]
    public function registersBothShutdownSignalsWhenStartingWork(): void
    {
        pcntl_async_signals(false);
        $queue = new JobQueue(new MemoryDriver());
        $queue->registerHandler(SampleJob::class, new ScriptedHandler());
        $queue->dispatch(new SampleJob());
        $command = new QueueWorkCommand(static fn(): QueueWorker => new QueueWorker($queue), 'default');
        $console = ConsoleServiceProvider::buildApplication()->add($command);
        $status = $console->run('queue:work', new ArrayInput([], ['max-jobs' => '1']), new BufferedOutput());
        self::assertSame(ExitCode::Success, $status->exitCode);
        self::assertTrue(pcntl_async_signals());
        self::assertIsCallable(pcntl_signal_get_handler(\SIGINT));
        self::assertIsCallable(pcntl_signal_get_handler(\SIGTERM));
    }
}
