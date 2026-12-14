<?php
declare(strict_types=1);

require_once __DIR__.'/Manager3ConversationSnapshot.php';
require_once __DIR__.'/Manager3InboxSnapshot.php';

/** Passive Manager3 reads. The endpoint supplies the canonical session starter. */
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
            if (($_SERVER['HTTP_X_MANAGER3_READ'] ?? '') !== '1'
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
            } elseif ($action === 'idea_answer') {
                $mid = $body['message_id'] ?? null;
                if (count($body) !== 4 || !is_int($cid) || $cid < 1 || $cid > 9007199254740991
                    || !is_int($mid) || $mid < 1 || $mid > 9007199254740991) self::deny(400);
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
            $start();
            $actor = ManagerHttp::managerId();
            if ($actor < 1 || !hash_equals($cookie, session_id())) self::deny(401);
            if ($action === 'session') self::session($actor);
            if (!ManagerHttp::validCsrf($csrf) || !hash_equals(self::binding() ?? '', $binding)) self::deny(403);
            if ($action === 'attachment') {
                $file = Manager3ConversationSnapshot::openAttachment($cid,$mid,$index,$revision,$csrf);
                if ($file === null) self::deny(403);
                if (!$file) self::deny(404);
                if (!empty($file['too_large'])) self::deny(413);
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
                header('Content-Security-Policy: sandbox');
                header('Content-Disposition: attachment');
                header('Content-Length: '.(int)$file['size']);
                try { fpassthru($file['stream']); } finally { fclose($file['stream']); }
                exit;
            }
            $data = $action === 'inbox'
                ? Manager3InboxSnapshot::fromSession($csrf)
                : Manager3ConversationSnapshot::fromSession($cid, $csrf);
            if (!$data || $data['viewer_id'] !== $actor) self::deny(403);
            // Each snapshot validates access *after* its last session wait.
            // Starting another session here could make that authorization stale.
            if ($action === 'idea_answer') {
                // Use exactly the selected conversation's authorization and draft
                // checks. No transcript or attachment handles leave this projection.
                $last = $data['messages'][array_key_last($data['messages'])] ?? null;
                $ghost = $data['ghost_audit'];
                $matches = $ghost && $data['current_source_id'] === $mid
                    && $last && $last['id'] === $mid && $last['sender_type'] === 'customer'
                    && $ghost['latest_message_id'] === $mid && $ghost['last_tourist_message_id'] === $mid;
                // The card contains at most 240 characters. A matching prefix cannot certify a longer question.
                if ($matches && !preg_match('/^.{1,240}$/usD', $last['text'])) $matches=false;
                $data = ['ok'=>true,'viewer_id'=>$actor,'conversation_id'=>$cid,'message_id'=>$mid,
                    'channel'=>$data['conversation']['channel'],
                    'question'=>$matches ? $last['text'] : null,
                    'ghost_audit'=>$matches ? $ghost : null];
            } elseif ($action === 'conversation') {
                // Only trim the response after a fresh authorized read. Bind every
                // projected field (including viewer, conversation and history) to
                // this login, while allowing Ghost to change independently.
                $transcript = $data;
                unset($transcript['ghost_audit'], $transcript['current_source_id']);
                $digest = hash('sha256', json_encode([$binding, $transcript],
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
                header('X-Manager3-Transcript: '.$digest);
                if (hash_equals($digest, $_SERVER['HTTP_X_MANAGER3_TRANSCRIPT'] ?? '')) {
                    $data = ['ok'=>true, 'viewer_id'=>$actor, 'same_transcript'=>true,
                        'current_source_id'=>$data['current_source_id'] ?? null,
                        'ghost_audit'=>$data['ghost_audit'] ?? null];
                }
            }
            ManagerHttp::respond($data);
        } catch (Throwable $ignored) {
            self::deny(503);
        }
    }

    private static function session(int $actor): never
    {
        $csrf = ManagerHttp::csrf();
        $binding = self::binding();
        if ($binding === null || $actor > 9007199254740991) self::deny(403);
        $current = Manager3ReadAccess::sessionActor($csrf);
        if (!$current || $current() !== $actor) self::deny(403);
        ProjectAccessService::initializeReadOnly();
        $pdo = ConversationDb::connection();
        if ($pdo->inTransaction() || !Manager3ReadAccess::admitted($actor)
            || $current() !== $actor || $pdo->inTransaction() || !Manager3ReadAccess::admitted($actor)) {
            self::deny(403);
        }
        ManagerHttp::respond(['ok'=>true, 'actorId'=>$actor, 'csrf'=>$csrf, 'binding'=>$binding]);
    }

    private static function deny(int $status): never
    {
        if (session_status() === PHP_SESSION_ACTIVE) session_abort();
        ManagerHttp::respond(['ok'=>false,'error'=>'unavailable'], $status);
    }
}
