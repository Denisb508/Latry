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
               m.created_at,
               COUNT(r.message_id) AS recipient_count,
               SUM(r.delivered_at IS NOT NULL) AS delivered_count,
               SUM(r.acknowledged_at IS NOT NULL) AS acknowledged_count
        FROM app_pager_messages m
        JOIN app_pager_recipients r ON r.message_id=m.id
        WHERE m.sender_user_id=?
          AND m.tg IN ($allowed)
        GROUP BY m.id, m.tg, m.mode, m.body, m.created_at
        ORDER BY m.id DESC
        LIMIT 100
    ");

    $stmt->bind_param('i', $uid);
    $stmt->execute();

    $result = $stmt->get_result();
    $messages = [];

    while ($row = $result->fetch_assoc()) {
        $row['message_id'] = (string)$row['message_id'];

        foreach ([
            'tg',
            'recipient_count',
            'delivered_count',
            'acknowledged_count'
        ] as $key) {
            $row[$key] = (int)$row[$key];
        }

        $messages[] = $row;
    }

    $stmt->close();

    return $messages;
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
                'send_tgs' => !empty($actor['tx_prohibit'])
                    ? []
                    : pagerAllowedTgs($db, $actor['callsign'], true),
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
