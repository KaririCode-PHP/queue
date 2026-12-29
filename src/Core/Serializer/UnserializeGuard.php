<?php

declare(strict_types=1);

namespace KaririCode\Queue\Core\Serializer;

use KaririCode\Queue\Exception\DecodeFailedException;
use KaririCode\Queue\Exception\MalformedPayloadException;

/**
 * unserialize() without error suppression.
 *
 * Converts what unserialize() reports for malformed input, a warning or an
 * error it throws, into MalformedPayloadException, with the cause chained, and
 * applies the allowed_classes restriction.
 *
 * Preconditions: $allowedClasses null allows every class; a list restricts
 * unserialize() to those classes.
 *
 * Thread-safety: the error handler it installs lasts for the one
 * unserialize() call and is restored afterwards.
 *
 * Side effects: sets and restores an error handler; unserialize() may call a
 * class's __unserialize() or __wakeup().
 *
 * Example:
 *
 *     $envelope = UnserializeGuard::unserialize($bytes, [JobEnvelope::class, SendInvoice::class]);
 *
 * References: ADR-010 (Payload Integrity for Serialized Jobs).
 *
 * @see https://www.php.net/manual/en/function.unserialize.php
 *
 * @internal
 *
 * @since 4.0.0
 */
final class UnserializeGuard
{
    /**
     * @param list<class-string>|null $allowedClasses null allows any class
     */
    public static function unserialize(string $bytes, ?array $allowedClasses): mixed
    {
        set_error_handler(static function (int $severity, string $message): never {
            throw DecodeFailedException::unserializeRejected(new \ErrorException(message: $message, code: 0, severity: $severity));
        });

        try {
            /** @var mixed $value */
            $value = \unserialize($bytes, ['allowed_classes' => $allowedClasses ?? true]);
        } catch (MalformedPayloadException $rejected) {
            throw $rejected;
        } catch (\Throwable $throwable) {
            // A class that is not allowed, or a value that does not fit a typed property
            throw DecodeFailedException::unserializeRejected($throwable);
        } finally {
            restore_error_handler();
        }

        if ($value === false && $bytes !== \serialize(false)) {
            throw DecodeFailedException::unserializeRejected();
        }

        return $value;
    }
}
