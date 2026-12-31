CREATE TABLE IF NOT EXISTS app_pager_bridges (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    bridge_key VARCHAR(64) NOT NULL,
    protocol VARCHAR(32) NOT NULL,
    source_system VARCHAR(128) NOT NULL,
    source_room VARCHAR(128) NOT NULL,
    tg INT UNSIGNED NOT NULL,
    service_user_id INT UNSIGNED NOT NULL,
    enabled TINYINT(1) NOT NULL DEFAULT 0,
    inbound_enabled TINYINT(1) NOT NULL DEFAULT 0,
    outbound_enabled TINYINT(1) NOT NULL DEFAULT 0,
    public_format_verified TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_bridge_key (bridge_key),
    UNIQUE KEY uq_bridge_identity (service_user_id),
    UNIQUE KEY uq_bridge_source (
        protocol, source_system, source_room
    ),
    KEY idx_bridge_tg (tg)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
