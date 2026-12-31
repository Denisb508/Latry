<?php
declare(strict_types=1);

require_once __DIR__ . '/pager_common.php';

function pagerBridgeQueueOutbound(
    mysqli $db,
    array $sender,
    string $messageId
): int {
    if (!pagerAdminTx($db, $sender)) {
        return 0;
    }

    $senderId = (int)$sender['user_id'];

    $portalId = isset($sender['portal_user_id'])
        ? (int)$sender['portal_user_id']
        : null;

    $stmt = $db->prepare("
        INSERT INTO app_pager_bridge_outbox
            (bridge_id, message_id, authorized_portal_user_id)
        SELECT b.id, m.id, ?
        FROM app_pager_messages m
        JOIN app_pager_bridges b ON b.tg=m.tg
        WHERE m.id=?
          AND m.sender_user_id=?
          AND m.mode='cq'
          AND m.forward_to_bridge=1
          AND m.reply_to_message_id IS NULL
          AND b.enabled=1
          AND b.outbound_enabled=1
          AND b.outbound_format_verified=1
          AND m.tg NOT IN (100,29321)
          AND NOT EXISTS (
              SELECT 1 FROM hidden_tg_permissions h
              WHERE h.tg=m.tg
          )
          AND NOT EXISTS (
              SELECT 1 FROM app_pager_bridges origin
              WHERE origin.service_user_id=m.sender_user_id
          )
    ");

    $stmt->bind_param('isi', $portalId, $messageId, $senderId);
    $stmt->execute();

    $count = $stmt->affected_rows;
    $stmt->close();

    return $count;
}

function pagerBridgeOutboundRoutes(
    mysqli $db,
    array $actor
): array {
    if (!empty($actor['tx_prohibit']) ||
        !pagerAdminTx($db,$actor)) {
        return [];
    }

    $allowed = pagerAllowedTgs($db,$actor['callsign'],true);

    $result = $db->query("
        SELECT bridge_key,protocol,source_system,source_room,tg
        FROM app_pager_bridges b
        WHERE enabled=1
          AND outbound_enabled=1
          AND outbound_format_verified=1
          AND tg NOT IN (100,29321)
          AND NOT EXISTS (
              SELECT 1 FROM hidden_tg_permissions h
              WHERE h.tg=b.tg
          )
        ORDER BY tg,bridge_key
    ");

    $routes = [];

    while ($row = $result->fetch_assoc()) {
        $row['tg'] = (int)$row['tg'];

        if (in_array($row['tg'],$allowed,true)) {
            $routes[] = $row;
        }
    }

    return $routes;
}
