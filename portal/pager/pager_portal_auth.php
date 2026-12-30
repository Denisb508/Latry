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

function pagerPortalActor(mysqli $db, int $portalId): array
{
    $stmt = $db->prepare("
        SELECT l.app_user_id
        FROM app_pager_portal_links l
        JOIN users p ON p.id=l.portal_user_id
        JOIN app_users a ON a.id=l.app_user_id
        WHERE l.portal_user_id=?
          AND l.enabled=1
          AND a.enabled=1
          AND a.deleted_at IS NULL
          AND BINARY UPPER(TRIM(p.Username)) =
              BINARY UPPER(TRIM(a.callsign))
    ");

    $stmt->bind_param('i', $portalId);
    $stmt->execute();

    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $actor = $row
        ? pagerUser($db, (int)$row['app_user_id'])
        : null;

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
