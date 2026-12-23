<?php
declare(strict_types=1);

require_once __DIR__.'/Manager3ReadAccess.php';
require_once __DIR__.'/ConversationRecordClock.php';
require_once __DIR__.'/ManagerCallbackPresentationService.php';

/** Passive projection only. No route, queue mutation, read receipt or provider call. */
final class Manager3ConversationSnapshot
{
    /** Caller starts the existing authenticated Manager session and sets no-store. */
    public static function fromSession(int $cid, string $csrf): ?array
    {
        $sessionActor = Manager3ReadAccess::sessionActor($csrf);
        return $sessionActor ? self::read($cid, $sessionActor, $csrf) : null;
    }

    /**
     * The trusted session adapter must return the same authenticated actor on each check,
     * failing closed on a changed session or CSRF token, even for the same ID.
     * Neither identity nor permissions are taken from the conversation request.
     * @param Closure():int $sessionActor
     */
    public static function read(int $cid, Closure $sessionActor, string $mediaKey = ''): ?array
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
                // The existing reply provider is optional. A read never creates a job.
                $before = null;
                $provider = __DIR__.'/ManagerAutomaticDraftService.php';
                if (($owner === $actor || $header['role'] === 'admin') && is_file($provider)) {
                    require_once __DIR__.'/ManagerPreparationEligibility.php';
                    $source = ManagerPreparationEligibility::ghostSource($pdo, $cid);
                    if ($source) {
                        require_once $provider;
                        if (self::ready($pdo, $cid, $source['id'], $owner)) {
                            $before = self::context($cid, $actor, $owner);
                        }
                    }
                }
            } catch (Throwable $ignored) {
                $before = null;
            }
            $rows = self::latestRows($pdo, $cid, 201);
            $history = self::history($rows, $header['conversation']['channel'], $mediaKey);
            $catalog = $header['conversation']['channel'] === 'max'
                ? self::catalogEntries($pdo, $cid, (int)$header['customer']) : [];
            $window = $before ? self::draftWindow($rows) : null;
            unset($rows);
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
                if (Manager3ReadAccess::role($actor) !== $header['role']) return null;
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
                        && $source === ManagerPreparationEligibility::ghostSource($pdo, $cid)
                        // The question can stay unchanged across a new button or an
                        // edit to an earlier message during the final session wait.
                        && $window === self::draftWindow(self::latestRows(
                            $pdo, $cid, ManagerAiDraftContextService::MAX_MESSAGES + 1))) {
                        $ghost = ['viewer_id'=>$actor, 'conversation_id'=>$cid] +
                            array_intersect_key($candidate, array_flip(['state','draft','expires_at',
                                'latest_message_id','last_tourist_message_id']));
                        if ($owner === $actor) $ghost['ghost_id'] = $candidate['ghost_id'];
                    }
                } catch (Throwable $ignored) {
                    $ghost = null;
                }
            }
            if ($catalog && self::catalogEntries($pdo, $cid, (int)$header['customer']) === $catalog) {
                $history['catalog_entries'] = $catalog;
            }
            if ($pdo->inTransaction() || self::visible($pdo, $cid, $actor) !== $header || Manager3ReadAccess::role($actor) !== $header['role']) return null;
            if ($ghost && $ghost['expires_at'] <= gmdate('Y-m-d H:i:s')) $ghost = null;
            return ['ok'=>true, 'viewer_id'=>$actor, 'conversation'=>$header['conversation'],
                '_ghost_owner'=>$owner===$actor&&$header['status']==='manager',
                'current_source_id'=>$ghost['last_tourist_message_id'] ?? null, 'ghost_audit'=>$ghost] + $history;
        } catch (Throwable $ignored) {
            return null;
        }
    }

    // Cheap negative filter only. A hit still requires the full authorization,
    // input revision, policy, receipt and assignment checks of the canonical reader.
    private static function ready(PDO $pdo, int $cid, int $source, int $owner): bool
    {
        $where = "FROM manager_prepared_replies WHERE job_id=? AND manager_id IN (0,?)
            AND status='ready'";
        $args = [ManagerPreparedReplyService::automaticJobId($cid, $source), $owner];
        // A completed decision may intentionally have no draft. Only an explicit
        // JSON boolean false rules one out. Never fetch the proposal here.
        try {
            if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
                // The production cache stores the canonical JSON as VARBINARY.
                $doc = 'CONVERT(proposal_json USING utf8mb4)';
                $flag = "JSON_EXTRACT($doc, '$.should_draft')";
                $skip = "JSON_TYPE($flag)='BOOLEAN' AND JSON_UNQUOTE($flag)='false'";
            } else {
                $doc = 'CAST(proposal_json AS TEXT)';
                $skip = "JSON_TYPE($doc, '$.should_draft')='false'";
            }
            $q = $pdo->prepare("SELECT CASE WHEN JSON_VALID($doc)
                THEN CASE WHEN $skip THEN 0 ELSE 1 END ELSE 1 END $where");
            if ($q && $q->execute($args)) return (bool)$q->fetchColumn();
        } catch (PDOException $ignored) {
            // A missing JSON function must not hide a valid suggestion.
        }
        $q = $pdo->prepare("SELECT 1 $where");
        $q->execute($args);
        return (bool)$q->fetchColumn();
    }

    /** Same visibility as a full read. A waiting row can be visible without access to its draft. */
    public static function watchAccess(PDO $pdo, int $cid, int $actor): ?array
    {
        $header = self::visible($pdo, $cid, $actor);
        if (!$header) return null;
        return ['owner'=>$header['owner'], 'may_preview'=>$header['owner'] === $actor || $header['role'] === 'admin'];
    }

    private static function visible(PDO $pdo, int $cid, int $actor, bool $media = false): ?array
    {
        $role = Manager3ReadAccess::role($actor);
        if ($role === null) return null;
        // Project only the routing inputs and display fields of an open Manager3 row.
        // Keep the shared policy, including stricter direct visibility for files.
        $q = $pdo->prepare('SELECT c.id,c.project_key,c.source_id,c.channel,c.status,c.manager_id,
                c.customer_id,c.started_at,c.last_message_at,COALESCE(cn.working_name,cu.display_name) AS display_name
            FROM conversations c JOIN customers cu ON cu.id=c.customer_id
            LEFT JOIN manager_customer_names cn ON cn.customer_id=c.customer_id
            WHERE c.id=? AND '.Manager3ReadAccess::openPredicate($pdo));
        $q->execute([$cid]);
        $c = $q->fetch(PDO::FETCH_ASSOC);
        if (!$c || $c['project_key'] !== 'anytour' || !in_array($c['channel'], ['telegram','max','website'], true)
            || ($role === 'manager' && $c['manager_id'] !== null && (int)$c['manager_id'] !== $actor)) return null;
        if ($media || $role === 'manager') {
            if (!ManagerConversationAccessPolicy::canView($actor, $c)) return null;
        } elseif (!ManagerConversationAccessPolicy::canRead($actor, $c)) return null;
        return ['role'=>$role, 'owner'=>(int)$c['manager_id'], 'source'=>$c['source_id'], 'status'=>$c['status'],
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

    // Keep confirmed catalogue openings separate from messages, questions and post attribution.
    private static function catalogEntries(PDO $pdo, int $cid, int $customer): array
    {
        try {
            $q = $pdo->prepare("SELECT k.id,k.offer_id,k.created_at,k.external_user_id,
                    cc.external_user_id AS actor,cc.external_chat_id AS channel_chat,c.external_chat_id AS chat,
                    cc.channel,cc.project_key
                FROM max2_catalog_entries k
                JOIN conversations c ON c.id=k.conversation_id AND c.customer_channel_id=k.customer_channel_id
                JOIN customer_channels cc ON cc.id=k.customer_channel_id AND cc.customer_id=c.customer_id
                WHERE k.conversation_id=? AND c.customer_id=? AND c.channel='max' AND c.project_key='anytour'
                    AND c.is_test=0 AND c.closed_at IS NULL
                ORDER BY k.created_at DESC,k.id DESC LIMIT 20");
            $q->execute([$cid,$customer]);
            $entries = $q->fetchAll(PDO::FETCH_ASSOC);
            if (!$entries || !is_file(__DIR__.'/Max2HotelCatalog.php')) return [];
            require_once __DIR__.'/Max2HotelCatalog.php';

            $q = $pdo->prepare("SELECT event_type,actor_type,payload_json FROM conversation_events
                WHERE conversation_id=? AND event_type='max2_catalog_entry' AND actor_type='system'
                    AND LENGTH(payload_json)<=512 ORDER BY id DESC LIMIT 20");
            $q->execute([$cid]);
            $confirmed = [];
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $event) {
                if ($event['event_type'] !== 'max2_catalog_entry' || $event['actor_type'] !== 'system') continue;
                $p = json_decode($event['payload_json'],true,4);
                $id = $p['catalog_entry_id'] ?? null;
                if (is_string($id) && preg_match('/\A[1-9][0-9]{0,19}\z/', $id) && is_string($p['offer_id'] ?? null)) {
                    $confirmed[$id] = array_key_exists($id, $confirmed) ? null : $p['offer_id'];
                }
            }

            $result = [];
            foreach (array_reverse($entries) as $entry) {
                $offer = $entry['offer_id'];
                $actor = (string)$entry['actor'];
                if (($confirmed[$entry['id']] ?? null) !== $offer || !preg_match('/\Amax_([1-9][0-9]{0,8})\z/', $offer, $m)
                    || $entry['project_key'] !== 'anytour' || $entry['channel'] !== 'max'
                    || !preg_match('/\A[1-9][0-9]{0,19}\z/', $actor) || $entry['external_user_id'] !== $actor
                    || $entry['chat'] !== '-'.$actor || $entry['channel_chat'] !== '-'.$actor) continue;
                $hotel = Max2HotelCatalog::row($offer);
                // Only this table's recording time has an explicit UTC contract.
                $at = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $entry['created_at'], new DateTimeZone('UTC'));
                if (!$at || $at->format('Y-m-d H:i:s') !== $entry['created_at'] || ($hotel['tvid'] ?? null) !== $m[1]
                    || !is_string($hotel['name'] ?? null) || trim($hotel['name']) === '') continue;
                $result[] = ['conversation_id'=>$cid,'tvid'=>$m[1],'name'=>$hotel['name'],'created_at'=>$at->format('Y-m-d\TH:i:s\Z')];
            }
            return $result;
        } catch (Throwable $ignored) {
            // Older schemas and rollback must leave the ordinary transcript usable.
            return [];
        }
    }

    private static function latestRows(PDO $pdo, int $cid, int $limit): array
    {
        $q = $pdo->prepare('SELECT id,conversation_id,direction,sender_type,text,created_at,metadata_json,channel
            FROM messages WHERE conversation_id=? ORDER BY id DESC LIMIT '.$limit);
        $q->execute([$cid]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    // Compare the draft input before display formatting or callback redaction.
    // The extra row determines history completeness. Never include raw rows in the response.
    private static function draftWindow(array $rows): array
    {
        $limit = ManagerAiDraftContextService::MAX_MESSAGES;
        return [array_slice($rows, 0, $limit), count($rows) > $limit];
    }

    private static function items(array $meta): array
    {
        return array_values(array_filter((array)($meta['attachments'] ?? []),static fn($item)=>is_array($item)
            && in_array($item['type'] ?? null,['image','video','audio','file'],true)));
    }

    // Positions must match the filtered indices used by the two media services.
    // The revision prevents a replaced file occupying the same slot from opening.
    private static function files(array $row, array $meta, string $channel, string $key): array
    {
        if ($key === '' || !empty($meta['is_deleted']) || !empty($meta['is_bot']) || $row['direction'] !== 'inbound' || $row['sender_type'] !== 'customer'
            || $row['channel'] !== $channel || !in_array($channel, ['max','telegram'], true)) return [];
        $out = [];
        foreach (self::items($meta) as $index=>$item) {
            if ($index > 20) break;
            if ($channel === 'max' ? !is_array($item['local_media'] ?? null)
                : (($item['provider'] ?? null) !== 'telegram' || !is_string($item['telegram_file_id'] ?? null)
                    || $item['telegram_file_id'] === '')) continue;
            $out[$index] = ['type'=>$item['type'], 'index'=>$index,
                'revision'=>hash_hmac('sha256', json_encode([$channel,(int)$row['conversation_id'],
                    (int)$row['id'],$index,$item], JSON_THROW_ON_ERROR), $key)];
        }
        return $out;
    }

    /** Return a verified stream without opening a session during provider I/O. */
    public static function openAttachment(int $cid, int $mid, int $index, string $revision, string $csrf): ?array
    {
        $current = Manager3ReadAccess::sessionActor($csrf);
        if (!$current || ($actor = $current()) < 1) return null;
        ProjectAccessService::initializeReadOnly();
        $pdo = ConversationDb::connection();
        $read = static function() use ($pdo,$cid,$mid,$actor): ?array {
            if ($pdo->inTransaction() || !($header = self::visible($pdo,$cid,$actor,true))) return null;
            $q = $pdo->prepare('SELECT id,conversation_id,channel,direction,sender_type,metadata_json
                FROM messages WHERE id=? AND conversation_id=?');
            $q->execute([$mid,$cid]);
            $row = $q->fetch(PDO::FETCH_ASSOC);
            return [$header,$row ?: null];
        };
        $before = $read();
        if (!$before) return null;
        [$header,$row] = $before;
        if (!$row) return [];
        $channel = $header['conversation']['channel'];
        $meta = json_decode((string)$row['metadata_json'],true);
        if (!is_array($meta)) return [];
        $file = self::files($row,$meta,$channel,$csrf)[$index] ?? null;
        if (!$file || !hash_equals($file['revision'],$revision)) return [];
        if ($channel === 'max') {
            require_once __DIR__.'/ManagerMaxMediaService.php';
            $result = ManagerMaxMediaService::attachment($mid,$index,$actor)
                ? MaxInboundMediaArchiveService::openLocal(self::items($meta)[$index]['local_media']) : null;
        } else {
            require_once __DIR__.'/ManagerTelegramMediaService.php';
            $item = ManagerTelegramMediaService::attachment($mid,$index,$actor);
            $result = null;
            if ($item && $item === self::items($meta)[$index]) {
                try {
                    $result = ManagerTelegramMediaService::open($item);
                } catch (RuntimeException $e) {
                    if ($e->getCode() !== 413) throw $e;
                    $tooLarge = true;
                }
            }
        }
        $keep = false;
        try {
            if ($current() !== $actor || !($after = $read()) || Manager3ReadAccess::role($actor) !== $header['role']) return null;
            // The conversation is still authorized. A removed or replaced
            // attachment must not log the manager out or discard their draft.
            if ($after !== $before) return [];
            if (!empty($tooLarge)) return ['too_large'=>true];
            $keep = true;
            return $result ?? [];
        } finally {
            if (!$keep && $result) fclose($result['stream']);
        }
    }

    private static function history(array $rows, string $channel, string $key): array
    {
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
            // The reader independently checks the last eligible question.
            // Expose only the flags it recognizes, never the metadata object.
            if ($row['direction'] === 'inbound' && $row['sender_type'] === 'customer' && is_array($meta)) {
                if (($meta['is_bot'] ?? null) === true) $message['is_bot'] = true;
                if (in_array($meta['type'] ?? null, ['start','bot_started','spam'], true)) {
                    $message['event_type'] = $meta['type'];
                }
            }
            if ($action) $message['service_action'] = ['type'=>'callback','label'=>$action['label']];
            if (is_array($meta['attachments'] ?? null) && $meta['attachments']) {
                $message['attachments'] = array_values(self::files($row,$meta,$channel,$key)) ?: [true];
            }
            $messages[] = $message;
        }
        return ['history'=>['mode'=>'latest','has_more'=>$more], 'messages'=>$messages];
    }
}
