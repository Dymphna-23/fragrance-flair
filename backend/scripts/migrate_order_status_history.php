<?php
/** Add append-only order status history. Safe to rerun; no existing orders are altered. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../config/database.php';

$pdo = db();
$configuredDatabase = (string) ff_config()['database']['name'];
$connectedDatabase = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
if ($configuredDatabase === '' || $connectedDatabase !== $configuredDatabase) {
    throw new RuntimeException('The connected database does not match the configured Fragrance Flair database. No migration was run.');
}
$tableExists = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=:table_name');
foreach (['orders', 'admin_users'] as $table) {
    $tableExists->execute(['table_name' => $table]);
    if (!(int) $tableExists->fetchColumn()) throw new RuntimeException("Required table $table is missing.");
}
$statusColumn = $pdo->prepare('SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME="orders" AND COLUMN_NAME="order_status"');
$statusColumn->execute();
$statusType = (string) $statusColumn->fetchColumn();
foreach (['quote_requested','pending_payment','confirmed','processing','shipped','delivered','cancelled'] as $status) {
    if (!str_contains($statusType, "'" . $status . "'")) {
        throw new RuntimeException('The orders status enum is not current. Apply migration 004 before this migration.');
    }
}

// New history table only. Existing orders and their current statuses are deliberately untouched.
$pdo->exec("CREATE TABLE IF NOT EXISTS order_status_history (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id BIGINT UNSIGNED NOT NULL,
    actor_user_id BIGINT UNSIGNED NULL,
    previous_status ENUM('quote_requested','pending_payment','confirmed','processing','shipped','delivered','cancelled') NOT NULL,
    new_status ENUM('quote_requested','pending_payment','confirmed','processing','shipped','delivered','cancelled') NOT NULL,
    reason VARCHAR(500) NULL,
    created_at_utc DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_order_status_history_order_date (order_id, created_at_utc, id),
    KEY idx_order_status_history_actor_date (actor_user_id, created_at_utc),
    CONSTRAINT fk_order_status_history_order FOREIGN KEY (order_id) REFERENCES orders(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_order_status_history_actor FOREIGN KEY (actor_user_id) REFERENCES admin_users(id) ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$columnNames = $pdo->query('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME="order_status_history"')->fetchAll(PDO::FETCH_COLUMN);
$requiredColumns = ['id','order_id','actor_user_id','previous_status','new_status','reason','created_at_utc'];
if (array_diff($requiredColumns, $columnNames)) throw new RuntimeException('The order_status_history table is incomplete; inspect it before retrying.');
fwrite(STDOUT, "Order status history is ready. Existing orders were preserved; no historical transitions were invented.\n");
