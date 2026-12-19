<?php

declare(strict_types=1);

use KaririCode\Contract\Context\ContextStorage;
use KaririCode\Queue\Contract\ContextPropagator;
use KaririCode\Queue\Core\{JobQueue, JobEnvelope};
use KaririCode\Queue\Core\Driver\MemoryDriver;
use KaririCode\Queue\Core\Worker\{FiberQueueWorker, JobFibers, FiberContext};
use KaririCode\Queue\ValueObject\{QueueConfiguration, QueueTelemetry};

require_once __DIR__ . '/bench-queue-common.php';

final readonly class IdentityProbe
{
    public function __construct(public array $headers) {}
}

final class ProbeStorage implements ContextStorage, ContextPropagator
{
    private WeakMap $map;
    public int $clears = 0;

    public function __construct(private bool $fiberLocal)
    {
        $this->map = new WeakMap();
    }

    private function key(): object
    {
        return $this->fiberLocal ? (Fiber::getCurrent() ?? $this) : $this;
    }

    public function store(string $type, object $value): void
    {
        $this->map[$this->key()] ??= [];
        $this->map[$this->key()][$type] = $value;
    }

    public function find(string $type): ?object
    {
        return $this->map[$this->key()][$type] ?? null;
    }

    public function clear(): void
    {
        unset($this->map[$this->key()]);
        ++$this->clears;
    }

    public function capture(): array
    {
        return $this->find(IdentityProbe::class)?->headers ?? [];
    }

    public function restore(array $headers): void
    {
        check(isset($headers['tenant_id'], $headers['correlation_id']), 'missing identity');
        $this->store(IdentityProbe::class, new IdentityProbe($headers));
    }
}

function identityOf(int $i): array
{
    return ['tenant_id' => ($i % 2 ? 'B' : 'A'), 'correlation_id' => "trace-$i"];
}

function contextTrial(bool $local): array
{
    $store = $local ? new FiberContext() : new ProbeStorage(false);
    $cfg = new QueueConfiguration(workerConcurrency: 200, multiTenant: $local);
    $q = new JobQueue(new MemoryDriver(), $cfg, new QueueTelemetry(propagator: $store, context: $store));
    $fibers = new JobFibers();
    $worker = new FiberQueueWorker($q, $cfg, jobFibers: $fibers);
    for ($i = 0; $i < 200; ++$i) {
        $store->restore(identityOf($i));
        $q->dispatch(new Probe($i));
    }
    $store->clear();
    $counts = $mismatch = $cross = $missing = $wrongTenant = [];
    $high = $checks = 0;
    $live = $witness = [];
    handler($q, function (int $i, JobEnvelope $e) use ($worker, $store, $fibers, &$mismatch, &$cross,
        &$missing, &$wrongTenant, &$counts, &$high, &$checks, &$live, &$witness) {
        $live[] = Fiber::getCurrent();
        $marker = new IdentityProbe(identityOf($i));
        $store->store(IdentityProbe::class, $marker);
        $witness[] = WeakReference::create($marker);
        $high = max($high, $worker->activeFiberCount);
        $expected = identityOf($i);
        check($e->context === $expected, 'wrong capture');
        for ($k = 0; $k < 4; ++$k) {
            if ($k > 0) {
                $fibers->cooperate(); // calls Fiber::suspend with the worker's token
            }
            ++$checks;
            if ($store instanceof FiberContext) {
                check($store->find(IdentityProbe::class) === $marker, "wrong typed context");
            }
            $current = $store->capture();
            if ($current !== $expected) {
                $mismatch[$i] = true;
                if (!$current) {
                    $missing[$i] = true;
                } else {
                    $cross[$i] = true;
                    if ($current['tenant_id'] !== $expected['tenant_id']) {
                        $wrongTenant[$i] = true;
                    }
                }
            }
        }
        $counts[$i] = ($counts[$i] ?? 0) + 1;
    });
    $start = hrtime(true);
    $worker->run(200);
    $elapsed = ms($start);
    $clears = count(array_filter($witness, static fn($ref) => $ref->get() === null));
    check(count($live) === 200, 'hold fibers until explicit cleanup is verified');
    check($high === 200 && $checks === 800 && $worker->failedCount === 0 && $clears === 200
        && $worker->processedCount === 200 && $store->capture() === [], 'isolation coverage');
    // Assert outside processEnvelope: the worker converts handler exceptions into failed jobs.
    if ($local) {
        assert($mismatch === [], 'cross-fiber mismatch');
        check(!$mismatch, 'cross-fiber mismatch');
    } else {
        check(count($wrongTenant) > 0, 'negative control was insensitive');
    }
    return ledger($counts, 200) + peaks() + ['timeMs' => $elapsed, 'concurrent' => $high,
        'checks' => $checks, 'mismatchJobs' => count($mismatch), 'foreignJobs' => count($cross),
        'otherTenant' => count($wrongTenant), 'emptyJobs' => count($missing), 'clears' => $clears];
}

function rawSuspendProbe(): array
{
    $q = new JobQueue(new MemoryDriver());
    $q->dispatch(new Probe(0));
    handler($q, static fn() => Fiber::suspend());
    $worker = new FiberQueueWorker($q);
    $worker->run(1);
    return ['failed' => $worker->failedCount, 'dlq' => $q->status()->failed,
        'reason' => $q->driver->failed('default')[0]->failReason ?? null];
}
