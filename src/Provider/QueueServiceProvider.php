<?php

declare(strict_types=1);

namespace KaririCode\Queue\Provider;

use KaririCode\AsyncPrimitives\Contract\BackoffStrategy;
use KaririCode\AsyncPrimitives\Core\Monitor\InMemoryMetricsCollector;
use KaririCode\AsyncPrimitives\Core\Retry\ExponentialBackoff;
use KaririCode\Contract\DI\BindableContainer;
use KaririCode\Contract\DI\ServiceProvider;
use KaririCode\Queue\Contract\QueueDriver;
use KaririCode\Queue\Contract\QueueInspector;
use KaririCode\Queue\Core\Driver\MemoryDriver;
use KaririCode\Queue\Core\JobQueue;
use KaririCode\Queue\Core\Middleware\RetryMiddleware;
use KaririCode\Queue\Core\Middleware\TimeoutMiddleware;
use KaririCode\Queue\Core\Worker\QueueWorker;
use KaririCode\Queue\Core\Worker\WorkerPool;
use KaririCode\Queue\Exception\InvalidConfigurationException;
use KaririCode\Queue\Integration\Console\QueueWorkCommand;
use KaririCode\Queue\ValueObject\QueueConfiguration;
use KaririCode\Queue\ValueObject\QueueTelemetry;

/**
 * Gives an application a working queue and worker, with a time limit and failure classification, with or without a container.
 *
 * Provides sensible defaults for quick setup while allowing
 * full customization via constructor parameters.
 *
 * Preconditions: register() takes the driver, telemetry and backoff from the
 * container when bound (QueueDriver, QueueTelemetry, BackoffStrategy) and
 * uses MemoryDriver, an in-memory metrics collector and ExponentialBackoff
 * otherwise; create() builds the same JobQueue without a container.
 *
 * Thread-safety: the JobQueue and WorkerPool it binds are singletons of the
 * container; give each process its own container.
 *
 * Side effects: register() adds bindings and resolves nothing; create()
 * builds a JobQueue with the timeout and retry middleware.
 *
 * References: ADR-021 (queue:work and the recipe); ADR-004 (Middleware Pipeline over Stamp and Trait Patterns);
 * ADR-011 (Complexity Budgets and Parameter Objects); ADR-012 (Exceptions,
 * the QU Code Block 4000–4099 and the Service Provider).
 *
 * Example:
 *
 * ```php
 * use KaririCode\Queue\Contract\Job;
 * use KaririCode\Queue\Contract\JobHandler;
 * use KaririCode\Queue\Core\JobEnvelope;
 * use KaririCode\Queue\Provider\QueueServiceProvider;
 *
 * final readonly class SendInvoice implements Job
 * {
 *     public function __construct(public int $invoiceId) {}
 * }
 *
 * $queue = QueueServiceProvider::create();   // no container: memory driver, timeout and retry
 * $queue->registerHandler(SendInvoice::class, new class implements JobHandler {
 *     public function handle(Job $job, JobEnvelope $envelope): void {}
 * });
 * $queue->dispatch(new SendInvoice(42));
 * $worker = QueueServiceProvider::createWorker($queue);
 * $worker->run(maxJobs: 1);
 *
 * assert($worker->processedCount === 1 && $worker->failedCount === 0);
 * ```
 *
 * @see https://github.com/KaririCode-PHP/contract
 *
 * @since 4.0.0
 *
 * @api
 */
final class QueueServiceProvider implements ServiceProvider
{
    /**
     * @param \Closure(): QueueDriver|null $driver the driver of the queue, resolved once; the container's QueueDriver, or MemoryDriver, when null
     */
    public function __construct(
        private readonly QueueConfiguration $config = new QueueConfiguration(),
        private readonly ?\Closure $driver = null,
    ) {}

    /**
     * Binds the configuration, a JobQueue singleton with the default
     * middleware, a QueueWorker factory, a WorkerPool singleton and the
     * QueueInspector (the queue's driver). The driver, telemetry and backoff
     * are taken from the container when bound (QueueDriver, QueueTelemetry,
     * BackoffStrategy) and default otherwise; an entry of another type is
     * refused with InvalidConfigurationException. Only binds: nothing is
     * resolved until the services are requested.
     */
    #[\Override]
    public function register(BindableContainer $container): void
    {
        $container->instance(QueueConfiguration::class, $this->config);

        if ($this->driver !== null) {
            $container->bind(abstract: QueueDriver::class, concrete: $this->driver, singleton: true);
        }
        $container->bind(
            abstract: JobQueue::class,
            concrete: static fn(BindableContainer $c): JobQueue => self::create(
                driver: self::find($c, QueueDriver::class),
                config: self::find($c, QueueConfiguration::class),
                telemetry: self::find($c, QueueTelemetry::class),
                backoff: self::find($c, BackoffStrategy::class),
            ),
            singleton: true,
        );
        $container->bind(
            QueueWorker::class,
            static fn(BindableContainer $c): QueueWorker => new QueueWorker(
                queue: self::find($c, JobQueue::class) ?? self::create(),
                config: self::find($c, QueueConfiguration::class),
                telemetry: self::find($c, QueueTelemetry::class),
            ),
        );
        $container->bind(abstract: WorkerPool::class, concrete: static fn(): WorkerPool => new WorkerPool(), singleton: true);

        if (interface_exists(\KaririCode\Console\Contract\Command::class)) {
            $container->bind(
                abstract: QueueWorkCommand::class,
                concrete: static fn(BindableContainer $c): QueueWorkCommand => new QueueWorkCommand(
                    static fn(): QueueWorker => self::find($c, QueueWorker::class) ?? new QueueWorker(self::create()),
                    (self::find($c, QueueConfiguration::class) ?? new QueueConfiguration())->name,
                ),
                singleton: true,
            );
        }

        $container->bind(
            abstract: QueueInspector::class,
            concrete: static fn(BindableContainer $c): QueueInspector => (self::find($c, JobQueue::class) ?? self::create())->driver,
            singleton: true,
        );
    }

    /** Nothing to wire after registration: handlers are registered by the application. */
    #[\Override]
    public function boot(): void {}

    /**
     * The container's entry under $type, or null when it has none. An entry of
     * another type is refused: falling back to a default would, for the driver,
     * keep the jobs in this process instead of the backend that was bound.
     *
     * @template T of object
     * @param class-string<T> $type
     * @return T|null
     * @throws InvalidConfigurationException 4001 when the entry is not a $type
     */
    private static function find(BindableContainer $container, string $type): ?object
    {
        if (!$container->has($type)) {
            return null;
        }

        /** @var mixed $entry the container returns mixed; Psalm reports MixedAssignment for any mixed value, even one narrowed next (E-077) */
        $entry = $container->get($type);

        return $entry instanceof $type ? $entry : throw InvalidConfigurationException::bindingOfAnotherType(id: $type, givenType: get_debug_type($entry));
    }

    /**
     * A JobQueue with the default middleware: the configured job timeout,
     * then failure classification (ADR-004). Build `new JobQueue(...)`
     * directly for a queue without middleware.
     */
    public static function create(
        ?QueueDriver $driver = null,
        ?QueueConfiguration $config = null,
        ?QueueTelemetry $telemetry = null,
        ?BackoffStrategy $backoff = null,
    ): JobQueue {
        $config ??= new QueueConfiguration();
        $telemetry ??= new QueueTelemetry(new InMemoryMetricsCollector());

        $queue = new JobQueue(driver: $driver ?? new MemoryDriver(), config: $config, telemetry: $telemetry, backoff: $backoff ?? new ExponentialBackoff());
        $queue->addMiddleware(new TimeoutMiddleware($config->jobTimeoutSeconds, $telemetry->metrics));
        $queue->addMiddleware(new RetryMiddleware());

        return $queue;
    }

    public static function createWorker(
        JobQueue $queue,
        ?QueueConfiguration $config = null,
        ?QueueTelemetry $telemetry = null,
    ): QueueWorker {
        return new QueueWorker(queue: $queue, config: $config, telemetry: $telemetry);
    }

    public static function createPool(): WorkerPool
    {
        return new WorkerPool();
    }
}
