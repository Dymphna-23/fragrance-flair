-- Order ownership and response history for staff assignment and performance tracking.
ALTER TABLE admin_users ADD COLUMN session_version INT UNSIGNED NOT NULL DEFAULT 0;

ALTER TABLE orders
    ADD COLUMN assigned_to BIGINT UNSIGNED NULL,
    ADD COLUMN assigned_by BIGINT UNSIGNED NULL,
    ADD COLUMN assigned_at DATETIME NULL,
    ADD KEY idx_orders_assignee_status (assigned_to, order_status, created_at),
    ADD CONSTRAINT fk_orders_assigned_to FOREIGN KEY (assigned_to) REFERENCES admin_users(id) ON UPDATE CASCADE ON DELETE SET NULL,
    ADD CONSTRAINT fk_orders_assigned_by FOREIGN KEY (assigned_by) REFERENCES admin_users(id) ON UPDATE CASCADE ON DELETE SET NULL;

ALTER TABLE inquiries
    ADD COLUMN assigned_by BIGINT UNSIGNED NULL,
    ADD COLUMN assigned_at DATETIME NULL,
    ADD COLUMN last_responded_at DATETIME NULL,
    ADD COLUMN updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    ADD KEY idx_inquiries_assignee_status (assigned_to, status, received_at),
    ADD CONSTRAINT fk_inquiries_assigned_by FOREIGN KEY (assigned_by) REFERENCES admin_users(id) ON UPDATE CASCADE ON DELETE SET NULL;

CREATE TABLE IF NOT EXISTS inquiry_responses (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
