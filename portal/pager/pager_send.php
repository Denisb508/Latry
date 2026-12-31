<?php
declare(strict_types=1);

require_once __DIR__ . '/pager_common.php';

class PagerProblem extends RuntimeException
{
    public function __construct(
        public readonly int $httpStatus,
        string $message
    ) {
        parent::__construct($message);
    }
}

require_once __DIR__ . '/pager_bridge_acl.php';
require_once __DIR__ . '/pager_bridge_outbox.php';

function pagerSend(
    mysqli $db,
    array $actor,
    array $input,
    ?int $bridgeId = null
): array
{
    $tg = $input['tg'] ?? null;
    $mode = $input['mode'] ?? null;
    $body = $input['message'] ?? null;
    $requestId = $input['request_id'] ?? null;

    $deliveryReceipt = $input['require_delivery_receipt'] ?? true;
    $requireAck = $input['require_ack'] ?? false;

    $forwardToBridge = array_key_exists('forward_to_bridge', $input)
        ? $input['forward_to_bridge'] : false;

    if (!is_bool($forwardToBridge) ||
        ($forwardToBridge && ($mode !== 'cq' || $bridgeId !== null))) {
        throw new PagerProblem(400, 'Invalid bridge forwarding option');
    }

    $forwardToBridge = (int)$forwardToBridge;

    if (!is_bool($deliveryReceipt) || !is_bool($requireAck)) {
        throw new PagerProblem(400, 'Invalid receipt options');
    }

    $deliveryReceipt = (int)$deliveryReceipt;
    $requireAck = (int)$requireAck;

    if (!is_int($tg) || $tg < 1 || $tg > 2147483647 ||
        !in_array($mode, ['cq', 'individual', 'group'], true) ||
        !is_string($body) ||
        !is_string($requestId) ||
        !preg_match('/^[A-Za-z0-9_-]{16,64}$/D', $requestId)) {
        throw new PagerProblem(400, 'Invalid message');
    }

    $body = trim($body);

    if ($body === '' || !mb_check_encoding($body, 'UTF-8') ||
        mb_strlen($body, 'UTF-8') > 240 ||
        preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $body)) {
        throw new PagerProblem(400, 'Message must contain 1-240 characters');
    }

    $targets = $input['recipients'] ?? [];

    if (!is_array($targets) || !array_is_list($targets) ||
        count($targets) > 20) {
        throw new PagerProblem(400, 'Invalid recipients');
    }

    $normalized = [];

    foreach ($targets as $target) {
        if (!is_string($target)) {
            throw new PagerProblem(400, 'Invalid callsign');
        }

        $target = strtoupper(trim($target));

        if (!preg_match('~^[A-Z0-9][A-Z0-9_/-]{0,31}$~D', $target)) {
            throw new PagerProblem(400, 'Invalid callsign');
        }

        $normalized[] = $target;
    }

    $targets = array_values(array_unique($normalized));
    sort($targets);

    if (($mode === 'cq' && count($targets) !== 0) ||
        ($mode === 'individual' && count($targets) !== 1) ||
        ($mode === 'group' && count($targets) < 1)) {
        throw new PagerProblem(400, 'Invalid recipient count');
    }

    $replyId = $input['reply_to_message_id'] ?? null;

    if ($replyId !== null) {
        if ((!is_string($replyId) && !is_int($replyId)) ||
            !preg_match('/^[1-9][0-9]{0,19}$/D', (string)$replyId) ||
            $mode !== 'individual') {
            throw new PagerProblem(400, 'Invalid reply reference');
        }

        $replyId = (string)$replyId;
    }

    $senderId = (int)$actor['user_id'];

    $db->begin_transaction();

    try {
        $stmt = $db->prepare(
            "SELECT id FROM app_users WHERE id=? FOR UPDATE"
        );
        $stmt->bind_param('i', $senderId);
        $stmt->execute();
        $stmt->get_result();
        $stmt->close();

        $sender = pagerUser($db, $senderId);

        if ($sender && isset($actor['portal_user_id'])) {
            $sender['portal_user_id'] = $actor['portal_user_id'];
        }

        $permitted = $sender && (
            $bridgeId === null
            ? pagerCanUseTg($db, $sender, $tg, true)
            : pagerBridgeCanSend(
                $db, $sender, $bridgeId, $tg,
                $mode, $replyId, $requireAck
              )
        );

        if (!$permitted) {
            throw new PagerProblem(403, 'TX not permitted');
        }

        // Idempotent retry: same request cannot transmit twice.
        $stmt = $db->prepare("
            SELECT id, tg, mode, body,
                   require_delivery_receipt, require_ack,
                   forward_to_bridge, reply_to_message_id
            FROM app_pager_messages
            WHERE sender_user_id=? AND request_id=?
        ");

        $stmt->bind_param('is', $senderId, $requestId);
        $stmt->execute();
        $previous = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($previous) {
            $id = (string)$previous['id'];

            if ((int)$previous['tg'] !== $tg ||
                $previous['mode'] !== $mode ||
                $previous['body'] !== $body ||
                (int)$previous['require_delivery_receipt'] !== $deliveryReceipt ||
                (int)$previous['require_ack'] !== $requireAck ||
                (int)$previous['forward_to_bridge'] !== $forwardToBridge ||
                ($previous['reply_to_message_id'] === null
                    ? null
                    : (string)$previous['reply_to_message_id']) !== $replyId) {
                throw new PagerProblem(409, 'Request ID already used');
            }

            $stmt = $db->prepare("
                SELECT recipient_callsign
                FROM app_pager_recipients
                WHERE message_id=?
            ");
            $stmt->bind_param('s', $id);
            $stmt->execute();
            $result = $stmt->get_result();

            $oldTargets = [];

            while ($row = $result->fetch_assoc()) {
                $oldTargets[] = strtoupper($row['recipient_callsign']);
            }

            $stmt->close();
            sort($oldTargets);

            if ($mode !== 'cq' && $oldTargets !== $targets) {
                throw new PagerProblem(409, 'Request ID already used');
            }

            $db->commit();

            return [
                'message_id' => $id,
                'recipient_count' => count($oldTargets),
                'duplicate' => true
            ];
        }

        // Limit accidental or abusive repeated notifications.
        $stmt = $db->prepare("
            SELECT COUNT(*) AS n
            FROM app_pager_messages
            WHERE sender_user_id=?
              AND created_at >= UTC_TIMESTAMP(6) - INTERVAL 1 MINUTE
        ");

        $stmt->bind_param('i', $senderId);
        $stmt->execute();
        $count = (int)$stmt->get_result()->fetch_assoc()['n'];
        $stmt->close();

        if ($count >= 5) {
            throw new PagerProblem(429, 'Too many messages');
        }

        $originalSenderId = null;

        if ($replyId !== null) {
            $stmt = $db->prepare("
                SELECT m.sender_user_id, m.tg
                FROM app_pager_messages m
                JOIN app_pager_recipients r
                  ON r.message_id=m.id
                WHERE m.id=?
                  AND r.recipient_user_id=?
                  AND (
                      m.mode<>'cq'
                      OR r.released_at IS NOT NULL
                  )
                FOR UPDATE
            ");

            $stmt->bind_param('si', $replyId, $senderId);
            $stmt->execute();
            $original = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$original ||
                (int)$original['tg'] !== $tg ||
                !pagerCanUseTg($db, $sender, $tg, false)) {
                throw new PagerProblem(404, 'Original message unavailable');
            }

            $originalSenderId = (int)$original['sender_user_id'];
        }

        $ids = [];

        if ($mode === 'cq') {
            $stmt = $db->prepare("
                SELECT DISTINCT u.id AS user_id
                FROM app_users u
                JOIN app_tokens t ON t.user_id=u.id
                WHERE u.id<>?
                  AND u.enabled=1
                  AND u.deleted_at IS NULL
                  AND t.enabled=1
                  AND t.deleted_at IS NULL
                  AND (t.expires_at IS NULL OR t.expires_at>NOW())
            ");

            $stmt->bind_param('i', $senderId);
            $stmt->execute();
            $result = $stmt->get_result();

            while ($row = $result->fetch_assoc()) {
                $ids[] = (int)$row['user_id'];
            }

            $stmt->close();

        } else {
            $stmt = $db->prepare("
                SELECT id FROM app_users
                WHERE UPPER(TRIM(callsign))=?
                  AND enabled=1
                  AND deleted_at IS NULL
            ");

            foreach ($targets as $target) {
                $stmt->bind_param('s', $target);
                $stmt->execute();
                $row = $stmt->get_result()->fetch_assoc();

                if (!$row) {
                    throw new PagerProblem(422, 'Recipient unavailable');
                }

                $ids[] = (int)$row['id'];
            }

            $stmt->close();
        }

        if ($replyId !== null &&
            (count($ids) !== 1 ||
             (int)reset($ids) !== $originalSenderId)) {
            throw new PagerProblem(422, 'Invalid reply recipient');
        }

        $recipients = [];

        foreach (array_unique($ids) as $id) {
            $recipient = pagerUser($db, $id);

            if (!$recipient ||
                !pagerCanUseTg($db, $recipient, $tg, false)) {

                if ($mode === 'cq') {
                    continue;
                }

                throw new PagerProblem(422, 'Recipient unavailable');
            }

            $recipients[] = $recipient;
        }

        if (!$recipients) {
            throw new PagerProblem(422, 'No available recipients');
        }

        $callsign = $sender['callsign'];

        $stmt = $db->prepare("
            INSERT INTO app_pager_messages
                (sender_user_id, sender_callsign, tg,
                 mode, body, request_id,
                 require_delivery_receipt, require_ack,
                 forward_to_bridge, reply_to_message_id, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(6))
        ");

        $stmt->bind_param(
            'isisssiiis',
            $senderId,
            $callsign,
            $tg,
            $mode,
            $body,
            $requestId,
            $deliveryReceipt,
            $requireAck,
            $forwardToBridge,
            $replyId
        );

        $stmt->execute();
        $messageId = (string)$db->insert_id;
        $stmt->close();

        $stmt = $db->prepare("
            INSERT INTO app_pager_recipients
                (message_id, recipient_user_id, recipient_callsign)
            VALUES (?, ?, ?)
        ");

        foreach ($recipients as $recipient) {
            $uid = (int)$recipient['user_id'];
            $call = $recipient['callsign'];

            $stmt->bind_param('sis', $messageId, $uid, $call);
            $stmt->execute();
        }

        $stmt->close();

        if ($replyId !== null) {
            $stmt = $db->prepare("
                UPDATE app_pager_recipients
                SET delivered_at=COALESCE(
                        delivered_at, UTC_TIMESTAMP(6)
                    ),
                    acknowledged_at=COALESCE(
                        acknowledged_at, UTC_TIMESTAMP(6)
                    )
                WHERE message_id=?
                  AND recipient_user_id=?
            ");

            $stmt->bind_param('si', $replyId, $senderId);
            $stmt->execute();
            $stmt->close();
        }

        if ($forwardToBridge === 1 &&
            pagerBridgeQueueOutbound($db, $sender, $messageId) < 1) {
            throw new PagerProblem(422, 'FRN forwarding unavailable');
        }

        $db->commit();

        return [
            'message_id' => $messageId,
            'recipient_count' => count($recipients),
            'duplicate' => false
        ];

    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }
}
