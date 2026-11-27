<?php

declare(strict_types=1);

namespace KaririCode\Queue\Exception;

use KaririCode\Contract\Exception\Configuration;

/**
 * The job cannot be processed as set up: no handler, a failure that retrying
 * cannot fix, an invalid identifier or dispatch option.
 *
 * Family: Configuration (Spec V4.3.3 §8.4). Built by JobException::handlerNotFound(), JobException::permanentFailure(), JobException::invalidIdentifier(), JobException::invalidOption().
 *
 * References: ADR-012 (Contract Exception Families and Service Provider).
 *
 * @since 4.0.0
 */
final class UnprocessableJobException extends JobException implements Configuration {}
