<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Unit\Exception;

use KaririCode\Contract\Exception\Configuration;
use KaririCode\Contract\Exception\Protocol;
use KaririCode\Contract\Exception\Runtime;
use KaririCode\Contract\Exception\Validation;
use KaririCode\Queue\Exception\DriverFailureException;
use KaririCode\Queue\Exception\InvalidConfigurationException;
use KaririCode\Queue\Exception\InvalidInputException;
use KaririCode\Queue\Exception\MalformedPayloadException;
use KaririCode\Queue\Exception\QuCode;
use KaririCode\Queue\Exception\SerializerMisuseException;
use KaririCode\Queue\Exception\UnprocessableJobException;
use KaririCode\Queue\Exception\WorkerMisuseException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Every named constructor: its code, its family and its exact message (E-047: input is quoted, causes are chained). */
#[CoversClass(QuCode::class)]
#[CoversClass(InvalidConfigurationException::class)]
#[CoversClass(InvalidInputException::class)]
#[CoversClass(DriverFailureException::class)]
#[CoversClass(MalformedPayloadException::class)]
#[CoversClass(UnprocessableJobException::class)]
#[CoversClass(SerializerMisuseException::class)]
#[CoversClass(WorkerMisuseException::class)]
final class ExceptionCatalogueTest extends TestCase
{
    /** @return iterable<string, array{\Closure(): \Throwable, QuCode, class-string, string}> */
    public static function catalogue(): iterable
    {
        $cause = new \RuntimeException('connection refused');

        yield 'invalid value' => [static fn() => InvalidConfigurationException::invalidValue('name', 'must not be empty'), QuCode::InvalidConfiguration, Configuration::class, 'Invalid queue configuration: "name" must not be empty.'];
        yield 'invalid identifier, input quoted' => [static fn() => InvalidInputException::invalidIdentifier("42\n"), QuCode::InvalidIdentifier, Validation::class, '"42\\n" is not an RFC 9562 UUID.'];
        yield 'invalid dispatch option' => [static fn() => InvalidInputException::invalidDispatchOption('delaySeconds', 'must be >= 0'), QuCode::InvalidDispatchOption, Validation::class, 'Invalid dispatch option: "delaySeconds" must be >= 0.'];
        yield 'push failed' => [static fn() => DriverFailureException::pushFailed('mail', $cause), QuCode::PushFailed, Runtime::class, 'Pushing a job to queue "mail" failed; the cause is chained.'];
        yield 'pop failed' => [static fn() => DriverFailureException::popFailed('mail', $cause), QuCode::PopFailed, Runtime::class, 'Taking a job from queue "mail" failed; the cause is chained.'];
        yield 'acknowledge failed' => [static fn() => DriverFailureException::acknowledgeFailed('0192-…', $cause), QuCode::AcknowledgeFailed, Runtime::class, 'Acknowledging job "0192-…" failed; the cause is chained.'];
        yield 'operation failed' => [static fn() => DriverFailureException::operationFailed('peek', 'mail', $cause), QuCode::OperationFailed, Runtime::class, 'The peek operation failed on queue "mail"; the cause is chained.'];
        yield 'transaction failed, error quoted' => [static fn() => DriverFailureException::transactionFailed('push', 'mail', 'EXECABORT Transaction discarded'), QuCode::TransactionFailed, Runtime::class, 'Redis aborted the transaction of the push operation on queue "mail": "EXECABORT Transaction discarded".'];
        yield 'script failed, error quoted' => [static fn() => DriverFailureException::scriptFailed('move', 'mail', 'ERR wrong'), QuCode::ScriptFailed, Runtime::class, 'The script of the move operation failed on queue "mail": "ERR wrong".'];
        yield 'inconsistent batch' => [static fn() => MalformedPayloadException::inconsistentBatch('b-1'), QuCode::InconsistentBatch, Protocol::class, 'Batch "b-1" has progress counts that do not add up.'];
        yield 'decode failed' => [static fn() => MalformedPayloadException::decodeFailed('the payload is not valid JSON'), QuCode::DecodeFailed, Protocol::class, 'The job payload cannot be decoded: the payload is not valid JSON.'];
        yield 'signature mismatch' => [static fn() => MalformedPayloadException::signatureMismatch(), QuCode::SignatureMismatch, Protocol::class, 'The payload signature is missing or invalid; the job was not decoded.'];
        yield 'handler not found' => [static fn() => UnprocessableJobException::handlerNotFound('App\\SendMail'), QuCode::HandlerNotFound, Configuration::class, 'No handler is registered for job class "App\\\\SendMail".'];
        yield 'permanent failure' => [static fn() => UnprocessableJobException::permanentFailure('j-1', $cause), QuCode::PermanentFailure, Configuration::class, 'Job "j-1" failed permanently; the cause is chained.'];
        yield 'encode failed' => [static fn() => SerializerMisuseException::encodeFailed('j-1', $cause), QuCode::EncodeFailed, Configuration::class, 'Job "j-1" cannot be encoded; the cause is chained.'];
        yield 'weak signing key' => [static fn() => SerializerMisuseException::weakSigningKey(9, 32), QuCode::WeakSigningKey, Configuration::class, 'The signing key has 9 bytes; at least 32 are required.'];
        yield 'foreign suspension' => [static fn() => WorkerMisuseException::foreignSuspension(), QuCode::ForeignSuspension, Configuration::class, 'The job suspended its fiber outside JobFibers::cooperate(); no event loop runs in this worker to resume it. Use EventLoopWorker for event-loop I/O.'];
    }

    /**
     * @param \Closure(): \Throwable $build
     * @param class-string           $family
     */
    #[DataProvider('catalogue')]
    public function testCodeFamilyAndMessage(\Closure $build, QuCode $code, string $family, string $message): void
    {
        $exception = $build();

        self::assertInstanceOf($family, $exception);
        self::assertSame($code->value, $exception->getCode());
        self::assertSame('[QU_' . $code->value . '] ' . $message, $exception->getMessage());
    }

    public function testACauseIsChainedNotRepeated(): void
    {
        $cause = new \RuntimeException('READONLY You can\'t write against a read only replica.');

        foreach ([
            DriverFailureException::pushFailed('mail', $cause),
            DriverFailureException::operationFailed('flush', 'mail', $cause),
            UnprocessableJobException::permanentFailure('j-1', $cause),
            SerializerMisuseException::encodeFailed('j-1', $cause),
            MalformedPayloadException::decodeFailed('an envelope field is invalid', $cause),
        ] as $exception) {
            self::assertSame($cause, $exception->getPrevious());
            self::assertStringNotContainsString('READONLY', $exception->getMessage());
        }
    }

    public function testTheCodeTableNamesItsPrefixAndBlock(): void
    {
        self::assertSame('QU', QuCode::prefix());
        self::assertSame([4000, 4099], [QuCode::block()->first, QuCode::block()->last]);
    }
}
