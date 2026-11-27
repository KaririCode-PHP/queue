# ADR-016 — Context Propagation Through the Envelope

**Status:** Accepted
**Date:** 2026-10-01

Related: ADR-013 (the driver owns the clock), ADR-014 (inspection and batch progress).

## Context

A queue is where a trace breaks: the job runs later, in another process, and without help its
logs and spans cannot be tied to the request that dispatched it. ARFA P5 asks every operation to
stay traceable. OpenTelemetry's messaging conventions put the duty on the producer, which should
attach a creation context to each message, and on every component in between, which must pass it
on; they leave the mechanism to each messaging system.

A worker also runs one job after another in a long-lived process, so whatever a job stores in the
request context (trace, tenant, identity) would reach the next job: the leak that §12 and erratum
E-029 of the Spec forbid in persistent runtimes. kariricode/contract 2.11 offers
`Context\ContextStorage`, one typed slot per class, which the runtime clears at the end of each
request. The trace itself sits in that storage as a type the tracer owns (`SpanContext` in
KaririCode Observability), which the queue must not depend on.

## Decision

1. The envelope carries the context as string headers in a typed field,
   `JobEnvelope::$context` (`array<string, string>`), which the JSON serializer validates and
   signed payloads cover.
2. A `ContextPropagator` port captures the current context as headers at dispatch and restores it
   before the job runs. The queue never reads the headers: the implementation decides their format
   (W3C `traceparent` and `tracestate` in Observability) and where a consumer span starts, since
   the conventions allow either a child or a link.
3. `JobQueue` captures in `dispatch()` and, once per batch, in `dispatchBatch()`, and restores at
   the start of `processEnvelope()`, which runs inside the job's own fiber under
   `FiberQueueWorker`.
4. Workers own a job's scope: after each job, in a `finally`, they call `JobQueue::clearContext()`,
   which clears the ContextStorage. `JobQueue` never clears by itself, so code that runs a job
   inline keeps its request's context.
5. Both ports are optional and travel in `QueueTelemetry`, with the other observability
   dependencies.

## Consequences

- With a propagator, logs and spans written while a job runs carry the dispatching request's trace;
  without one, envelopes carry no headers and nothing changes.
- A ContextStorage alone already isolates jobs from one another.
- Jobs that run concurrently under `FiberQueueWorker` need a storage that keeps one context per
  fiber, as Observability's fiber storage does; a process-wide storage would mix their contexts.
- A job run inline leaves its restored context in place for the caller.
- Bridging to KaririCode Observability takes a small adapter over its `W3CTraceContext` propagator,
  the example in `ContextPropagator`. Observability still defines its own ContextStorage; once it
  adopts the contract's, that adapter is the whole bridge.

## Alternatives Considered

- **Reading the trace from ContextStorage directly.** The slot is typed by class and the class
  belongs to the tracer: the queue would depend on Observability, or on a trace type the contract
  does not define yet.
- **Headers in the stamps.** Stamps are `array<string, mixed>` for middleware: headers there would
  be untyped and could collide with a stamp name.
- **Clearing in `processEnvelope()`.** A job processed inline inside a request would wipe the
  request's own context.
- **Propagation as job middleware.** Middleware runs when the job is processed; capturing has to
  happen at dispatch, in the producer.

## References

- OpenTelemetry semantic conventions, messaging spans (message creation context).
- OpenTelemetry OTEP 0220, messaging semantic conventions span structure.
- W3C Trace Context (`traceparent` and `tracestate`).
- kariricode/contract 2.11, `Context\ContextStorage`.
