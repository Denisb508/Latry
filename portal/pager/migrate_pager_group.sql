START TRANSACTION;

INSERT INTO app_groups
    (code, name, enabled, all_sources)
VALUES
    ('PAGER', 'Latry Pager', 1, 0);

INSERT INTO app_group_members (user_id, group_id)
SELECT u.id, g.id
FROM app_users u
JOIN app_groups g ON g.code='PAGER'
WHERE u.enabled=1
  AND u.deleted_at IS NULL;

COMMIT;
