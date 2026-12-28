<?php

declare(strict_types=1);

namespace KaririCode\Queue\Exception;

use KaririCode\Exception\CodeBlock;
use KaririCode\Exception\ErrorCode;

/**
 * The error codes of kariricode/queue: block 4000–4099 of the ecosystem
 * registry under the prefix QU, so a log line that starts with `[QU_4041]`
 * names this package and one failure. The layout follows the modules:
 *
 *     4000–4009  configuration
 *     4010–4019  drivers
 *     4020–4029  jobs and dispatch input
 *     4030–4039  workers
 *     4040–4049  serialization
 *
 * Preconditions: a code is stable API (registry rule 4). A case is never
 * renumbered and a retired value is never reused.
 *
 * Thread-safety: enum cases are immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Queue\Exception\QuCode;
 * use KaririCode\Queue\Exception\QueueException;
 * use KaririCode\Queue\ValueObject\DispatchOptions;
 *
 * try {
 *     new DispatchOptions(delaySeconds: -1);
 * } catch (QueueException $e) {
 *     $refused = $e;
 * }
 *
 * assert(isset($refused));
 * assert($refused->errorCode === QuCode::InvalidDispatchOption);
 * assert(QuCode::prefix() === 'QU' && QuCode::InvalidDispatchOption->value === 4025);
 * ```
 *
 * References: KaririCode Specification 4.8.1 §8.4; kariricode/exception
 * ErrorCode and CODE-BLOCKS.md; ADR-012, ADR-019.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
 *
 * @api
 */
enum QuCode: int implements ErrorCode
{
    case InvalidConfiguration = 4001;

    case PushFailed = 4010;
    case PopFailed = 4011;
    case AcknowledgeFailed = 4012;
    case OperationFailed = 4014;
    case ScriptFailed = 4015;
    case InconsistentBatch = 4016;
    case TransactionFailed = 4017;

    case HandlerNotFound = 4020;
    case PermanentFailure = 4023;
    case InvalidIdentifier = 4024;
    case InvalidDispatchOption = 4025;

    case ForeignSuspension = 4033;

    case EncodeFailed = 4040;
    case DecodeFailed = 4041;
    case SignatureMismatch = 4042;
    case WeakSigningKey = 4043;

    #[\Override]
    public static function prefix(): string
    {
        return 'QU';
    }

    #[\Override]
    public static function block(): CodeBlock
    {
        return new CodeBlock(4000, 4099);
    }
}
