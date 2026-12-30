<?php
declare(strict_types=1);

require_once __DIR__ . '/pager_portal_auth.php';

function pagerPortalReflectorUsers(
    mysqli $db,
    array $actor,
    int $portalId,
    int $tg
): ?array {
    if (!pagerCanUseTg($db, $actor, $tg, true)) {
        throw new PagerProblem(403, 'TG not permitted');
    }

    $stmt = $db->prepare("
        SELECT Is_admin FROM users WHERE id=?
    ");
    $stmt->bind_param('i', $portalId);
    $stmt->execute();
    $portal = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$portal || (int)$portal['Is_admin'] !== 1) {
        return [];
    }

    $ctx = stream_context_create([
        'http' => [
            'timeout' => 3,
            'follow_location' => 0
        ]
    ]);

    $raw = @file_get_contents(
        'http://127.0.0.1:8080/status',
        false, $ctx, 0, 5242881
    );

    if ($raw === false || strlen($raw) > 5242880) {
        return null;
    }

    $data = json_decode($raw);

    if (!isset($data->nodes) ||
        !is_object($data->nodes)) {
        return null;
    }

    $active = [];

    foreach ($data->nodes as $call => $node) {
        $active[strtoupper(trim((string)$call))] = true;
    }

    $rows = $db->query("
        SELECT id, callsign
        FROM app_users
        WHERE enabled=1 AND deleted_at IS NULL
    ");

    $users = [];

    while ($row = $rows->fetch_assoc()) {
        $call = strtoupper(trim($row['callsign']));

        if (!isset($active[$call])) {
            continue;
        }

        $user = pagerUser($db, (int)$row['id']);

        if ($user && pagerCanUseTg($db, $user, $tg)) {
            $users[] = $user['callsign'];
        }
    }

    $users = array_values(array_unique($users));
    sort($users);

    return $users;
}
