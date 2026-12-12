<?php
declare(strict_types=1);

require_once __DIR__.'/../manager/lib/ManagerHttp.php';
require_once __DIR__.'/Manager3PreviewAccess.php';
require_once __DIR__.'/ManagerAutomaticDraftService.php';
require_once __DIR__.'/ManagerCallbackPresentationService.php';

/** Passive projection only. No route, queue mutation, read receipt or provider call. */
final class Manager3ConversationSnapshot
{
    /** Caller starts the existing authenticated Manager session and sets no-store. */
    public static function fromSession(int $cid, string $csrf): ?array
    {
        if (session_status() !== PHP_SESSION_ACTIVE || !ManagerHttp::validCsrf($csrf)) return null;
        $actor = ManagerHttp::managerId();
        $session = session_id();
        if (!session_abort() || $session === '' || $actor < 1) return null;
        $first = true;
        return self::read($cid, static function() use ($actor, $session, $csrf, &$first): int {
            if ($first) {
                $first = false;
                return $actor;
            }
            ManagerHttp::revalidateSession($actor, $csrf);
            return hash_equals($session, session_id()) ? $actor : 0;
        });
    }

    /**
     * The trusted session adapter must return the authenticated actor twice,
     * failing closed on a changed session or CSRF token, even for the same ID.
     * Neither identity nor permissions are taken from the conversation request.
     * @param Closure():int $sessionActor
     */
    public static function read(int $cid, Closure $sessionActor): ?array
    {
        try {
            if ($cid < 1) return null;
            ProjectAccessService::initializeReadOnly();
            $actor = $sessionActor();
            if (!is_int($actor) || $actor < 1) return null;
            $pdo = ConversationDb::connection();
            if ($pdo->inTransaction()) return null;
            $header = self::visible($pdo, $cid, $actor);
            if (!$header) return null;

            // Do not hold the session lock while reading the transcript and cache.
            $owner = $header['owner'];
            try {
                $source = ManagerPreparationEligibility::source($pdo, $cid);
                $before = $source && self::ready($pdo, $cid, $source['id'], $owner)
                    ? self::context($cid, $actor, $owner) : null;
            } catch (Throwable $ignored) {
                $before = null;
            }
            $history = self::history($pdo, $cid);
            $latest = $history['messages'] ? $history['messages'][array_key_last($history['messages'])]['id'] : 0;
            $candidate = null;
            if ($before && $before['latest_message_id'] === $latest) {
                try {
                    $candidate = $owner === $actor
                        ? ManagerAutomaticDraftService::suggestion($cid, $actor, $latest)
                        : ManagerAutomaticDraftService::auditSuggestion($cid, $before);
                } catch (Throwable $ignored) {
                    // The optional draft cannot authorize or suppress the transcript.
                }
            }
            if ($sessionActor() !== $actor || $pdo->inTransaction()) return null;
            $ghost = null;
            if ($candidate) {
                try {
                    $after = self::context($cid, $actor, $owner);
                    if ($after && $after['latest_message_id'] === $latest
                        && hash_equals($before['revision'], $after['revision'])
                        && ($before['viewer_access_revision'] ?? null) === ($after['viewer_access_revision'] ?? null)
                        && $candidate['state'] === 'ready' && $candidate['latest_message_id'] === $latest
                        && $candidate['last_tourist_message_id'] === $source['id']
                        && $source === ManagerPreparationEligibility::source($pdo, $cid)) {
                        $ghost = ['viewer_id'=>$actor, 'conversation_id'=>$cid] +
                            array_intersect_key($candidate, array_flip(['state','draft','expires_at',
                                'latest_message_id','last_tourist_message_id']));
                    }
                } catch (Throwable $ignored) {
                    $ghost = null;
                }
            }
            if ($pdo->inTransaction() || self::visible($pdo, $cid, $actor) !== $header) return null;
            if ($ghost && $ghost['expires_at'] <= gmdate('Y-m-d H:i:s')) $ghost = null;
            return ['ok'=>true, 'viewer_id'=>$actor, 'conversation'=>$header['conversation'],
                'current_source_id'=>$ghost['last_tourist_message_id'] ?? null, 'ghost_audit'=>$ghost] + $history;
        } catch (Throwable $ignored) {
            return null;
        }
    }

    // Cheap negative filter only. A hit still requires the full authorization,
    // input revision, policy, expiry and assignment checks of the canonical reader.
    private static function ready(PDO $pdo, int $cid, int $source, int $owner): bool
    {
        $q = $pdo->prepare("SELECT 1 FROM manager_prepared_replies WHERE job_id=? AND manager_id IN (0,?)
            AND status='ready' AND expires_at>?");
        $q->execute([ManagerPreparedReplyService::automaticJobId($cid, $source), $owner, gmdate('Y-m-d H:i:s')]);
        return (bool)$q->fetchColumn();
    }

    private static function visible(PDO $pdo, int $cid, int $actor): ?array
    {
        if (!Manager3PreviewAccess::allowed(ManagerAuthService::byId($actor), $actor)) return null;
        $c = ManagerConversationService::visibleConversation($cid, $actor, true);
        if (!$c || $c['project_key'] !== 'anytour' || !in_array($c['channel'], ['telegram','max','website'], true)) return null;
        $q = $pdo->prepare("SELECT 1 FROM conversations WHERE id=? AND project_key='anytour' AND is_test=0
            AND closed_at IS NULL AND ((status='manager' AND manager_id>0) OR (status='waiting_manager' AND manager_id IS NULL))");
        $q->execute([$cid]);
        if (!$q->fetchColumn()) return null;
        return ['owner'=>(int)$c['manager_id'], 'source'=>$c['source_id'], 'status'=>$c['status'],
            'customer'=>$c['customer_id'], 'conversation'=>['id'=>$cid, 'project_key'=>'anytour',
                'channel'=>$c['channel'], 'display_name'=>$c['display_name']]];
    }

    private static function context(int $cid, int $actor, int $owner): ?array
    {
        $s = ManagerAiDraftContextService::viewerSnapshot($cid, $actor);
        if (empty($s['ok']) || $s['project_key'] !== 'anytour' || $s['owner_id'] !== $owner) return null;
        if ($owner === $actor) return empty($s['supervisor_read']) ? $s : null;
        return ($s['viewer_id'] ?? null) === $actor && !empty($s['supervisor_read']) && !empty($s['owner_read']) ? $s : null;
    }

    private static function history(PDO $pdo, int $cid): array
    {
        $q = $pdo->prepare('SELECT id,conversation_id,direction,sender_type,text,created_at,metadata_json
            FROM messages WHERE conversation_id=? ORDER BY id DESC LIMIT 201');
        $q->execute([$cid]);
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        $more = count($rows) > 200;
        if ($more) array_pop($rows);
        $messages = [];
        foreach (array_reverse($rows) as $row) {
            $meta = json_decode((string)$row['metadata_json'], true);
            $action = ManagerCallbackPresentationService::fromMessage($row, is_array($meta) ? $meta : []);
            $text = (string)$row['text'];
            if ($row['sender_type'] === 'manager') $text = html_entity_decode($text, ENT_QUOTES|ENT_HTML5, 'UTF-8');
            $recorded = ConversationRecordClock::read($row['metadata_json']);
            $message = ['id'=>(int)$row['id'], 'conversation_id'=>(int)$row['conversation_id'],
                'sender_type'=>$row['sender_type'], 'created_at'=>$recorded === null
                    ? $row['created_at'] : gmdate('Y-m-d\TH:i:s\Z', $recorded),
                'text'=>$action ? '' : $text];
            if ($action) $message['service_action'] = ['type'=>'callback','label'=>$action['label']];
            if (is_array($meta['attachments'] ?? null) && $meta['attachments']) $message['attachments'] = [true];
            $messages[] = $message;
        }
        return ['history'=>['mode'=>'latest','has_more'=>$more], 'messages'=>$messages];
    }
}
