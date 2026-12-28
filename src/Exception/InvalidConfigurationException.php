<?php

declare(strict_types=1);

namespace KaririCode\Queue\Exception;

use KaririCode\Exception\ConfigurationException;

// ── Exception: InvalidConfigurationException ─────────────────────────
// A setting of the queue out of its range (code 4001).
// ─────────────────────────────────────────────────────────────────────

/**
 * A setting of QueueConfiguration, RedisDriverOptions or an inspection
 * call is out of its range, or the container holds an entry of another type. The application sets these, so only a change
 * of its configuration or code fixes them (E-076); the setting is named,
 * by the name this package gives it.
 *
 * One final class per failure (KaririCode Specification 4.8.1 §8.4,
 * ADR-019): a kariricode/contract Configuration failure, code QU_4001
 * (QuCode::InvalidConfiguration). Its private constructor fixes the code;
 * each named constructor states one rule.
 *
 * Preconditions: built only by its named constructors; a message states
 * the rule and never repeats a value a client supplied (E-047).
 *
 * Thread-safety: an exception, created per failure.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Queue\Exception\InvalidConfigurationException;
 * use KaririCode\Queue\ValueObject\QueueConfiguration;
 *
 * try {
 *     new QueueConfiguration(workerConcurrency: 0);
 * } catch (InvalidConfigurationException $e) {
 *     $refused = $e;
 * }
 *
 * assert(isset($refused));
 * assert($refused->setting === 'workerConcurrency');
 * ```
 *
 * References: ADR-011 (parameter objects); ADR-014 (inspection);
 * ADR-021 (recipe); KaririCode Specification 4.8.1 §8.4; ADR-012, ADR-019.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
 *
 * @api
 */
final class InvalidConfigurationException extends ConfigurationException implements QueueException
{
    /** The setting, by the name this package gives it. */
    public private(set) string $setting = '';

    /** The debug type of the container entry that is refused. */
    public private(set) ?string $givenType = null;

    private function __construct(string $message)
    {
        parent::__construct(errorCode: QuCode::InvalidConfiguration, message: $message);
    }

    public static function blank(string $setting): self
    {
        $failure = new self('The setting ' . self::quote($setting) . ' must not be empty.');
        $failure->setting = $setting;

        return $failure;
    }

    public static function negative(string $setting): self
    {
        $failure = new self('The setting ' . self::quote($setting) . ' must be zero or more.');
        $failure->setting = $setting;

        return $failure;
    }

    public static function notPositive(string $setting): self
    {
        $failure = new self('The setting ' . self::quote($setting) . ' must be more than zero.');
        $failure->setting = $setting;

        return $failure;
    }

    public static function belowOne(string $setting): self
    {
        $failure = new self('The setting ' . self::quote($setting) . ' must be one or more.');
        $failure->setting = $setting;

        return $failure;
    }

    public static function sleepRangeInverted(): self
    {
        $failure = new self('The setting "workerMaxSleepMs" must be at least "workerMinSleepMs".');
        $failure->setting = 'workerMaxSleepMs';

        return $failure;
    }

    public static function invalidContext(): self
    {
        $failure = new self('Multi-tenant jobs require one matching FiberContext and correctly typed values.');
        $failure->setting = 'context';
        return $failure;
    }

    public static function dedicatedPostgresSession(): self
    {
        $failure = new self('The PostgreSQL queue needs a dedicated connection outside any transaction.');
        $failure->setting = 'connection';
        return $failure;
    }

    public static function postgresText(): self
    {
        $failure = new self('PostgreSQL text parameters cannot contain NUL.');
        $failure->setting = 'parameter';
        return $failure;
    }

    public static function postgresRange(string $setting): self
    {
        $failure = new self('The PostgreSQL setting must be a positive 32-bit integer.');
        $failure->setting = $setting;
        return $failure;
    }

    /** The recipe of kcli add queue: a variable that holds no port. */
    public static function notAPort(string $setting): self
    {
        $failure = new self('The setting ' . self::quote($setting) . ' must be a port, from 1 to 65535.');
        $failure->setting = $setting;

        return $failure;
    }

    /** The container holds an entry of another type under $id. */
    public static function bindingOfAnotherType(string $id, string $givenType): self
    {
        $failure = new self('The container entry ' . self::quote($id) . ' must be an instance of the type that names it.');
        $failure->setting = $id;
        $failure->givenType = $givenType;

        return $failure;
    }
}
