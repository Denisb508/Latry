<?php
declare(strict_types=1);

require_once __DIR__ . '/pager_send.php';

function pagerBridgeIngest(
    mysqli $db,
    string $bridgeKey,
    string $eventId,
    string $visibility,
    string $sourceCall,
    string $text
): array {
    if ($visibility !== 'room_public') {
        throw new PagerProblem(403, 'Public room messages only');
    }

    $sourceCall = strtoupper(trim($sourceCall));

    if (!preg_match('/^[a-z0-9_-]{1,64}$/D', $bridgeKey) ||
        !preg_match('/^[a-f0-9]{64}$/D', $eventId) ||
        !preg_match('~^[A-Z0-9][A-Z0-9_/-]{0,31}$~D', $sourceCall) ||
        trim($text) === '') {
        throw new PagerProblem(400, 'Invalid bridge event');
    }

    $stmt = $db->prepare("
        SELECT id, protocol, tg, service_user_id
        FROM app_pager_bridges
        WHERE bridge_key=?
        LIMIT 1
    ");
    $stmt->bind_param('s', $bridgeKey);
    $stmt->execute();

    $bridge = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$bridge) {
        throw new PagerProblem(404, 'Bridge unavailable');
    }

    $actor = pagerUser($db, (int)$bridge['service_user_id']);

    if (!$actor) {
        throw new PagerProblem(403, 'Bridge identity unavailable');
    }

    $body = '[' . strtoupper($bridge['protocol']) .
            ' ' . $sourceCall . '] ' . trim($text);

    return pagerSend($db, $actor, [
        'tg' => (int)$bridge['tg'],
        'mode' => 'cq',
        'recipients' => [],
        'message' => $body,
        'require_delivery_receipt' => true,
        'require_ack' => false,
        'request_id' => hash(
            'sha256', $bridgeKey . "\0" . $eventId
        )
    ], (int)$bridge['id']);
}
