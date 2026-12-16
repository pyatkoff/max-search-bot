<?php
declare(strict_types=1);

require_once __DIR__.'/Manager3ReadApp.php';
require_once __DIR__.'/Manager3ReadV1.php';

/** Passive Manager3 reads. The endpoint supplies the canonical session starter. */
final class Manager3ReadHttp
{
    public static function binding(): ?string
    {
        return Manager3ReadApp::binding();
    }

    /** Invoke with the canonical Manager configuration loaded, before session start. */
    public static function serve(Closure $start): never
    {
        // ManagerHttp can exit during an unlocked session recheck. A stale read
        // must neither replace a newer login cookie nor inherit a public limiter.
        $type = 'application/json; charset=utf-8';
        header_register_callback(static function() use (&$type): void {
            header_remove('Set-Cookie');
            header('Cache-Control: no-store');
            header('Vary: Cookie');
            header('Content-Type: '.$type);
            header('X-Content-Type-Options: nosniff');
        });
        try {
            if (($_SERVER['SCRIPT_NAME'] ?? '') !== '/manager/manager3-read.php'
                || ($_SERVER['REQUEST_URI'] ?? '') !== '/manager/manager3-read.php') self::deny(404);
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
                header('Allow: POST');
                self::deny(405);
            }
            if (($_SERVER['HTTP_X_MANAGER3_READ'] ?? '') !== Manager3ReadV1::VERSION
                || ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? 'same-origin') !== 'same-origin') self::deny(403);
            if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') self::deny(415);
            $raw = file_get_contents('php://input', false, null, 0, 2049);
            if ($raw === false || strlen($raw) > 2048) self::deny(400);
            $body = json_decode($raw, true, 4);
            $action = $body['action'] ?? null;
            $cid = $body['conversation_id'] ?? null;
            if ($action === 'session') {
                // A shell has no CSRF yet. Never return any business data on this path.
                if (count($body) !== 1) self::deny(400);
                if (($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') !== 'same-origin'
                    || isset($_SERVER['HTTP_X_MANAGER3_BINDING'])) self::deny(403);
            } elseif ($action === 'inbox') {
                if (count($body) !== 2) self::deny(400);
            } elseif ($action === 'attachment') {
                $mid = $body['message_id'] ?? null;
                $index = $body['attachment'] ?? null;
                $revision = $body['revision'] ?? null;
                if (count($body) !== 6 || !is_int($cid) || $cid < 1 || $cid > 9007199254740991
                    || !is_int($mid) || $mid < 1 || $mid > 9007199254740991
                    || !is_int($index) || $index < 0 || $index > 20
                    || !is_string($revision) || !preg_match('/^[a-f0-9]{64}$/D',$revision)) self::deny(400);
            } elseif ($action === 'conversation') {
                if (count($body) !== 3 || !is_int($cid) || $cid < 1 || $cid > 9007199254740991) self::deny(400);
            } else {
                self::deny(400);
            }
            $csrf = $body['csrf'] ?? null;
            $binding = $_SERVER['HTTP_X_MANAGER3_BINDING'] ?? '';
            if ($action !== 'session' && (!is_string($csrf) || $csrf === ''
                || !preg_match('/^[0-9a-f]{64}$/D', $binding))) self::deny(403);
            $cookie = $_COOKIE['anytour_manager_panel'] ?? null;
            if (!is_string($cookie) || $cookie === '') self::deny(401);
            if (session_status() !== PHP_SESSION_NONE) self::deny(503);
            // Take the release snapshot before starting the session. No registry
            // wait may intervene between the final ACL check and the response.
            if ($action === 'conversation') {
                require_once __DIR__.'/Manager3WorkspaceAssets.php';
                $profile = Manager3WorkspaceAssets::transcriptProfile(dirname(__DIR__));
            }
            $app = new Manager3ReadApp($start, $cookie);
            if ($action === 'session') {
                $session = $app->session();
                header('X-Manager3-Read: '.Manager3ReadV1::VERSION);
                ManagerHttp::respond($session);
            }
            if ($action === 'attachment') {
                $file = $app->attachment($csrf, $binding, $cid, $mid, $index, $revision);
                // Telegram wraps some audio and documents as octet-stream.
                // Only types on the byte-verified allowlist below are rendered.
                if ($file['mime'] === 'application/octet-stream') {
                    $probe = fread($file['stream'],8192);
                    rewind($file['stream']);
                    if ($probe) $file['mime'] = (new finfo(FILEINFO_MIME_TYPE))->buffer($probe);
                }
                if ($file['mime'] === 'audio/x-wav') $file['mime'] = 'audio/wav';
                $type = in_array($file['mime'], ['image/jpeg','image/png','image/webp','image/gif',
                    'audio/mpeg','audio/mp4','audio/ogg','audio/wav','audio/webm','video/mp4','video/webm',
                    'application/pdf'],true) ? $file['mime'] : 'application/octet-stream';
                header('X-Manager3-Read: '.Manager3ReadV1::VERSION);
                header('Content-Security-Policy: sandbox');
                header('Content-Disposition: attachment');
                header('Content-Length: '.(int)$file['size']);
                try { fpassthru($file['stream']); } finally { fclose($file['stream']); }
                exit;
            }
            [$data, $digest] = Manager3ReadV1::read($app, $csrf, $binding,
                $action === 'conversation' ? $cid : null, $profile ?? null,
                $_SERVER['HTTP_X_MANAGER3_TRANSCRIPT'] ?? '');
            if (isset($profile)) header('X-Manager3-Profile: '.$profile);
            if ($digest !== null) header('X-Manager3-Transcript: '.$digest);
            header('X-Manager3-Read: '.Manager3ReadV1::VERSION);
            ManagerHttp::respond($data);
        } catch (Manager3ReadDenied $denied) {
            self::deny($denied->getCode());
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
