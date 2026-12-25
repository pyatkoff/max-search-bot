<?php
declare(strict_types=1);

require_once __DIR__.'/Manager3ReadAccess.php';
require_once __DIR__.'/Manager3InboxPriority.php';
require_once __DIR__.'/ConversationRecordClock.php';
require_once __DIR__.'/ManagerCustomerAvatarService.php';
require_once __DIR__.'/ManagerCallbackPresentationService.php';

/** One ranked, read-only first page. No personal filters, tickets, drafts or read receipts. */
final class Manager3InboxSnapshot
{
    public static function fromSession(string $csrf): ?array
    {
        $sessionActor = Manager3ReadAccess::sessionActor($csrf);
        return $sessionActor ? self::read($sessionActor) : null;
    }

    /** @param Closure():int $sessionActor Trusted session adapter, never request input. */
    public static function read(Closure $sessionActor, ?ManagerCustomerAvatarService $avatars=null): ?array
    {
        try {
            ProjectAccessService::initializeReadOnly();
            $actor = $sessionActor();
            $pdo = ConversationDb::connection();
            if (!is_int($actor) || $pdo->inTransaction()) return null;
            $role = Manager3ReadAccess::role($actor);
            if ($role === null) return null;

            // Check the unlocked session before reading any conversation and again after I/O.
            if ($sessionActor() !== $actor || $pdo->inTransaction() || Manager3ReadAccess::role($actor) !== $role) return null;
            $now = time();
            $visible = self::page($pdo,$actor,$role,$now);
            $names = self::names($pdo,array_values(array_unique(array_column($visible,'customer_id'))));
            $portraits = ($avatars ?? new ManagerCustomerAvatarService())->cachedThumbnails($visible);
            // Revalidate the chosen page after the unlocked I/O, including the actual
            // message, manual resolution, task owner, deadline and same-second edits.
            if ($sessionActor() !== $actor || $pdo->inTransaction() || Manager3ReadAccess::role($actor) !== $role) return null;
            $ids = array_column($visible,'id');
            if ($ids) {
                $fresh = self::batch($pdo,$actor,$role,$now,0,$ids);
                $expected = array_column($visible,null,'id');
                ksort($expected);
                if (array_column($fresh,null,'id') !== $expected) return null;
            }
            if ($pdo->inTransaction() || Manager3ReadAccess::role($actor) !== $role) return null;
            $rows = [];
            $today = (new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone(ManagerAvailabilityService::BUSINESS_TIMEZONE));
            $yesterday = $today->modify('-1 day')->setTime(0,0);
            $tomorrow = $today->modify('+1 day')->setTime(0,0);
            foreach (array_slice($visible,0,100) as $row) {
                if (!array_key_exists($row['customer_id'],$names)) return null;
                $reason = $row['due'] !== null ? 'task_due' : ($row['manager_id'] === null ? 'unassigned' : 'recent');
                $next = $row['next_action'];
                $entry = ['id'=>(int)$row['id'], 'project_key'=>'anytour', 'channel'=>$row['channel'],
                    'display_name'=>$names[$row['customer_id']], 'last_preview_text'=>$row['preview'],
                    'priority_reason'=>$reason, 'next_action'=>$next, 'queue_reason'=>$row['queue_reason']];
                if ($row['since']!==null) $entry['waiting_since']=gmdate('Y-m-d\TH:i:s\Z',$row['since']);
                // A legacy DATETIME has a calendar date, but its offset is unknown.
                $recorded = ConversationRecordClock::read($row['metadata_json']);
                if ($recorded !== null) $entry['recorded_at'] = gmdate('Y-m-d\TH:i:s\Z', $recorded);
                elseif (is_string($row['created_at'])) $entry['message_day'] = substr($row['created_at'], 0, 10);
                if ($row['due'] !== null) $entry['task_due_at'] = str_replace(' ', 'T', $row['due']).'Z';
                // Older clients understand these two hints, but the server owns the order.
                $recent = $recorded!==null
                    ? $recorded>=$yesterday->getTimestamp() && $recorded<=$now
                    : $row['last_message_at']>=$yesterday->format('Y-m-d H:i:s') && $row['last_message_at']<$tomorrow->format('Y-m-d H:i:s');
                if ($recent && $next==='reply' && $row['message_id'] && $row['queue_reason']!=='courtesy') {
                    $entry['fresh_question'] = true;
                }
                if ($next==='task' && $row['due']>=gmdate('Y-m-d H:i:s',$now-86400)) $entry['fresh_deadline'] = true;
                // An identical question sent again is a new turn. No extra query.
                if ($next === 'reply' && (int)$row['message_id'] > 0 && (int)$row['message_id'] <= 9007199254740991) {
                    $entry['latest_message_id'] = (int)$row['message_id'];
                }
                if (isset($portraits[$entry['id']])) $entry['portrait']=$portraits[$entry['id']];
                $rows[]=$entry;
            }
            return ['ok'=>true, 'viewer_id'=>$actor, 'has_more'=>count($visible)>100, 'conversations'=>$rows];
        } catch (Throwable $ignored) {
            return null;
        }
    }

    private const BATCH = 200;

    /** Scan by immutable ID. Retain one authorized batch and at most one page plus overflow. */
    private static function page(PDO $pdo,int $actor,string $role,int $now): array
    {
        $best = [];
        $cursor = 0;
        do {
            $batch = self::batch($pdo,$actor,$role,$now,$cursor,[],$last);
            $best = array_merge($best,$batch);
            usort($best, static function(array $left,array $right): int {
                $a = $left['sort'];
                $b = $right['sort'];
                return $a[0]===6 && $b[0]===6 ? $b <=> $a : $a <=> $b;
            });
            $best = array_slice($best,0,101);
            $cursor = $last;
        } while ($cursor!==null);
        return $best;
    }

    private static function batch(PDO $pdo,int $actor,string $role,int $now,int $cursor,array $ids,?int &$last=null): array
    {
        $open = Manager3ReadAccess::openPredicate($pdo);
        $args = [$cursor];
        if ($role==='manager') {
            $args[] = $actor;
            $open .= ' AND (c.manager_id IS NULL OR c.manager_id=?) AND '
                .RegionalRoutingScopeService::candidatePredicate($actor,'c',$args);
        }
        if ($ids) {
            $open .= ' AND c.id IN ('.implode(',',array_fill(0,count($ids),'?')).')';
            array_push($args,...$ids);
        }
        $query = $pdo->prepare("SELECT c.id,c.project_key,c.channel,c.source_id,c.customer_id,c.manager_id,c.status,
                c.started_at,c.last_message_at,c.customer_channel_id,cc.external_user_id
            FROM conversations c JOIN customers cu ON cu.id=c.customer_id
            LEFT JOIN customer_channels cc ON cc.id=c.customer_channel_id AND cc.customer_id=c.customer_id
                AND cc.project_key=c.project_key AND cc.channel=c.channel
            WHERE c.id>? AND $open ORDER BY c.id LIMIT ".self::BATCH);
        $query->execute($args);
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        $last = count($rows)===self::BATCH ? (int)end($rows)['id'] : null;
        $allowed = ManagerConversationAccessPolicy::visibleRows($actor,$rows);
        if ($role==='admin' && count($allowed)!==count($rows)) throw new RuntimeException('access_changed');
        $signals = Manager3InboxPriority::evidence($pdo,$allowed,$actor,$role,$now);
        $ranked = [];
        foreach ($allowed as $row) {
            $work = $signals[$row['id']] ?? null;
            if (!$work || $work['manager_id']!==$row['manager_id'] || $work['status']!==$row['status']) {
                throw new RuntimeException('access_changed');
            }
            $row += $work;
            [$preview,$reply,$attachment] = self::preview($row);
            // Do not turn a renewed manager request into a reply to the
            // last *resolved* message. Keep the actual last preview in history.
            if ($row['needed'] && $row['input_id']<=$row['answered']) {
                $row['message_id']=null;
                $reply=$attachment=false;
            }
            if ($reply && isset($row['prev_id']) && Manager3TurnSignals::classify(
                $row['text'], json_decode($row['metadata_json']??'{}',true))==='courtesy') {
                $prior = array_replace($row,['message_id'=>$row['prev_id'],'created_at'=>$row['prev_at'],
                    'metadata_json'=>$row['prev_meta'],'text'=>$row['prev_text'],'version'=>null]);
                [$priorText,$priorReply,$priorFile] = self::preview($prior);
                if ($priorReply || $priorFile) {
                    $row=$prior;
                    [$preview,$reply,$attachment]=[$priorText,$priorReply,$priorFile];
                }
            }
            $row += Manager3InboxPriority::rank($row,$reply,$attachment,$now);
            $row['preview']=mb_substr($preview,0,240,'UTF-8');
            $ranked[]=$row;
        }
        return $ranked;
    }

    /** Resolve sensitive customer labels only on the chosen page. */
    private static function names(PDO $pdo,array $ids): array
    {
        if (!$ids) return [];
        $slots = implode(',',array_fill(0,count($ids),'?'));
        $query = $pdo->prepare("SELECT cu.id,COALESCE(cn.working_name,cu.display_name) AS display_name
            FROM customers cu LEFT JOIN manager_customer_names cn ON cn.customer_id=cu.id WHERE cu.id IN ($slots)");
        $query->execute($ids);
        return $query->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    /** @return array{string,bool,bool} Safe preview, reply candidate and attachment-only flag. */
    private static function preview(array $row): array
    {
        $raw = $row['metadata_json'];
        if ($raw !== null && strlen($raw)>4096) return ['', false, false];
        $metadata = $raw === null ? [] : json_decode($raw, true);
        if (!is_array($metadata)) return ['', false, false];
        $action = ManagerCallbackPresentationService::fromMessage($row, $metadata);
        if ($action) return [$action['label'], false, false];
        $text = (string)$row['text'];
        if ($row['sender_type']==='manager') $text = html_entity_decode($text, ENT_QUOTES|ENT_HTML5, 'UTF-8');
        $attachments = $metadata['attachments'] ?? null;
        $customer = $row['direction']==='inbound' && $row['sender_type']==='customer'
            && ($metadata['type']??'message')==='message' && empty($metadata['is_bot']) && empty($metadata['is_deleted']);
        $empty = preg_match('/^\s*$/uD',$text)===1;
        if (is_array($attachments) && array_is_list($attachments) && ($empty || str_starts_with($text,'📎 '))) {
            foreach ($attachments as $file) {
                if (is_array($file) && in_array($file['type']??null,['image','video','audio','file'],true)) {
                    return [$empty ? 'Вложение' : $text, false, $customer];
                }
            }
        }
        // Never promote a service event or a recorder-generated attachment description.
        $reply = $customer
            && !($attachments && str_starts_with($text, '📎 '))
            && preg_match('/[\p{L}\p{N}]/u', $text) === 1
            && preg_match('~\A\s*/start(?:\s+\S+)?\s*\z~iu', $text) === 0;
        return [$text, $reply, false];
    }
}
