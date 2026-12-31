<?php
declare(strict_types=1);

require_once __DIR__ . '/pager_receive.php';

function pagerOutbox(mysqli $db, array $actor): array
{
    $tgs = pagerAllowedTgs($db, $actor['callsign']);

    if (!$tgs) {
        return [];
    }

    $allowed = implode(',', array_map('intval', $tgs));
    $uid = (int)$actor['user_id'];

    $stmt = $db->prepare("
        SELECT m.id AS message_id,
               m.tg,
               m.mode,
               m.body AS message,
               m.require_delivery_receipt,
               m.require_ack,
               m.reply_to_message_id,
               m.created_at,
               COUNT(r.message_id) AS recipient_count,
               SUM(
                   m.mode='cq'
                   AND r.released_at IS NULL
               ) AS queued_count,
               SUM(r.delivered_at IS NOT NULL) AS delivered_count,
               SUM(r.acknowledged_at IS NOT NULL) AS acknowledged_count,
               SUM(EXISTS (
                   SELECT 1
                   FROM app_pager_messages reply
                   WHERE reply.reply_to_message_id=m.id
                     AND reply.sender_user_id=r.recipient_user_id
               )) AS replied_count
        FROM app_pager_messages m
        JOIN app_pager_recipients r ON r.message_id=m.id
        WHERE m.sender_user_id=?
          AND m.tg IN ($allowed)
        GROUP BY m.id, m.tg, m.mode, m.body, m.created_at,
                 m.require_delivery_receipt, m.require_ack,
                 m.reply_to_message_id
        ORDER BY m.id DESC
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

        foreach ([
            'tg',
            'recipient_count',
            'queued_count',
            'delivered_count',
            'acknowledged_count',
            'replied_count'
        ] as $key) {
            $row[$key] = (int)$row[$key];
        }

        $messages[] = $row;
    }

    $stmt->close();

    return $messages;
}

function pagerRecipientStatuses(
    mysqli $db,
    array $actor,
    string $messageId
): array {
    if (!preg_match('/^[1-9][0-9]{0,19}$/D', $messageId) ||
        (strlen($messageId) === 20 &&
         strcmp($messageId, '18446744073709551615') > 0)) {
        throw new PagerProblem(400, 'Invalid message ID');
    }

    $tgs = pagerAllowedTgs($db, $actor['callsign']);

    if (!$tgs) {
        throw new PagerProblem(404, 'Message unavailable');
    }

    $allowed = implode(',', array_map('intval', $tgs));
    $uid = (int)$actor['user_id'];

    $stmt = $db->prepare("
        SELECT r.recipient_callsign AS callsign,
               m.mode,
               r.released_at,
               r.delivered_at,
               r.acknowledged_at,
               (
                   SELECT MIN(reply.created_at)
                   FROM app_pager_messages reply
                   WHERE reply.reply_to_message_id=m.id
                     AND reply.sender_user_id=r.recipient_user_id
               ) AS replied_at
        FROM app_pager_messages m
        JOIN app_pager_recipients r ON r.message_id=m.id
        WHERE m.id=CAST(? AS UNSIGNED)
          AND m.sender_user_id=?
          AND m.tg IN ($allowed)
        ORDER BY r.recipient_callsign, r.recipient_user_id
    ");

    $stmt->bind_param('si', $messageId, $uid);
    $stmt->execute();

    $result = $stmt->get_result();
    $recipients = [];

    while ($row = $result->fetch_assoc()) {
        if ($row['replied_at'] !== null) {
            $row['status'] = 'replied';
        } elseif ($row['acknowledged_at'] !== null) {
            $row['status'] = 'acknowledged';
        } elseif ($row['delivered_at'] !== null) {
            $row['status'] = 'delivered';
        } elseif ($row['mode'] === 'cq' &&
                  $row['released_at'] === null) {
            $row['status'] = 'queued';
        } else {
            $row['status'] = 'pending_delivery';
        }

        unset($row['mode']);
        $recipients[] = $row;
    }

    $stmt->close();

    if (!$recipients) {
        throw new PagerProblem(404, 'Message unavailable');
    }

    return $recipients;
}

function pagerDispatch(
    mysqli $db,
    array $actor,
    ?int $tokenId,
    array $input
): array {
    $action = $input['action'] ?? '';

    switch ($action) {
        case 'options':
            return [
                'callsign' => $actor['callsign'],
                'send_tgs' => (!empty($actor['tx_prohibit'])
                    || !pagerAdminTx($db, $actor))
                    ? []
                    : pagerAllowedTgs($db, $actor['callsign'], true),
                'forward_bridges' => pagerBridgeOutboundRoutes($db, $actor),
                'receive_tgs' => !empty($actor['rx_prohibit'])
                    ? []
                    : pagerAllowedTgs($db, $actor['callsign']),
                'max_message_chars' => 240,
                'poll_after_seconds' => 10
            ];

        case 'send':
            return pagerSend($db, $actor, $input);

        case 'sync':
            $tg = $input['tg'] ?? null;

            if ($tokenId === null ||
                !is_int($tg) || $tg < 0 ||
                $tg > 2147483647) {
                throw new PagerProblem(400, 'Invalid sync');
            }

            pagerPresence($db, $actor, $tokenId, $tg);

            return [
                'messages' => pagerInbox($db, $actor, true),
                'poll_after_seconds' => 10
            ];

        case 'inbox':
            return [
                'messages' => pagerInbox($db, $actor)
            ];

        case 'outbox':
            return [
                'messages' => pagerOutbox($db, $actor)
            ];

        case 'recipient_status':
            $id = $input['message_id'] ?? null;

            if (!is_string($id) && !is_int($id)) {
                throw new PagerProblem(400, 'Invalid message ID');
            }

            return [
                'message_id' => (string)$id,
                'recipients' => pagerRecipientStatuses(
                    $db, $actor, (string)$id
                )
            ];

        case 'online':
            $tg = $input['tg'] ?? null;

            if (!is_int($tg) || $tg < 1 ||
                $tg > 2147483647) {
                throw new PagerProblem(400, 'Invalid TG');
            }

            return [
                'users' => pagerOnline($db, $actor, $tg)
            ];

        case 'ack':
            $id = $input['message_id'] ?? null;
            $status = $input['status'] ?? null;

            if ((!is_string($id) && !is_int($id)) ||
                !is_string($status)) {
                throw new PagerProblem(400, 'Invalid acknowledgement');
            }

            pagerAcknowledge(
                $db,
                $actor,
                (string)$id,
                $status
            );

            return ['message_id' => (string)$id];

        default:
            throw new PagerProblem(400, 'Unknown action');
    }
}
