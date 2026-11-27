<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Fixture;

use KaririCode\Contract\DI\BindableContainer;

/**
 * The smallest BindableContainer the provider tests need; counts resolutions
 * so a test can prove register() resolved nothing.
 */
final class ArrayContainer implements BindableContainer
{
    public int $resolutions = 0;

    /** @var array<string, array{concrete: callable|string|null, singleton: bool}> */
    private array $bindings = [];

    /** @var array<string, mixed> */
    private array $instances = [];

    #[\Override]
    public function get(string $id): mixed
    {
        ++$this->resolutions;

        if (\array_key_exists($id, $this->instances)) {
            return $this->instances[$id];
        }

        if (!isset($this->bindings[$id])) {
            throw new \OutOfBoundsException("Unknown service {$id}.");
        }

        ['concrete' => $concrete, 'singleton' => $singleton] = $this->bindings[$id];
        $service = match (true) {
            \is_callable($concrete) => $concrete($this),
            \is_string($concrete) => new $concrete(),
            default => new $id(),
        };

        if ($singleton) {
            $this->instances[$id] = $service;
        }

        return $service;
    }

    #[\Override]
    public function has(string $id): bool
    {
        return \array_key_exists($id, $this->instances) || isset($this->bindings[$id]);
    }

    #[\Override]
    public function bind(string $abstract, callable|string|null $concrete, bool $singleton = false): void
    {
        $this->bindings[$abstract] = ['concrete' => $concrete, 'singleton' => $singleton];
        unset($this->instances[$abstract]);
    }

    #[\Override]
    public function instance(string $abstract, mixed $value): void
    {
        $this->instances[$abstract] = $value;
    }
}
