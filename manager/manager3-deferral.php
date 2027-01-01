<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/config.php';
require_once __DIR__.'/lib/ManagerHttp.php';
require_once dirname(__DIR__).'/services/Manager3IdeaDeferral.php';

header_register_callback(static function(): void {
    header_remove('Set-Cookie');
    header('Cache-Control: no-store');
    header('Vary: Cookie');
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
});

$deny = static function(int $status): never {
    throw new Manager3ReadDenied('unavailable', $status);
};
try {
    $route = '/manager/manager3-deferral.php';
    if (($_SERVER['SCRIPT_NAME'] ?? '') !== $route || ($_SERVER['REQUEST_URI'] ?? '') !== $route) $deny(404);
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: POST');
        $deny(405);
    }
    $host = strtolower($_SERVER['HTTP_HOST'] ?? '');
    $scheme = PHP_SAPI === 'cli-server' && preg_match('/\A(?:127\.0\.0\.1|localhost)(?::[0-9]+)?\z/', $host)
        ? 'http://' : 'https://';
    $binding = $_SERVER['HTTP_X_MANAGER3_BINDING'] ?? '';
    if (($_SERVER['HTTP_X_MANAGER3_DEFERRAL'] ?? '') !== '1'
        || ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') !== 'same-origin'
        || (isset($_SERVER['HTTP_ORIGIN']) && strtolower($_SERVER['HTTP_ORIGIN']) !== $scheme.$host)
        || !preg_match('/\A[0-9a-f]{64}\z/', $binding)) $deny(403);
    if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') $deny(415);
    $raw = file_get_contents('php://input', false, null, 0, 2049);
    if ($raw === false || strlen($raw) > 2048) $deny(400);
    $body = json_decode($raw, true, 4);
    $action = $body['action'] ?? null;
    $id = $body['conversation_id'] ?? null;
    $version = $body['version'] ?? null;
    $plan = $action === 'plan';
    $outcome = $body['outcome'] ?? null;
    $until = $body['until'] ?? null;
    if (!is_array($body) || count($body) !== ($plan ? 6 : 4)
        || !in_array($action, ['defer','restore','check','reopen','plan'], true)
        || ($plan && (!in_array($outcome, Manager3InboxSnapshot::REVIEW_OUTCOMES, true)
            || !is_int($until) || $until < 1 || $until > 9007199254740991))
        || !is_int($id) || $id < 1 || $id > 9007199254740991
        || !is_string($version) || !preg_match('/\A[0-9a-f]{64}\z/', $version)) $deny(400);
    $csrf = $body['csrf'] ?? null;
    if (!is_string($csrf) || $csrf === '') $deny(403);
    ManagerHttp::respond(Manager3IdeaDeferral::change(ManagerHttp::startJson(...), $csrf, $binding, $id, $action, $version, $outcome, $until));
} catch (Manager3ReadDenied $denied) {
    $status = $denied->getCode();
} catch (Throwable $ignored) {
    $status = 503;
}
if (session_status() === PHP_SESSION_ACTIVE) session_abort();
ManagerHttp::respond(['ok'=>false, 'error'=>'unavailable'], $status);
