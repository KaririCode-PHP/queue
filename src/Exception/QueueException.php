<?php

declare(strict_types=1);

namespace KaririCode\Queue\Exception;

/**
 * Base exception for all Queue errors.
 *
 * Error code ranges:
 *   4000–4009  Queue lifecycle
 *   4010–4019  Driver errors
 *   4020–4029  Job errors
 *   4030–4039  Worker errors
 *   4040–4049  Serialization errors
 *   4050–4059  Middleware errors (reserved)
 *
 * Ecosystem allocation (non-overlapping):
 *   1000–1499  AsyncPrimitives     (kariricode/async-primitives)
 *   2000–2499  EventLoop       (kariricode/eventloop)
 *   3000–3049  Async           (kariricode/async)
 *   4000–4099  Queue           (this package)
 *   7100–7199  CircuitBreaker  (kariricode/circuit-breaker)
 *   8100–8199  EventDispatcher (kariricode/event-dispatcher)
 *   8200–8249  Observability   (kariricode/observability)
 *   8300–8399  RateLimiter     (kariricode/rate-limiter)
 *
 * References: ADR-007 (Rate Limiting Delegated to KaririCode\RateLimiter);
 * ADR-012 (Contract Exception Families and Service Provider).
 *
 * @since 4.0.0
 */
abstract class QueueException extends \RuntimeException
{
    public static function invalidConfiguration(string $field, string $rule): InvalidConfigurationException
    {
        return new InvalidConfigurationException("Invalid queue configuration: {$field} {$rule}.", 4001);
    }
}
