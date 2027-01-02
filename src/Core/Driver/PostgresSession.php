<?php

declare(strict_types=1);

namespace KaririCode\Queue\Core\Driver;

use KaririCode\Queue\Exception\InvalidConfigurationException;
use KaririCode\Queue\Exception\OperationFailedException;
use Pdo\Pgsql;

/**
 * Own the short SQL transitions and the notification subscription.
 *
 * Preconditions: dedicated PostgreSQL session in autocommit mode.
 * Thread-safety: one session per synchronous worker process.
 * Side effects: transactions, SQL statements and session-local LISTEN.
 * Example:
 *
 *     $session = new PostgresSession($connection, 250);
 *
 * References: ADR-023, SPEC-001 §7.
 *
 * @see https://www.postgresql.org/docs/17/sql-listen.html
 * @internal
 */
final readonly class PostgresSession
{
    public function __construct(private Pgsql $db, private int $recheckMs)
    {
        $this->db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->db->setAttribute(\PDO::ATTR_EMULATE_PREPARES, false);
        $this->db->setAttribute(\PDO::ATTR_STRINGIFY_FETCHES, true);
    }

    /**
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    public function run(string $queue, \Closure $work, bool $atomic = false): mixed
    {
        try {
            if ($this->db->inTransaction()) {
                $this->refuseTransaction();
            }
            if (!$atomic) {
                return $work();
            }
            $this->db->beginTransaction();
            try {
                $result = $work();
                $this->db->commit();
                return $result;
            } catch (\Throwable $error) {
                if ($this->db->inTransaction()) {
                    $this->db->rollBack();
                }
                throw $error;
            }
        } catch (\PDOException $error) {
            throw OperationFailedException::onQueue(operation: 'postgresql', queueName: $queue, previous: $error);
        }
    }

    /**
     * PDO also says that a session which was lost is in a transaction. A statement
     * tells the two apart: after the loss it fails, and its failure is the cause.
     *
     * @throws \PDOException when the session was lost
     */
    private function refuseTransaction(): never
    {
        try {
            $this->db->exec('SELECT 1');
        } catch (\PDOException $error) {
            // 25P02: the transaction is open and has failed
            if (($error->errorInfo[0] ?? null) !== '25P02') {
                throw $error;
            }
        }

        throw InvalidConfigurationException::dedicatedPostgresSession();
    }

    /** @param list<string|int|null> $params */
    public function execute(string $sql, array $params): \PDOStatement
    {
        // libpq text parameters stop at NUL. Never address a truncated queue or id.
        foreach ($params as $value) {
            if (is_string($value) && str_contains($value, "\0")) {
                throw InvalidConfigurationException::postgresText();
            }
        }
        $statement = $this->db->prepare($sql);
        $statement->execute($params);

        return $statement;
    }

    /**
     * ATTR_STRINGIFY_FETCHES preserves SQL NULL and makes every other column text.
     * @param list<string|int|null> $params
     * @return list<array<string, string|null>>
     */
    public function rows(string $sql, array $params): array
    {
        /** @var list<array<string, string|null>> $result */
        $result = $this->execute($sql, $params)->fetchAll(\PDO::FETCH_ASSOC);

        return $result;
    }

    public function notify(string $queue): void
    {
        $this->execute("SELECT pg_notify(?, '')", [self::channel($queue)]);
    }

    /**
     * Subscribe before checking the table. Periodic probes cover delayed jobs,
     * expired leases, missed notifications and locks released by a rollback.
     *
     * @template T of array
     * @param \Closure(): ?T $claim
     * @return ?T
     */
    public function wait(string $queue, int $timeout, \Closure $claim): ?array
    {
        if ($timeout <= 0) {
            return $claim();
        }
        $channel = self::channel($queue);
        $end = hrtime(true) + $timeout * 1_000_000_000;
        $this->db->exec('LISTEN ' . $channel);
        try {
            do {
                $job = $claim();
                $remaining = $end - hrtime(true);
                if ($job !== null || $remaining <= 0) {
                    return $job;
                }
                $this->db->getNotify(\PDO::FETCH_ASSOC, min($this->recheckMs, (int) ceil($remaining / 1_000_000)));
            } while (true);
        } finally {
            $this->db->exec('UNLISTEN ' . $channel);
        }
    }

    private static function channel(string $queue): string
    {
        return 'kcq_' . substr(hash('sha256', $queue), 0, 48);
    }
}
