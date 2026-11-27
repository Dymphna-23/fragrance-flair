-- Manual review metadata and append-only staff decisions for exceptional product payments.
-- Apply with migrate_manual_payment_review.php, which adds missing columns safely.
ALTER TABLE orders
    ADD COLUMN payment_review_status ENUM('not_required','pending','approved','refund_required','refund_completed') NOT NULL DEFAULT 'not_required',
    ADD COLUMN payment_review_reason VARCHAR(255) NULL,
    ADD COLUMN payment_review_opened_at DATETIME NULL,
    ADD COLUMN payment_review_decided_by BIGINT UNSIGNED NULL,
    ADD COLUMN payment_review_decided_at DATETIME NULL,
    ADD COLUMN payment_review_notes TEXT NULL,
    ADD COLUMN refund_status ENUM('not_required','required','completed_verified') NOT NULL DEFAULT 'not_required',
    ADD COLUMN refund_reference VARCHAR(100) NULL,
    ADD COLUMN refund_verified_by BIGINT UNSIGNED NULL,
    ADD COLUMN refund_verified_at DATETIME NULL,
    ADD COLUMN refund_verification_notes TEXT NULL,
    ADD KEY idx_orders_payment_review (payment_review_status, payment_review_opened_at),
    ADD CONSTRAINT fk_orders_payment_review_decider FOREIGN KEY (payment_review_decided_by) REFERENCES admin_users(id) ON UPDATE CASCADE ON DELETE SET NULL,
    ADD CONSTRAINT fk_orders_refund_verifier FOREIGN KEY (refund_verified_by) REFERENCES admin_users(id) ON UPDATE CASCADE ON DELETE SET NULL;

CREATE TABLE IF NOT EXISTS order_payment_review_audit (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
