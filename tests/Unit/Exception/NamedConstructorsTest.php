<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Unit\Exception;

use KaririCode\Contract\Exception\Configuration;
use KaririCode\Contract\Exception\Runtime;
use KaririCode\Contract\Exception\Validation;
use KaririCode\Exception\Category;
use KaririCode\Exception\Failure;
use KaririCode\Queue\Exception\AcknowledgeFailedException;
use KaririCode\Queue\Exception\DecodeFailedException;
use KaririCode\Queue\Exception\EncodeFailedException;
use KaririCode\Queue\Exception\HandlerNotFoundException;
use KaririCode\Queue\Exception\InconsistentBatchException;
use KaririCode\Queue\Exception\InvalidConfigurationException;
use KaririCode\Queue\Exception\InvalidDispatchOptionException;
use KaririCode\Queue\Exception\InvalidIdentifierException;
use KaririCode\Queue\Exception\OperationFailedException;
use KaririCode\Queue\Exception\PermanentFailureException;
use KaririCode\Queue\Exception\PopFailedException;
use KaririCode\Queue\Exception\PushFailedException;
use KaririCode\Queue\Exception\QuCode;
use KaririCode\Queue\Exception\QueueException;
use KaririCode\Queue\Exception\ScriptFailedException;
use KaririCode\Queue\Exception\SignatureMismatchException;
use KaririCode\Queue\Exception\TransactionFailedException;
use KaririCode\Queue\Exception\WeakSigningKeyException;
use KaririCode\Queue\Exception\WorkerMisuseException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Each named constructor of each final exception: its code, its family,
 * its message and its typed data (KaririCode Specification 4.8.1 §8.4,
 * ADR-019). A message states the rule and repeats no value it was given
 * (E-047).
 */
#[CoversClass(InvalidConfigurationException::class)]
#[CoversClass(PushFailedException::class)]
#[CoversClass(PopFailedException::class)]
#[CoversClass(AcknowledgeFailedException::class)]
#[CoversClass(OperationFailedException::class)]
#[CoversClass(ScriptFailedException::class)]
#[CoversClass(InconsistentBatchException::class)]
#[CoversClass(TransactionFailedException::class)]
#[CoversClass(HandlerNotFoundException::class)]
#[CoversClass(PermanentFailureException::class)]
#[CoversClass(InvalidIdentifierException::class)]
#[CoversClass(InvalidDispatchOptionException::class)]
#[CoversClass(WorkerMisuseException::class)]
#[CoversClass(EncodeFailedException::class)]
#[CoversClass(DecodeFailedException::class)]
#[CoversClass(SignatureMismatchException::class)]
#[CoversClass(WeakSigningKeyException::class)]
#[CoversClass(QuCode::class)]
final class NamedConstructorsTest extends TestCase
{
    #[Test]
    #[Group('fail-closed')]
    public function classificationKeepsRejectedDataAndDriverDetailsPrivate(): void
    {
        $invalid = Failure::of(InvalidIdentifierException::notUuid('private-job'));
        self::assertSame(Category::Validation, $invalid->category);
        self::assertSame('QU_4024', $invalid->code);
        self::assertStringNotContainsString('private-job', $invalid->message);

        $cause = new \RuntimeException('private-host');
        $error = AcknowledgeFailedException::forJob('private-job', $cause);
        $failure = Failure::of($error);
        self::assertSame(Category::Runtime, $failure->category);
        self::assertNull($failure->code);
        self::assertSame($error, $failure->cause);
        self::assertSame($cause, $error->getPrevious());
        self::assertStringNotContainsString('private-', $failure->message);
    }

    /** @return iterable<string, array{\Closure(): QueueException, QuCode, class-string, string, array<string, mixed>}> */
    public static function constructors(): iterable
    {
        yield 'InvalidConfigurationException::postgresText' => [static fn(): QueueException => InvalidConfigurationException::postgresText(), QuCode::InvalidConfiguration, Configuration::class, '[QU_4001] PostgreSQL text parameters cannot contain NUL.', ['setting' => 'parameter']];
        yield 'InvalidConfigurationException::dedicatedPostgresSession' => [static fn(): QueueException => InvalidConfigurationException::dedicatedPostgresSession(), QuCode::InvalidConfiguration, Configuration::class, '[QU_4001] The PostgreSQL queue needs a dedicated connection outside any transaction.', ['setting' => 'connection']];
        yield 'InvalidConfigurationException::postgresRange' => [static fn(): QueueException => InvalidConfigurationException::postgresRange('leaseSeconds'), QuCode::InvalidConfiguration, Configuration::class, '[QU_4001] The PostgreSQL setting must be a positive 32-bit integer.', ['setting' => 'leaseSeconds']];
        yield 'OperationFailedException::staleLease' => [static fn(): QueueException => OperationFailedException::staleLease('billing'), QuCode::OperationFailed, Runtime::class, '[QU_4014] The delivery no longer owns an unexpired reservation.', ['operation' => 'lease', 'queueName' => 'billing', 'reason' => 'STALE_LEASE']];
        yield 'InvalidConfigurationException::invalidContext' => [static fn(): QueueException => InvalidConfigurationException::invalidContext(), QuCode::InvalidConfiguration, Configuration::class, '[QU_4001] Multi-tenant jobs require one matching FiberContext and correctly typed values.', ['setting' => 'context']];
        yield 'InvalidConfigurationException::blank' => [static fn(): QueueException => InvalidConfigurationException::blank(setting: 'workerConcurrency'), QuCode::InvalidConfiguration, Configuration::class, '[QU_4001] The setting "workerConcurrency" must not be empty.', ['setting' => 'workerConcurrency']];
        yield 'InvalidConfigurationException::negative' => [static fn(): QueueException => InvalidConfigurationException::negative(setting: 'workerConcurrency'), QuCode::InvalidConfiguration, Configuration::class, '[QU_4001] The setting "workerConcurrency" must be zero or more.', ['setting' => 'workerConcurrency']];
        yield 'InvalidConfigurationException::notPositive' => [static fn(): QueueException => InvalidConfigurationException::notPositive(setting: 'workerConcurrency'), QuCode::InvalidConfiguration, Configuration::class, '[QU_4001] The setting "workerConcurrency" must be more than zero.', ['setting' => 'workerConcurrency']];
        yield 'InvalidConfigurationException::belowOne' => [static fn(): QueueException => InvalidConfigurationException::belowOne(setting: 'workerConcurrency'), QuCode::InvalidConfiguration, Configuration::class, '[QU_4001] The setting "workerConcurrency" must be one or more.', ['setting' => 'workerConcurrency']];
        yield 'InvalidConfigurationException::notAPort' => [static fn(): QueueException => InvalidConfigurationException::notAPort(setting: 'workerConcurrency'), QuCode::InvalidConfiguration, Configuration::class, '[QU_4001] The setting "workerConcurrency" must be a port, from 1 to 65535.', ['setting' => 'workerConcurrency']];
        yield 'InvalidConfigurationException::sleepRangeInverted' => [static fn(): QueueException => InvalidConfigurationException::sleepRangeInverted(), QuCode::InvalidConfiguration, Configuration::class, '[QU_4001] The setting "workerMaxSleepMs" must be at least "workerMinSleepMs".', ['setting' => 'workerMaxSleepMs']];
        yield 'InvalidConfigurationException::bindingOfAnotherType' => [static fn(): QueueException => InvalidConfigurationException::bindingOfAnotherType(id: 'App\Driver', givenType: 'stdClass'), QuCode::InvalidConfiguration, Configuration::class, '[QU_4001] The container entry "App\\\\Driver" must be an instance of the type that names it.', ['setting' => 'App\Driver', 'givenType' => 'stdClass']];
        yield 'PushFailedException::onQueue' => [static fn(): QueueException => PushFailedException::onQueue(queueName: 'mail', previous: new \RuntimeException('READONLY')), QuCode::PushFailed, Runtime::class, '[QU_4010] Pushing a job to queue "mail" failed; the cause is chained.', ['queueName' => 'mail']];
        yield 'PopFailedException::onQueue' => [static fn(): QueueException => PopFailedException::onQueue(queueName: 'mail', previous: new \RuntimeException('READONLY')), QuCode::PopFailed, Runtime::class, '[QU_4011] Taking a job from queue "mail" failed; the cause is chained.', ['queueName' => 'mail']];
        yield 'AcknowledgeFailedException::forJob' => [static fn(): QueueException => AcknowledgeFailedException::forJob(jobId: '0192f5e0-0000-7000-8000-000000000001', previous: new \RuntimeException('READONLY')), QuCode::AcknowledgeFailed, Runtime::class, '[QU_4012] Acknowledging a job failed; the cause is chained.', ['jobId' => '0192f5e0-0000-7000-8000-000000000001']];
        yield 'OperationFailedException::onQueue' => [static fn(): QueueException => OperationFailedException::onQueue(operation: 'peek', queueName: 'mail', previous: new \RuntimeException('READONLY')), QuCode::OperationFailed, Runtime::class, '[QU_4014] The "peek" operation failed on queue "mail"; the cause is chained.', ['operation' => 'peek', 'queueName' => 'mail']];
        yield 'ScriptFailedException::errorReply' => [static fn(): QueueException => ScriptFailedException::errorReply(operation: 'peek', queueName: 'mail', redisError: 'ERR wrong number of arguments'), QuCode::ScriptFailed, Runtime::class, '[QU_4015] The script of the "peek" operation on queue "mail" ended with an error reply.', ['operation' => 'peek', 'queueName' => 'mail', 'redisError' => 'ERR wrong number of arguments']];
        yield 'InconsistentBatchException::countsDoNotAddUp' => [static fn(): QueueException => InconsistentBatchException::countsDoNotAddUp(batchId: 'b-1'), QuCode::InconsistentBatch, Runtime::class, '[QU_4016] The progress counts of a batch are negative or settle more jobs than it holds.', ['batchId' => 'b-1']];
        yield 'TransactionFailedException::partial' => [static fn(): QueueException => TransactionFailedException::partial(operation: 'push', queueName: 'mail', redisError: 'WRONGTYPE', offset: 0), QuCode::TransactionFailed, Runtime::class, '[QU_4017] Redis reported an unsuccessful command in the transaction. Reconcile the queue before retrying.', ['failedReply' => 0, 'redisError' => 'WRONGTYPE']];
        yield 'TransactionFailedException::aborted' => [static fn(): QueueException => TransactionFailedException::aborted(operation: 'peek', queueName: 'mail', redisError: 'ERR wrong number of arguments'), QuCode::TransactionFailed, Runtime::class, '[QU_4017] Redis aborted the transaction of the "peek" operation on queue "mail".', ['operation' => 'peek', 'queueName' => 'mail', 'redisError' => 'ERR wrong number of arguments']];
        yield 'HandlerNotFoundException::forJobClass' => [static fn(): QueueException => HandlerNotFoundException::forJobClass(jobClass: 'App\\SendMail'), QuCode::HandlerNotFound, Configuration::class, '[QU_4020] No handler is registered for job class "App\\\\SendMail".', ['jobClass' => 'App\\SendMail']];
        yield 'PermanentFailureException::ofJob' => [static fn(): QueueException => PermanentFailureException::ofJob(jobId: '0192f5e0-0000-7000-8000-000000000001', previous: new \RuntimeException('READONLY')), QuCode::PermanentFailure, Configuration::class, '[QU_4023] A job failed permanently; the cause is chained.', ['jobId' => '0192f5e0-0000-7000-8000-000000000001']];
        yield 'InvalidIdentifierException::notUuid' => [static fn(): QueueException => InvalidIdentifierException::notUuid(value: '42'), QuCode::InvalidIdentifier, Validation::class, '[QU_4024] A job identifier is an RFC 9562 UUID.', ['value' => '42']];
        yield 'InvalidDispatchOptionException::blank' => [static fn(): QueueException => InvalidDispatchOptionException::blank(option: 'delaySeconds'), QuCode::InvalidDispatchOption, Configuration::class, '[QU_4025] The dispatch option "delaySeconds" must not be empty.', ['option' => 'delaySeconds']];
        yield 'InvalidDispatchOptionException::negative' => [static fn(): QueueException => InvalidDispatchOptionException::negative(option: 'delaySeconds'), QuCode::InvalidDispatchOption, Configuration::class, '[QU_4025] The dispatch option "delaySeconds" must be zero or more.', ['option' => 'delaySeconds']];
        yield 'WorkerMisuseException::foreignSuspension' => [static fn(): QueueException => WorkerMisuseException::foreignSuspension(), QuCode::ForeignSuspension, Configuration::class, '[QU_4033] The job suspended its fiber outside JobFibers::cooperate(); no event loop runs in this worker to resume it. Use EventLoopWorker for event-loop I/O.', []];
        yield 'EncodeFailedException::ofJob' => [static fn(): QueueException => EncodeFailedException::ofJob(jobId: '0192f5e0-0000-7000-8000-000000000001', previous: new \RuntimeException('READONLY')), QuCode::EncodeFailed, Configuration::class, '[QU_4040] A job cannot be encoded; the cause is chained.', ['jobId' => '0192f5e0-0000-7000-8000-000000000001']];
        yield 'DecodeFailedException::notJson' => [static fn(): QueueException => DecodeFailedException::notJson(previous: new \RuntimeException('READONLY')), QuCode::DecodeFailed, Runtime::class, '[QU_4041] The payload is not valid JSON; the cause is chained.', []];
        yield 'DecodeFailedException::notAnObject' => [static fn(): QueueException => DecodeFailedException::notAnObject(), QuCode::DecodeFailed, Runtime::class, '[QU_4041] The payload is not a JSON object.', []];
        yield 'DecodeFailedException::fieldInvalid' => [static fn(): QueueException => DecodeFailedException::fieldInvalid(previous: new \RuntimeException('READONLY')), QuCode::DecodeFailed, Runtime::class, '[QU_4041] An envelope field holds a value of the wrong form; the cause is chained.', []];
        yield 'DecodeFailedException::fieldNotString' => [static fn(): QueueException => DecodeFailedException::fieldNotString(field: 'queue'), QuCode::DecodeFailed, Runtime::class, '[QU_4041] The envelope field "queue" must be a string.', ['field' => 'queue']];
        yield 'DecodeFailedException::fieldNotInteger' => [static fn(): QueueException => DecodeFailedException::fieldNotInteger(field: 'queue'), QuCode::DecodeFailed, Runtime::class, '[QU_4041] The envelope field "queue" must be an integer.', ['field' => 'queue']];
        yield 'DecodeFailedException::fieldNotObject' => [static fn(): QueueException => DecodeFailedException::fieldNotObject(field: 'queue'), QuCode::DecodeFailed, Runtime::class, '[QU_4041] The envelope field "queue" must be an object.', ['field' => 'queue']];
        yield 'DecodeFailedException::headersNotStrings' => [static fn(): QueueException => DecodeFailedException::headersNotStrings(), QuCode::DecodeFailed, Runtime::class, '[QU_4041] The headers of the context must map strings to strings.', []];
        yield 'DecodeFailedException::stampNamesNotStrings' => [static fn(): QueueException => DecodeFailedException::stampNamesNotStrings(), QuCode::DecodeFailed, Runtime::class, '[QU_4041] The names of the stamps must be strings.', []];
        yield 'DecodeFailedException::jobDataNotBase64' => [static fn(): QueueException => DecodeFailedException::jobDataNotBase64(), QuCode::DecodeFailed, Runtime::class, '[QU_4041] The envelope field "job_data" is not valid base64.', ['field' => 'job_data']];
        yield 'DecodeFailedException::ofAnotherRecord' => [static fn(): QueueException => DecodeFailedException::ofAnotherRecord(), QuCode::DecodeFailed, Runtime::class, '[QU_4041] The payload names another job or batch than the record that holds it.', []];
        yield 'DecodeFailedException::jobNotAllowed' => [static fn(): QueueException => DecodeFailedException::jobNotAllowed(), QuCode::DecodeFailed, Runtime::class, '[QU_4041] The job data does not hold an allowed job of the class the payload names.', []];
        yield 'DecodeFailedException::envelopeNotAllowed' => [static fn(): QueueException => DecodeFailedException::envelopeNotAllowed(), QuCode::DecodeFailed, Runtime::class, '[QU_4041] The payload does not deserialize to an allowed JobEnvelope.', []];
        yield 'DecodeFailedException::unserializeRejected' => [static fn(): QueueException => DecodeFailedException::unserializeRejected(previous: new \RuntimeException('READONLY')), QuCode::DecodeFailed, Runtime::class, '[QU_4041] unserialize() rejected the payload.', []];
        yield 'SignatureMismatchException::missing' => [static fn(): QueueException => SignatureMismatchException::missing(), QuCode::SignatureMismatch, Runtime::class, '[QU_4042] The payload carries no signature; the job was not decoded.', []];
        yield 'SignatureMismatchException::invalid' => [static fn(): QueueException => SignatureMismatchException::invalid(), QuCode::SignatureMismatch, Runtime::class, '[QU_4042] The signature of the payload does not match the key; the job was not decoded.', []];
        yield 'WeakSigningKeyException::belowMinimum' => [static fn(): QueueException => WeakSigningKeyException::belowMinimum(length: 9, minimum: 32), QuCode::WeakSigningKey, Configuration::class, '[QU_4043] The signing key holds fewer than 32 bytes.', ['length' => 9, 'minimum' => 32]];
    }

    /**
     * @param \Closure(): QueueException $build
     * @param class-string $family
     * @param array<string, mixed> $data
     */
    #[Test]
    #[DataProvider('constructors')]
    public function eachNamedConstructorCarriesItsCodeFamilyMessageAndData(\Closure $build, QuCode $code, string $family, string $message, array $data): void
    {
        $exception = $build();

        self::assertInstanceOf($family, $exception);
        self::assertSame($code, $exception->errorCode);
        self::assertSame($code->value, $exception->getCode());
        self::assertSame($message, $exception->getMessage());

        foreach ($data as $property => $value) {
            self::assertSame($value, (new ReflectionProperty($exception, $property))->getValue($exception), $property);
        }
    }

    #[Test]
    public function aCauseIsChainedNotRepeated(): void
    {
        $cause = new \RuntimeException('READONLY You can\'t write against a read only replica.');

        foreach ([
            PushFailedException::onQueue('mail', $cause),
            PopFailedException::onQueue('mail', $cause),
            AcknowledgeFailedException::forJob('j-1', $cause),
            OperationFailedException::onQueue('flush', 'mail', $cause),
            PermanentFailureException::ofJob('j-1', $cause),
            EncodeFailedException::ofJob('j-1', $cause),
            DecodeFailedException::fieldInvalid($cause),
            DecodeFailedException::notJson($cause),
            DecodeFailedException::unserializeRejected($cause),
        ] as $exception) {
            self::assertSame($cause, $exception->getPrevious());
            self::assertStringNotContainsString('READONLY', $exception->getMessage());
        }

        self::assertNull(DecodeFailedException::unserializeRejected()->getPrevious());
    }

    #[Test]
    public function whatRedisReportedStaysOutOfTheMessage(): void
    {
        foreach ([
            TransactionFailedException::aborted('push', 'mail', 'EXECABORT Transaction discarded'),
            ScriptFailedException::errorReply('move', 'mail', 'EXECABORT Transaction discarded'),
        ] as $exception) {
            self::assertSame('EXECABORT Transaction discarded', $exception->redisError);
            self::assertStringNotContainsString('EXECABORT', $exception->getMessage());
        }
    }

    #[Group('fail-closed')]
    #[Test]
    public function aQueueNameCannotForgeALogLine(): void
    {
        $message = PushFailedException::onQueue("mail\n[CRITICAL] forged", new \RuntimeException())->getMessage();

        self::assertStringNotContainsString("\n", $message);
    }

    #[Test]
    public function theCodeTableNamesItsPrefixAndBlock(): void
    {
        self::assertSame('QU', QuCode::prefix());
        self::assertSame([4000, 4099], [QuCode::block()->first, QuCode::block()->last]);
    }
}
