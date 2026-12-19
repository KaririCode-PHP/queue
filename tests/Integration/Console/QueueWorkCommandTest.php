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
use KaririCode\Queue\Integration\Console\QueueWorkCommand;
use KaririCode\Queue\Tests\Fixture\RequiresProgress;
use KaririCode\Queue\Tests\Fixture\SampleJob;
use KaririCode\Queue\Tests\Fixture\ScriptedHandler;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(QueueWorkCommand::class)]
final class QueueWorkCommandTest extends TestCase
{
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
        self::assertStringContainsString('2 processed, 0 failed', $output->fetch());
        self::assertSame(ExitCode::Failure, $console->run('queue:work', new ArrayInput([], ['max-jobs' => '-1']), new BufferedOutput())->exitCode);
    }
}
