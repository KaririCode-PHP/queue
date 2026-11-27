<?php

declare(strict_types=1);

namespace KaririCode\Queue\Exception;

use KaririCode\Contract\Exception\Configuration;

/**
 * A worker was driven against its lifecycle, or a job suspended a fiber the
 * worker does not own.
 *
 * Family: Configuration (Spec V4.3.3 §8.4). Built by WorkerException::alreadyRunning(), WorkerException::notRunning(), WorkerException::foreignSuspension().
 *
 * References: ADR-012 (Contract Exception Families and Service Provider).
 *
 * @since 4.0.0
 */
final class WorkerMisuseException extends WorkerException implements Configuration {}
