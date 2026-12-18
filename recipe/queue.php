<?php

declare(strict_types=1);

use KaririCode\Contract\Environment\EnvironmentResolver;
use KaririCode\Queue\Contract\QueueDriver;
use KaririCode\Queue\Core\Driver\RedisDriver;
use KaririCode\Queue\Integration\Console\QueueWorkCommand;
use KaririCode\Queue\Provider\QueueServiceProvider;
use KaririCode\Queue\ValueObject\QueueConfiguration;

// kariricode/queue, written by kcli add queue and removed by kcli remove queue.
// The queue QUEUE_NAME on the Redis server of REDIS_HOST and REDIS_PORT
// (ext-redis), connected when a job is dispatched or a worker starts.
// Register the handlers of your jobs on JobQueue in a provider of yours.
return static fn (EnvironmentResolver $environment): array => [
    'providers' => [
        new QueueServiceProvider(
            new QueueConfiguration(name: $environment->get('QUEUE_NAME') ?: 'default'),
            static function () use ($environment): QueueDriver {
                $redis = new Redis();
                $redis->connect($environment->get('REDIS_HOST') ?: '127.0.0.1', (int) ($environment->get('REDIS_PORT') ?: 6379));

                return new RedisDriver($redis);
            },
        ),
    ],
    'commands' => [
        QueueWorkCommand::class,
    ],
];
