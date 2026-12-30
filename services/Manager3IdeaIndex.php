<?php
declare(strict_types=1);

require_once __DIR__.'/Manager3IdeaFeed.php';
require_once __DIR__.'/Manager3IdeaValue.php';

/** Private, replaceable projection. A hit is never a card, permission or a price quote. */
final class Manager3IdeaIndex
{
    // Revisit even dormant rows when the scoring rules change.
    private const VERSION=2;
    private const BATCH=200;
    private const QUIET=255;

    /** A sufficient, live proof of a quiet reply queue, never a new decision.
     * The last message s must itself cover both frontiers. Earlier sends and
     * manual resolutions can only increase the maxima in neededSql(). */
    private static function tailCoversQueue(bool $mysql): string
    {
        $get=static function(string $field) use ($mysql): string {
            $boundary=ManagerReplyQueueService::SEND_BOUNDARY;
            $json="JSON_EXTRACT(CASE WHEN JSON_VALID(s.metadata_json) THEN s.metadata_json ELSE '{}' END,'$.$boundary.$field')";
            return $mysql ? "JSON_UNQUOTE($json)" : $json;
        };
        $version=$get('version');
        $message=$get('customer_message_id');
        $request=$get('request_event_id');
        // Legacy sends cover the last message ID and handoffs through their
        // wall time. A modern send covers only its pre-transport frontier.
        // Check even callbacks here: extra rows merely force the full test.
        return "c.status='manager' AND s.sender_type='manager' AND s.direction='outbound'
            AND CASE WHEN $version IS NULL THEN NOT EXISTS (SELECT 1 FROM conversation_events h
                WHERE h.conversation_id=c.id AND h.event_type='waiting_manager'
                    AND (h.created_at IS NULL OR s.created_at IS NULL OR h.created_at>s.created_at))
            WHEN $version=1 THEN NOT EXISTS (SELECT 1 FROM messages z WHERE z.conversation_id=c.id
                AND z.direction='inbound' AND z.sender_type='customer' AND z.id>CAST(COALESCE($message,0) AS UNSIGNED))
                AND NOT EXISTS (SELECT 1 FROM conversation_events h WHERE h.conversation_id=c.id
                    AND h.event_type='waiting_manager' AND h.id>CAST(COALESCE($request,0) AS UNSIGNED))
            ELSE 0 END";
    }

    /** Only skip proven dormant rows. All sources of work remain live even when a
     * task, delivery state or calendar changes without advancing the message ID.
     * Null means scan everything (cold start, missing or unavailable index). */
    public static function liveIds(PDO $pdo,int $actor,string $role,int $now,?array &$stats=null): ?array
    {
        $stats=null;
        if ($actor<1 || !in_array($role,['manager','admin'],true) || $now<1) return null;
        try {
            if (!$pdo->query('SELECT 1 FROM manager3_idea_index LIMIT 1')->fetchColumn()) return null;
            $open=Manager3ReadAccess::openPredicate($pdo);
            $params=[];
            if ($role==='manager') {
                $params[]=$actor;
                $open.=' AND (c.manager_id IS NULL OR c.manager_id=?) AND '
                    .RegionalRoutingScopeService::candidatePredicate($actor,'c',$params);
            }
            $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
            $covered=self::tailCoversQueue($mysql);
            $needed=ManagerReplyQueueService::neededSql('c',$mysql,$mysql && ManagerReplyQueueService::supportsCorrelatedBoundary($pdo));
            $clock=ConversationRecordClock::sql('s.metadata_json',$mysql);
            $since=$now-Manager3IdeaValue::ACTIVITY_WINDOW-1;
            $v=self::VERSION;
            // Personal reminders include long-term return visits. A team offer
            // has the narrower recorded-clock window used by IdeaOutreach.
            $q=$pdo->prepare("SELECT c.id,CASE WHEN i.version_id=$v THEN 1 ELSE 0 END AS indexed_row,
                CASE WHEN i.version_id=$v AND i.expected_rub IS NOT NULL THEN 1 ELSE 0 END AS priced_row,
                CASE WHEN i.conversation_id IS NULL OR i.version_id<>$v OR i.priority_band<>255
                    OR i.evaluated_unix>$now OR i.next_check_unix<=$now
                    OR i.message_id<>COALESCE(s.id,0) OR c.status='waiting_manager'
                    OR i.event_id<>COALESCE((SELECT e.id FROM conversation_events e
                        WHERE e.conversation_id=c.id ORDER BY e.id DESC LIMIT 1),0)
                    OR EXISTS (SELECT 1 FROM lead_tasks t WHERE t.conversation_id=c.id AND t.status='open')
                    OR EXISTS (SELECT 1 FROM conversation_events f WHERE f.conversation_id=c.id AND f.event_type='manager_message_failed')
                    OR (s.sender_type='manager' AND s.direction='outbound' AND (c.manager_id=$actor OR $clock>$since))
                    THEN 1 WHEN $covered THEN 0 WHEN $needed THEN 1 ELSE 0 END AS check_live
                FROM conversations c LEFT JOIN manager3_idea_index i ON i.conversation_id=c.id
                LEFT JOIN messages s ON s.id=(SELECT l.id FROM messages l WHERE l.conversation_id=c.id ORDER BY l.id DESC LIMIT 1)
                WHERE $open ORDER BY c.id");
            $q->execute($params);
            $ids=[];
            $indexed=$priced=$total=0;
            while ($r=$q->fetch(PDO::FETCH_ASSOC)) {
                ++$total;
                $indexed+=(int)$r['indexed_row'];
                $priced+=(int)$r['priced_row'];
                if ($r['check_live']) $ids[]=(int)$r['id'];
            }
            $stats=['index_rows'=>$indexed,'index_forecasted'=>$priced,'index_live'=>count($ids),'index_skipped'=>$total-count($ids)];
            return $ids;
        } catch (PDOException $e) {
            return null;
        }
    }

    /** Source keys only. Re-read the selected keys before publishing. */
    private static function sources(PDO $pdo,array $ids=[]): array
    {
        $open=Manager3ReadAccess::openPredicate($pdo);
        $owner=InternalOwnerDialogueScope::conversationSql('c');
        if ($ids) $open.=' AND c.id IN ('.implode(',',array_map('intval',$ids)).')';
        $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
        [$profile]=Manager3IdeaValue::profileScopeSql($mysql);
        if (!$mysql && !$pdo->query("SELECT 1 FROM sqlite_master WHERE type='table'
            AND name='modeled_conversion_profile_versions'")->fetchColumn()) $profile='NULL';
        $q=$pdo->query("SELECT c.id,c.manager_id,c.status,c.channel,c.customer_id,c.customer_channel_id,
                c.source_id,c.lead_stage_key,c.lead_outcome,c.last_message_at,
                (SELECT m.id FROM messages m WHERE m.conversation_id=c.id ORDER BY m.id DESC LIMIT 1) AS mid,
                (SELECT e.id FROM conversation_events e WHERE e.conversation_id=c.id ORDER BY e.id DESC LIMIT 1) AS eid,
                $profile AS pid,i.version_id,i.scope_sha256,i.message_id,i.event_id,i.profile_id,i.evaluated_unix,i.next_check_unix
            FROM conversations c LEFT JOIN manager3_idea_index i ON i.conversation_id=c.id
            WHERE $open AND NOT $owner ORDER BY c.id");
        $rows=[];
        while ($r=$q->fetch(PDO::FETCH_ASSOC)) {
            $scope=hash('sha256',json_encode([$r['manager_id'],$r['status'],$r['channel'],$r['customer_id'],
                $r['customer_channel_id'],$r['source_id'],$r['lead_stage_key'],$r['lead_outcome'],$r['last_message_at']],JSON_THROW_ON_ERROR));
            $key=[$scope,(int)$r['mid'],(int)$r['eid'],(int)$r['pid']];
            $changed=(int)$r['version_id']!==self::VERSION ||
                $key!==[$r['scope_sha256'],(int)$r['message_id'],(int)$r['event_id'],(int)$r['profile_id']];
            $rows[(int)$r['id']]=[$key,$changed,(int)$r['evaluated_unix'],(int)$r['next_check_unix']];
        }
        return $rows;
    }

    /** One bounded pass in the existing locked AnyTour worker. Reserve progress
     * for the oldest unexamined rows even during a flood of arrivals. */
    public static function refresh(PDO $pdo,int $now): int
    {
        if (PHP_SAPI!=='cli' || $pdo->inTransaction() || $pdo!==ConversationDb::connection()
            || ProjectConfig::projectId()!=='anytour' || $now<1) throw new LogicException('invalid_index_context');
        ProjectAccessService::initializeReadOnly();
        $actor=(int)$pdo->query("SELECT m.id FROM managers m JOIN manager_projects mp ON mp.manager_id=m.id
            JOIN projects p ON p.id=mp.project_id WHERE m.role='admin' AND m.is_active=1
            AND p.project_key='anytour' AND p.is_active=1 ORDER BY m.id LIMIT 1")->fetchColumn();
        if (Manager3ReadAccess::role($actor)!=='admin') throw new RuntimeException('index_unavailable');
        $open=Manager3ReadAccess::openPredicate($pdo);
        $owner=InternalOwnerDialogueScope::conversationSql('c');
        // A closed or transferred sale must not leave a permanent shadow score.
        // Never delete source data, personal holds or immutable observations.
        $gone=$pdo->query("SELECT i.conversation_id FROM manager3_idea_index i
            WHERE NOT EXISTS (SELECT 1 FROM conversations c WHERE c.id=i.conversation_id AND $open AND NOT $owner)
            LIMIT 200")->fetchAll(PDO::FETCH_COLUMN);
        if ($gone) {
            $marks=implode(',',array_fill(0,count($gone),'?'));
            $pdo->prepare("DELETE FROM manager3_idea_index WHERE conversation_id IN ($marks)
                AND NOT EXISTS (SELECT 1 FROM conversations c WHERE c.id=manager3_idea_index.conversation_id AND $open AND NOT $owner)")
                ->execute($gone);
        }
        $rows=self::sources($pdo);
        $fresh=$old=[];
        foreach ($rows as $id=>[$key,$changed,$at,$due]) {
            if (!$changed && $at<=$now && $due>$now) continue;
            $old[$id]=[$at>$now ? 0 : $at,$id];
            if ($changed) $fresh[$id]=[(int)($at>0),$key[1],$key[2],$id];
        }
        if (!$old) return 0;
        arsort($fresh);
        asort($old);
        $ids=array_slice(array_keys(array_slice($fresh,0,40,true)+$old),0,self::BATCH);
        $scores=Manager3IdeaFeed::indexBatch($pdo,$actor,$ids,$now);
        $after=self::sources($pdo,$ids);
        $midnight=(new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone('Europe/Moscow'))
            ->modify('tomorrow')->getTimestamp();
        $records=[];
        foreach ($scores as $id=>[$band,$rub]) {
            if (!isset($after[$id]) || $rows[$id]!==$after[$id]) continue;
            $due=min($midnight,$now+($band===self::QUIET ? 21600 : 300));
            $records[]=[$id,self::VERSION,...$rows[$id][0],$now,$due,$band,$rub];
        }
        $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
        $cols=['version_id','scope_sha256','message_id','event_id','profile_id','evaluated_unix','next_check_unix','priority_band','expected_rub'];
        $set=array_map(static fn($c)=>$mysql ? "$c=VALUES($c)" : "$c=excluded.$c",$cols);
        foreach (array_chunk($records,50) as $page) {
            $q=$pdo->prepare('INSERT INTO manager3_idea_index (conversation_id,'.implode(',',$cols).') VALUES '
                .implode(',',array_fill(0,count($page),'(?,?,?,?,?,?,?,?,?,?)'))
                .($mysql ? ' ON DUPLICATE KEY UPDATE ' : ' ON CONFLICT(conversation_id) DO UPDATE SET ').implode(',',$set));
            $q->execute(array_merge(...$page));
        }
        return count($records);
    }
}
