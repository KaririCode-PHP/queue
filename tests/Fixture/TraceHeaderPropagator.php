<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Fixture;

use KaririCode\Contract\Context\ContextStorage;
use KaririCode\Queue\Contract\ContextPropagator;

/** A W3C-shaped bridge: the current trace travels as a traceparent header. */
final readonly class TraceHeaderPropagator implements ContextPropagator
{
    public function __construct(
        private ContextStorage $context,
    ) {}

    #[\Override]
    public function capture(): array
    {
        $trace = $this->context->find(CurrentTrace::class);

        return $trace === null ? [] : ['traceparent' => $trace->traceparent];
    }

    #[\Override]
    public function restore(array $headers): void
    {
        if (isset($headers['traceparent'])) {
            $this->context->store(CurrentTrace::class, new CurrentTrace($headers['traceparent']));
        }
    }
}
