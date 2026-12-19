#!/usr/bin/env php
<?php

declare(strict_types=1);

use KaririCode\Queue\Contract\Inbox;
use KaririCode\Queue\ValueObject\InboxKey;

require_once __DIR__ . '/bench-queue-common.php';

// The transaction belongs to this adapter. In an ORM application inject the
// same connection into the repository that performs the effect.
final readonly class SqlInbox implements Inbox
{
    public function __construct(private PDO $db) {}

    public function once(InboxKey $key, Closure $effect): bool
    {
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare('INSERT INTO inbox(tenant_id,consumer,operation,business_id)
                VALUES(?,?,?,?) ON CONFLICT(tenant_id,consumer,operation,business_id) DO NOTHING');
            $stmt->execute([$key->tenantId, $key->consumer, $key->operation, $key->businessId]);
            $new = $stmt->rowCount() === 1;
            if ($new) {
                $effect();
            }
            $this->db->commit();
            return $new;
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME']) !== __FILE__) {
    return;
}

$db = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE inbox(tenant_id TEXT NOT NULL, consumer TEXT NOT NULL,
    operation TEXT NOT NULL, business_id TEXT NOT NULL,
    PRIMARY KEY(tenant_id, consumer, operation, business_id))');
$db->exec('CREATE TABLE ledger(tenant_id TEXT NOT NULL, amount INTEGER NOT NULL)');
$inbox = new SqlInbox($db);
$key = new InboxKey('a', 'billing', 'capture', 'pay-42');
$write = static function () use ($db): void {
    $db->exec("INSERT INTO ledger VALUES ('a', 100)");
};
try {
    $inbox->once($key, static function () use ($write): void {
        $write();
        throw new RuntimeException('rollback');
    });
    throw new LogicException('missing rollback');
} catch (RuntimeException $e) {
    check($e->getMessage() === 'rollback', 'unexpected error');
}
check((int) $db->query('SELECT count(*) FROM inbox')->fetchColumn() === 0, 'receipt leaked');
check($inbox->once($key, $write), 'retry after rollback');
check(!$inbox->once($key, $write), 'duplicate effect');
check($inbox->once(new InboxKey('b', 'billing', 'capture', 'pay-42'), static function () use ($db): void {
    $db->exec("INSERT INTO ledger VALUES ('b', 100)");
}), 'tenant collision');
check((int) $db->query('SELECT sum(amount) FROM ledger')->fetchColumn() === 200, 'ledger mismatch');
echo "PASS rollback, retry, duplicate suppression and separate tenants\n";
