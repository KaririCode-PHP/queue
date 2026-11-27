<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Fixture;

use Random\Engine;

/** A Random\Engine that returns the given 8-byte blocks in turn, over and over. */
final class FixedEngine implements Engine
{
    private int $next = 0;

    /** @param non-empty-list<string> $blocks */
    public function __construct(private readonly array $blocks) {}

    #[\Override]
    public function generate(): string
    {
        $block = $this->blocks[$this->next % \count($this->blocks)];
        ++$this->next;

        return $block;
    }
}
