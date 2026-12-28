<?php

declare(strict_types=1);

namespace KaririCode\Queue\Core\Worker;

use KaririCode\Contract\Context\ContextStorage;
use KaririCode\Queue\Contract\ContextPropagator;
use KaririCode\Queue\Exception\InvalidConfigurationException;

/**
 * Bind tenant and correlation headers and typed services to the current Fiber.
 *
 * Preconditions: use the same instance for propagation and storage. Verify
 * tenant authorization before dispatch. Headers alone do not grant access.
 * Thread-safety: no Fiber inherits another Fiber's or the producer's slots.
 * Side effects: restores and clears only the calling execution's context.
 * References: ADR-022, ADR-016 (Context Propagation Through the Envelope).
 *
 * Example:
 *
 * ```php
 * use KaririCode\Queue\Core\Worker\FiberContext;
 *
 * $context = new FiberContext();
 * $context->restore(['tenant_id' => 'shop', 'correlation_id' => 'order-881']);
 * $context->store(DateTimeZone::class, new DateTimeZone('America/Sao_Paulo'));
 *
 * assert($context->capture()['tenant_id'] === 'shop');
 * assert($context->find(DateTimeZone::class)?->getName() === 'America/Sao_Paulo');
 *
 * $context->clear();
 * assert($context->capture() === []);
 * ```
 *
 * @see https://www.php.net/manual/en/class.weakmap.php
 * @api
 */
final class FiberContext implements ContextStorage, ContextPropagator
{
    private readonly \stdClass $root;

    /** @var \WeakMap<object, array<string, string>> */
    private \WeakMap $headers;

    /** @var \WeakMap<object, array<class-string, object>> */
    private \WeakMap $values;

    public function __construct()
    {
        $this->root = new \stdClass();
        /** @var \WeakMap<object, array<string, string>> $headers */
        $headers = new \WeakMap();
        /** @var \WeakMap<object, array<class-string, object>> $values */
        $values = new \WeakMap();
        $this->headers = $headers;
        $this->values = $values;
    }

    private function scope(): object
    {
        return \Fiber::getCurrent() ?? $this->root;
    }

    #[\Override]
    public function capture(): array
    {
        $headers = $this->headers[$this->scope()] ?? null;
        return $headers ?? [];
    }

    #[\Override]
    public function restore(array $headers): void
    {
        $this->clear();
        foreach (['tenant_id', 'correlation_id'] as $field) {
            if (!\is_string($headers[$field] ?? null) || trim($headers[$field]) === '') {
                throw InvalidConfigurationException::blank($field);
            }
        }
        $this->headers[$this->scope()] = $headers;
    }

    #[\Override]
    public function find(string $type): ?object
    {
        $slots = $this->values[$this->scope()] ?? null;
        $value = ($slots ?? [])[$type] ?? null;
        return $value instanceof $type ? $value : null;
    }

    #[\Override]
    public function store(string $type, mixed $value): void
    {
        $scope = $this->scope();
        $slots = $this->values[$scope] ?? [];
        $slots[$type] = self::checked($type, $value);
        $this->values[$scope] = $slots;
    }

    /** @param class-string $type */
    private static function checked(string $type, mixed $value): object
    {
        if (!\is_object($value) || !$value instanceof $type) {
            throw InvalidConfigurationException::invalidContext();
        }
        return $value;
    }

    #[\Override]
    public function clear(): void
    {
        $scope = $this->scope();
        unset($this->headers[$scope], $this->values[$scope]);
    }
}
