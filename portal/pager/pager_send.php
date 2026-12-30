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

function pagerSend(mysqli $db, array $actor, array $input): array
{
    $tg = $input['tg'] ?? null;
    $mode = $input['mode'] ?? null;
    $body = $input['message'] ?? null;
    $requestId = $input['request_id'] ?? null;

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

        if (!$sender || !pagerCanUseTg($db, $sender, $tg, true)) {
            throw new PagerProblem(403, 'TX not permitted');
        }

        // Idempotent retry: same request cannot transmit twice.
        $stmt = $db->prepare("
            SELECT id, tg, mode, body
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
                $previous['body'] !== $body) {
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

        $ids = [];

        if ($mode === 'cq') {
            $stmt = $db->prepare("
                SELECT DISTINCT p.user_id
                FROM app_pager_presence p
                JOIN app_tokens t
                  ON t.id=p.token_id
                 AND t.user_id=p.user_id
                WHERE p.tg=?
                  AND p.user_id<>?
                  AND p.last_seen >=
                      UTC_TIMESTAMP(6) - INTERVAL 45 SECOND
                  AND t.enabled=1
                  AND t.deleted_at IS NULL
                  AND (t.expires_at IS NULL OR t.expires_at>NOW())
            ");

            $stmt->bind_param('ii', $tg, $senderId);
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
                 mode, body, request_id, created_at)
            VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(6))
        ");

        $stmt->bind_param(
            'isisss',
            $senderId,
            $callsign,
            $tg,
            $mode,
            $body,
            $requestId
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
