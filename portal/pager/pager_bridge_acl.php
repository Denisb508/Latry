<?php
declare(strict_types=1);

require_once __DIR__ . '/pager_common.php';

function pagerBridgeCanSend(
    mysqli $db,
    array $sender,
    int $bridgeId,
    int $tg,
    string $mode,
    ?string $replyId,
    int $requireAck
): bool {
    if ($mode !== 'cq' ||
        $replyId !== null ||
        $requireAck !== 0 ||
        !empty($sender['tx_prohibit']) ||
        empty($sender['rx_prohibit']) ||
        !in_array($tg, pagerAllowedTgs(
            $db, $sender['callsign'], true
        ), true)) {
        return false;
    }

    $uid = (int)$sender['user_id'];

    $stmt = $db->prepare("
        SELECT id FROM app_pager_bridges
        WHERE id=?
          AND service_user_id=?
          AND tg=?
          AND enabled=1
          AND inbound_enabled=1
          AND public_format_verified=1
          AND NOT EXISTS (
              SELECT 1 FROM app_tokens t
              WHERE t.user_id=app_pager_bridges.service_user_id
                AND t.enabled=1
                AND t.deleted_at IS NULL
                AND (t.expires_at IS NULL OR t.expires_at>NOW())
          )
        LIMIT 1 FOR UPDATE
    ");

    $stmt->bind_param('iii', $bridgeId, $uid, $tg);
    $stmt->execute();

    $allowed = $stmt->get_result()->num_rows > 0;
    $stmt->close();

    return $allowed;
}
