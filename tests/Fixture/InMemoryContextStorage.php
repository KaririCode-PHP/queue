<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Fixture;

use KaririCode\Contract\Context\ContextStorage;

/** One process-wide slot per class, the simplest ContextStorage. */
final class InMemoryContextStorage implements ContextStorage
{
    /** @var array<class-string, object> */
    public array $values = [];

    #[\Override]
    public function find(string $type): ?object
    {
        $value = $this->values[$type] ?? null;

        return $value instanceof $type ? $value : null;
    }

    #[\Override]
    public function store(string $type, object $value): void
    {
        $this->values[$type] = $value;
    }

    #[\Override]
    public function clear(): void
    {
        $this->values = [];
    }
}
