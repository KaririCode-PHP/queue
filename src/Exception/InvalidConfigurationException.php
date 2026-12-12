<?php

declare(strict_types=1);

namespace KaririCode\Queue\Exception;

use KaririCode\Exception\ConfigurationException;

/**
 * A value the application configured breaks its rule: an empty queue
 * name, a negative retry count, sleep bounds that cross, a Redis key
 * prefix that is empty, an inspection limit below 1. Found when the object
 * is built or the value is first used, never later.
 *
 * ARFA 1.3: P5. Spec V4.3.3: final, a kariricode/contract Configuration
 * failure, built by named constructors.
 *
 * Preconditions: none.
 *
 * Thread-safety: an exception belongs to the call that threw it.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     new QueueConfiguration(name: '');   // InvalidConfigurationException 4001
 *
 * References: KaririCode Spec V4.3.3 §8.4, E-047; ADR-012.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
 *
 * @api
 */
final class InvalidConfigurationException extends ConfigurationException
{
    /**
     * @param string $field the configuration field, named by this package
     * @param string $rule  what the value must be, in this package's words
     */
    public static function invalidValue(string $field, string $rule): self
    {
        return new self(QuCode::InvalidConfiguration, sprintf('Invalid queue configuration: %s %s.', self::quote($field), $rule));
    }
}
