<?php
/** Add manual payment-review state and immutable decision history. Safe to rerun. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../config/database.php';
$pdo = db();
$columnExists = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=:table_name AND COLUMN_NAME=:column_name');
$indexExists = $pdo->prepare('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=:table_name AND INDEX_NAME=:index_name');
$foreignExists = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME=:table_name AND CONSTRAINT_NAME=:constraint_name AND CONSTRAINT_TYPE="FOREIGN KEY"');

$columns = [
    'payment_review_status' => "ENUM('not_required','pending','approved','refund_required','refund_completed') NOT NULL DEFAULT 'not_required'",
    'payment_review_reason' => 'VARCHAR(255) NULL',
    'payment_review_opened_at' => 'DATETIME NULL',
    'payment_review_decided_by' => 'BIGINT UNSIGNED NULL',
    'payment_review_decided_at' => 'DATETIME NULL',
    'payment_review_notes' => 'TEXT NULL',
    'refund_status' => "ENUM('not_required','required','completed_verified') NOT NULL DEFAULT 'not_required'",
    'refund_reference' => 'VARCHAR(100) NULL',
    'refund_verified_by' => 'BIGINT UNSIGNED NULL',
    'refund_verified_at' => 'DATETIME NULL',
    'refund_verification_notes' => 'TEXT NULL',
];
foreach ($columns as $name => $definition) {
    $columnExists->execute(['table_name' => 'orders', 'column_name' => $name]);
    if (!(int) $columnExists->fetchColumn()) $pdo->exec("ALTER TABLE orders ADD COLUMN `$name` $definition");
}
$indexExists->execute(['table_name' => 'orders', 'index_name' => 'idx_orders_payment_review']);
if (!(int) $indexExists->fetchColumn()) $pdo->exec('ALTER TABLE orders ADD KEY idx_orders_payment_review (payment_review_status, payment_review_opened_at)');
foreach ([
    'fk_orders_payment_review_decider' => 'payment_review_decided_by',
    'fk_orders_refund_verifier' => 'refund_verified_by',
] as $name => $column) {
    $foreignExists->execute(['table_name' => 'orders', 'constraint_name' => $name]);
    if (!(int) $foreignExists->fetchColumn()) $pdo->exec("ALTER TABLE orders ADD CONSTRAINT `$name` FOREIGN KEY (`$column`) REFERENCES admin_users(id) ON UPDATE CASCADE ON DELETE SET NULL");
}

$pdo->exec("CREATE TABLE IF NOT EXISTS order_payment_review_audit (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id BIGINT UNSIGNED NOT NULL,
    staff_user_id BIGINT UNSIGNED NULL,
    action ENUM('opened','approved','refund_required','refund_verified') NOT NULL,
    previous_status ENUM('not_required','pending','approved','refund_required','refund_completed') NOT NULL,
    new_status ENUM('not_required','pending','approved','refund_required','refund_completed') NOT NULL,
    notes TEXT NULL,
    refund_reference VARCHAR(100) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_payment_review_audit_order_date (order_id, created_at),
    KEY idx_payment_review_audit_staff_date (staff_user_id, created_at),
    CONSTRAINT fk_payment_review_audit_order FOREIGN KEY (order_id) REFERENCES orders(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_payment_review_audit_staff FOREIGN KEY (staff_user_id) REFERENCES admin_users(id) ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
fwrite(STDOUT, "Manual payment-review schema is ready. No existing orders or payment rows were changed.\n");
