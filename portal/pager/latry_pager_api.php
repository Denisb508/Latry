<?php
declare(strict_types=1);

ini_set('display_errors', '0');

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

require_once __DIR__ . '/latry_api_auth.php';
require_once '/opt/svxportal/latry-pager/pager_api.php';

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        latryJsonFail(405, 'POST required');
    }

    $contentType = strtolower(trim(explode(
        ';',
        $_SERVER['CONTENT_TYPE'] ?? ''
    )[0]));

    if ($contentType !== 'application/json') {
        latryJsonFail(415, 'JSON required');
    }

    $raw = file_get_contents('php://input', false, null, 0, 8193);

    if ($raw === false || strlen($raw) > 8192) {
        latryJsonFail(413, 'Request too large');
    }

    $input = json_decode($raw, true);

    if (!is_array($input) || array_is_list($input)) {
        latryJsonFail(400, 'Invalid JSON');
    }

    $auth = latryAuthenticate();

    $uid = (int)$auth['user_id'];
    $tokenId = (int)$auth['token_id'];

    $link->set_charset('utf8mb4');

    $actor = pagerUser($link, $uid);

    if (!$actor) {
        latryJsonFail(403, 'Account unavailable');
    }

    $stmt = $link->prepare("
        SELECT id FROM app_tokens
        WHERE id=? AND user_id=?
          AND enabled=1
          AND deleted_at IS NULL
          AND (expires_at IS NULL OR expires_at>NOW())
    ");

    $stmt->bind_param('ii', $tokenId, $uid);
    $stmt->execute();

    $valid = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$valid) {
        latryJsonFail(401, 'Invalid token');
    }

    $result = pagerDispatch(
        $link,
        $actor,
        $tokenId,
        $input
    );

    echo json_encode(
        ['ok' => true] + $result,
        JSON_UNESCAPED_UNICODE |
        JSON_INVALID_UTF8_SUBSTITUTE |
        JSON_THROW_ON_ERROR
    );

} catch (PagerProblem $e) {
    latryJsonFail($e->httpStatus, $e->getMessage());

} catch (Throwable $e) {
    error_log('Latry Pager: ' . $e->getMessage());
    latryJsonFail(500, 'Pager server error');
}
