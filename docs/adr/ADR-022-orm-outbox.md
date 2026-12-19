# ADR-022 — Relay ORM outbox events to Redis

## Context

The ORM commits the event and the producing transaction together. Its relay
locks one due row and calls a publisher before committing the published flag.
A process can die between accepting the Redis write and committing that flag.

## Decision

Pass the first-class callable OutboxPublisher::publish to OutboxRelay::poll.
Accept only an explicit event-to-queue map and a RedisDriver. A volatile or
discarding driver could return success and lose the event. Preserve the JSON
and event identity. Use a private FiberContext populated from the event, and
clear it even when the push throws. Validate the event against the row at
publication and against the envelope at consumption.

The consumer passes tenant ID, stable consumer name, event type and event ID
to Inbox::once. Its callback and receipt must share a transaction. A committed
duplicate returns normally so that the worker can acknowledge that delivery.

## Consequences

One event may yield several transport IDs. Duplicate transport messages are
observable. Effects in the same transactional inbox are applied once per key.
External effects need a separate idempotency protocol. Distinct event IDs for
the same business operation need a business constraint. An unknown route
consumes the ORM retry budget. Untrusted headers never authorize a tenant.
Configure a finite Redis timeout and retain receipts through the replay window.
The ORM stays optional. Consumers must allow OutboxJob in their serializer.

## Alternatives Considered

Dispatch after commit leaves an unrecorded interval. Reusing a transport ID
can overwrite a live reservation and cannot identify an already settled job.
An in-process cache loses its history when a worker dies.

## References

- ADR-003, ADR-009, ADR-016 and SPEC-001 §11.
- [KaririCode ORM OutboxRelay](https://github.com/KaririCode-PHP/orm/blob/f16740b695f9f859b2fbbbf5f2c1038e643299b5/src/Core/Outbox/OutboxRelay.php)
