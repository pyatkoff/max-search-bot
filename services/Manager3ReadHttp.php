<?php
declare(strict_types=1);

require_once __DIR__.'/Manager3ConversationSnapshot.php';
require_once __DIR__.'/Manager3InboxSnapshot.php';

/** Passive adapter. No public entry point or modification of the demo shell. */
final class Manager3ReadHttp
{
    /**
     * Hand the opaque value only to the already admitted page, never in a URL.
     * A login can replace the session cookie while retaining its CSRF value.
     * This is a precondition for a read, never a source of identity or access.
     */
    public static function binding(): ?string
    {
        $actor = ManagerHttp::managerId();
        $csrf = ManagerHttp::csrf();
        if (session_status() !== PHP_SESSION_ACTIVE || session_id() === '' || $actor < 1 || $csrf === '') return null;
        return hash_hmac('sha256', 'manager3-read-v1|'.$actor.'|'.$csrf, session_id());
    }

    /** Invoke with the canonical Manager configuration loaded, before session start. */
    public static function serve(): never
    {
        // ManagerHttp can exit during an unlocked session recheck. A stale read
        // must neither replace a newer login cookie nor inherit a public limiter.
        header_register_callback(static function(): void {
            header_remove('Set-Cookie');
            header('Cache-Control: no-store');
            header('Vary: Cookie');
            header('Content-Type: application/json; charset=utf-8');
            header('X-Content-Type-Options: nosniff');
        });
        try {
            if (($_SERVER['SCRIPT_NAME'] ?? '') !== '/manager/manager3-read.php'
                || ($_SERVER['REQUEST_URI'] ?? '') !== '/manager/manager3-read.php') self::deny(404);
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
                header('Allow: POST');
                self::deny(405);
            }
            if (($_SERVER['HTTP_X_MANAGER3_READ'] ?? '') !== '1'
                || ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? 'same-origin') !== 'same-origin') self::deny(403);
            if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') self::deny(415);
            $raw = file_get_contents('php://input', false, null, 0, 2049);
            if ($raw === false || strlen($raw) > 2048) self::deny(400);
            $body = json_decode($raw, true, 4);
            $action = $body['action'] ?? null;
            $cid = $body['conversation_id'] ?? null;
            if ($action === 'inbox') {
                if (count($body) !== 2) self::deny(400);
            } elseif ($action === 'conversation') {
                if (count($body) !== 3 || !is_int($cid) || $cid < 1 || $cid > 9007199254740991) self::deny(400);
            } else {
                self::deny(400);
            }
            $csrf = $body['csrf'] ?? null;
            $binding = $_SERVER['HTTP_X_MANAGER3_BINDING'] ?? '';
            if (!is_string($csrf) || $csrf === '' || !preg_match('/^[0-9a-f]{64}$/D', $binding)) self::deny(403);
            $cookie = $_COOKIE['anytour_manager_panel'] ?? null;
            if (!is_string($cookie) || $cookie === '') self::deny(401);
            if (session_status() !== PHP_SESSION_NONE) self::deny(503);
            ManagerHttp::startJson();
            $actor = ManagerHttp::managerId();
            if ($actor < 1 || !hash_equals($cookie, session_id())) self::deny(401);
            if (!ManagerHttp::validCsrf($csrf) || !hash_equals(self::binding() ?? '', $binding)) self::deny(403);
            $data = $action === 'inbox'
                ? Manager3InboxSnapshot::fromSession($csrf)
                : Manager3ConversationSnapshot::fromSession($cid, $csrf);
            if (!$data || $data['viewer_id'] !== $actor) self::deny(403);
            // Each snapshot validates access *after* its last session wait.
            // Starting another session here could make that authorization stale.
            ManagerHttp::respond($data);
        } catch (Throwable $ignored) {
            self::deny(503);
        }
    }

    private static function deny(int $status): never
    {
        if (session_status() === PHP_SESSION_ACTIVE) session_abort();
        ManagerHttp::respond(['ok'=>false,'error'=>'unavailable'], $status);
    }
}
