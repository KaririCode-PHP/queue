<?php

declare(strict_types=1);

use KaririCode\Contract\Environment\EnvironmentResolver;
use KaririCode\Queue\Contract\QueueDriver;
use KaririCode\Queue\Core\Driver\RedisDriver;
use KaririCode\Queue\Exception\InvalidConfigurationException;
use KaririCode\Queue\Integration\Console\QueueWorkCommand;
use KaririCode\Queue\Provider\QueueServiceProvider;
use KaririCode\Queue\ValueObject\QueueConfiguration;

// kariricode/queue, written by kcli add queue and removed by kcli remove queue.
// The queue QUEUE_NAME on the Redis server of REDIS_HOST and REDIS_PORT
// (ext-redis), connected when a job is dispatched or a worker starts.
// Register the handlers of your jobs on JobQueue in a provider of yours.
return static function (EnvironmentResolver $environment): array {
    $host = $environment->get('REDIS_HOST') ?: '127.0.0.1';
    $port = $environment->get('REDIS_PORT') ?? '';
    $port = filter_var($port === '' ? '6379' : $port, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
    $port !== false || throw InvalidConfigurationException::notAPort('REDIS_PORT');

    return [
        'providers' => [
            new QueueServiceProvider(
                new QueueConfiguration(name: $environment->get('QUEUE_NAME') ?: 'default'),
                static function () use ($host, $port): QueueDriver {
                    $redis = new Redis();
                    $redis->connect($host, $port);

                    return new RedisDriver($redis);
                },
            ),
        ],
        'commands' => [
            QueueWorkCommand::class,
        ],
    ];
};
