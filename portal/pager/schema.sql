CREATE TABLE IF NOT EXISTS app_pager_messages (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    sender_user_id INT UNSIGNED NOT NULL,
    sender_callsign VARCHAR(32) NOT NULL,
    tg INT UNSIGNED NOT NULL,
    mode ENUM('cq','individual','group') NOT NULL,
    body VARCHAR(240) NOT NULL,
    require_delivery_receipt TINYINT(1) NOT NULL DEFAULT 1,
    require_ack TINYINT(1) NOT NULL DEFAULT 0,
    reply_to_message_id BIGINT UNSIGNED DEFAULT NULL,
    request_id VARCHAR(64) CHARACTER SET ascii
        COLLATE ascii_bin NOT NULL,
    created_at DATETIME(6) NOT NULL
        DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    UNIQUE KEY uq_sender_request (sender_user_id, request_id),
    KEY idx_sender (sender_user_id, id),
    KEY idx_tg (tg, id),
    KEY idx_reply (reply_to_message_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS app_pager_recipients (
    message_id BIGINT UNSIGNED NOT NULL,
    recipient_user_id INT UNSIGNED NOT NULL,
    recipient_callsign VARCHAR(32) NOT NULL,
    released_at DATETIME(6) DEFAULT NULL,
    delivered_at DATETIME(6) DEFAULT NULL,
    acknowledged_at DATETIME(6) DEFAULT NULL,
    PRIMARY KEY (message_id, recipient_user_id),
    KEY idx_inbox (recipient_user_id, message_id),
    CONSTRAINT fk_pager_message
        FOREIGN KEY (message_id)
        REFERENCES app_pager_messages(id)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS app_pager_presence (
    token_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    tg INT UNSIGNED NOT NULL,
    last_seen DATETIME(6) NOT NULL
        DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (token_id),
    KEY idx_online (tg, last_seen, user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
