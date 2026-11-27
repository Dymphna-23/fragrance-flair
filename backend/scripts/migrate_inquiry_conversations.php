<?php
/** Create the enquiry email-conversation table. Safe to rerun; preserves existing enquiries and notes. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../config/database.php';
$pdo = db();
$pdo->exec("CREATE TABLE IF NOT EXISTS inquiry_messages (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    inquiry_id BIGINT UNSIGNED NOT NULL,
    admin_user_id BIGINT UNSIGNED NULL,
    sender_role ENUM('admin','manager','staff') NOT NULL,
    channel ENUM('email','whatsapp') NOT NULL DEFAULT 'email',
    provider VARCHAR(40) NULL,
    provider_message_id VARCHAR(190) NULL,
    idempotency_key CHAR(36) NOT NULL,
    request_fingerprint CHAR(64) NOT NULL,
    message_body TEXT NOT NULL,
    delivery_status ENUM('pending','accepted','delivered','failed','unknown') NOT NULL DEFAULT 'pending',
    failure_code VARCHAR(64) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    accepted_at DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_inquiry_messages_idempotency (idempotency_key),
    UNIQUE KEY uq_inquiry_messages_provider_ref (provider, provider_message_id),
    KEY idx_inquiry_messages_conversation (inquiry_id, created_at, id),
    KEY idx_inquiry_messages_staff_date (admin_user_id, created_at),
    KEY idx_inquiry_messages_customer_visible (inquiry_id, channel, delivery_status, created_at),
    CONSTRAINT fk_inquiry_messages_inquiry FOREIGN KEY (inquiry_id) REFERENCES inquiries(id) ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_inquiry_messages_admin FOREIGN KEY (admin_user_id) REFERENCES admin_users(id) ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$pdo->exec("CREATE TABLE IF NOT EXISTS inquiry_message_audit (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    inquiry_message_id BIGINT UNSIGNED NOT NULL,
    admin_user_id BIGINT UNSIGNED NULL,
    action ENUM('confirmed_accepted','confirmed_failed') NOT NULL,
    previous_status ENUM('pending','unknown') NOT NULL,
    new_status ENUM('accepted','failed') NOT NULL,
    provider_message_id VARCHAR(190) NULL,
    verification_note TEXT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_inquiry_message_audit_message_date (inquiry_message_id, created_at),
    KEY idx_inquiry_message_audit_admin_date (admin_user_id, created_at),
    CONSTRAINT fk_inquiry_message_audit_message FOREIGN KEY (inquiry_message_id) REFERENCES inquiry_messages(id) ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_inquiry_message_audit_admin FOREIGN KEY (admin_user_id) REFERENCES admin_users(id) ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
fwrite(STDOUT, "Enquiry conversation schema is ready. Existing enquiry and note rows were not changed.\n");
