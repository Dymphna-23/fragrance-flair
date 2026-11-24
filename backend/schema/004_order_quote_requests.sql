-- Keep the final delivery fee and amount unknown until staff send a delivery quote.
ALTER TABLE orders
    MODIFY delivery_fee DECIMAL(12,2) NULL DEFAULT NULL,
    MODIFY total_amount DECIMAL(12,2) NULL DEFAULT NULL,
    MODIFY order_status ENUM('quote_requested','pending_payment','confirmed','processing','shipped','delivered','cancelled') NOT NULL DEFAULT 'quote_requested',
    ADD COLUMN request_key CHAR(36) NULL AFTER order_number,
    ADD UNIQUE KEY uq_orders_request_key (request_key);
