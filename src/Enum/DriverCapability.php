<?php

declare(strict_types=1);

namespace KaririCode\Queue\Enum;

/**
 * Feature flags for queue driver capability detection.
 *
 * Not all backends support all features. Code can query
 * capabilities at runtime to adapt behavior without
 * unsupported-operation exceptions (ARFA 1.3 P4).
 *
 * Preconditions: QueueDriver::supports() answers for one driver; a driver
 * that does not support a capability still accepts the call and degrades (a
 * delay runs at once, a pop does not block) rather than throwing.
 *
 * Thread-safety: enum cases are immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Queue\Core\Driver\MemoryDriver;
 * use KaririCode\Queue\Enum\DriverCapability;
 *
 * $driver = new MemoryDriver();
 *
 * assert($driver->supports(DriverCapability::DelayedDispatch));
 * assert(!$driver->supports(DriverCapability::BlockingPop));   // pop() ignores its timeout
 * ```
 *
 * References: ADR-009 (At-Least-Once Delivery in RedisDriver); ADR-014
 * (Inspection and Batch Progress in the Driver).
 *
 * @see https://www.enterpriseintegrationpatterns.com/patterns/messaging/MessageChannel.html
 *
 * @since 4.0.0
 *
 * @api
 */
enum DriverCapability
{
    case Priority;
    case DelayedDispatch;
    case AtomicBatch;
    case BlockingPop;
    case DeadLetterQueue;
    case Acknowledgment;
}
