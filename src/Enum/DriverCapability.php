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
 * @since 4.0.0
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
