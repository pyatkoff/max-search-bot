<?php
declare(strict_types=1);

require_once __DIR__.'/Manager3TurnSignals.php';
require_once __DIR__.'/ManagerAvailabilityService.php';
require_once __DIR__.'/SolAssessment.php';

/** Read-only inputs for the two Manager3 lists. No model calls, writes or assignments. */
final class Manager3InboxPriority
{
    private const URGENT_SECONDS = 300;

    /** Five working minutes, including the previous shift for an overnight wait. */
    public static function waiting(int $since, int $now): bool
    {
        if ($now - $since < self::URGENT_SECONDS) return false;
        $zone = new DateTimeZone(ManagerAvailabilityService::BUSINESS_TIMEZONE);
        $day = (new DateTimeImmutable('@'.$now))->setTimezone($zone);
        $remaining = self::URGENT_SECONDS;
        // An entire intervening working day always exceeds the threshold.
        foreach ([$day, $day->modify('-1 day')] as $date) {
            $start = $date->setTime(ManagerAvailabilityService::WORKDAY_START_HOUR,0)->getTimestamp();
            $end = $date->setTime(ManagerAvailabilityService::WORKDAY_END_HOUR,0)->getTimestamp();
            $remaining -= max(0, min($now,$end) - max($since,$start));
            if ($remaining <= 0) return true;
            if ($since >= $start) break;
        }
        return false;
    }

    /** The shared reply frontier covers manual resolution, late sends and suspended delivery.
     *  Inspect only authorized conversations, in batches, never one query per dialogue. */
    public static function evidence(PDO $pdo, array $rows, int $actor, string $role, int $now): array
    {
        if (!$rows) return [];
        $ids = array_column($rows,'id');
        $slots = implode(',',array_fill(0,count($ids),'?'));
        $owner = $role==='manager' ? ' AND lt.assigned_manager_id=?' : '';
        $cutoff = gmdate('Y-m-d H:i:s',$now);
        $args = [...$ids, gmdate('Y-m-d H:i:s',$now-86400), ...$ids, $cutoff];
        if ($owner) $args[] = $actor;

        // A standalone reader can run without the operational reply service.
        // In that case show history and tasks only, never infer an unanswered turn.
        $needed = '0';
        $tail = 'LEFT JOIN messages s ON s.id=(SELECT l.id FROM messages l WHERE l.conversation_id=c.id ORDER BY l.id DESC LIMIT 1)';
        $since = $promise = $input = 'NULL';
        $links = '';
        $boundary = $latestHuman = '0';
        if (is_file(__DIR__.'/ManagerReplyQueueService.php')) {
            require_once __DIR__.'/ManagerReplyQueueService.php';
            $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
            $materialize = ManagerReplyQueueService::supportsCorrelatedBoundary($pdo);
            require_once __DIR__.'/Manager3IdeaObligations.php';
            [$tail,$needed]=Manager3IdeaObligations::queueSql($mysql,$materialize);
            $since = ManagerReplyQueueService::pendingWaitStartedSql('q',$mysql,$materialize,$mysql && $materialize);
            $boundary = ManagerReplyQueueService::answeredThroughSql('c',$mysql);
            $latestHuman = '(SELECT x.id FROM messages x WHERE x.conversation_id=c.id AND '
                .ManagerReplyQueueService::humanSql('x',$mysql).' ORDER BY x.id DESC LIMIT 1)';
            require_once __DIR__.'/ManagerPreparationEligibility.php';
            $human = ManagerPreparationEligibility::customerSql('x',$mysql?'mysql':'sqlite').' AND '.Manager3TurnSignals::notRestartSql('x');
            $input = "(SELECT x.id FROM messages x WHERE x.conversation_id=c.id AND $human ORDER BY x.id DESC LIMIT 1)";
            $links = "LEFT JOIN manager_task_promises p ON p.task_id=lt.id AND p.conversation_id=lt.conversation_id
                AND p.kind IN ('send_calculation','send_selection')";
            $promise = 'MIN(CASE WHEN p.task_id IS NOT NULL THEN lt.due_at_utc END)';
        }
        // Materialize the decision once. Only pending work uses customer
        // frontiers. A settled row still has its actual tail and live tasks.
        $sql = "SELECT q.*,CASE WHEN q.needed=1 THEN $since END AS reply_wait_started_unix,
                t.promised,COALESCE(t.promised,t.recent,t.oldest) AS due,
                m.id AS message_id,m.created_at,m.direction,m.sender_type,
                SUBSTR(m.text,1,1025) AS text,SUBSTR(m.metadata_json,1,4097) AS metadata_json
            FROM (
                SELECT c.*,
                    CASE WHEN c.needed=1 THEN $input END AS input_id,
                    CASE WHEN c.needed=1 THEN $boundary ELSE 0 END AS answered,
                    CASE WHEN c.needed=1 THEN $latestHuman END AS latest_human
                FROM (
                    SELECT c.id,c.manager_id,c.status,$needed AS needed,s.id AS tail_id
                    FROM conversations c $tail WHERE c.id IN ($slots) LIMIT ".count($ids)."
                ) c LIMIT ".count($ids)."
            ) q
            LEFT JOIN (
                SELECT lt.conversation_id,$promise AS promised,
                    MIN(CASE WHEN lt.due_at_utc>=? THEN lt.due_at_utc END) AS recent,
                    MIN(lt.due_at_utc) AS oldest
                FROM lead_tasks lt $links
                WHERE lt.conversation_id IN ($slots) AND lt.status='open' AND lt.due_at_utc<=? $owner
                GROUP BY lt.conversation_id
            ) t ON t.conversation_id=q.id
            LEFT JOIN messages m ON m.conversation_id=q.id AND m.id=CASE
                WHEN q.needed=1 AND q.input_id>q.answered THEN q.input_id ELSE q.tail_id END";
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql') {
            // With stale InnoDB statistics, ORDER BY id LIMIT 1 can walk the entire
            // primary key for every conversation. Restrict only correlated history
            // lookups to the two (conversation_id,id) indexes from migration 001.
            // Keep the shared reply rules, direct primary-key reads and joins intact.
            foreach (['messages'=>'idx_messages_conversation','conversation_events'=>'idx_conversation_events_conversation'] as $table=>$index) {
                $sql = preg_replace('~\b((?:FROM|CROSS JOIN) '.$table.' ([a-z_]+))(?=\s+WHERE \2\.conversation_id=)~',
                    '$1 FORCE INDEX ('.$index.')', $sql);
            }
        }
        $query = $pdo->prepare($sql);
        $query->execute($args);
        $result = $query->fetchAll(PDO::FETCH_ASSOC);
        if (!class_exists(ManagerReplyQueueService::class,false)) return array_column($result,null,'id');
        $result = array_column(ManagerReplyQueueService::decorate($result,$now),null,'id');
        self::beforeCourtesy($pdo,$result);
        self::forecasts($pdo,$actor,$result);
        require_once __DIR__.'/Manager3SolSeries.php';
        Manager3SolSeries::apply($pdo,$result,$now);
        return $result;
    }

    /** Look behind short acknowledgements and clarifications, never across the reply frontier.
     *  One bounded batch only for affected rows. A substantive update, including
     *  a refusal or a file, supersedes earlier intent. */
    public static function beforeCourtesy(PDO $pdo,array &$rows): void
    {
        $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
        $index=$mysql?' FORCE INDEX (idx_messages_conversation)':'';
        $human=ManagerPreparationEligibility::customerSql('x',$mysql?'mysql':'sqlite').' AND '.Manager3TurnSignals::notRestartSql('x');
        $parts=$args=$tails=[];
        foreach ($rows as $id=>$row) {
            if (!$row['needed'] || $row['input_id']<=$row['answered']) continue;
            $kind=self::turnKind($row);
            if (!in_array($kind,['courtesy','either','support_detail','booking_detail'],true)) continue;
            $tails[$id]=$kind;
            $parts[]="SELECT * FROM (
                SELECT x.conversation_id,x.id AS message_id,x.created_at,
                    SUBSTR(x.text,1,1025) AS text,SUBSTR(x.metadata_json,1,4097) AS metadata_json
                FROM messages x$index WHERE x.conversation_id=? AND x.id>? AND x.id<? AND $human
                ORDER BY x.id DESC LIMIT 8
            ) prior_turns";
            array_push($args,$id,$row['answered'],$row['input_id']);
        }
        if (!$parts) return;
        $query=$pdo->prepare(implode(' UNION ALL ',$parts));
        $query->execute($args);
        $prior=[];
        while ($turn=$query->fetch(PDO::FETCH_ASSOC)) {
            $id=$turn['conversation_id'];
            $prior[$id][$turn['message_id']]=$turn;
        }
        foreach ($prior as $id=>$turns) {
            krsort($turns,SORT_NUMERIC);
            // Only a courtesy moves the preview back. A question keeps its own ID.
            $needsPreview=$tails[$id]==='courtesy';
            $scope=$needsPreview ? 'either' : $tails[$id];
            foreach ($turns as $turn) {
                $kind=self::turnKind($turn);
                if ($kind==='courtesy') continue;
                if ($needsPreview) {
                    $rows[$id]['previous']=$turn;
                    $needsPreview=false;
                }
                if ($kind==='either') continue;
                if ($kind==='support_detail' || $kind==='booking_detail') {
                    if ($scope!=='either' && $scope!==$kind) break;
                    $scope=$kind;
                    continue;
                }
                if (($kind==='support' || $kind==='booking') && ($scope==='either' || $scope===$kind.'_detail')) {
                    $rows[$id]['prior_signal']=$kind;
                }
                break;
            }
        }
    }

    private static function turnKind(array $turn): string
    {
        $raw=$turn['metadata_json']??'{}';
        if (strlen($raw)>4096) return 'reply';
        $metadata=json_decode($raw,true);
        if (!is_array($metadata)) return 'reply';
        $text=(string)$turn['text'];
        $direct=Manager3TurnSignals::classify($text,$metadata);
        if ($direct!=='reply') return $direct;
        return Manager3TurnSignals::continuation($text,$metadata) ?? 'reply';
    }

    /** The optional prediction store cannot block the working queue. */
    private static function forecasts(PDO $pdo,int $actor,array &$rows): void
    {
        $inputs = [];
        foreach ($rows as $id=>$row) {
            if ($row['needed'] && $row['input_id']>$row['answered']) $inputs[$id]=$row['input_id'];
        }
        if (!$inputs) return;
        $slots = implode(',',array_fill(0,count($inputs),'?'));
        try {
            $query = $pdo->prepare("SELECT s.conversation_id,s.input_message_id,s.version,s.recorded_at_unix,
                s.purchase_30d_pct,s.priority,s.reason_code FROM sol_dialogue_assessments s
                JOIN conversations c ON c.id=s.conversation_id
                WHERE s.input_message_id IN ($slots) AND (c.manager_id IS NULL OR c.manager_id=?)");
            $query->execute([...array_values($inputs),$actor]);
            foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $hint) {
                $id = $hint['conversation_id'];
                if (($inputs[$id]??null)===$hint['input_message_id']) $rows[$id]+=$hint;
            }
        } catch (PDOException $ignored) {
            // Installations without migration 121 still use the current customer message.
        }
    }

    /** A Sol hint belongs only to the same current message. Ignore stale or malformed forecasts. */
    private static function signal(array $row,int $now): string
    {
        $meta = json_decode($row['metadata_json'] ?? '{}',true);
        $direct = Manager3TurnSignals::classify($row['text'],$meta);
        if ($direct!=='reply' || !isset($row['version']) || (string)$row['version']!==(string)SolAssessment::VERSION
            || mb_strlen($row['text'],'UTF-8')>=1025 || Manager3TurnSignals::resolved($row['text'])
            || preg_match('~\b(?:не|нет|отмена|передумал[аи]?|если|отказываюсь)\b|[«»"“”„>]~iu',$row['text'])
            || !empty($meta['forwarded']) || !empty($meta['forward_origin']) || !empty($meta['is_forwarded'])
            || (!empty($meta['linked_message']) && ($meta['linked_message']['type']??null)!=='reply')) return $direct;
        $input = ConversationRecordClock::read($row['metadata_json']);
        $at = (int)$row['recorded_at_unix'];
        if ($input===null || (string)$at!==(string)$row['recorded_at_unix'] || $at<$input || $at>$now || (string)(int)$row['purchase_30d_pct']!==(string)$row['purchase_30d_pct']) return $direct;
        $row['purchase_30d_pct']=(int)$row['purchase_30d_pct'];
        if (!SolAssessment::valid($row)) return $direct;
        return match ($row['reason_code']) {
            'support'=>'support', 'booking'=>'booking', default=>$direct,
        };
    }

    /** Compare confirmed times only. Historical mixed-zone DATETIME fields never start an SLA. */
    public static function rank(array $row, bool $reply, bool $attachment, int $now): array
    {
        $pending = (bool)$row['needed'];
        $handoff = $pending && $row['latest_human']<=$row['answered'] && $row['manager_id']!==null;
        $signal = $pending && $reply && $row['input_id']>$row['answered'] ? self::signal($row,$now) : null;
        if (isset($row['prior_signal']) && ($signal==='reply' || ($signal==='booking' && $row['prior_signal']==='support'))) {
            $signal=$row['prior_signal'];
        }
        if ($signal!==null && $signal!=='declined' && !$attachment && isset($row['series_reason'])) {
            $signal=match($row['series_reason']){
                'support'=>'support',
                'booking'=>'booking',
                'resolved'=>$signal==='courtesy'?'courtesy':'reply',
                'reply'=>'reply',
                default=>$signal,
            };
        }
        if ($handoff) $signal = 'reply';
        $assign = $pending && $row['manager_id']===null && $signal!=='declined';
        $since = $row['reply_wait_started_unix'];
        $active = $pending && ($signal==='reply' || $attachment || $assign);
        $late = $active && $since!==null && self::waiting($since,$now);
        $due = $row['due']===null ? null : strtotime($row['due'].' UTC');
        $promised = $row['promised']!==null && $signal!=='declined';
        $why = match (true) {
            $signal==='support', $signal==='booking' => $signal,
            $promised => 'promise',
            $late && !$attachment => 'waiting',
            $assign => 'unassigned',
            $signal==='reply' => 'reply',
            $pending && $attachment => 'attachment',
            $due!==null => 'task',
            $signal==='courtesy' => 'courtesy',
            default => 'review',
        };
        $next = match (true) {
            $why==='task', $why==='promise' => 'task',
            $signal!==null && $signal!=='declined' => 'reply',
            $assign => 'assign',
            default => 'review',
        };
        $band = match ($why) {
            'support'=>0, 'booking'=>1, 'promise','waiting'=>2, 'unassigned'=>3,
            'reply'=>4, 'attachment'=>$late?2:4, 'task'=>5, default=>6,
        };
        $wait = ($band<5 && ($active || $signal==='support' || $signal==='booking')) ? $since : null;
        $key = match ($why) {
            'task'=>$due,
            'promise'=>$late ? min($due,$wait) : $due,
            'review','courtesy'=>null,
            default=>$wait,
        };
        // At equal urgency oldest verified wait wins. Unknown clocks stay unknown.
        // The last group keeps ordinary reverse-chronological browsing.
        $fallback = $band===6 ? ($row['last_message_at'] ?? $row['started_at'] ?? '') :
            ($row['manager_id']===null ? $row['started_at'] : $row['created_at']);
        return ['queue_reason'=>$why, 'next_action'=>$next, 'since'=>$wait,
            'sort'=>[$band,$key ?? PHP_INT_MAX,$fallback ?? '',(int)$row['id']]];
    }
}
