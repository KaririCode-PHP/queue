<?php

declare(strict_types=1);

namespace KaririCode\Queue\Integration\Console;

use KaririCode\Console\Attribute\AsCommand;
use KaririCode\Console\Contract\Command;
use KaririCode\Console\Contract\Input;
use KaririCode\Console\Contract\InputDefinition;
use KaririCode\Console\Contract\Output;
use KaririCode\Console\Core\Formatter\AnsiFormatter;
use KaririCode\Console\Enum\ExitCode;
use KaririCode\Console\ValueObject\OptionDescriptor;
use KaririCode\Contract\Exception\ExceptionInterface;
use KaririCode\Queue\Core\Worker\QueueWorker;

/**
 * queue:work: runs the jobs of the application's queue in this process,
 * one at a time, until SIGINT or SIGTERM (with ext-pcntl) or until
 * --max-jobs of them ran, then prints how many it processed and how many
 * failed (ADR-021).
 *
 * Preconditions: the queue's handlers are registered; --max-jobs is a
 * whole number from 0, 0 meaning no limit (exit 1 otherwise).
 *
 * Thread-safety: one worker per process; run more processes for more
 * throughput.
 *
 * Side effects: runs the handlers of the jobs; installs SIGINT and SIGTERM
 * handlers that stop the worker after the job in hand; lines to Output.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Console\Core\Application;
 * use KaririCode\Console\Core\CommandRegistry;
 * use KaririCode\Console\Core\Input\ArrayInput;
 * use KaririCode\Console\Core\Output\BufferedOutput;
 * use KaririCode\Queue\Contract\Job;
 * use KaririCode\Queue\Core\Driver\MemoryDriver;
 * use KaririCode\Queue\Core\JobQueue;
 * use KaririCode\Queue\Core\Worker\QueueWorker;
 * use KaririCode\Queue\Integration\Console\QueueWorkCommand;
 * use KaririCode\Queue\ValueObject\DispatchOptions;
 * use KaririCode\Queue\ValueObject\QueueConfiguration;
 *
 * final readonly class SendInvoice implements Job
 * {
 *     public function __construct(public int $invoiceId) {}
 * }
 *
 * $queue = new JobQueue(new MemoryDriver());
 * $queue->dispatch(new SendInvoice(42), new DispatchOptions(queue: 'mail'));
 * $worker = new QueueWorker($queue, new QueueConfiguration(name: 'mail'));
 *
 * $console = new Application(new CommandRegistry());
 * $console->add(new QueueWorkCommand(static fn (): QueueWorker => $worker, 'mail'));
 * $output = new BufferedOutput();
 * $result = $console->run('queue:work', new ArrayInput([], ['max-jobs' => '1']), $output);
 *
 * assert($result->isSuccess() && str_contains($output->fetch(), '1 processed'));
 * ```
 *
 * References: ADR-021; Workers (README).
 *
 * @see https://www.php.net/manual/en/function.pcntl-signal.php
 *
 * @api
 */
#[AsCommand(name: 'queue:work', description: 'Run the jobs of the queue until stopped, or --max-jobs of them')]
final class QueueWorkCommand implements Command
{
    public private(set) string $name = 'queue:work';

    public private(set) string $description = 'Run the jobs of the queue until stopped, or --max-jobs of them';

    private ?QueueWorker $worker = null;

    /** A signal came, perhaps before the worker existed */
    private bool $stopped = false;

    /**
     * @param \Closure(): QueueWorker $workers builds the worker when the command runs, so listing the commands
     *                                          does not connect to the queue's backend
     */
    public function __construct(
        private readonly \Closure $workers,
        private readonly string $queue,
    ) {}

    #[\Override]
    public function configure(InputDefinition $definition): void
    {
        $definition->addOption(new OptionDescriptor(
            name: 'max-jobs',
            description: 'Stop after this many jobs; 0 runs until SIGINT or SIGTERM',
            default: '0',
        ));
    }

    #[\Override]
    public function execute(Input $input, Output $output): ExitCode
    {
        $maxJobs = $input->getOption('max-jobs', '0');

        if (!\is_string($maxJobs) || preg_match('/\A\d+\z/', $maxJobs) !== 1) {
            $output->writeln('<e>✗ --max-jobs is a whole number from 0, such as 100; 0 runs until stopped.</e>');

            return ExitCode::Failure;
        }

        $this->stopped = false;
        $this->stopOnSignals();
        $output->writeln('<info>  working</info>  ' . AnsiFormatter::escape($this->queue));

        try {
            $worker       = ($this->workers)();
            $this->worker = $worker;
            $this->passOnEarlySignal();
            $worker->run(maxJobs: (int) $maxJobs);
        } catch (ExceptionInterface $e) {
            // The container says which service failed, and its cause which setting.
            for ($failure = $e; $failure instanceof ExceptionInterface; $failure = $failure->getPrevious()) {
                $output->writeln('<e>✗ ' . AnsiFormatter::escape($failure->getMessage()) . '</e>');
            }

            return ExitCode::Failure;
        }

        $output->writeln("<info>  stopped</info>  {$worker->processedCount} processed, {$worker->failedCount} failed");

        return ExitCode::Success;
    }

    private function stopOnSignals(): void
    {
        if (!\function_exists('pcntl_async_signals')) {
            return;
        }

        pcntl_async_signals(true);
        pcntl_signal(\SIGINT, fn(): null => $this->stop());
        pcntl_signal(\SIGTERM, fn(): null => $this->stop());
    }

    /** A signal that came before the worker existed: its run then takes no job. */
    private function passOnEarlySignal(): void
    {
        if ($this->stopped) {
            $this->worker?->stop();
        }
    }

    private function stop(): null
    {
        $this->stopped = true;
        $this->worker?->stop();

        return null;
    }
}
