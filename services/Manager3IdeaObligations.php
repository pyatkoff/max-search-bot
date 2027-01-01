<?php
declare(strict_types=1);
require_once __DIR__.'/Manager3ReadAccess.php';
require_once __DIR__.'/Manager3TurnSignals.php';
require_once __DIR__.'/Manager3IdeaInterest.php';
require_once __DIR__.'/ManagerReplyQueueService.php';

/** Read-only reply and task evidence for an already admitted Manager3 page. */
final class Manager3IdeaObligations
{
    public const PROMISE_AGE = 7 * 86400;
    public const ACTIVE_OVERDUE = 86400;

    /** A sufficient, live proof of a quiet reply queue, never a new decision.
     * The last message s must itself cover both frontiers. Earlier sends and
     * manual resolutions can only increase the maxima in neededSql().
     * @return array{string,string} Last-message join and 0/1 reply decision for alias c. */
    public static function queueSql(bool $mysql,bool $materialize): array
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
        $covered="c.status='manager' AND s.sender_type='manager' AND s.direction='outbound'
            AND CASE WHEN $version IS NULL THEN NOT EXISTS (SELECT 1 FROM conversation_events h
                WHERE h.conversation_id=c.id AND h.event_type='waiting_manager'
                    AND (h.created_at IS NULL OR s.created_at IS NULL OR h.created_at>s.created_at))
            WHEN $version=1 THEN NOT EXISTS (SELECT 1 FROM messages z WHERE z.conversation_id=c.id
                AND z.direction='inbound' AND z.sender_type='customer' AND z.id>CAST(COALESCE($message,0) AS UNSIGNED))
                AND NOT EXISTS (SELECT 1 FROM conversation_events h WHERE h.conversation_id=c.id
                    AND h.event_type='waiting_manager' AND h.id>CAST(COALESCE($request,0) AS UNSIGNED))
            ELSE 0 END";
        $tail="LEFT JOIN messages s ON s.id=(SELECT l.id FROM messages l WHERE l.conversation_id=c.id ORDER BY l.id DESC LIMIT 1)";
        $needed=ManagerReplyQueueService::neededSql('c',$mysql,$mysql && $materialize);
        return [$tail,"CASE WHEN $covered THEN 0 WHEN $needed THEN 1 ELSE 0 END"];
    }

    /** @return array<int,array{needed:bool,since:?int,restricted:bool,due:?string,promise:bool,task_id:?int,series_reason?:string,activity_day?:string,new_handoff?:true,may_have_decision?:true,may_need_links?:true}> */
    public static function read(PDO $pdo, int $actor, string $role, array $rows, ?int $now=null): array
    {
        if ($actor < 1 || !in_array($role, ['manager','admin'], true)) throw new InvalidArgumentException('invalid_actor');
        return self::collect($pdo,$actor,$role,$rows,$now);
    }

    /** CLI observation of admitted work, with no manager identity or draft access. */
    public static function forForecast(PDO $pdo,array $rows,int $now): array
    {
        if (PHP_SAPI!=='cli') throw new LogicException('cli_only');
        return self::collect($pdo,null,'admin',$rows,$now);
    }

    private static function collect(PDO $pdo, ?int $actor, string $role, array $rows, ?int $now): array
    {
        $ids = array_values(array_unique(array_map('intval', array_column($rows, 'id'))));
        if (!$ids) return [];
        $params = implode(',', array_fill(0, count($ids), '?'));
        $owner = $assignee = '';
        $args = $ids;
        if ($role === 'manager') {
            $owner = 'AND (c.manager_id=? OR c.manager_id IS NULL)';
            $assignee = 'AND lt.assigned_manager_id=?';
            array_push($args, $actor, $actor);
        }

        $open = Manager3ReadAccess::openPredicate($pdo);
        $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $materialize = ManagerReplyQueueService::supportsCorrelatedBoundary($pdo);
        [$tail,$needed]=self::queueSql($mysql,$materialize);
        $since = ManagerReplyQueueService::pendingWaitStartedSql('page', $mysql, $materialize, $mysql && $materialize);
        $suspended = ManagerDeliveryStateService::activeSuspensionSql('page');
        if (!$mysql) $suspended = str_replace('JSON_UNQUOTE(', '(', $suspended);
        $human = ManagerReplyQueueService::humanSql('last_input', $mysql).' AND '.Manager3TurnSignals::notRestartSql('last_input');
        // A stale promise is still a contact restriction, but must never mask
        // a current task for the same dialogue. Rank it behind all live work.
        $stale = '';
        if ($now !== null) {
            $stale = 'CASE WHEN link.task_id IS NOT NULL AND lt.due_at_utc<=? THEN 2
                WHEN lt.due_at_utc<? THEN 1 ELSE 0 END,';
            $args[] = gmdate('Y-m-d H:i:s', $now-self::PROMISE_AGE);
            $args[] = gmdate('Y-m-d H:i:s', $now-self::ACTIVE_OVERDUE);
        }

        // Materialize the canonical reply decision once. The closest open task
        // owns both the deadline and binding. A historical promise retains its
        // binding when a task is completed, moved, rescheduled or even deleted.
        $answered=ManagerReplyQueueService::answeredThroughSql('page',$mysql);
        $sql = "SELECT page.id,page.needed,page.manager_id,page.status,m.id AS input_id,m.created_at AS human_date,
                CASE WHEN page.needed=1 THEN (SELECT rq.created_at FROM conversation_events rq
                    WHERE rq.conversation_id=page.id AND rq.event_type='waiting_manager'
                    ORDER BY rq.conversation_id DESC,rq.id DESC LIMIT 1) END AS request_date,
                CASE WHEN page.needed=1 THEN $answered ELSE 0 END AS answered,
                CASE WHEN page.needed=1 THEN $since END AS reply_wait_started_unix,
                CASE WHEN page.needed=0 AND $suspended THEN 1 ELSE 0 END AS suspended,
                t.id AS task_id,t.due_at_utc,p.kind,
                SUBSTR(m.text,1,257) AS input_text,SUBSTR(m.metadata_json,1,4097) AS input_meta
            FROM (
                SELECT c.id,c.status,c.manager_id,$needed AS needed,
                    (SELECT last_input.id FROM messages last_input WHERE last_input.conversation_id=c.id
                        AND $human ORDER BY last_input.conversation_id DESC,last_input.id DESC LIMIT 1) AS human_id
                FROM conversations c $tail
                WHERE c.id IN ($params) AND $open $owner
                LIMIT ".count($ids)."
            ) page
            LEFT JOIN lead_tasks t ON t.id=(
                SELECT lt.id FROM lead_tasks lt
                LEFT JOIN manager_task_promises link ON link.task_id=lt.id AND link.conversation_id=lt.conversation_id
                    AND link.kind IN ('send_calculation','send_selection')
                WHERE lt.conversation_id=page.id AND lt.status='open' $assignee
                ORDER BY $stale lt.due_at_utc IS NULL,lt.due_at_utc,link.task_id IS NULL,lt.id DESC LIMIT 1
            )
            LEFT JOIN manager_task_promises p ON p.task_id=t.id AND p.conversation_id=page.id
            LEFT JOIN messages m ON m.id=page.human_id";
        $query = $pdo->prepare($sql);
        $query->execute($args);
        $out = $pending = [];
        foreach (ManagerReplyQueueService::decorate($query->fetchAll(PDO::FETCH_ASSOC)) as $row) {
            $declined = self::declined($row['input_text'], $row['input_meta']);
            $restricted = (bool)$row['suspended'] || $declined;
            $reply = !$restricted && (bool)$row['needed'];
            if ($now!==null && $reply) $pending[$row['id']]=$row;
            $out[(int)$row['id']] = [
                'needed'=>$reply, 'since'=>$reply ? $row['reply_wait_started_unix'] : null,
                'restricted'=>$restricted, 'due'=>$row['due_at_utc'],
                'promise'=>in_array($row['kind'], ['send_selection','send_calculation'], true),
                'task_id'=>$row['task_id'] === null ? null : (int)$row['task_id'],
            ];
            if (!$reply && $row['input_id'] && ConversationRecordClock::read($row['input_meta'])===null) {
                $out[(int)$row['id']]['unknown_clock']=true;
            }
            if ($actor!==null && $role==='admin' && $row['suspended'] && !$declined) {
                $out[(int)$row['id']]['suspended']=true;
            }
            if ($actor!==null && $role==='admin' && $row['input_id'] && !$declined) {
                $out[(int)$row['id']]['last_human']=(int)$row['input_id'];
            }
            if (($actor===null || $now!==null) && !$restricted && ($evidence=Manager3IdeaInterest::evidence($row))!==null) {
                $out[(int)$row['id']]['evidence']=$evidence;
                if ($reply && $now!==null && $evidence['interest']===null
                    && mb_stripos((string)$row['input_text'],'ссылк',0,'UTF-8')!==false)
                    $out[(int)$row['id']]['may_need_links']=true;
                // Cheap prefilter for older rows. Only the bounded sales
                // reader can establish a date, an adjacent photo or a receipt.
                if ($now!==null && ($evidence['interest']==='courtesy'
                    || in_array(trim((string)$row['input_text']),['','📎 Фото'],true)
                    || mb_stripos((string)$row['input_text'],'заброни',0,'UTF-8')!==false)) {
                    $out[(int)$row['id']]['may_have_decision']=true;
                }
            }
            if ($reply && $now!==null) self::legacyActivity($out[(int)$row['id']],$row,$now);
        }
        if ($pending) {
            require_once __DIR__.'/Manager3SolSeries.php';
            Manager3SolSeries::apply($pdo,$pending,$now);
            foreach ($pending as $id=>$row) {
                if (isset($row['series_reason'])) $out[$id]['series_reason']=$row['series_reason'];
            }
        }
        return $out;
    }

    // A later customer question and a later handoff can each start a new turn.
    // Keep an extra calendar day between different clock sources. A system
    // notice, callback or manager action alone cannot renew an old question.
    private static function legacyActivity(array &$work,array $row,int $now): void
    {
        $at=ConversationRecordClock::read($row['input_meta']);
        $since=$work['since'];
        if ($at!==null && $since!==null) return;
        $zone=new DateTimeZone('Europe/Moscow');
        $day=static fn(int $at):string=>(new DateTimeImmutable('@'.$at))->setTimezone($zone)->format('Y-m-d');
        $human=$at===null ? self::calendarDay($row['human_date']) : $day($at);
        $request=$since===null ? self::calendarDay($row['request_date']) : $day($since);
        $latest=max($human,$request);
        if ($latest===null || $latest>$day($now+86400)) return;
        $work['activity_day']=$latest;
        if ($human===null || $request===null) return;
        if ($at===null && $since!==null && $row['input_id']>$row['answered'] && $human>$day($since+86400)) {
            $work['since']=null;
        } elseif ($row['request_date']!==null && $request>$human
            && $request>(new DateTimeImmutable($human,$zone))->modify('+1 day')->format('Y-m-d')) {
            $work['new_handoff']=true;
        }
    }

    /** A historical DATETIME supplies a calendar day only. Its time zone is unknown. */
    public static function calendarDay(?string $value): ?string
    {
        if ($value===null || !preg_match('/\A(\d{4})-(\d{2})-(\d{2})(?: (?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d)?\z/',$value,$m)
            || !checkdate((int)$m[2],(int)$m[3],(int)$m[1])) return null;
        return substr($value,0,10);
    }

    /** Only a direct, self-contained refusal on the last human turn. A phone
     * preference, a quoted phrase or a model no_contact is not a chat opt-out. */
    public static function declined(?string $text, ?string $metadata): bool
    {
        if ($text === null || mb_strlen($text, 'UTF-8') > 256) return false;
        $meta = json_decode($metadata ?? '{}', true, 32);
        // The text is complete, but metadata may end inside a long quote.
        // Uncertain metadata cannot grant contact on an explicit refusal.
        if (is_array($meta) && (($meta['type'] ?? 'message') !== 'message'
            || !empty($meta['is_deleted']) || !empty($meta['is_bot'])
            || (!empty($meta['linked_message']) && ($meta['linked_message']['type'] ?? null) !== 'reply')
            || !empty($meta['is_forwarded']) || !empty($meta['forwarded']) || !empty($meta['forward_origin']))) return false;
        // The customer's own reply can decline further contact even when it quotes a message.
        return preg_match('~\A\s*(?:спасибо[\s,.!]+)?(?:пожалуйста[\s,]+)?(?:прошу\s+)?(?:(?:больше|мне)\s+){0,2}'
            .'не\s+(?:пишите|писать|беспокойте|беспокоить|связывайтесь|связываться)'
            .'(?:[\s,]+(?:больше|мне|меня|со\s+мной|пожалуйста)){0,3}[\s.!…]*\z~iu', $text) === 1;
    }
}
