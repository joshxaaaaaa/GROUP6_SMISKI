USE ecommerce_activity_db;

-- PayMongo online payments.
-- A checkout attempt is stored in payment_checkouts (cart snapshot + PayMongo checkout session).
-- An order is only created once PayMongo reports the payment as paid, so cancelled or failed
-- payments never leave an order behind.
-- Safe to run more than once.

CREATE TABLE IF NOT EXISTS payment_checkouts (
    id INT PRIMARY KEY AUTO_INCREMENT,
    reference CHAR(32) NOT NULL,
    customer_id INT NOT NULL,
    provider VARCHAR(20) NOT NULL DEFAULT 'paymongo',
    checkout_session_id VARCHAR(100) NULL,
    amount_centavos INT UNSIGNED NOT NULL,
    status ENUM('pending', 'paid', 'cancelled', 'failed', 'expired', 'needs_review') NOT NULL DEFAULT 'pending',
    snapshot MEDIUMTEXT NOT NULL,
    order_id INT NULL,
    payment_id VARCHAR(100) NULL,
    payment_method_label VARCHAR(100) NULL,
    failure_reason VARCHAR(255) NULL,
    livemode TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    completed_at DATETIME NULL,
    UNIQUE KEY uq_payment_checkout_reference (reference),
    UNIQUE KEY uq_payment_checkout_session (checkout_session_id),
    INDEX idx_payment_checkout_customer (customer_id, status),
    CONSTRAINT fk_payment_checkout_customer FOREIGN KEY (customer_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_payment_checkout_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS payment_webhook_events (
    event_id VARCHAR(100) PRIMARY KEY,
    event_type VARCHAR(100) NOT NULL,
    checkout_session_id VARCHAR(100) NULL,
    received_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @orders_has_provider = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'payment_provider'
);
SET @orders_provider_sql = IF(@orders_has_provider = 0,
    'ALTER TABLE orders
        ADD COLUMN payment_provider VARCHAR(20) NULL AFTER payment_status,
        ADD COLUMN payment_reference VARCHAR(100) NULL AFTER payment_provider,
        ADD COLUMN checkout_session_id VARCHAR(100) NULL AFTER payment_reference,
        ADD UNIQUE KEY uq_orders_checkout_session (checkout_session_id)',
    'SELECT 1');
PREPARE orders_provider_stmt FROM @orders_provider_sql;
EXECUTE orders_provider_stmt;
DEALLOCATE PREPARE orders_provider_stmt;
