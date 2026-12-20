<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Fixture;

/**
 * A real Redis connection that can be told to fail inside a transaction:
 * eval() throws as a dropped connection would, eval() queues a command
 * Redis refuses (so Redis aborts EXEC and reports why), EXEC is aborted
 * without a reason, or a Lua script call loses the connection.
 */
final class ScriptedRedis extends \Redis
{
    public bool $failEnqueue = false;

    public bool $queueBadCommand = false;

    public bool $partialExec = false;

    public bool $abortExec = false;

    public bool $failEval = false;

    public bool $loseNextEvalReply = false;

    /** @var array<array-key, mixed>|null */
    public ?array $evalReply = null;

    /** @var array<array-key, mixed>|null */
    public ?array $execReply = null;

    /** @var list<string> Argument types only, never payloads or receipts. */
    public array $nonStringArgumentTypes = [];

    public int $discards = 0;

    /** @return \Redis|array<array-key, mixed>|false */
    #[\Override]
    public function exec(): \Redis|array|false
    {
        $reply = $this->execReply;
        if ($reply !== null) {
            parent::discard();
            return $reply;
        }
        if ($this->abortExec) {
            parent::discard();

            return false;
        }

        $result = parent::exec();
        return $this->partialExec ? [0, false] : $result;
    }

    /** @param array<array-key, mixed> $args */
    #[\Override]
    public function eval(string $script, array $args = [], int $num_keys = 0): mixed
    {
        foreach ($args as $argument) {
            if (!\is_string($argument)) {
                $this->nonStringArgumentTypes[] = get_debug_type($argument);
            }
        }
        if ($this->evalReply !== null) {
            return $this->evalReply;
        }
        if ($this->failEnqueue) {
            throw new \RedisException('Connection reset by peer');
        }
        if ($this->queueBadCommand) {
            parent::rawCommand('ZADD', 'invalid');
        }
        if ($this->failEval) {
            throw new \RedisException('Connection reset by peer');
        }

        $reply = parent::eval($script, $args, $num_keys);
        if ($this->loseNextEvalReply) {
            $this->loseNextEvalReply = false;
            throw new \RedisException('Connection reset after script execution');
        }

        return $reply;
    }

    #[\Override]
    public function discard(): \Redis|bool
    {
        ++$this->discards;

        return parent::discard();
    }
}
