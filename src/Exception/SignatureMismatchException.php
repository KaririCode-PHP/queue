<?php

declare(strict_types=1);

namespace KaririCode\Queue\Exception;

use KaririCode\Exception\RuntimeException;

// ── Exception: SignatureMismatchException ────────────────────────────
// A payload without the signature of the queue's key (code 4042).
// ─────────────────────────────────────────────────────────────────────

/**
 * A signed payload taken from the store carries no signature, or one the
 * queue's key did not make, so the job is not decoded. The payload comes
 * from a dependency (E-075); a mismatch on every job points at the keys of
 * the producers and the workers.
 *
 * One final class per failure (KaririCode Specification 4.8.1 §8.4,
 * ADR-019): a kariricode/contract Runtime failure, code QU_4042
 * (QuCode::SignatureMismatch). Its private constructor fixes the code;
 * each named constructor states one rule. It implements
 * MalformedPayloadException, so a catch of that name takes it with the
 * other failures of its block.
 *
 * Preconditions: built only by its named constructors; a message states
 * the rule and never repeats a value a client supplied (E-047).
 *
 * Thread-safety: an exception, created per failure.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Queue\Contract\Job;
 * use KaririCode\Queue\Core\JobEnvelope;
 * use KaririCode\Queue\Core\JobIdentifier;
 * use KaririCode\Queue\Core\Serializer\JsonJobSerializer;
 * use KaririCode\Queue\Core\Serializer\SignedJobSerializer;
 * use KaririCode\Queue\Exception\QuCode;
 * use KaririCode\Queue\Exception\SignatureMismatchException;
 *
 * final readonly class SendInvoice implements Job
 * {
 *     public function __construct(public int $invoiceId) {}
 * }
 *
 * $now = new DateTimeImmutable('2026-03-01 12:00:00');
 * $envelope = new JobEnvelope(new SendInvoice(42), JobIdentifier::at($now), $now);
 * $signed = new SignedJobSerializer(new JsonJobSerializer(), str_repeat('k', 32));
 * $tampered = $signed->serialize($envelope) . ' ';
 *
 * try {
 *     $signed->deserialize($tampered);
 * } catch (SignatureMismatchException $e) {
 *     $refused = $e;
 * }
 *
 * assert(isset($refused));
 * assert($refused->errorCode === QuCode::SignatureMismatch);
 * ```
 *
 * References: ADR-010 (payload integrity); RFC 2104 (HMAC); KaririCode
 * Specification 4.8.1 §8.4; ADR-012, ADR-019.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
 *
 * @api
 */
final class SignatureMismatchException extends RuntimeException implements MalformedPayloadException
{
    private function __construct(string $message)
    {
        parent::__construct(errorCode: QuCode::SignatureMismatch, message: $message);
    }

    public static function missing(): self
    {
        return new self('The payload carries no signature; the job was not decoded.');
    }

    public static function invalid(): self
    {
        return new self('The signature of the payload does not match the key; the job was not decoded.');
    }
}
