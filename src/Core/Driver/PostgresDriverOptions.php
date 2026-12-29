<?php

declare(strict_types=1);

namespace KaririCode\Queue\Core\Driver;

use KaririCode\Queue\Exception\InvalidConfigurationException;

/**
 * Lease and waiting policy for a PostgreSQL worker.
 *
 * Preconditions: lease and recheck interval are positive. A cooperative
 * handler must yield frequently enough to renew before its lease expires.
 * Thread-safety: immutable.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Queue\Core\Driver\PostgresDriverOptions;
 *
 * // The lease must outlast the slowest job, unless the job sends heartbeats
 * $options = new PostgresDriverOptions(leaseSeconds: 60, heartbeat: true);
 *
 * assert($options->leaseSeconds === 60 && $options->recheckMs === 250);
 * ```
 *
 * References: ADR-023, ADR-011.
 *
 * @see https://www.postgresql.org/docs/17/sql-listen.html
 * @api
 */
final readonly class PostgresDriverOptions
{
    public function __construct(
        public int $leaseSeconds = 300,
        public bool $heartbeat = false,
        public int $recheckMs = 250,
    ) {
        if ($leaseSeconds < 1 || $leaseSeconds > 2_147_483_647) {
            throw InvalidConfigurationException::postgresRange('leaseSeconds');
        }
        if ($recheckMs < 1 || $recheckMs > 2_147_483_647) {
            throw InvalidConfigurationException::postgresRange('recheckMs');
        }
    }
}
