<?php

declare(strict_types=1);

namespace KaririCode\Queue\Exception;

use KaririCode\Contract\Exception\Runtime;

/**
 * The storage backend did not complete an operation; the same call may
 * succeed later.
 *
 * Family: Runtime (Spec V4.3.3 §8.4). Built by DriverException::pushFailed(), DriverException::popFailed(), DriverException::acknowledgeFailed(), DriverException::operationFailed().
 *
 * References: ADR-012 (Contract Exception Families and Service Provider).
 *
 * @since 4.0.0
 */
final class DriverFailureException extends DriverException implements Runtime {}
