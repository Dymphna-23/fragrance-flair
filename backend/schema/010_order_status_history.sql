-- Order transition audit history. This only adds a new table and never rewrites order records.
-- Apply with backend/scripts/migrate_order_status_history.php after migration 004.
CREATE TABLE IF NOT EXISTS order_status_history (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
