<?php
declare(strict_types=1);

require_once __DIR__ . '/pager_bridge_ingest.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$lab = $argv[1] ?? '';
if (!preg_match('/^svxportal_pager_test_[0-9_]+$/D', $lab)) {
    throw new RuntimeException('Invalid test database');
}

$db = new mysqli('localhost', 'root', '', $lab);
$db->set_charset('utf8mb4');

function verify(bool $ok, string $test): void
{
    if (!$ok) {
        throw new RuntimeException("FAIL: $test");
    }
    echo "PASS: $test\n";
}

$db->query("
    INSERT INTO app_users (id,callsign,enabled) VALUES
    (9101,'BRTEST-ADMIN',1),
    (9102,'BRTEST-RX',1),
    (9103,'BRTEST-SLO',1),
    (9104,'BRTEST-OBA',1),
    (9105,'BRTEST-HIDDEN',1)
");

$db->query("
    INSERT INTO app_group_members (user_id,group_id)
    SELECT u.id,g.id
    FROM app_users u
    JOIN app_groups g ON g.code='PAGER'
    WHERE u.id BETWEEN 9101 AND 9105
");

$db->query("
    INSERT INTO app_group_members (user_id,group_id)
    SELECT 9101,id FROM app_groups WHERE code='ADMIN'
");

$db->query("
    INSERT INTO app_tokens (id,user_id,token_hash,enabled)
    SELECT id+10000,id,
           UNHEX(SHA2(CONCAT('bridge-test-',id),256)),1
    FROM app_users WHERE id IN (9101,9102)
");

$db->query("
    INSERT INTO app_user_controls
        (user_id,tx_prohibit,rx_prohibit)
    VALUES (9103,0,1),(9104,0,1),(9105,0,1)
");

$db->query("
    INSERT INTO Talkgroup (TG,TXT,Collor) VALUES
    (327,'Test Slovenija',''),
    (3276,'Test Obala',''),
    (777001,'Test hidden','')
");

$db->query("
    INSERT INTO hidden_tg_permissions
        (scope,target_id,tg,can_view,can_select,can_tx)
    VALUES
        ('client','BRTEST-ADMIN',777001,1,1,1),
        ('client','BRTEST-RX',777001,1,1,0)
");

$db->query("
    INSERT INTO app_pager_bridges
        (bridge_key,protocol,source_system,source_room,tg,service_user_id)
    VALUES
        ('test-slo','frn','lab','Slovenija',327,9103),
        ('test-oba','frn','lab','Obala',3276,9104),
        ('test-hidden','frn','lab','Hidden',777001,9105)
");

$a = pagerUser($db,9101);
$b = pagerUser($db,9102);

function sendTest(
    mysqli $db, array $actor, int $n, int $tg,
    string $mode='cq', array $targets=[]
): array {
    $result = pagerSend($db,$actor,[
        'request_id'=>sprintf('bridge-test-%06d',$n),
        'mode'=>$mode,
        'tg'=>$tg,
        'recipients'=>$targets,
        'message'=>'FRN laboratory test'
    ]);

    // Keep repeated laboratory tests outside the rate-limit window.
    $id = (string)$result['message_id'];
    $stmt = $db->prepare("
        UPDATE app_pager_messages
        SET created_at=UTC_TIMESTAMP(6)-INTERVAL 1 DAY
        WHERE id=?
    ");
    $stmt->bind_param('s',$id);
    $stmt->execute();
    $stmt->close();

    return $result;
}

function destinations(mysqli $db,array $message): array
{
    $id = (string)$message['message_id'];
    $stmt = $db->prepare("
        SELECT b.bridge_key FROM app_pager_bridge_outbox o
        JOIN app_pager_bridges b ON b.id=o.bridge_id
        WHERE o.message_id=?
        ORDER BY b.bridge_key
    ");
    $stmt->bind_param('s',$id);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    return array_column($rows,'bridge_key');
}

verify(destinations($db,sendTest($db,$a,1,327)) === [],
       'Disabled bridge cannot queue');

$db->query("
    UPDATE app_pager_bridges SET enabled=1,outbound_enabled=1
");

verify(destinations($db,sendTest($db,$a,2,327)) === [],
       'Unverified outbound format cannot queue');

$db->query("
    UPDATE app_pager_bridges SET outbound_format_verified=1
");

$r = sendTest($db,$a,3,327);
verify(destinations($db,$r) === ['test-slo'],
       'TG327 routes only to Slovenija');

$r = sendTest($db,$a,3,327);
verify($r['duplicate'] && destinations($db,$r) === ['test-slo'],
       'Retry does not duplicate FRN queue');

$r = sendTest($db,$a,4,3276);
verify(destinations($db,$r) === ['test-oba'],
       'TG3276 routes only to Obala');

verify(destinations($db,
    sendTest($db,$a,5,327,'individual',['BRTEST-RX'])
) === [], 'Individual message stays in Latry');

verify(destinations($db,
    sendTest($db,$a,6,327,'group',['BRTEST-RX'])
) === [], 'Group message stays in Latry');

verify(destinations($db,sendTest($db,$a,7,777001)) === [],
       'Hidden TG cannot forward to public bridge');

$denied = false;
try {
    sendTest($db,$b,8,327);
} catch (PagerProblem $e) {
    $denied = $e->httpStatus === 403;
}

verify($denied,'RX-only user cannot forward CQ');

$db->query("
    UPDATE app_pager_bridges
    SET inbound_enabled=1,public_format_verified=1
    WHERE bridge_key='test-oba'
");

$r = pagerBridgeIngest(
    $db,'test-oba',hash('sha256','frn-origin-test'),
    'room_public','BRTEST-REMOTE','FRN origin test'
);

verify(destinations($db,$r) === [],
       'FRN-origin message cannot return to FRN');

$count = (int)$db->query("
    SELECT COUNT(*) AS n FROM app_pager_bridge_outbox
")->fetch_assoc()['n'];

verify($count === 2,'Exactly two outbound jobs created');

echo "FRN OUTBOX TESTS: PASS\n";
