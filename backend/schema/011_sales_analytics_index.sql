-- Supports date-filtered verified product-payment analytics without changing payment data.
-- The rerunnable PHP runner checks the exact index definition before applying this index.
ALTER TABLE payment_transactions
    ADD INDEX idx_payment_transactions_analytics (payment_type, provider, mode, status, verified_at, order_id);
