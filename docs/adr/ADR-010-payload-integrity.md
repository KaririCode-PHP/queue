# ADR-010 — Payload Integrity for Serialized Jobs

**Status:** Accepted
**Date:** 2026-09-30 (revised 2026-11-27)

## Context

Both serializers call `unserialize()` on bytes read from the backend
(`JsonJobSerializer` keeps the job PHP-serialized inside a base64 field).
They did so without `allowed_classes` and under `@`: anyone able to write to
the Redis instance could make workers instantiate arbitrary classes
(CWE-502, PHP object injection). Malformed JSON surfaced as `TypeError` or
`ValueError` instead of a queue exception, and the messages repeated what
the decoder said, payload bytes included.

## Decision

- `SignedJobSerializer` decorates any serializer with HMAC-SHA256. Wire
  format: `<64 hex characters>.<payload>`, verified with `hash_equals()`
  before the inner serializer sees the bytes. A key under 32 bytes is
  refused (`SerializerMisuseException`, 4043); a missing or wrong signature
  is `MalformedPayloadException` 4042. The key parameter is
  `#[\SensitiveParameter]`.
- Both serializers accept `allowedClasses` (the job classes and the classes
  nested in them); the envelope's own classes are always allowed.
- `UnserializeGuard` replaces `@unserialize()`: `allowed_classes` is always
  explicit, and a warning becomes `MalformedPayloadException` 4041 with the
  warning chained as an `\ErrorException`. A payload that decodes to `false`
  without being `serialize(false)`, or to anything but an envelope, is
  refused the same way.
- `JsonJobSerializer` checks the type of every field before building the
  envelope; context headers must map strings to strings and stamp names
  must be strings (ADR-016).
- A job that cannot be encoded (a closure in it) is
  `SerializerMisuseException` 4040, with PHP's error chained.
- Messages are fixed text: what the decoder reported is chained, never
  repeated (Spec V4.3.3 E-047).

The README recommends signing in production and an allow-list when the set
of jobs is known.

## Amendment — 2026-12-28: what 6.4.0 refuses

`unserialize()` reports a damaged payload in more ways than a warning: a value that
does not fit a typed property is a `TypeError`, and a job's own `__unserialize()` or
`__wakeup()` can throw anything. It also restores an envelope with a field missing,
and an identifier without validating it. The drivers expect a
`MalformedPayloadException`, so such a job came back after every lease.

- `UnserializeGuard` turns every exception and error of `unserialize()` into 4041,
  with the cause chained.
- `PhpJobSerializer` reads every field of the envelope and validates its identifier
  again. A field without a value, or an identifier that is no lowercase UUID, is
  4041. Only the lease receipt may be missing: versions before 6.2.0 did not write
  it.
- On Redis, as on PostgreSQL before, a payload that names another job than its
  record is 4041 (ADR-009).

Refusing these within 6.x is an exception to Specification 4.11.0 §32.3. The result
was wrong before: an incomplete envelope, or a job that nobody could settle. Both
serializers write the same bytes as in 6.3.0 and read what it wrote. A job whose
trouble would pass, such as a connection that `__wakeup()` opens or a class that the
worker does not have yet, is now refused too, and its payload stays in the poison
list; 6.3.0 tried it again after the lease.

## Consequences

- A forged or altered payload never reaches `unserialize()`.
- Corrupt input fails with `MalformedPayloadException`; in Redis it is
  quarantined (ADR-009).
- Signing is opt-in, and payloads stay readable in the backend.
- Rotating the key requires draining the queue; there is no dual-key
  verifier yet.

## Alternatives Considered

- **JSON-only jobs rebuilt through constructors.** Removes `unserialize()`
  entirely but limits job properties to scalars and arrays. Kept as a future
  option.
- **Encryption** (Laravel's `ShouldBeEncrypted`). Adds confidentiality but
  needs a cipher and a key-rotation policy; integrity is the requirement
  here.

## References

- https://www.php.net/manual/en/function.unserialize.php
- https://cheatsheetseries.owasp.org/cheatsheets/Deserialization_Cheat_Sheet.html
- https://cwe.mitre.org/data/definitions/502.html
- KaririCode Spec V4.3.3 E-047.
- ADR-009, ADR-012, ADR-016.
