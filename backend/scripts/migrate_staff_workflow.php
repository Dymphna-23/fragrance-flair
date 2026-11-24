<?php
/** Add order assignment and enquiry response tracking. Safe to rerun after partial deployment. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../config/database.php';

$pdo = db();
$columns = [
    'admin_users' => [
        'session_version' => 'ALTER TABLE admin_users ADD COLUMN session_version INT UNSIGNED NOT NULL DEFAULT 0',
    ],
    'orders' => [
        'assigned_to' => 'ALTER TABLE orders ADD COLUMN assigned_to BIGINT UNSIGNED NULL',
        'assigned_by' => 'ALTER TABLE orders ADD COLUMN assigned_by BIGINT UNSIGNED NULL',
        'assigned_at' => 'ALTER TABLE orders ADD COLUMN assigned_at DATETIME NULL',
    ],
    'inquiries' => [
        'assigned_by' => 'ALTER TABLE inquiries ADD COLUMN assigned_by BIGINT UNSIGNED NULL',
        'assigned_at' => 'ALTER TABLE inquiries ADD COLUMN assigned_at DATETIME NULL',
        'last_responded_at' => 'ALTER TABLE inquiries ADD COLUMN last_responded_at DATETIME NULL',
        'updated_at' => 'ALTER TABLE inquiries ADD COLUMN updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
    ],
];
$columnExists = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=:table_name AND COLUMN_NAME=:column_name');
foreach ($columns as $table => $definitions) {
    foreach ($definitions as $column => $ddl) {
        $columnExists->execute(['table_name' => $table, 'column_name' => $column]);
        if ((int) $columnExists->fetchColumn() === 0) $pdo->exec($ddl);
    }
}

$indexExists = $pdo->prepare('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=:table_name AND INDEX_NAME=:index_name');
foreach ([['orders','idx_orders_assignee_status','ALTER TABLE orders ADD KEY idx_orders_assignee_status (assigned_to, order_status, created_at)'], ['inquiries','idx_inquiries_assignee_status','ALTER TABLE inquiries ADD KEY idx_inquiries_assignee_status (assigned_to, status, received_at)']] as [$table,$index,$ddl]) {
    $indexExists->execute(['table_name' => $table, 'index_name' => $index]);
    if ((int) $indexExists->fetchColumn() === 0) $pdo->exec($ddl);
}

$constraintExists = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME=:table_name AND CONSTRAINT_NAME=:constraint_name');
foreach ([
    ['orders','fk_orders_assigned_to','ALTER TABLE orders ADD CONSTRAINT fk_orders_assigned_to FOREIGN KEY (assigned_to) REFERENCES admin_users(id) ON UPDATE CASCADE ON DELETE SET NULL'],
    ['orders','fk_orders_assigned_by','ALTER TABLE orders ADD CONSTRAINT fk_orders_assigned_by FOREIGN KEY (assigned_by) REFERENCES admin_users(id) ON UPDATE CASCADE ON DELETE SET NULL'],
    ['inquiries','fk_inquiries_assigned_by','ALTER TABLE inquiries ADD CONSTRAINT fk_inquiries_assigned_by FOREIGN KEY (assigned_by) REFERENCES admin_users(id) ON UPDATE CASCADE ON DELETE SET NULL'],
] as [$table,$constraint,$ddl]) {
    $constraintExists->execute(['table_name' => $table, 'constraint_name' => $constraint]);
    if ((int) $constraintExists->fetchColumn() === 0) $pdo->exec($ddl);
}

$pdo->exec("CREATE TABLE IF NOT EXISTS inquiry_responses (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    inquiry_id BIGINT UNSIGNED NOT NULL,
    admin_user_id BIGINT UNSIGNED NULL,
    response_message TEXT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_inquiry_responses_inquiry_date (inquiry_id, created_at),
    KEY idx_inquiry_responses_staff_date (admin_user_id, created_at),
    CONSTRAINT fk_inquiry_responses_inquiry FOREIGN KEY (inquiry_id) REFERENCES inquiries(id) ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_inquiry_responses_admin FOREIGN KEY (admin_user_id) REFERENCES admin_users(id) ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
fwrite(STDOUT, "Staff order assignment and enquiry response tracking are ready.\n");
