CREATE TABLE IF NOT EXISTS app_pager_portal_links (
    portal_user_id INT UNSIGNED NOT NULL,
    app_user_id INT UNSIGNED NOT NULL,
    enabled TINYINT(1) NOT NULL DEFAULT 1,
    admin_only TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (portal_user_id),
    UNIQUE KEY uq_app_user (app_user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
