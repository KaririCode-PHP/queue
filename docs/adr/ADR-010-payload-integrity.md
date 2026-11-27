# ADR-010: Payload Integrity for Serialized Jobs

## Status: Accepted
## Date: 2026-09-30

## Context

Both serializers call `unserialize()` on bytes read from the backend
(JsonJobSerializer keeps the job PHP-serialized inside a base64 field).
They did so without `allowed_classes` and under `@`. Anyone able to write
to the Redis instance could make workers instantiate arbitrary classes
(CWE-502, PHP object injection). Malformed JSON also surfaced as
`TypeError` / `ValueError` instead of a queue exception.

## Decision

- `SignedJobSerializer` decorates any serializer with HMAC-SHA256. Wire
  format: `<64 hex chars>.<payload>`, verified with `hash_equals()` before
  the inner serializer sees the bytes. Keys shorter than 32 bytes are
  refused (4043); a missing or wrong signature raises 4042. The key
  parameter is marked `#[\SensitiveParameter]`.
- Both serializers accept `allowedClasses` (job classes and their nested
  classes); the envelope's own classes are always allowed.
- `UnserializeGuard` replaces `@unserialize`: warnings become
  `SerializationException`, and `allowed_classes` is always explicit.
- JsonJobSerializer validates the type of every field before building the
  envelope.

The README recommends signing in production and an allow-list when the
job set is known.

## Alternatives Considered

- **JSON-only jobs rebuilt through constructors** — removes `unserialize()`
  entirely but limits job properties to scalars and arrays. Kept as a
  future option.
- **Encryption** (Laravel's `ShouldBeEncrypted`) — adds confidentiality but
  needs a cipher and a key-rotation policy; integrity is the requirement
  here.

## Consequences

### Positive
- A forged or altered payload never reaches `unserialize()`.
- Corrupt input fails with SerializationException; in Redis it is
  quarantined (ADR-009).

### Negative
- Signing is opt-in, and payloads remain readable in the backend.
- Rotating the key requires draining the queue; a dual-key verifier is not
  provided yet.

## References
- PHP manual, unserialize() — security warning:
  https://www.php.net/manual/en/function.unserialize.php
- OWASP Deserialization Cheat Sheet:
  https://cheatsheetseries.owasp.org/cheatsheets/Deserialization_Cheat_Sheet.html
- CWE-502: https://cwe.mitre.org/data/definitions/502.html
