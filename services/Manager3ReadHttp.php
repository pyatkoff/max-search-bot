<?php
declare(strict_types=1);

if (!interface_exists('Manager3ReadPortV1', false)) require_once __DIR__.'/Manager3ReadPortV1.php';
require_once __DIR__.'/Manager3ReadV1.php';

/** HTTP v1 depends only on the versioned port and wire projection. */
final class Manager3ReadHttp
{
    public static function serve(Manager3ReadHostV1 $host): never
    {
        // The host can exit during an unlocked session recheck. A stale read
        // must neither replace a newer login cookie nor inherit a public limiter.
        $type = 'application/json; charset=utf-8';
        header_register_callback(static function() use (&$type): void {
            header_remove('Set-Cookie');
            header('X-Manager3-Contract: '.Manager3ReadV1::VERSION);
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
            $viewManager = null;
            $feed = null;
            if ($action === 'ideas' && array_key_exists('feed', $body)) {
                if (!Manager3ReadV1::validFeed($body['feed'])) self::deny(400);
                $feed = $body['feed'];
                unset($body['feed']);
            }
            if (($action === 'ideas' || $action === 'perspective_reason') && array_key_exists('view_manager_id', $body)) {
                $viewManager = $body['view_manager_id'];
                if (!is_int($viewManager) || $viewManager < 1 || $viewManager > 9007199254740991) self::deny(400);
                unset($body['view_manager_id']);
            }
            $page = 1;
            if ($action === 'session') {
                // A shell has no CSRF yet. Never return any business data on this path.
                if (count($body) !== 1) self::deny(400);
                if (($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') !== 'same-origin'
                    || isset($_SERVER['HTTP_X_MANAGER3_BINDING'])) self::deny(403);
            } elseif ($action === 'ideas' && array_key_exists('page', $body)) {
                $page = $body['page'];
                if (count($body) !== 3 || !is_int($page) || $page < 1 || $page > 9007199254740991) self::deny(400);
            } elseif ($action === 'inbox' || $action === 'ideas' || $action === 'perspectives') {
                if (count($body) !== 2) self::deny(400);
            } elseif ($action === 'attachment') {
                $mid = $body['message_id'] ?? null;
                $index = $body['attachment'] ?? null;
                $revision = $body['revision'] ?? null;
                if (count($body) !== 6 || !is_int($cid) || $cid < 1 || $cid > 9007199254740991
                    || !is_int($mid) || $mid < 1 || $mid > 9007199254740991
                    || !is_int($index) || $index < 0 || $index > 20
                    || !is_string($revision) || !preg_match('/^[a-f0-9]{64}$/D',$revision)) self::deny(400);
            } elseif ($action === 'conversation' || $action === 'perspective_reason') {
                if (count($body) !== 3 || !is_int($cid) || $cid < 1 || $cid > 9007199254740991
                    || ($action === 'perspective_reason' && $viewManager === null)) self::deny(400);
            } else {
                self::deny(400);
            }
            $csrf = $body['csrf'] ?? null;
            $binding = $_SERVER['HTTP_X_MANAGER3_BINDING'] ?? '';
            if ($action !== 'session' && (!is_string($csrf) || $csrf === ''
                || !preg_match('/^[0-9a-f]{64}$/D', $binding))) self::deny(403);
            $app = $host->connect();
            // Resolve the release before the APP opens a session, never after its final ACL check.
            $profile = $action === 'conversation' ? $host->transcriptProfile() : null;
            if ($action === 'session') {
                $session = $app->session();
                header('X-Manager3-Read: '.Manager3ReadV1::VERSION);
                header('X-Manager3-Ghost-Watch: 1');
                header('X-Manager3-Ghost-Diagnostics: 1');
                if (Manager3ReadV1::supportsIdeas($app)) header('X-Manager3-Ideas: 1');
                if (Manager3ReadV1::supportsFeeds($app)) header('X-Manager3-Feeds: 1');
                if (Manager3ReadV1::supportsPerspective($app) && $app->canSelectManager()) {
                    header('X-Manager3-Perspective: 1');
                    if (Manager3ReadV1::supportsReason($app)) header('X-Manager3-Perspective-Reason: 1');
                }
                $host->respond($session, 200);
            }
            $salesChecks = ($_SERVER['HTTP_X_MANAGER3_SALES_CHECKS'] ?? '') === '1';
            if ($action === 'perspectives' || $viewManager !== null) {
                $data = $action === 'perspective_reason'
                    ? Manager3ReadV1::perspectiveReason($app, $csrf, $binding, $viewManager, $cid)
                    : Manager3ReadV1::perspective($app, $csrf, $binding, $viewManager, $page, $salesChecks, $feed);
                header('X-Manager3-Read: '.Manager3ReadV1::VERSION);
                $host->respond($data, 200);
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
                $action === 'conversation' ? $cid : null, $profile,
                $_SERVER['HTTP_X_MANAGER3_TRANSCRIPT'] ?? '', $ghostOwner, $action === 'ideas', $page, $salesChecks, $feed);
            if ($ghostOwner) header('X-Manager3-Ghost-Owner: 1');
            if (isset($profile)) header('X-Manager3-Profile: '.$profile);
            if ($digest !== null) header('X-Manager3-Transcript: '.$digest);
            header('X-Manager3-Read: '.Manager3ReadV1::VERSION);
            $host->respond($data, 200);
        } catch (Manager3ReadDenied $denied) {
            $status = $denied->getCode();
        } catch (Throwable $ignored) {
            $status = 503;
        }
        $host->respond(['ok'=>false,'error'=>'unavailable'], $status);
    }

    private static function deny(int $status): never
    {
        throw new Manager3ReadDenied('unavailable', $status);
    }
}
