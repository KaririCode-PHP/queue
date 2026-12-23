<?php

declare(strict_types=1);

use KaririCode\Contract\Environment\EnvironmentResolver;
use KaririCode\Queue\Contract\QueueDriver;
use KaririCode\Queue\Core\Driver\RedisDriver;
use KaririCode\Queue\Core\Serializer\JsonJobSerializer;
use KaririCode\Queue\Core\Serializer\SignedJobSerializer;
use KaririCode\Queue\Exception\InvalidConfigurationException;
use KaririCode\Queue\Integration\Console\QueueWorkCommand;
use KaririCode\Queue\Provider\QueueServiceProvider;
use KaririCode\Queue\ValueObject\QueueConfiguration;

// kariricode/queue, written by kcli add queue and removed by kcli remove queue.
// The queue QUEUE_NAME on the Redis server of REDIS_HOST and REDIS_PORT
// (ext-redis), connected when a job is dispatched or a worker starts.
// QUEUE_KEY, 32 bytes or more, signs each job: php -r 'echo bin2hex(random_bytes(32));'
// A job that this application did not write is refused before it is read.
// Register the handlers of your jobs on JobQueue in boot() of a provider of
// yours: it connects nothing.
return static function (EnvironmentResolver $environment): array {
    $host = $environment->get('REDIS_HOST') ?: '127.0.0.1';
    $port = $environment->get('REDIS_PORT') ?? '';
    $port = filter_var($port === '' ? '6379' : $port, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
    $port !== false || throw InvalidConfigurationException::notAPort('REDIS_PORT');

    return [
        'providers' => [
            new QueueServiceProvider(
                new QueueConfiguration(name: $environment->get('QUEUE_NAME') ?: 'default'),
                static function () use ($environment, $host, $port): QueueDriver {
                    $key = $environment->get('QUEUE_KEY') ?? '';
                    $key !== '' || throw InvalidConfigurationException::blank('QUEUE_KEY');

                    return new RedisDriver(new Redis(['host' => $host, 'port' => $port]), new SignedJobSerializer(new JsonJobSerializer(), $key));
                },
            ),
        ],
        'commands' => [
            QueueWorkCommand::class,
        ],
    ];
};
