ALTER TABLE app_pager_messages
    ADD COLUMN IF NOT EXISTS require_delivery_receipt
        TINYINT(1) NOT NULL DEFAULT 1 AFTER body,
    ADD COLUMN IF NOT EXISTS require_ack
        TINYINT(1) NOT NULL DEFAULT 0 AFTER require_delivery_receipt,
    ADD COLUMN IF NOT EXISTS reply_to_message_id
        BIGINT UNSIGNED DEFAULT NULL AFTER require_ack,
    ADD INDEX IF NOT EXISTS idx_reply (reply_to_message_id);
