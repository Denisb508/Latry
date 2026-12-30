<?php
declare(strict_types=1);

require_once __DIR__ . '/pager_api.php';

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

check(pagerOnline($db, $a, 32799) === ['PAGERTEST-B'],
      'Online user selection by TG');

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

check($r['recipient_count'] === 1,
      'CQ reaches selected TG only');

$id = $r['message_id'];

$inbox = pagerInbox($db, $b, true);

check(count($inbox) === 1 &&
      $inbox[0]['message'] === 'Pozdrav, ščž!',
      'UTF-8 message received');

check(pagerInbox($db, $c) === [],
      'Other TG receives nothing');

expectProblem(404,
    fn() => pagerAcknowledge($db, $c, $id, 'acknowledged'),
    'Non-recipient cannot acknowledge');

pagerAcknowledge($db, $b, $id, 'delivered');

check(pagerInbox($db, $b, true) === [],
      'Delivery acknowledgement');

pagerAcknowledge($db, $b, $id, 'acknowledged');

$out = pagerOutbox($db, $a);

check($out[0]['delivered_count'] === 1 &&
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

echo "PAGER FUNCTIONAL TESTS: PASS\n";
