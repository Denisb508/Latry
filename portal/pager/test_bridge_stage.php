<?php
declare(strict_types=1);

require_once __DIR__ . '/pager_bridge_ingest.php';
require_once __DIR__ . '/pager_api.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$db = new mysqli(
    'localhost', 'root', '', 'svxportal_pager_stage'
);
$db->set_charset('utf8mb4');

function verify(bool $ok, string $test): void
{
    if (!$ok) {
        throw new RuntimeException("FAIL: $test");
    }
    echo "PASS: $test\n";
}

function denied(callable $fn, string $test): void
{
    try {
        $fn();
    } catch (PagerProblem $e) {
        verify($e->httpStatus === 403, $test);
        return;
    }
    throw new RuntimeException("FAIL: $test");
}

$key = 'frn-obala';
$event = hash('sha256', 'frn-obala-20261230-235608-test');

$send = fn() => pagerBridgeIngest(
    $db, $key, $event, 'room_public',
    'OB508CROSS', 'LATRYFRN-CHECK-OBA'
);

denied($send, 'Disabled bridge cannot send');

try {
    // Simulated authorization ONLY in the staging database.
    $db->query("
        UPDATE app_pager_bridges
        SET enabled=1,inbound_enabled=1,public_format_verified=1
        WHERE bridge_key='frn-obala'
    ");

    denied(fn() => pagerBridgeIngest(
        $db, $key, $event, 'private',
        'OB508CROSS', 'PRIVATE-TEST'
    ), 'Private message blocked');

    $sent = $send();
    $retry = $send();

    verify(
        $sent['message_id'] === $retry['message_id'],
        'Duplicate FRN event prevented'
    );

    print_r($sent);

    $bridge = $db->query("
        SELECT id,service_user_id
        FROM app_pager_bridges
        WHERE bridge_key='frn-obala'
    ")->fetch_assoc();

    $actor = pagerUser($db, (int)$bridge['service_user_id']);

    $input = [
        'action' => 'send',
        'tg' => 327,
        'mode' => 'cq',
        'message' => 'Wrong TG test',
        'request_id' => 'bridge-test-wrong-tg-001'
    ];

    denied(fn() => pagerSend(
        $db, $actor, $input, (int)$bridge['id']
    ), 'Obala cannot send to Slovenija TG');

    $input['tg'] = 3276;
    $input['bridge_id'] = (int)$bridge['id'];

    denied(fn() => pagerDispatch(
        $db, $actor, null, $input
    ), 'Bridge authorization cannot be used through normal API');

} finally {
    $db->query("
        UPDATE app_pager_bridges
        SET enabled=0,inbound_enabled=0,public_format_verified=0
        WHERE bridge_key='frn-obala'
    ");
}

echo "FRN BRIDGE STAGE TESTS: PASS\n";
