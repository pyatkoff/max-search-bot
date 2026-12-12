<?php
declare(strict_types=1);

require_once __DIR__.'/Manager3ReadAccess.php';
require_once __DIR__.'/ManagerAutomaticDraftService.php';
require_once __DIR__.'/ManagerCallbackPresentationService.php';

/** Passive projection only. No route, queue mutation, read receipt or provider call. */
final class Manager3ConversationSnapshot
{
    /** Caller starts the existing authenticated Manager session and sets no-store. */
    public static function fromSession(int $cid, string $csrf, bool $checkGhost = false): ?array
    {
        $sessionActor = Manager3ReadAccess::sessionActor($csrf);
        return $sessionActor ? self::read($cid, $sessionActor, $checkGhost) : null;
    }

    /**
     * The trusted session adapter must return the same authenticated actor on each check,
     * failing closed on a changed session or CSRF token, even for the same ID.
     * Neither identity nor permissions are taken from the conversation request.
     * @param Closure():int $sessionActor
     */
    public static function read(int $cid, Closure $sessionActor, bool $checkGhost = false): ?array
    {
        try {
            if ($cid < 1) return null;
            ProjectAccessService::initializeReadOnly();
            $actor = $sessionActor();
            if (!is_int($actor) || $actor < 1) return null;
            $pdo = ConversationDb::connection();
            if ($pdo->inTransaction()) return null;
            $initial = self::visible($pdo, $cid, $actor, true);
            if (!$initial) return null;
            $header = $initial['header'];

            // Do not hold the session lock while reading the transcript and cache.
            $owner = $header['owner'];
            try {
                $source = $initial['possible']
                    ? ManagerPreparationEligibility::source($pdo, $cid) : null;
                $before = $source && self::ready($pdo, $cid, $source['id'], $owner)
                    ? self::context($cid, $actor, $owner) : null;
            } catch (Throwable $ignored) {
                $before = null;
            }
            // Extra checks between normal reads need no transcript on a miss.
            // Keep the same final session, visibility and assignment checks below.
            $history = $checkGhost && !$before ? null : self::history($pdo, $cid);
            $latest = !empty($history['messages']) ? $history['messages'][array_key_last($history['messages'])]['id'] : 0;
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
                if (!Manager3ReadAccess::admitted($actor)) return null;
                try {
                    $after = self::context($cid, $actor, $owner);
                } catch (Throwable $ignored) {
                    $after = null;
                }
                // Do not swallow a session failure as a missing optional suggestion.
                // Recheck the input and conversation *after* waiting for the lock.
                if ($sessionActor() !== $actor || $pdo->inTransaction()) return null;
                try {
                    if ($after && $after['latest_message_id'] === $latest
                        && hash_equals($before['revision'], $after['revision'])
                        && ($before['viewer_access_revision'] ?? null) === ($after['viewer_access_revision'] ?? null)
                        && $candidate['state'] === 'ready' && $candidate['latest_message_id'] === $latest
                        && $candidate['last_tourist_message_id'] === $source['id']
                        && $source === ManagerPreparationEligibility::source($pdo, $cid)
                        // A callback can move the tail without changing the source.
                        // A prior message can also be edited without a new ID.
                        && self::history($pdo, $cid) === $history) {
                        $ghost = ['viewer_id'=>$actor, 'conversation_id'=>$cid] +
                            array_intersect_key($candidate, array_flip(['state','draft','expires_at',
                                'latest_message_id','last_tourist_message_id']));
                    }
                } catch (Throwable $ignored) {
                    $ghost = null;
                }
            }
            if ($pdo->inTransaction()
                || (self::visible($pdo, $cid, $actor, false)['header'] ?? null) !== $header
                || !Manager3ReadAccess::admitted($actor)) return null;
            if ($ghost && $ghost['expires_at'] <= gmdate('Y-m-d H:i:s')) $ghost = null;
            if ($checkGhost && !$ghost) {
                // Never disclose whether a job exists, is expired or failed validation.
                return ['ok'=>true,'viewer_id'=>$actor,'conversation_id'=>$cid,'ghost_audit'=>null];
            }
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

    private static function visible(PDO $pdo, int $cid, int $actor, bool $sample): ?array
    {
        if (!Manager3ReadAccess::admitted($actor)) return null;
        $c = ManagerConversationService::visibleConversation($cid, $actor, true);
        if (!$c || $c['project_key'] !== 'anytour' || !in_array($c['channel'], ['telegram','max','website'], true)) return null;
        $owner = (int)$c['manager_id'];
        $open = 'c.id=? AND '.Manager3ReadAccess::openPredicate($pdo);
        // The conversation may have been reassigned since visibleConversation().
        // Bind both reads, including the no-cache fallback, to that same assignment.
        $open .= $owner ? ' AND c.manager_id=?' : ' AND c.manager_id IS NULL';
        $binding = $owner ? [$cid, $owner] : [$cid];
        $header = ['owner'=>$owner, 'source'=>$c['source_id'], 'status'=>$c['status'],
            'customer'=>$c['customer_id'], 'conversation'=>['id'=>$cid, 'project_key'=>'anytour',
                'channel'=>$c['channel'], 'display_name'=>$c['display_name']]];

        if ($sample) {
            try {
                // LEFT JOIN yields one zero for an open chat without jobs and no rows
                // for a hidden chat. Limit all jobs, including expired ones.
                $limit = 8;
                $q = $pdo->prepare("SELECT CASE WHEN j.manager_id IN (0,?) AND j.project_key='anytour'
                        AND j.purpose='background' AND j.status='ready' AND j.expires_at>? THEN 1 ELSE 0 END
                    FROM conversations c LEFT JOIN manager_prepared_replies j ON j.conversation_id=c.id
                    WHERE $open LIMIT $limit");
                $q->execute([$owner, gmdate('Y-m-d H:i:s'), ...$binding]);
                $flags = $q->fetchAll(PDO::FETCH_COLUMN);
                if (!$flags) return null;
                // A full sample can miss a ready job. Always check the exact key then.
                return ['header'=>$header, 'possible'=>count($flags) === $limit || array_sum($flags) > 0];
            } catch (PDOException $ignored) {
                // The optional store cannot grant access or suppress the transcript.
            }
        }
        // Final check and fallback both require an independent open conversation.
        $q = $pdo->prepare("SELECT 1 FROM conversations c WHERE $open");
        $q->execute($binding);
        return $q->fetchColumn() ? ['header'=>$header, 'possible'=>false] : null;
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
            $raw = (string)$row['metadata_json'];
            $meta = $raw === '' ? [] : json_decode($raw, true);
            $action = ManagerCallbackPresentationService::fromMessage($row, is_array($meta) ? $meta : []);
            // Malformed metadata can hide a callback whose text is a private token.
            $text = is_array($meta) ? (string)$row['text'] : '';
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
