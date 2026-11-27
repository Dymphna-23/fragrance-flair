<?php
/** Add a UTC accepted-quote timestamp without inventing values for historical orders. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../config/database.php';

$pdo = db();
$column = $pdo->prepare('SELECT IS_NULLABLE,DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=:table_name AND COLUMN_NAME=:column_name LIMIT 1');
$column->execute(['table_name' => 'orders', 'column_name' => 'request_fingerprint']);
if (!$column->fetch()) throw new RuntimeException('Apply checkout and order migrations before quotation expiry.');

$column->execute(['table_name' => 'orders', 'column_name' => 'quote_accepted_at_utc']);
$existing = $column->fetch();
if (!$existing) {
    $sql = trim((string) file_get_contents(__DIR__ . '/../schema/006_quote_expiry.sql'));
    $pdo->exec($sql);
} elseif (strtoupper((string) $existing['DATA_TYPE']) !== 'DATETIME' || strtoupper((string) $existing['IS_NULLABLE']) !== 'YES') {
    throw new RuntimeException('orders.quote_accepted_at_utc exists with an unexpected definition; inspect it before continuing.');
}

fwrite(STDOUT, "Quotation expiry schema is ready. Existing timestamps were not backfilled.\n");
