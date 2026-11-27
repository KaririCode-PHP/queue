<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Fixture;

/**
 * A real Redis connection that can be told to fail inside a transaction:
 * hSet() throws as a dropped connection would, hSet() queues a command
 * Redis refuses (so Redis aborts EXEC and reports why), EXEC is aborted
 * without a reason, or a Lua script call loses the connection.
 */
final class ScriptedRedis extends \Redis
{
    public bool $failHSet = false;

    public bool $queueBadCommand = false;

    public bool $abortExec = false;

    public bool $failEval = false;

    public int $discards = 0;

    #[\Override]
    public function hSet(string $key, mixed ...$fields_and_vals): \Redis|int|false
    {
        if ($this->failHSet) {
            throw new \RedisException('Connection reset by peer');
        }

        if ($this->queueBadCommand) {
            parent::rawCommand('ZADD', $key); // wrong number of arguments: Redis will refuse EXEC
        }

        return parent::hSet($key, ...$fields_and_vals);
    }

    /** @return \Redis|array<array-key, mixed>|false */
    #[\Override]
    public function exec(): \Redis|array|false
    {
        if ($this->abortExec) {
            parent::discard();

            return false;
        }

        return parent::exec();
    }

    /** @param array<array-key, mixed> $args */
    #[\Override]
    public function eval(string $script, array $args = [], int $num_keys = 0): mixed
    {
        if ($this->failEval) {
            throw new \RedisException('Connection reset by peer');
        }

        return parent::eval($script, $args, $num_keys);
    }

    #[\Override]
    public function discard(): \Redis|bool
    {
        ++$this->discards;

        return parent::discard();
    }
}
