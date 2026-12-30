<?php
declare(strict_types=1);

require_once __DIR__ . '/pager_send.php';

function pagerPresence(
    mysqli $db,
    array $actor,
    int $tokenId,
    int $tg
): void {
    $uid = (int)$actor['user_id'];

    if (!empty($actor['rx_prohibit'])) {
        $stmt = $db->prepare("
            DELETE FROM app_pager_presence
            WHERE token_id=? AND user_id=?
        ");

        $stmt->bind_param('ii', $tokenId, $uid);
        $stmt->execute();
        $stmt->close();

        throw new PagerProblem(403, 'RX not permitted');
    }

    $tgs = pagerAllowedTgs($db, $actor['callsign']);

    // Active voice TG is informational, not a delivery condition.
    $presenceTg = in_array($tg, $tgs, true) ? $tg : 0;

    $stmt = $db->prepare("
        INSERT INTO app_pager_presence
            (token_id, user_id, tg, last_seen)
        VALUES (?, ?, ?, UTC_TIMESTAMP(6))
        ON DUPLICATE KEY UPDATE
            user_id=VALUES(user_id),
            tg=VALUES(tg),
            last_seen=UTC_TIMESTAMP(6)
    ");

    $stmt->bind_param('iii', $tokenId, $uid, $presenceTg);
    $stmt->execute();
    $stmt->close();

    if (!$tgs) {
        return;
    }

    $allowed = implode(',', array_map('intval', $tgs));

    $stmt = $db->prepare("
        UPDATE app_pager_recipients r
        JOIN app_pager_messages m ON m.id=r.message_id
        SET r.released_at=UTC_TIMESTAMP(6)
        WHERE r.recipient_user_id=?
          AND m.tg IN ($allowed)
          AND m.mode='cq'
          AND r.released_at IS NULL
    ");

    $stmt->bind_param('i', $uid);
    $stmt->execute();
    $stmt->close();
}

function pagerInbox(
    mysqli $db,
    array $actor,
    bool $pendingOnly = false
): array {
    if (!empty($actor['rx_prohibit'])) {
        throw new PagerProblem(403, 'RX not permitted');
    }

    $tgs = pagerAllowedTgs($db, $actor['callsign']);

    if (!$tgs) {
        return [];
    }

    $allowed = implode(',', array_map('intval', $tgs));
    $pending = $pendingOnly ? 'AND r.delivered_at IS NULL' : '';
    $order = $pendingOnly ? 'ASC' : 'DESC';

    $uid = (int)$actor['user_id'];

    $stmt = $db->prepare("
        SELECT m.id AS message_id,
               m.sender_callsign AS sender,
               m.tg,
               m.mode,
               m.body AS message,
               m.require_delivery_receipt,
               m.require_ack,
               m.reply_to_message_id,
               m.created_at,
               r.delivered_at,
               r.acknowledged_at
        FROM app_pager_recipients r
        JOIN app_pager_messages m ON m.id=r.message_id
        WHERE r.recipient_user_id=?
          AND m.tg IN ($allowed)
          AND (
              m.mode<>'cq'
              OR r.released_at IS NOT NULL
          )
          $pending
        ORDER BY m.id $order
        LIMIT 100
    ");

    $stmt->bind_param('i', $uid);
    $stmt->execute();
    $result = $stmt->get_result();

    $messages = [];

    while ($row = $result->fetch_assoc()) {
        $row['message_id'] = (string)$row['message_id'];
        $row['require_delivery_receipt'] =
            (bool)$row['require_delivery_receipt'];
        $row['require_ack'] =
            (bool)$row['require_ack'];
        $row['reply_to_message_id'] =
            $row['reply_to_message_id'] === null
            ? null : (string)$row['reply_to_message_id'];
        $row['tg'] = (int)$row['tg'];
        $messages[] = $row;
    }

    $stmt->close();

    return $messages;
}

function pagerAcknowledge(
    mysqli $db,
    array $actor,
    string $messageId,
    string $status
): void {
    if (!preg_match('/^[1-9][0-9]{0,19}$/D', $messageId) ||
        !in_array($status, ['delivered', 'acknowledged'], true)) {
        throw new PagerProblem(400, 'Invalid acknowledgement');
    }

    $uid = (int)$actor['user_id'];

    $stmt = $db->prepare("
        SELECT m.tg
        FROM app_pager_messages m
        JOIN app_pager_recipients r ON r.message_id=m.id
        WHERE m.id=? AND r.recipient_user_id=?
          AND (
              m.mode<>'cq'
              OR r.released_at IS NOT NULL
          )
    ");

    $stmt->bind_param('si', $messageId, $uid);
    $stmt->execute();

    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row || !pagerCanUseTg($db, $actor, (int)$row['tg'])) {
        throw new PagerProblem(404, 'Message unavailable');
    }

    $stmt = $db->prepare("
        UPDATE app_pager_recipients
        SET delivered_at=COALESCE(
                delivered_at, UTC_TIMESTAMP(6)
            ),
            acknowledged_at=CASE
                WHEN ?='acknowledged'
                THEN COALESCE(
                    acknowledged_at, UTC_TIMESTAMP(6)
                )
                ELSE acknowledged_at
            END
        WHERE message_id=? AND recipient_user_id=?
    ");

    $stmt->bind_param('ssi', $status, $messageId, $uid);
    $stmt->execute();
    $stmt->close();
}

function pagerOnline(
    mysqli $db,
    array $actor,
    int $tg
): array {
    if (!pagerCanUseTg($db, $actor, $tg, true)) {
        throw new PagerProblem(403, 'TG not permitted');
    }

    $stmt = $db->prepare("
        SELECT DISTINCT p.user_id
        FROM app_pager_presence p
        JOIN app_tokens t
          ON t.id=p.token_id
         AND t.user_id=p.user_id
        WHERE p.last_seen >=
              UTC_TIMESTAMP(6) - INTERVAL 45 SECOND
          AND t.enabled=1
          AND t.deleted_at IS NULL
          AND (t.expires_at IS NULL OR t.expires_at>NOW())
    ");

    $stmt->execute();

    $result = $stmt->get_result();
    $ids = [];

    while ($row = $result->fetch_assoc()) {
        $ids[] = (int)$row['user_id'];
    }

    $stmt->close();

    $users = [];

    foreach ($ids as $id) {
        $user = pagerUser($db, $id);

        if ($user && pagerCanUseTg($db, $user, $tg)) {
            $users[] = $user['callsign'];
        }
    }

    sort($users);

    return $users;
}
