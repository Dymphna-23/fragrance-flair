-- Acceptance timestamps are UTC and remain NULL for historical orders whose time cannot be proven.
-- Apply through migrate_order_quote_expiry.php; the runner checks the column first so it is rerunnable.
ALTER TABLE orders ADD COLUMN quote_accepted_at_utc DATETIME NULL AFTER request_fingerprint;
