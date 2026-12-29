<?php

declare(strict_types=1);

namespace KaririCode\Queue\Integration;

use KaririCode\Queue\Core\Driver\PostgresDriver;
use KaririCode\Queue\Core\Driver\RedisDriver;
use KaririCode\Queue\Core\JobQueue;
use KaririCode\Queue\Core\Worker\FiberContext;
use KaririCode\Queue\Exception\DecodeFailedException;
use KaririCode\Queue\Exception\InvalidConfigurationException;
use KaririCode\Queue\ValueObject\DispatchOptions;
use KaririCode\Queue\ValueObject\QueueTelemetry;

/**
 * Publish one ORM OutboxRelay row to a configured Redis or PostgreSQL destination.
 *
 * Preconditions: allow OutboxJob in the serializer. Bound backend I/O while
 * the SQL row is locked. Only application configuration selects a queue.
 * Thread-safety: one publisher and dedicated connection per relay worker.
 * Side effects: dispatch, or throw so that the relay accounts for failure.
 *
 * Example:
 *
 * ```php
 * // illustrative: needs a running Redis (or PostgreSQL) server and the ORM's OutboxRelay
 * use KaririCode\Queue\Core\Driver\RedisDriver;
 * use KaririCode\Queue\Integration\OutboxPublisher;
 * use KaririCode\Queue\ValueObject\DispatchOptions;
 *
 * $redis = new \Redis();
 * $redis->connect('127.0.0.1');
 * $publisher = new OutboxPublisher(new RedisDriver($redis), [
 *     'order.paid' => new DispatchOptions(queue: 'billing'),
 * ]);
 *
 * $relay->poll($publisher->publish(...));
 * ```
 *
 * References: ADR-022, SPEC-001 §11.
 *
 * @see https://github.com/KaririCode-PHP/orm
 * @api
 */
final readonly class OutboxPublisher
{
    private FiberContext $context;
    private JobQueue $queue;

    /** @param array<array-key, DispatchOptions> $routes Event type to destination. */
    public function __construct(RedisDriver|PostgresDriver $driver, private array $routes)
    {
        if ($routes === []) {
            throw InvalidConfigurationException::blank('outbox routes');
        }
        foreach ($routes as $type => $options) {
            if (trim((string) $type) === '' || trim($options->queue ?? '') === '') {
                throw InvalidConfigurationException::blank('outbox route');
            }
        }
        $this->context = new FiberContext();
        $this->queue = new JobQueue($driver, telemetry: new QueueTelemetry(propagator: $this->context, context: $this->context));
    }

    public function publish(string $eventId, string $eventType, string $payload): void
    {
        $options = $this->routes[$eventType] ?? throw DecodeFailedException::jobNotAllowed();
        $job = new OutboxJob(eventId: $eventId, eventType: $eventType, payload: $payload);
        try {
            $this->context->restore($job->context());
            $this->queue->dispatch($job, $options);
        } finally {
            $this->context->clear();
        }
    }
}
