-- Keep delivery bank-transfer status independent from product payment.
-- The equivalent PHP runner introspects the required columns and is safe to rerun.
ALTER TABLE orders
    MODIFY delivery_payment_status ENUM('not_confirmed','awaiting_transfer','pending','paid','failed','refunded') NOT NULL DEFAULT 'not_confirmed';

-- Earlier pending/not_confirmed delivery records with a saved fee now await manual receipt confirmation.
-- Order status is deliberately not used to infer whether the transfer was paid.
UPDATE orders
SET delivery_payment_status = 'not_confirmed'
WHERE delivery_fee IS NULL
  AND delivery_payment_status IN ('pending','awaiting_transfer');

UPDATE orders
SET delivery_payment_status = 'awaiting_transfer'
WHERE delivery_fee IS NOT NULL
  AND delivery_payment_status IN ('not_confirmed','pending');

-- One immutable confirmation snapshot per order prevents duplicate receipt confirmations.
CREATE TABLE IF NOT EXISTS order_delivery_payment_confirmations (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
