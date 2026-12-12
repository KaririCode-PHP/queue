<?php

declare(strict_types=1);

namespace KaririCode\Queue\Contract;

/**
 * Carries the dispatching context, the trace at least, to where the job runs,
 * as string headers on the envelope: capture() when the job is dispatched,
 * restore() right before it runs.
 *
 * The queue never reads the headers. Their format (W3C traceparent and
 * tracestate, B3, baggage) belongs to the implementation, typically a bridge
 * to the tracer, which is also where a consumer span starts, as a child of
 * the restored context or linked to it.
 *
 * Preconditions: restore() receives headers from a stored payload, so it
 * treats them as untrusted and ignores what it cannot parse.
 *
 * Thread-safety: both methods act on the current context; with
 * FiberQueueWorker running jobs concurrently, that context must be kept per
 * fiber.
 *
 * Side effects: restore() makes the headers the current context; capture()
 * only reads.
 *
 * Example:
 *
 *     final class TracePropagator implements ContextPropagator
 *     {
 *         public function __construct(
 *             private ContextStorage $context,
 *             private W3CTraceContext $w3c = new W3CTraceContext(),
 *         ) {}
 *
 *         public function capture(): array
 *         {
 *             $current = $this->context->find(SpanContext::class);
 *
 *             return $current === null ? [] : $this->w3c->inject($current);
 *         }
 *
 *         public function restore(array $headers): void
 *         {
 *             $parent = $this->w3c->extract($headers);
 *             if ($parent !== null) {
 *                 $this->context->store($parent);
 *             }
 *         }
 *     }
 *
 * References: ADR-016 (Context Propagation Through the Envelope).
 *
 * @see https://www.w3.org/TR/trace-context/
 *
 * @since 4.0.0
 *
 * @api
 */
interface ContextPropagator
{
    /**
     * The current context as headers to travel with the job.
     *
     * @return array<string, string>
     */
    public function capture(): array;

    /**
     * Make the job's headers the current context.
     *
     * @param array<string, string> $headers
     */
    public function restore(array $headers): void;
}
