-- Phase 2 Paystack test-mode payment records. Apply with migrate_paystack_product_payments.php.
-- The runner introspects each column/index so it is safe to rerun and preserves order history.
CREATE TABLE IF NOT EXISTS payment_transactions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id BIGINT UNSIGNED NOT NULL,
    customer_id BIGINT UNSIGNED NOT NULL,
    payment_type ENUM('product','delivery') NOT NULL DEFAULT 'product',
    provider VARCHAR(32) NOT NULL DEFAULT 'paystack',
    mode ENUM('test','live') NOT NULL DEFAULT 'test',
    reference VARCHAR(100) NOT NULL,
    amount_kobo BIGINT UNSIGNED NOT NULL,
    currency CHAR(3) NOT NULL DEFAULT 'NGN',
    status VARCHAR(24) NOT NULL DEFAULT 'pending',
    provider_transaction_id VARCHAR(32) NULL,
    authorization_url VARCHAR(500) NULL,
    failure_reason VARCHAR(255) NULL,
    verified_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_payment_transactions_reference (reference),
    UNIQUE KEY uq_payment_transactions_provider_id (provider, provider_transaction_id),
    KEY idx_payment_transactions_order_type_date (order_id, payment_type, created_at),
    KEY idx_payment_transactions_customer_date (customer_id, created_at),
    KEY idx_payment_transactions_status_date (status, created_at),
    KEY idx_payment_transactions_analytics (payment_type, provider, mode, status, verified_at, order_id),
    CONSTRAINT fk_payment_transactions_order FOREIGN KEY (order_id) REFERENCES orders(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_payment_transactions_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
