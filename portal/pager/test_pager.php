<?php
declare(strict_types=1);

require_once __DIR__ . '/pager_portal_auth.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$lab = $argv[1] ?? '';

if (!preg_match('/^svxportal_pager_test_[0-9_]+$/D', $lab)) {
    throw new RuntimeException('Invalid test database');
}

$db = new mysqli('localhost', 'root', '', $lab);
$db->set_charset('utf8mb4');

function check(bool $valid, string $name): void
{
    if (!$valid) {
        throw new RuntimeException("FAIL: $name");
    }

    echo "PASS: $name\n";
}

function expectProblem(int $status, callable $fn, string $name): void
{
    try {
        $fn();
    } catch (PagerProblem $e) {
        check($e->httpStatus === $status, $name);
        return;
    }

    throw new RuntimeException("FAIL: $name");
}

$db->query("
    INSERT INTO app_users (id, callsign, enabled)
    VALUES
        (1,'PAGERTEST-A',1),
        (2,'PAGERTEST-B',1),
        (3,'PAGERTEST-C',1),
        (4,'PAGERTEST-D',1),
        (5,'PAGERTEST-E',1)
");

$db->query("
    INSERT INTO app_tokens
        (id, user_id, token_hash, enabled)
    SELECT id+100, id,
           UNHEX(SHA2(CONCAT('test-token-', id),256)),
           1
    FROM app_users
");

$db->query("
    INSERT INTO Talkgroup (TG, TXT, Collor)
    VALUES
        (32799,'Pager test',''),
        (32720,'Other TG',''),
        (100,'Restricted TG',''),
        (29321,'Restricted TG',''),
        (327112,'Restricted TG','')
");

$db->query("
    INSERT INTO hidden_tg_permissions
        (scope, target_id, tg, can_view, can_select, can_tx)
    VALUES
        ('client','PAGERTEST-A',100,1,1,1),
        ('client','PAGERTEST-B',100,1,1,0),
        ('client','PAGERTEST-A',327112,1,1,1)
");

$db->query("
    INSERT INTO app_user_controls
        (user_id, tx_prohibit, rx_prohibit)
    VALUES (5,1,1)
");


$db->query("
    INSERT INTO app_groups (id, code, name, enabled)
    VALUES (1,'ADMIN','Test admin',1),
           (2,'PAGER','Test pager',1)
");

$db->query("
    INSERT INTO app_group_members (user_id, group_id)
    SELECT id,2 FROM app_users
");

$db->query("
    INSERT INTO app_group_members (user_id, group_id)
    SELECT id,1 FROM app_users WHERE id IN (1,2,3)
");

$a = pagerUser($db, 1);
$b = pagerUser($db, 2);
$c = pagerUser($db, 3);
$d = pagerUser($db, 4);
$e = pagerUser($db, 5);

check(in_array(100, pagerAllowedTgs($db, $a['callsign'], true)),
      'Hidden TG TX authorized');

check(!in_array(100, pagerAllowedTgs($db, $b['callsign'], true)),
      'Hidden TG TX denied');

check(!in_array(327112, pagerAllowedTgs($db, $b['callsign'])),
      'Additional hidden TG protected');

pagerPresence($db, $b, 102, 32799);
pagerPresence($db, $c, 103, 32720);

check(pagerOnline($db, $a, 32799) === ['PAGERTEST-B','PAGERTEST-C'],
      'Online users independent of active TG');

expectProblem(403, fn() => pagerPresence($db, $e, 105, 32799),
              'Prohibited RX user');

function request(int $n, string $mode, int $tg, array $targets): array
{
    return [
        'mode' => $mode,
        'tg' => $tg,
        'recipients' => $targets,
        'message' => 'Pozdrav, ščž!',
        'request_id' => sprintf('pager-test-%06d', $n)
    ];
}

$cq = request(1, 'cq', 32799, []);
$r = pagerSend($db, $a, $cq);

check($r['recipient_count'] === 3,
      'CQ queues all authorized users');

$id = $r['message_id'];

check(pagerInbox($db, $b, true) === [],
      'CQ waits for next sync');

check(pagerInbox($db, $d, true) === [],
      'Offline CQ waits on server');

$out = pagerOutbox($db, $a);

check($out[0]['queued_count'] === 3,
      'Three CQ recipients queued');

pagerPresence($db, $b, 102, 32799);

$inbox = pagerInbox($db, $b, true);

check(count($inbox) === 1 &&
      $inbox[0]['message'] === 'Pozdrav, ščž!',
      'UTF-8 message received');

check(pagerInbox($db, $c) === [],
      'CQ remains queued before recipient sync');

expectProblem(404,
    fn() => pagerAcknowledge($db, $c, $id, 'acknowledged'),
    'Unreleased CQ cannot be acknowledged');

expectProblem(404,
    fn() => pagerAcknowledge($db, $a, $id, 'acknowledged'),
    'Non-recipient cannot acknowledge');

pagerPresence($db, $c, 103, 32720);

check(count(pagerInbox($db, $c, true)) === 1,
      'CQ delivered while listening to another TG');

pagerPresence($db, $c, 103, 32799);

check(count(pagerInbox($db, $c, true)) === 1,
      'TG change does not duplicate CQ');

pagerPresence($db, $d, 104, 0);

check(count(pagerInbox($db, $d, true)) === 1,
      'Offline user receives CQ without active TG');

check(in_array('PAGERTEST-D',
      pagerOnline($db, $a, 32799), true),
      'User without active TG is online');

pagerAcknowledge($db, $d, $id, 'delivered');
pagerPresence($db, $d, 104, 0);
pagerPresence($db, $d, 104, 32799);

check(pagerInbox($db, $d, true) === [],
      'Reconnect does not redeliver confirmed delivery');

$out = pagerOutbox($db, $a);

check($out[0]['queued_count'] === 0,
      'All CQ recipients released');

pagerAcknowledge($db, $b, $id, 'delivered');

check(pagerInbox($db, $b, true) === [],
      'Delivery acknowledgement');

pagerAcknowledge($db, $b, $id, 'acknowledged');

$out = pagerOutbox($db, $a);

check($out[0]['delivered_count'] === 2 &&
      $out[0]['acknowledged_count'] === 1,
      'Sender sees acknowledgement');

$retry = pagerSend($db, $a, $cq);

check($retry['duplicate'] === true &&
      $retry['message_id'] === $id,
      'Duplicate transmission prevented');

$changed = $cq;
$changed['message'] = 'Different message';

expectProblem(409, fn() => pagerSend($db, $a, $changed),
              'Conflicting request ID rejected');

$r = pagerSend(
    $db, $a, request(2, 'individual', 32799, ['PAGERTEST-D'])
);

check($r['recipient_count'] === 1 &&
      count(pagerInbox($db, $d, true)) === 1,
      'Offline recipient queued');

$r = pagerSend(
    $db, $a, request(3, 'group', 32799,
                   ['PAGERTEST-B','PAGERTEST-D'])
);

check($r['recipient_count'] === 2,
      'Multiple recipients');

pagerSend($db, $a, request(4, 'individual', 100, ['PAGERTEST-B']));

expectProblem(422,
    fn() => pagerSend(
        $db, $a, request(5, 'individual', 100, ['PAGERTEST-C'])
    ),
    'Unauthorized hidden TG recipient');

expectProblem(403,
    fn() => pagerSend(
        $db, $b, request(6, 'individual', 100, ['PAGERTEST-A'])
    ),
    'Hidden TG sender denied');

pagerSend($db, $a, request(7, 'individual', 32799, ['PAGERTEST-B']));

expectProblem(429,
    fn() => pagerSend(
        $db, $a, request(8, 'individual', 32799, ['PAGERTEST-B'])
    ),
    'Rate limit');


// Receipt options: isolated from previous rate-limit tests.

$db->query("DELETE FROM app_pager_messages");

$n = 100;

foreach ([false, true] as $delivery) {
    foreach ([false, true] as $ack) {

        $input = request(
            $n++, 'individual', 32799, ['PAGERTEST-B']
        );

        $input['require_delivery_receipt'] = $delivery;
        $input['require_ack'] = $ack;

        $sent = pagerSend($db, $a, $input);
        $id = $sent['message_id'];

        $inbox = pagerInbox($db, $b, true);

        check(count($inbox) === 1 &&
              $inbox[0]['message_id'] === $id &&
              $inbox[0]['require_delivery_receipt'] === $delivery &&
              $inbox[0]['require_ack'] === $ack,
              'Inbox receipt flags ' .
              (int)$delivery . '/' . (int)$ack);

        $out = pagerOutbox($db, $a);

        check($out[0]['message_id'] === $id &&
              $out[0]['require_delivery_receipt'] === $delivery &&
              $out[0]['require_ack'] === $ack,
              'Outbox receipt flags ' .
              (int)$delivery . '/' . (int)$ack);

        $retry = pagerSend($db, $a, $input);

        check($retry['duplicate'] === true &&
              $retry['message_id'] === $id,
              'Receipt retry is idempotent');

        $changed = $input;
        $changed['require_ack'] = !$ack;

        expectProblem(
            409,
            fn() => pagerSend($db, $a, $changed),
            'Changed receipt flag rejected'
        );

        pagerAcknowledge($db, $b, $id, 'delivered');

        $out = pagerOutbox($db, $a);

        check($out[0]['delivered_count'] === 1 &&
              $out[0]['acknowledged_count'] === 0,
              'Delivery does not imply user acknowledgement');

        pagerAcknowledge($db, $b, $id, 'acknowledged');

        $out = pagerOutbox($db, $a);

        check($out[0]['acknowledged_count'] === 1,
              'Manual acknowledgement recorded');

        check(pagerInbox($db, $b, true) === [],
              'Delivered message not pending');
    }
}

$invalid = request(
    200, 'individual', 32799, ['PAGERTEST-B']
);

$invalid['require_ack'] = 'true';

expectProblem(
    400,
    fn() => pagerSend($db, $a, $invalid),
    'Invalid receipt option rejected'
);

$invalid['require_ack'] = true;
$invalid['require_delivery_receipt'] = 1;

expectProblem(
    400,
    fn() => pagerSend($db, $a, $invalid),
    'Invalid delivery option rejected'
);

$legacy = pagerSend(
    $db, $a,
    request(201, 'individual', 32799, ['PAGERTEST-B'])
);

$out = pagerOutbox($db, $a);

check($out[0]['message_id'] === $legacy['message_id'] &&
      $out[0]['require_delivery_receipt'] === true &&
      $out[0]['require_ack'] === false,
      'Legacy client defaults preserved');

echo "PAGER RECEIPT TESTS: PASS\n";


// ===== REPLY AND AUTOMATIC ACK =====

$db->query("DELETE FROM app_pager_messages");
$db->query("DELETE FROM app_pager_presence");

$original = request(300, 'cq', 32799, []);
$original['require_ack'] = true;
$original['require_delivery_receipt'] = true;

$sent = pagerSend($db, $a, $original);
$originalId = $sent['message_id'];

check($sent['recipient_count'] === 3,
      'Reply test CQ queued');

pagerPresence($db, $b, 102, 32799);

$reply = request(
    301, 'individual', 32799, ['PAGERTEST-A']
);

$reply['message'] = 'Sporočilo prejeto.';
$reply['reply_to_message_id'] = $originalId;
$reply['require_delivery_receipt'] = true;
$reply['require_ack'] = false;

// Unauthorized user cannot reply.

expectProblem(
    404,
    fn() => pagerSend($db, $c, $reply),
    'Unreleased CQ reply rejected'
);

$wrong = $reply;
$wrong['recipients'] = ['PAGERTEST-D'];

expectProblem(
    422,
    fn() => pagerSend($db, $b, $wrong),
    'Reply to wrong recipient rejected'
);

$wrong = $reply;
$wrong['tg'] = 32720;

expectProblem(
    404,
    fn() => pagerSend($db, $b, $wrong),
    'Reply on wrong TG rejected'
);

$out = pagerOutbox($db, $a);

check($out[0]['acknowledged_count'] === 0,
      'Rejected replies do not acknowledge original');

// Valid reply.

$response = pagerSend($db, $b, $reply);
$replyId = $response['message_id'];

check($response['recipient_count'] === 1,
      'Reply reaches original sender only');

$inbox = pagerInbox($db, $a, true);

check(count($inbox) === 1 &&
      $inbox[0]['message_id'] === $replyId &&
      $inbox[0]['reply_to_message_id'] === $originalId &&
      $inbox[0]['message'] === 'Sporočilo prejeto.',
      'Reply references original message');

$out = pagerOutbox($db, $a);

check($out[0]['delivered_count'] === 1 &&
      $out[0]['acknowledged_count'] === 1 &&
      $out[0]['queued_count'] === 2,
      'Reply acknowledges only responding CQ recipient');

check(pagerInbox($db, $b, true) === [],
      'Reply marks original as delivered');

$retry = pagerSend($db, $b, $reply);

check($retry['duplicate'] === true &&
      $retry['message_id'] === $replyId,
      'Reply retry is idempotent');

$changed = $reply;
$changed['reply_to_message_id'] = null;

expectProblem(
    409,
    fn() => pagerSend($db, $b, $changed),
    'Changed reply reference rejected'
);

pagerAcknowledge($db, $a, $replyId, 'delivered');

check(pagerInbox($db, $a, true) === [],
      'Reply delivery acknowledged');

echo "PAGER REPLY TESTS: PASS\n";


// ===== RECIPIENT STATUS TESTS =====

function statusDetails(
    mysqli $db,
    array $actor,
    string $id
): array {
    $result = pagerDispatch($db, $actor, null, [
        'action' => 'recipient_status',
        'message_id' => $id
    ]);

    return array_column(
        $result['recipients'], null, 'callsign'
    );
}

$statuses = statusDetails($db, $a, $originalId);

check(count($statuses) === 3,
      'All CQ recipient statuses available');

check($statuses['PAGERTEST-B']['status'] === 'replied' &&
      $statuses['PAGERTEST-B']['replied_at'] !== null,
      'Reply status and timestamp');

check($statuses['PAGERTEST-C']['status'] === 'queued' &&
      $statuses['PAGERTEST-D']['status'] === 'queued',
      'Offline recipients show queued');

pagerPresence($db, $c, 103, 32799);

$statuses = statusDetails($db, $a, $originalId);

check($statuses['PAGERTEST-C']['status'] === 'pending_delivery' &&
      $statuses['PAGERTEST-C']['released_at'] !== null,
      'Released recipient awaits delivery');

pagerAcknowledge($db, $c, $originalId, 'delivered');

$statuses = statusDetails($db, $a, $originalId);

check($statuses['PAGERTEST-C']['status'] === 'delivered' &&
      $statuses['PAGERTEST-C']['delivered_at'] !== null,
      'Delivered status and timestamp');

pagerAcknowledge($db, $c, $originalId, 'acknowledged');

$statuses = statusDetails($db, $a, $originalId);

check($statuses['PAGERTEST-C']['status'] === 'acknowledged' &&
      $statuses['PAGERTEST-C']['acknowledged_at'] !== null,
      'Acknowledged status and timestamp');

$out = pagerOutbox($db, $a);

check($out[0]['recipient_count'] === 3 &&
      $out[0]['queued_count'] === 1 &&
      $out[0]['delivered_count'] === 2 &&
      $out[0]['acknowledged_count'] === 2 &&
      $out[0]['replied_count'] === 1,
      'Outbox aggregate status counts');

$secondReply = $reply;
$secondReply['request_id'] = 'pager-test-000302';
$secondReply['message'] = 'Drugi odgovor.';

pagerSend($db, $b, $secondReply);

$out = pagerOutbox($db, $a);

check($out[0]['replied_count'] === 1,
      'Multiple replies count as one responding recipient');

expectProblem(
    404,
    fn() => statusDetails($db, $b, $originalId),
    'Recipient cannot inspect other recipients'
);

expectProblem(
    404,
    fn() => statusDetails($db, $d, $replyId),
    'Unrelated user cannot inspect status'
);

expectProblem(
    400,
    fn() => statusDetails($db, $a, '0'),
    'Invalid message ID rejected'
);

expectProblem(
    400,
    fn() => statusDetails($db, $a, '18446744073709551616'),
    'Overflow message ID rejected'
);

expectProblem(
    404,
    fn() => statusDetails($db, $a, '18446744073709551615'),
    'Nonexistent message rejected'
);

// Protected TG access revocation.

$hidden = pagerSend(
    $db, $a,
    request(303, 'individual', 100, ['PAGERTEST-B'])
);

check(count(statusDetails(
    $db, $a, $hidden['message_id']
)) === 1, 'Authorized hidden TG status');

$db->query("
    DELETE FROM hidden_tg_permissions
    WHERE scope='client'
      AND target_id='PAGERTEST-A'
      AND tg=100
");

expectProblem(
    404,
    fn() => statusDetails($db, $a, $hidden['message_id']),
    'Revoked TG permission blocks status access'
);

echo "PAGER RECIPIENT STATUS TESTS: PASS\n";


// ===== PAGER GROUP ACL TESTS =====

$options = pagerDispatch($db, $d, null, [
    'action' => 'options'
]);

check($options['send_tgs'] === [],
      'Ordinary Pager user has no TX');

check(in_array(32799, $options['receive_tgs']),
      'Ordinary Pager user retains RX');

expectProblem(403, fn() => pagerSend(
    $db, $d, request(901, 'cq', 32799, [])
), 'Ordinary user cannot send CQ');

expectProblem(403, fn() => pagerSend(
    $db, $d, request(902, 'individual', 32799, ['PAGERTEST-A'])
), 'Ordinary user cannot send individual message');

$blockedReply = request(903, 'individual', 32799, ['PAGERTEST-A']);
$blockedReply['reply_to_message_id'] = $originalId;

expectProblem(403, fn() => pagerSend(
    $db, $d, $blockedReply
), 'Ordinary user cannot send text reply');

pagerPresence($db, $d, 104, 0);

check(in_array($originalId, array_column(
    pagerInbox($db, $d, true), 'message_id'
)), 'Ordinary user receives queued CQ');

pagerAcknowledge($db, $d, $originalId, 'acknowledged');

check(statusDetails($db, $a, $originalId)
    ['PAGERTEST-D']['status'] === 'acknowledged',
    'Ordinary user can acknowledge message');

$db->query("
    INSERT INTO users
        (id,Username,Password,level,Is_admin,Firstname,lastname,email)
    VALUES
        (9001,'TEST-WEB-ADMIN','test-only',0,1,'','','')
");

$db->query("
    INSERT INTO app_pager_portal_links
        (portal_user_id,app_user_id,enabled,admin_only)
    VALUES (9001,4,1,1)
");

$web = pagerPortalActor($db, 9001);

check(!pagerAdminTx($db, $d),
      'Web admin link does not grant mobile TX');

check(pagerAdminTx($db, $web),
      'Authenticated portal administrator has TX');

$sent = pagerSend($db, $web,
    request(904, 'individual', 32799, ['PAGERTEST-A'])
);

check($sent['recipient_count'] === 1,
      'Portal administrator can send');

$db->query("UPDATE users SET Is_admin=0 WHERE id=9001");

check(!pagerAdminTx($db, $web),
      'Portal admin revocation blocks TX');

$db->query("
    DELETE FROM app_group_members
    WHERE user_id=4 AND group_id=2
");

check(pagerUser($db, 4) === null,
      'Removing PAGER membership disables access');

check(!in_array('PAGERTEST-D', pagerOnline($db, $a, 32799)),
      'Disabled Pager user absent from directory');

echo "PAGER GROUP ACL TESTS: PASS\n";

echo "PAGER FUNCTIONAL TESTS: PASS\n";
