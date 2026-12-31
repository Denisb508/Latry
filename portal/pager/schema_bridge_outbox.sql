ALTER TABLE app_pager_bridges
    ADD COLUMN IF NOT EXISTS outbound_format_verified
        TINYINT(1) NOT NULL DEFAULT 0
        AFTER public_format_verified;

CREATE TABLE IF NOT EXISTS app_pager_bridge_outbox (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    bridge_id INT UNSIGNED NOT NULL,
    message_id BIGINT UNSIGNED NOT NULL,
    authorized_portal_user_id INT UNSIGNED DEFAULT NULL,

    status ENUM(
        'queued',
        'claimed',
        'submitted',
        'uncertain',
        'failed',
        'cancelled'
    ) NOT NULL DEFAULT 'queued',

    claim_token CHAR(64) DEFAULT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    claimed_at DATETIME(6) DEFAULT NULL,
    submitted_at DATETIME(6) DEFAULT NULL,
    last_error VARCHAR(255) DEFAULT NULL,

    PRIMARY KEY (id),

    UNIQUE KEY uq_bridge_message (bridge_id, message_id),
    KEY idx_bridge_queue (bridge_id, status, id),

    FOREIGN KEY (bridge_id)
        REFERENCES app_pager_bridges(id),

    FOREIGN KEY (message_id)
        REFERENCES app_pager_messages(id)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE app_pager_messages
    ADD COLUMN IF NOT EXISTS forward_to_bridge
        TINYINT(1) NOT NULL DEFAULT 0
        AFTER require_ack;
