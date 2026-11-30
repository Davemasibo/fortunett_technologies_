CREATE TABLE IF NOT EXISTS router_vpn_monitor_state (
    router_id INT NOT NULL PRIMARY KEY,
    vpn_state VARCHAR(32) NOT NULL DEFAULT 'unknown',
    api_state VARCHAR(32) NOT NULL DEFAULT 'not_checked',
    reconnect_attempts INT NOT NULL DEFAULT 0,
    next_reconnect_at DATETIME NULL DEFAULT NULL,
    last_reconnect_at DATETIME NULL DEFAULT NULL,
    outage_started_at DATETIME NULL DEFAULT NULL,
    last_checked_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_router_vpn_monitor_state (vpn_state, last_checked_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
