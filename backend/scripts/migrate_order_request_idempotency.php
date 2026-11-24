<?php
/** Add customer-scoped order idempotency and request fingerprints. Safe to rerun. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../config/database.php';

$pdo = db();
$columnExists = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME="orders" AND COLUMN_NAME=:name');
$columnExists->execute(['name' => 'customer_id']);
if ((int) $columnExists->fetchColumn() === 0) throw new RuntimeException('orders.customer_id is missing; apply the customer and order migrations first.');
$columnExists->execute(['name' => 'request_key']);
if ((int) $columnExists->fetchColumn() === 0) throw new RuntimeException('orders.request_key is missing; apply migration 004 first.');

$columnExists->execute(['name' => 'request_fingerprint']);
if ((int) $columnExists->fetchColumn() === 0) {
    $pdo->exec('ALTER TABLE orders ADD COLUMN request_fingerprint CHAR(64) NULL AFTER request_key');
}

// The existing global unique index already prevents duplicate non-NULL keys; never delete history to repair one.
$duplicate = $pdo->query('SELECT customer_id,request_key FROM orders WHERE request_key IS NOT NULL GROUP BY customer_id,request_key HAVING COUNT(*)>1 LIMIT 1')->fetch();
if ($duplicate) throw new RuntimeException('Duplicate customer/request-key rows exist. Resolve them manually before changing unique indexes; no records were modified.');

$indexRows = $pdo->query('SELECT INDEX_NAME,NON_UNIQUE,SEQ_IN_INDEX,COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME="orders" ORDER BY INDEX_NAME,SEQ_IN_INDEX')->fetchAll();
$indexes = [];
foreach ($indexRows as $row) {
    $name = (string) $row['INDEX_NAME'];
    $indexes[$name]['unique'] = (int) $row['NON_UNIQUE'] === 0;
    $indexes[$name]['columns'][] = (string) $row['COLUMN_NAME'];
}
$hasCustomerScopedUnique = false;
foreach ($indexes as $index) {
    if ($index['unique'] && $index['columns'] === ['customer_id', 'request_key']) $hasCustomerScopedUnique = true;
}
if (!$hasCustomerScopedUnique) {
    if (isset($indexes['uq_orders_customer_request_key'])) {
        $pdo->exec('ALTER TABLE orders DROP INDEX uq_orders_customer_request_key');
    }
    $pdo->exec('ALTER TABLE orders ADD UNIQUE KEY uq_orders_customer_request_key (customer_id,request_key)');
}

// Drop only global unique indexes made solely from request_key; retain unrelated/other indexes.
foreach ($indexes as $name => $index) {
    if ($index['unique'] && $index['columns'] === ['request_key']) {
        $quoted = '`' . str_replace('`', '``', $name) . '`';
        $pdo->exec('ALTER TABLE orders DROP INDEX ' . $quoted);
    }
}

fwrite(STDOUT, "Order request idempotency is customer-scoped. Historical orders were preserved; rows without fingerprints remain unverifiable and will not be treated as successful retries.\n");
