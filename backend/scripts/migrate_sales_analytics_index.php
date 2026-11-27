<?php
/** Add the read-optimized verified-payment analytics index; safe to rerun. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../config/database.php';

$pdo = db();
$configuredDatabase = (string) ff_config()['database']['name'];
$connectedDatabase = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
if ($configuredDatabase === '' || $connectedDatabase !== $configuredDatabase) {
    throw new RuntimeException('Connected database does not match configured Fragrance Flair database; no migration was run.');
}
$table = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=:table_name');
$table->execute(['table_name' => 'payment_transactions']);
if (!(int) $table->fetchColumn()) throw new RuntimeException('payment_transactions is missing; apply migration 005 first.');
$requiredColumns = ['payment_type','provider','mode','status','verified_at','order_id'];
$columnsQuery = $pdo->query('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME="payment_transactions"')->fetchAll(PDO::FETCH_COLUMN);
if (array_diff($requiredColumns, $columnsQuery)) throw new RuntimeException('payment_transactions is incomplete; no migration was run.');
$indexQuery = $pdo->query('SELECT SEQ_IN_INDEX,COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME="payment_transactions" AND INDEX_NAME="idx_payment_transactions_analytics" ORDER BY SEQ_IN_INDEX');
$existing = $indexQuery->fetchAll(PDO::FETCH_COLUMN, 1);
if ($existing && $existing !== $requiredColumns) throw new RuntimeException('An analytics index with a different definition already exists; inspect it manually.');
if (!$existing) $pdo->exec('ALTER TABLE payment_transactions ADD INDEX idx_payment_transactions_analytics (payment_type, provider, mode, status, verified_at, order_id)');
$verified = $pdo->query('SELECT SEQ_IN_INDEX,COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME="payment_transactions" AND INDEX_NAME="idx_payment_transactions_analytics" ORDER BY SEQ_IN_INDEX')->fetchAll(PDO::FETCH_COLUMN, 1);
if ($verified !== $requiredColumns) throw new RuntimeException('Analytics index verification failed.');
fwrite(STDOUT, "Sales analytics index is ready. No payment or order records were modified.\n");
