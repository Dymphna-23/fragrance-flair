-- Fragrance Flair CRM schema (MySQL 8 / MariaDB compatible).
-- Create/select the fragrance_flair_crm database in phpMyAdmin, then import this file.
-- All timestamps are stored by MySQL; the PHP application displays them in Africa/Lagos time.

CREATE TABLE IF NOT EXISTS admin_users (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    display_name VARCHAR(120) NOT NULL,
    email VARCHAR(190) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    role ENUM('admin','manager','staff') NOT NULL DEFAULT 'admin',
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    last_login_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_admin_users_email (email),
    KEY idx_admin_users_active_role (is_active, role)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Stable category slugs are used by the website routes and product-card URLs.
CREATE TABLE IF NOT EXISTS product_categories (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    slug VARCHAR(80) NOT NULL,
    name VARCHAR(120) NOT NULL,
    description VARCHAR(500) NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    display_order SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_product_categories_slug (slug),
    KEY idx_product_categories_active_order (is_active, display_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Product fields cover the current fine perfumes, oils, bakhoor, accessories and future collections.
CREATE TABLE IF NOT EXISTS products (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    category_id BIGINT UNSIGNED NOT NULL,
    slug VARCHAR(160) NOT NULL,
    name VARCHAR(190) NOT NULL,
    brand VARCHAR(120) NULL,
    description TEXT NULL,
    price DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    currency CHAR(3) NOT NULL DEFAULT 'NGN',
    size_label VARCHAR(60) NULL,
    image_path VARCHAR(500) NULL,
    image_alt VARCHAR(190) NULL,
    stock_quantity INT UNSIGNED NULL DEFAULT NULL,
    status ENUM('draft','active','coming_soon','archived') NOT NULL DEFAULT 'draft',
    is_featured TINYINT(1) NOT NULL DEFAULT 0,
    display_order INT NOT NULL DEFAULT 0,
    created_by BIGINT UNSIGNED NULL,
    updated_by BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_products_slug (slug),
    KEY idx_products_category_status_order (category_id, status, display_order),
    KEY idx_products_name (name),
    CONSTRAINT fk_products_category FOREIGN KEY (category_id) REFERENCES product_categories(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_products_created_by FOREIGN KEY (created_by) REFERENCES admin_users(id) ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_products_updated_by FOREIGN KEY (updated_by) REFERENCES admin_users(id) ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Customer segments are separate so staff can rename categories without changing customer records.
CREATE TABLE IF NOT EXISTS customer_categories (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(100) NOT NULL,
    description VARCHAR(300) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_customer_categories_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS customers (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    customer_category_id BIGINT UNSIGNED NULL,
    first_name VARCHAR(100) NOT NULL,
    last_name VARCHAR(100) NOT NULL,
    email VARCHAR(190) NULL,
    phone VARCHAR(32) NOT NULL,
    alternate_phone VARCHAR(32) NULL,
    address VARCHAR(255) NULL,
    city VARCHAR(100) NULL,
    state_region VARCHAR(100) NULL,
    notes TEXT NULL,
    source VARCHAR(80) NULL,
    created_by BIGINT UNSIGNED NULL,
    updated_by BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_customers_name (last_name, first_name),
    KEY idx_customers_email (email),
    KEY idx_customers_phone (phone),
    KEY idx_customers_category (customer_category_id),
    CONSTRAINT fk_customers_category FOREIGN KEY (customer_category_id) REFERENCES customer_categories(id) ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_customers_created_by FOREIGN KEY (created_by) REFERENCES admin_users(id) ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_customers_updated_by FOREIGN KEY (updated_by) REFERENCES admin_users(id) ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Track products a customer asked about or purchased, including future admin-added collections.
CREATE TABLE IF NOT EXISTS customer_product_interests (
    customer_id BIGINT UNSIGNED NOT NULL,
    product_id BIGINT UNSIGNED NOT NULL,
    interest_note VARCHAR(300) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (customer_id, product_id),
    CONSTRAINT fk_interests_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_interests_product FOREIGN KEY (product_id) REFERENCES products(id) ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS interactions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    customer_id BIGINT UNSIGNED NOT NULL,
    admin_user_id BIGINT UNSIGNED NULL,
    interaction_type ENUM('call','email','whatsapp','in_person','social_media','enquiry','other') NOT NULL DEFAULT 'other',
    subject VARCHAR(190) NOT NULL,
    details TEXT NULL,
    occurred_at DATETIME NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_interactions_customer_date (customer_id, occurred_at),
    KEY idx_interactions_type_date (interaction_type, occurred_at),
    CONSTRAINT fk_interactions_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_interactions_admin FOREIGN KEY (admin_user_id) REFERENCES admin_users(id) ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS follow_ups (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    customer_id BIGINT UNSIGNED NOT NULL,
    interaction_id BIGINT UNSIGNED NULL,
    assigned_to BIGINT UNSIGNED NULL,
    title VARCHAR(190) NOT NULL,
    details TEXT NULL,
    due_at DATETIME NOT NULL,
    status ENUM('pending','completed','cancelled') NOT NULL DEFAULT 'pending',
    completed_at DATETIME NULL,
    created_by BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_followups_status_due (status, due_at),
    KEY idx_followups_customer (customer_id),
    CONSTRAINT fk_followups_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_followups_interaction FOREIGN KEY (interaction_id) REFERENCES interactions(id) ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_followups_assigned FOREIGN KEY (assigned_to) REFERENCES admin_users(id) ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_followups_created_by FOREIGN KEY (created_by) REFERENCES admin_users(id) ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Public enquiries can be converted into a customer and an interaction during the integration phase.
CREATE TABLE IF NOT EXISTS inquiries (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    customer_id BIGINT UNSIGNED NULL,
    assigned_to BIGINT UNSIGNED NULL,
    name VARCHAR(190) NOT NULL,
    email VARCHAR(190) NULL,
    phone VARCHAR(32) NULL,
    topic VARCHAR(120) NULL,
    message TEXT NOT NULL,
    status ENUM('new','in_progress','converted','closed') NOT NULL DEFAULT 'new',
    received_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    resolved_at DATETIME NULL,
    PRIMARY KEY (id),
    KEY idx_inquiries_status_date (status, received_at),
    KEY idx_inquiries_email (email),
    CONSTRAINT fk_inquiries_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_inquiries_assigned FOREIGN KEY (assigned_to) REFERENCES admin_users(id) ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Seed the stable storefront groups; upcoming collections can be activated from the admin tools later.
INSERT INTO product_categories (slug, name, description, display_order) VALUES
('fine-perfumes','Fine Perfumes','Arabic, designer and other fine fragrances.',1),
('bakhoor','Bakhoor & Incense','Bakhoor, scented incense and home fragrance.',2),
('perfume-oils','Perfume Oils','Concentrated perfume oils.',3),
('gift-sets','Gift Sets','Fragrance pairings and gift-ready products.',4),
('body-care','Body Care','Scented body care products.',5),
('bakhoor-sets','Bakhoor Sets','Bakhoor and burner sets for home rituals.',6),
('accessory','Accessories','Burners and other bakhoor essentials.',7)
ON DUPLICATE KEY UPDATE name=VALUES(name), description=VALUES(description), display_order=VALUES(display_order);

INSERT INTO customer_categories (name, description) VALUES
('New lead','Customer has made an enquiry but has not purchased yet.'),
('Returning customer','Customer has purchased before.'),
('Wholesale','Business or bulk-order customer.')
ON DUPLICATE KEY UPDATE description=VALUES(description);

-- Saved customer accounts and delivery addresses support the future customer profile and checkout.
CREATE TABLE IF NOT EXISTS customer_accounts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    customer_id BIGINT UNSIGNED NOT NULL,
    email VARCHAR(190) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    email_verified_at DATETIME NULL,
    last_login_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_customer_accounts_customer (customer_id),
    UNIQUE KEY uq_customer_accounts_email (email),
    CONSTRAINT fk_customer_accounts_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A customer may save multiple destinations and choose one default in their account profile.
CREATE TABLE IF NOT EXISTS customer_addresses (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    customer_id BIGINT UNSIGNED NOT NULL,
    label VARCHAR(80) NOT NULL DEFAULT 'Home',
    recipient_name VARCHAR(190) NOT NULL,
    phone VARCHAR(32) NOT NULL,
    address_line1 VARCHAR(255) NOT NULL,
    address_line2 VARCHAR(255) NULL,
    city VARCHAR(100) NOT NULL,
    state_region VARCHAR(100) NOT NULL,
    postal_code VARCHAR(24) NULL,
    landmark VARCHAR(190) NULL,
    delivery_instructions VARCHAR(500) NULL,
    is_default TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_customer_addresses_customer (customer_id, is_default),
    CONSTRAINT fk_customer_addresses_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Orders keep immutable delivery/contact snapshots so later profile edits do not rewrite old deliveries.
CREATE TABLE IF NOT EXISTS orders (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_number VARCHAR(32) NOT NULL,
    customer_id BIGINT UNSIGNED NULL,
    shipping_address_id BIGINT UNSIGNED NULL,
    contact_name VARCHAR(190) NOT NULL,
    contact_email VARCHAR(190) NULL,
    contact_phone VARCHAR(32) NOT NULL,
    shipping_address_line1 VARCHAR(255) NOT NULL,
    shipping_address_line2 VARCHAR(255) NULL,
    shipping_city VARCHAR(100) NOT NULL,
    shipping_state_region VARCHAR(100) NOT NULL,
    shipping_postal_code VARCHAR(24) NULL,
    shipping_landmark VARCHAR(190) NULL,
    delivery_instructions VARCHAR(500) NULL,
    subtotal DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    discount_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    delivery_fee DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    total_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    currency CHAR(3) NOT NULL DEFAULT 'NGN',
    order_status ENUM('quote_requested','pending_payment','confirmed','processing','shipped','delivered','cancelled') NOT NULL DEFAULT 'quote_requested',
    payment_status ENUM('unpaid','pending','paid','failed','refunded') NOT NULL DEFAULT 'unpaid',
    payment_provider VARCHAR(80) NULL,
    payment_reference VARCHAR(190) NULL,
    paid_at DATETIME NULL,
    payment_review_status ENUM('not_required','pending','approved','refund_required','refund_completed') NOT NULL DEFAULT 'not_required',
    payment_review_reason VARCHAR(255) NULL,
    payment_review_opened_at DATETIME NULL,
    payment_review_decided_by BIGINT UNSIGNED NULL,
    payment_review_decided_at DATETIME NULL,
    payment_review_notes TEXT NULL,
    refund_status ENUM('not_required','required','completed_verified') NOT NULL DEFAULT 'not_required',
    refund_reference VARCHAR(100) NULL,
    refund_verified_by BIGINT UNSIGNED NULL,
    refund_verified_at DATETIME NULL,
    refund_verification_notes TEXT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_orders_order_number (order_number),
    KEY idx_orders_customer_date (customer_id, created_at),
    KEY idx_orders_status_date (order_status, created_at),
    KEY idx_orders_payment_reference (payment_reference),
    KEY idx_orders_payment_review (payment_review_status, payment_review_opened_at),
    CONSTRAINT fk_orders_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_orders_shipping_address FOREIGN KEY (shipping_address_id) REFERENCES customer_addresses(id) ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_orders_payment_review_decider FOREIGN KEY (payment_review_decided_by) REFERENCES admin_users(id) ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_orders_refund_verifier FOREIGN KEY (refund_verified_by) REFERENCES admin_users(id) ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Append-only history for manual payment review decisions; financial payment records remain in payment_transactions.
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

-- Append-only application history for each authorized order status transition.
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
-- Store item names, prices and images as order-time snapshots even if the catalogue later changes.
CREATE TABLE IF NOT EXISTS order_items (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id BIGINT UNSIGNED NOT NULL,
    product_id BIGINT UNSIGNED NULL,
    product_name_snapshot VARCHAR(190) NOT NULL,
    product_slug_snapshot VARCHAR(160) NOT NULL,
    category_slug_snapshot VARCHAR(80) NOT NULL,
    size_snapshot VARCHAR(60) NULL,
    image_path_snapshot VARCHAR(500) NULL,
    unit_price DECIMAL(12,2) NOT NULL,
    quantity SMALLINT UNSIGNED NOT NULL,
    line_total DECIMAL(12,2) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_order_items_order (order_id),
    KEY idx_order_items_product (product_id),
    CONSTRAINT fk_order_items_order FOREIGN KEY (order_id) REFERENCES orders(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_order_items_product FOREIGN KEY (product_id) REFERENCES products(id) ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

