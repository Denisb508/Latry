<?php
declare(strict_types=1);

function pagerUser(mysqli $db, int $userId): ?array
{
    $stmt = $db->prepare("
        SELECT u.id AS user_id,
               u.callsign,
               COALESCE(c.tx_prohibit, 0) AS tx_prohibit,
               COALESCE(c.rx_prohibit, 0) AS rx_prohibit
        FROM app_users u
        LEFT JOIN app_user_controls c ON c.user_id = u.id
        WHERE u.id = ?
          AND u.enabled = 1
          AND u.deleted_at IS NULL
        LIMIT 1
    ");

    $stmt->bind_param('i', $userId);
    $stmt->execute();

    $user = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return $user ?: null;
}

function pagerAllowedTgs(
    mysqli $db,
    string $callsign,
    bool $transmit = false
): array {
    $callsign = strtoupper(trim($callsign));
    $tx = $transmit ? 1 : 0;

    $stmt = $db->prepare("
        SELECT DISTINCT t.TG AS tg
        FROM Talkgroup t
        WHERE t.TG > 0
          AND (
            (
                t.TG NOT IN (100, 29321)
                AND NOT EXISTS (
                    SELECT 1
                    FROM hidden_tg_permissions h0
                    WHERE h0.tg = t.TG
                )
            )
            OR EXISTS (
                SELECT 1
                FROM hidden_tg_permissions h
                LEFT JOIN users p
                    ON h.scope = 'portal_user'
                   AND h.target_id = CAST(p.id AS CHAR)
                WHERE h.tg = t.TG
                  AND h.can_select = 1
                  AND (t.TG = 100 OR h.can_view = 1)
                  AND (? = 0 OR h.can_tx = 1)
                  AND (
                    (
                        h.scope = 'client'
                        AND UPPER(TRIM(h.target_id)) = ?
                    )
                    OR (
                        t.TG = 100
                        AND h.scope = 'portal_user'
                        AND UPPER(TRIM(p.Username)) = ?
                    )
                  )
            )
          )
        ORDER BY t.TG
    ");

    $stmt->bind_param('iss', $tx, $callsign, $callsign);
    $stmt->execute();

    $result = $stmt->get_result();
    $tgs = [];

    while ($row = $result->fetch_assoc()) {
        $tgs[] = (int)$row['tg'];
    }

    $stmt->close();

    return $tgs;
}

function pagerCanUseTg(
    mysqli $db,
    array $user,
    int $tg,
    bool $transmit = false
): bool {
    $restriction = $transmit ? 'tx_prohibit' : 'rx_prohibit';

    if (!empty($user[$restriction])) {
        return false;
    }

    return in_array(
        $tg,
        pagerAllowedTgs($db, $user['callsign'], $transmit),
        true
    );
}
