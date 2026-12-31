<?php
declare(strict_types=1);

require_once __DIR__ . '/pager_api.php';

function pagerPortalId(): int
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }

    $id = filter_var(
        $_SESSION['loginid'] ?? null,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );

    if ($id === false) {
        throw new PagerProblem(401, 'Portal login required');
    }

    return (int)$id;
}


function pagerProvisionAdmin(mysqli $db, int $portalId): void
{
    $db->begin_transaction();

    try {
        $stmt = $db->prepare("
            SELECT Username, Is_admin
            FROM users WHERE id=? FOR UPDATE
        ");

        $stmt->bind_param('i', $portalId);
        $stmt->execute();

        $portal = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$portal || (int)$portal['Is_admin'] !== 1) {
            $db->commit();
            return;
        }

        $stmt = $db->prepare("
            SELECT app_user_id FROM app_pager_portal_links
            WHERE portal_user_id=?
        ");

        $stmt->bind_param('i', $portalId);
        $stmt->execute();

        $existing = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($existing) {
            $db->commit();
            return;
        }

        $username = trim($portal['Username']);

        $base = preg_replace(
            '/[^A-Z0-9_-]+/',
            '-',
            strtoupper($username)
        );

        $base = substr(trim($base, '-_'), 0, 24);

        $primary = $base === 'SVXPORTAL'
            ? 'SVXPORTAL'
            : 'WEB-' . $base;

        $candidates = [
            $primary,
            'WEB-ADMIN-' . $portalId,
            'WEB-ADMIN-' . $portalId . '-' .
                strtoupper(bin2hex(random_bytes(3)))
        ];

        $display = mb_substr(
            $username . ' (SVXportal)',
            0, 100, 'UTF-8'
        );

        $appId = 0;

        foreach ($candidates as $call) {
            $stmt = $db->prepare("
                INSERT INTO app_users
                    (callsign, display_name, enabled)
                VALUES (?, ?, 1)
            ");

            $stmt->bind_param('ss', $call, $display);

            try {
                $stmt->execute();
                $appId = (int)$db->insert_id;
                $stmt->close();
                break;

            } catch (mysqli_sql_exception $e) {
                $stmt->close();

                if ((int)$e->getCode() !== 1062) {
                    throw $e;
                }
            }
        }

        if (!$appId) {
            throw new RuntimeException('Cannot create Pager identity');
        }

        $stmt = $db->prepare("
            INSERT INTO app_group_members (user_id, group_id)
            SELECT ?, id FROM app_groups
            WHERE code='PAGER' AND deleted_at IS NULL
        ");
        $stmt->bind_param('i', $appId);
        $stmt->execute();
        $stmt->close();

        $stmt = $db->prepare("
            INSERT INTO app_pager_portal_links
                (portal_user_id, app_user_id, admin_only)
            VALUES (?, ?, 1)
        ");

        $stmt->bind_param('ii', $portalId, $appId);
        $stmt->execute();
        $stmt->close();

        $db->commit();

    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }
}

function pagerFindPortalActor(
    mysqli $db,
    int $portalId
): ?array {
    $stmt = $db->prepare("
        SELECT l.app_user_id
        FROM app_pager_portal_links l
        JOIN users p ON p.id=l.portal_user_id
        JOIN app_users a ON a.id=l.app_user_id
        WHERE l.portal_user_id=?
          AND l.enabled=1
          AND a.enabled=1
          AND a.deleted_at IS NULL
          AND (
            (l.admin_only=1 AND p.Is_admin=1)
            OR (
                l.admin_only=0
                AND BINARY UPPER(TRIM(p.Username)) =
                    BINARY UPPER(TRIM(a.callsign))
            )
          )
    ");

    $stmt->bind_param('i', $portalId);
    $stmt->execute();

    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $actor = $row
        ? pagerUser($db, (int)$row['app_user_id'])
        : null;

    if ($actor) {
        $actor['portal_user_id'] = $portalId;
    }

    return $actor;
}

function pagerPortalActor(mysqli $db, int $portalId): array
{
    $actor = pagerFindPortalActor($db, $portalId);

    if (!$actor) {
        pagerProvisionAdmin($db, $portalId);
        $actor = pagerFindPortalActor($db, $portalId);
    }

    if (!$actor) {
        throw new PagerProblem(403, 'Pager not enabled for account');
    }

    return $actor;
}

function pagerPortalCsrf(): string
{
    if (empty($_SESSION['latry_pager_csrf'])) {
        $_SESSION['latry_pager_csrf'] =
            bin2hex(random_bytes(32));
    }

    return $_SESSION['latry_pager_csrf'];
}
