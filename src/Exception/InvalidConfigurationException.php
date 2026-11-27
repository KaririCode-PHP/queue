<?php

declare(strict_types=1);

namespace KaririCode\Queue\Exception;

use KaririCode\Contract\Exception\Configuration;

/**
 * A QueueConfiguration value is outside its allowed range.
 *
 * Family: Configuration (Spec V4.3.3 §8.4). Built by QueueException::invalidConfiguration().
 *
 * References: ADR-012 (Contract Exception Families and Service Provider).
 *
 * @since 4.0.0
 */
final class InvalidConfigurationException extends QueueException implements Configuration {}
