USE ecommerce_activity_db;

-- SMIS, the Gemini-powered shopping assistant.
-- Conversations and messages are kept for the admin review page and for short-term chat memory,
-- and are deleted automatically after smis_retention_days.
-- Safe to run more than once.

CREATE TABLE IF NOT EXISTS smis_conversations (
    id INT PRIMARY KEY AUTO_INCREMENT,
    user_id INT NULL,
    guest_key CHAR(64) NULL,
    started_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    last_message_at DATETIME NULL,
    message_count INT NOT NULL DEFAULT 0,
    handed_off_message_id INT NULL,
    INDEX idx_smis_conv_user (user_id),
    INDEX idx_smis_conv_last (last_message_at),
    CONSTRAINT fk_smis_conv_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_smis_conv_handoff FOREIGN KEY (handed_off_message_id) REFERENCES contact_messages(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS smis_messages (
    id INT PRIMARY KEY AUTO_INCREMENT,
    conversation_id INT NOT NULL,
    role ENUM('user', 'assistant') NOT NULL,
    content TEXT NOT NULL,
    tools_used VARCHAR(255) NULL,
    is_error TINYINT(1) NOT NULL DEFAULT 0,
    prompt_tokens INT NULL,
    output_tokens INT NULL,
    ip_address VARCHAR(45) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_smis_msg_conv (conversation_id, id),
    INDEX idx_smis_msg_created (created_at),
    INDEX idx_smis_msg_ip (ip_address, created_at),
    CONSTRAINT fk_smis_msg_conv FOREIGN KEY (conversation_id) REFERENCES smis_conversations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO system_settings (setting_key, setting_value) VALUES
('smis_enabled', '1'),
('smis_retention_days', '90');
