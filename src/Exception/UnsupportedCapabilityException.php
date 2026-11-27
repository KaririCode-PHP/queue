<?php

declare(strict_types=1);

namespace KaririCode\Queue\Exception;

use KaririCode\Contract\Exception\Configuration;

/**
 * The configured driver lacks a capability the caller requires.
 *
 * Family: Configuration (Spec V4.3.3 §8.4). Built by DriverException::unsupportedCapability().
 *
 * References: ADR-012 (Contract Exception Families and Service Provider).
 *
 * @since 4.0.0
 */
final class UnsupportedCapabilityException extends DriverException implements Configuration {}
