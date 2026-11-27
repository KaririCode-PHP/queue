<?php

declare(strict_types=1);

namespace KaririCode\Queue\Exception;

use KaririCode\Contract\Exception\Runtime;

/**
 * A job failed while running, or failed on every attempt its retry budget
 * allowed.
 *
 * Family: Runtime (Spec V4.3.3 §8.4). Built by JobException::processingFailed(), JobException::maxRetriesExceeded().
 *
 * References: ADR-012 (Contract Exception Families and Service Provider).
 *
 * @since 4.0.0
 */
final class JobFailedException extends JobException implements Runtime {}
