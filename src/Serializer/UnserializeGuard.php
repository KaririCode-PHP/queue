<?php

declare(strict_types=1);

namespace KaririCode\Queue\Serializer;

use KaririCode\Queue\Exception\SerializationException;

/**
 * unserialize() without error suppression.
 *
 * Converts the warnings unserialize() emits for malformed input into
 * SerializationException and applies the allowed_classes restriction.
 *
 * References: ADR-010 (Payload Integrity for Serialized Jobs).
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
            throw SerializationException::decodeFailed($message);
        });

        try {
            $value = \unserialize($bytes, ['allowed_classes' => $allowedClasses ?? true]);
        } finally {
            restore_error_handler();
        }

        if ($value === false && $bytes !== \serialize(false)) {
            throw SerializationException::decodeFailed('unserialize() rejected the payload');
        }

        return $value;
    }
}
