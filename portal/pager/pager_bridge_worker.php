<?php
declare(strict_types=1);

require_once __DIR__ . '/pager_portal_auth.php';

function pagerBridgeClaimOutbound(
    mysqli $db,
    string $bridgeKey
): ?array {
    if (!preg_match('/^[a-z0-9_-]{1,64}$/D', $bridgeKey)) {
        throw new InvalidArgumentException('Invalid bridge key');
    }

    $db->begin_transaction();

    try {
        $stmt = $db->prepare("
            SELECT id,tg,protocol,source_system,source_room
            FROM app_pager_bridges
            WHERE bridge_key=?
              AND enabled=1
              AND outbound_enabled=1
              AND outbound_format_verified=1
            LIMIT 1 FOR UPDATE
        ");

        $stmt->bind_param('s',$bridgeKey);
        $stmt->execute();
        $bridge = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$bridge) {
            $db->commit();
            return null;
        }

        $bridgeId = (int)$bridge['id'];

        $stmt = $db->prepare("
            SELECT o.id AS job_id,
                   o.message_id,
                   o.authorized_portal_user_id,
                   m.sender_user_id,
                   m.sender_callsign,
                   m.tg,m.mode,m.body,m.reply_to_message_id,
                   m.forward_to_bridge,
                   NOT EXISTS (
                       SELECT 1 FROM hidden_tg_permissions h
                       WHERE h.tg=m.tg
                   ) AS public_tg,
                   NOT EXISTS (
                       SELECT 1 FROM app_pager_bridges b
                       WHERE b.service_user_id=m.sender_user_id
                   ) AS human_origin
            FROM app_pager_bridge_outbox o
            JOIN app_pager_messages m ON m.id=o.message_id
            WHERE o.bridge_id=?
              AND o.status='queued'
            ORDER BY o.id
            LIMIT 1 FOR UPDATE
        ");

        $stmt->bind_param('i',$bridgeId);
        $stmt->execute();
        $job = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$job) {
            $db->commit();
            return null;
        }

        $jobId = (string)$job['job_id'];
        $senderId = (int)$job['sender_user_id'];
        $tg = (int)$job['tg'];

        $sender = $job['authorized_portal_user_id'] === null
            ? pagerUser($db,$senderId)
            : pagerFindPortalActor(
                $db,(int)$job['authorized_portal_user_id']
              );

        $allowed = $sender
            && (int)$sender['user_id'] === $senderId
            && $sender['callsign'] === $job['sender_callsign']
            && $tg === (int)$bridge['tg']
            && $job['mode'] === 'cq'
            && (int)$job['forward_to_bridge'] === 1
            && $job['reply_to_message_id'] === null
            && (int)$job['public_tg'] === 1
            && (int)$job['human_origin'] === 1
            && !in_array($tg,[100,29321],true)
            && pagerCanUseTg($db,$sender,$tg,true);

        if (!$allowed) {
            $stmt = $db->prepare("
                UPDATE app_pager_bridge_outbox
                SET status='cancelled',
                    last_error='authorization_or_route_changed'
                WHERE id=? AND status='queued'
            ");
            $stmt->bind_param('s',$jobId);
            $stmt->execute();
            $stmt->close();

            $db->commit();
            return null;
        }

        $token = bin2hex(random_bytes(32));

        $stmt = $db->prepare("
            UPDATE app_pager_bridge_outbox
            SET status='claimed',
                claim_token=?,
                claimed_at=UTC_TIMESTAMP(6)
            WHERE id=? AND status='queued'
        ");

        $stmt->bind_param('ss',$token,$jobId);
        $stmt->execute();

        if ($stmt->affected_rows !== 1) {
            throw new RuntimeException('Bridge claim failed');
        }

        $stmt->close();
        $db->commit();

        return [
            'job_id'=>$jobId,
            'message_id'=>(string)$job['message_id'],
            'bridge_key'=>$bridgeKey,
            'protocol'=>$bridge['protocol'],
            'source_system'=>$bridge['source_system'],
            'source_room'=>$bridge['source_room'],
            'tg'=>$tg,
            'sender'=>$job['sender_callsign'],
            'message'=>$job['body'],
            'claim_token'=>$token
        ];

    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }
}

function pagerBridgeFinishOutbound(
    mysqli $db,
    string $bridgeKey,
    string $jobId,
    string $claimToken,
    string $status
): bool {
    if (!preg_match('/^[a-z0-9_-]{1,64}$/D',$bridgeKey) ||
        !preg_match('/^[1-9][0-9]{0,19}$/D',$jobId) ||
        (strlen($jobId) === 20 &&
         strcmp($jobId,'18446744073709551615') > 0) ||
        !preg_match('/^[a-f0-9]{64}$/D',$claimToken) ||
        !in_array($status,['submitted','failed','uncertain'],true)) {
        throw new InvalidArgumentException('Invalid bridge result');
    }

    $error = $status === 'submitted'
        ? null : 'transport_' . $status;

    $stmt = $db->prepare("
        UPDATE app_pager_bridge_outbox o
        JOIN app_pager_bridges b ON b.id=o.bridge_id
        SET o.status=?,
            o.last_error=?,
            o.claim_token=NULL,
            o.submitted_at=CASE
                WHEN ?='submitted' THEN UTC_TIMESTAMP(6)
                ELSE NULL END
        WHERE b.bridge_key=?
          AND o.id=?
          AND BINARY o.claim_token=?
          AND o.status='claimed'
    ");

    $stmt->bind_param(
        'ssssss',
        $status,$error,$status,
        $bridgeKey,$jobId,$claimToken
    );

    $stmt->execute();
    $ok = $stmt->affected_rows === 1;
    $stmt->close();

    return $ok;
}
