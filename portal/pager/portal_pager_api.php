<?php
declare(strict_types=1);

ini_set('display_errors', '0');

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}


header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

require_once __DIR__ . '/latry_api_auth.php';
require_once '/opt/svxportal/latry-pager/pager_portal_auth.php';
require_once '/opt/svxportal/latry-pager/pager_portal_directory.php';

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        latryJsonFail(405, 'POST required');
    }

    $portalId = pagerPortalId();

    $expected = $_SESSION['latry_pager_csrf'] ?? '';
    $provided = $_SERVER['HTTP_X_PAGER_CSRF'] ?? '';

    if (!is_string($expected) || $expected === '' ||
        !hash_equals($expected, $provided)) {
        latryJsonFail(403, 'Invalid CSRF token');
    }

    session_write_close();

    $contentType = strtolower(trim(explode(
        ';', $_SERVER['CONTENT_TYPE'] ?? ''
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

    $link->set_charset('utf8mb4');

    $actor = pagerPortalActor($link, $portalId);

    $result = pagerDispatch($link, $actor, null, $input);

    if (($input['action'] ?? '') === 'online') {
        $result['svx_users'] = pagerPortalReflectorUsers(
            $link, $actor, $portalId, (int)$input['tg']
        );
    }

    echo json_encode(
        ['ok' => true] + $result,
        JSON_UNESCAPED_UNICODE |
        JSON_INVALID_UTF8_SUBSTITUTE |
        JSON_THROW_ON_ERROR
    );

} catch (PagerProblem $e) {
    latryJsonFail($e->httpStatus, $e->getMessage());

} catch (Throwable $e) {
    error_log('Portal Pager: ' . $e->getMessage());
    latryJsonFail(500, 'Pager server error');
}
