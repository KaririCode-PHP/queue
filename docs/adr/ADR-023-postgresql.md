# ADR-023 — PostgreSQL reservations and wake-ups

## Context

Applications already running PostgreSQL can operate a queue without adding a
second storage service. A worker may disappear after any SQL statement.

## Decision

PostgresDriver reserves a row with one UPDATE over a locked candidate. The
candidate uses FOR UPDATE SKIP LOCKED. Database time determines eligibility.
A fresh receipt and a live deadline fence each transition. PostgresSession
uses a dedicated connection. No transaction spans handler execution.

A timed pop subscribes before checking for work. Notifications contain no
payload and only prompt another claim. Rechecks bound the delay for expired
leases, delayed work and rollbacks without notification.

## Consequences

Priority and arrival order apply among eligible unlocked rows. A slow job
can be redelivered. Every side effect must tolerate replay. Session pooling
is required for LISTEN. Do not block the event loop with a timed pop. Keep
a trusted search path and restrict SQL access to the application. Maintain
the batch history, dead letters and quarantine separately from live rows.

## Alternatives Considered

Holding a transaction across handlers ties up sessions and blocks maintenance.
Using notifications as the message store loses work across disconnections.

## References

- ADR-014 and SPEC-001 §7.
- https://www.postgresql.org/docs/17/sql-listen.html
- https://www.postgresql.org/docs/17/sql-select.html
