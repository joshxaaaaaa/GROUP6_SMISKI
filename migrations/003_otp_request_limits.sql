CREATE TABLE IF NOT EXISTS otp_request_limits (
    workflow ENUM('signup', 'password_reset') NOT NULL,
    ip_hash CHAR(64) NOT NULL,
    window_started_at DATETIME NOT NULL,
    request_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    last_requested_at DATETIME NULL,
    PRIMARY KEY (workflow, ip_hash),
    INDEX idx_otp_request_limits_window (window_started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
