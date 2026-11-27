<?php

declare(strict_types=1);

namespace KaririCode\Queue\Exception;

use KaririCode\Contract\Exception\Runtime;

/**
 * In-flight jobs did not finish within the drain timeout.
 *
 * Family: Runtime (Spec V4.3.3 §8.4). Built by WorkerException::shutdownTimeout().
 *
 * References: ADR-012 (Contract Exception Families and Service Provider).
 *
 * @since 4.0.0
 */
final class ShutdownTimeoutException extends WorkerException implements Runtime {}
