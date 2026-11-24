<?php
/** Prepare nullable final totals and idempotent quotation requests. Safe to rerun. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../config/database.php';

$pdo = db();
$columns = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME="orders" AND COLUMN_NAME=:column_name');
$columns->execute(['column_name' => 'request_key']);
if ((int) $columns->fetchColumn() === 0) $pdo->exec('ALTER TABLE orders ADD COLUMN request_key CHAR(36) NULL AFTER order_number');

$indexes = $pdo->prepare('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME="orders" AND INDEX_NAME="uq_orders_request_key"');
$indexes->execute();
if ((int) $indexes->fetchColumn() === 0) $pdo->exec('ALTER TABLE orders ADD UNIQUE KEY uq_orders_request_key (request_key)');

// Preserve existing totals, while allowing NULL to mean delivery and final total are pending.
$pdo->exec("ALTER TABLE orders MODIFY delivery_fee DECIMAL(12,2) NULL DEFAULT NULL, MODIFY total_amount DECIMAL(12,2) NULL DEFAULT NULL, MODIFY order_status ENUM('quote_requested','pending_payment','confirmed','processing','shipped','delivered','cancelled') NOT NULL DEFAULT 'quote_requested'");
fwrite(STDOUT, "Order quotation requests are ready. Existing totals were preserved; new delivery fees and totals may be NULL until quoted.\n");
