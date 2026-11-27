<?php
/** Add delivery-transfer confirmation history without changing product payments. Safe to rerun. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../config/database.php';

$pdo = db();
$configuredDatabase = (string) ff_config()['database']['name'];
$connectedDatabase = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
if ($configuredDatabase === '' || $connectedDatabase !== $configuredDatabase) {
    throw new RuntimeException('The connected database does not match the configured Fragrance Flair database. No migration was run.');
}
$columnExists = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=:table_name AND COLUMN_NAME=:column_name');
foreach (['delivery_fee', 'delivery_payment_status', 'order_status'] as $column) {
    $columnExists->execute(['table_name' => 'orders', 'column_name' => $column]);
    if (!(int) $columnExists->fetchColumn()) throw new RuntimeException("orders.$column is missing; apply the order and payment migrations first.");
}
$existingStatuses = $pdo->query('SELECT DISTINCT delivery_payment_status FROM orders')->fetchAll(PDO::FETCH_COLUMN);
$knownStatuses = ['not_confirmed','awaiting_transfer','pending','paid','failed','refunded'];
foreach ($existingStatuses as $status) {
    if (!in_array($status, $knownStatuses, true)) throw new RuntimeException('An unknown delivery-payment state exists; inspect it before retrying the migration.');
}

// This only extends the existing enum. Existing statuses and order/payment rows are retained.
$pdo->exec("ALTER TABLE orders MODIFY delivery_payment_status ENUM('not_confirmed','awaiting_transfer','pending','paid','failed','refunded') NOT NULL DEFAULT 'not_confirmed'");
$pdo->exec("UPDATE orders SET delivery_payment_status='not_confirmed' WHERE delivery_fee IS NULL AND delivery_payment_status IN ('pending','awaiting_transfer')");
$pdo->exec("UPDATE orders SET delivery_payment_status='awaiting_transfer' WHERE delivery_fee IS NOT NULL AND delivery_payment_status IN ('not_confirmed','pending')");

// The SQL migration file contains the matching DDL for manual application; IF NOT EXISTS makes this rerunnable.
$pdo->exec("CREATE TABLE IF NOT EXISTS order_delivery_payment_confirmations (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id BIGINT UNSIGNED NOT NULL,
    amount DECIMAL(12,2) NOT NULL,
    currency CHAR(3) NOT NULL DEFAULT 'NGN',
    confirmed_by BIGINT UNSIGNED NULL,
    confirmed_at_utc DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_order_delivery_payment_confirmation_order (order_id),
    KEY idx_delivery_payment_confirmation_staff_date (confirmed_by, confirmed_at_utc),
    CONSTRAINT fk_delivery_payment_confirmation_order FOREIGN KEY (order_id) REFERENCES orders(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_delivery_payment_confirmation_staff FOREIGN KEY (confirmed_by) REFERENCES admin_users(id) ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$confirmationColumns = $pdo->query('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME="order_delivery_payment_confirmations"')->fetchAll(PDO::FETCH_COLUMN);
foreach (['id','order_id','amount','currency','confirmed_by','confirmed_at_utc'] as $required) {
    if (!in_array($required, $confirmationColumns, true)) throw new RuntimeException('The delivery confirmation table is incomplete; inspect it before retrying the migration.');
}
$confirmationIndexes = $pdo->query('SELECT INDEX_NAME,SEQ_IN_INDEX,COLUMN_NAME,NON_UNIQUE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME="order_delivery_payment_confirmations" ORDER BY INDEX_NAME,SEQ_IN_INDEX')->fetchAll();
$uniqueOrderIndex = array_values(array_filter($confirmationIndexes, static fn(array $index): bool => $index['INDEX_NAME'] === 'uq_order_delivery_payment_confirmation_order'));
if (count($uniqueOrderIndex) !== 1 || $uniqueOrderIndex[0]['COLUMN_NAME'] !== 'order_id' || (int) $uniqueOrderIndex[0]['NON_UNIQUE'] !== 0) {
    throw new RuntimeException('Delivery confirmation uniqueness is incomplete; inspect the table before retrying the migration.');
}
$foreignKeys = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME="order_delivery_payment_confirmations" AND CONSTRAINT_TYPE="FOREIGN KEY" AND CONSTRAINT_NAME=:constraint_name');
foreach (['fk_delivery_payment_confirmation_order','fk_delivery_payment_confirmation_staff'] as $name) {
    $foreignKeys->execute(['constraint_name' => $name]);
    if (!(int) $foreignKeys->fetchColumn()) throw new RuntimeException('Delivery confirmation history is missing a required foreign key; inspect the table before retrying the migration.');
}

fwrite(STDOUT, "Delivery-payment confirmation schema is ready. Existing orders and payment transactions were preserved.\n");
