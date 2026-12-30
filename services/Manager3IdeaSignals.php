<?php
declare(strict_types=1);

require_once __DIR__.'/Manager3ReadAccess.php';
require_once __DIR__.'/ManagerPreparedReplyService.php';
require_once __DIR__.'/ManagerGhostHandoff.php';
require_once __DIR__.'/SolAssessment.php';
require_once __DIR__.'/Manager3InboxPriority.php';
require_once __DIR__.'/Manager3IdeaObligations.php';
require_once __DIR__.'/ManagerReplyQueueService.php';
require_once __DIR__.'/ManagerRequestService.php';

/** Internal ranking inputs only. Never return this map through the Manager3 wire port. */
final class Manager3IdeaSignals
{
    /** Caller passes the admitted rows and rechecks session, routing and messages before publishing. */
    public static function read(PDO $pdo, int $actor, array $rows, string $role='manager'): array
    {
        if ($actor < 1 || !$rows || $pdo->inTransaction()) return [];
        return self::load($pdo,$actor,$rows,$role);
    }

    private static function load(PDO $pdo,?int $actor,array $rows,string $role): array
    {
        $out = [];
        foreach (array_chunk($rows, 200) as $page) {
            $allowed = array_column($page, null, 'id');
            $signals = self::inputs($pdo, $actor, $allowed, $role);
            if (!$signals) continue;
            try {
                self::assessments($pdo, $signals);
            } catch (PDOException $ignored) {
                // Optional shadow store, including installations before migration 121.
            }
            try {
                if ($actor!==null) self::receipts($pdo, $actor, $allowed, $signals);
            } catch (Throwable $ignored) {
                // Missing preparation storage cannot promote a draft or hide a customer.
            }
            $out += $signals;
        }
        return $out;
    }

    /** Identical observation for the offline evaluator, without access to owner drafts. */
    public static function forForecast(PDO $pdo,array $rows): array
    {
        if (PHP_SAPI!=='cli' || $pdo->inTransaction()) throw new LogicException('cli_only');
        $out=[];
        foreach (array_chunk($rows,200) as $page) {
            $work=Manager3IdeaObligations::forForecast($pdo,$page);
            $out+=self::actionable($pdo,null,$page,'admin',$work);
        }
        return $out;
    }

    /** Keep the genuine unanswered turn when the customer ends it with thanks. */
    public static function actionable(PDO $pdo,?int $actor,array $rows,string $role,array &$work): array
    {
        if ($actor===null && PHP_SAPI!=='cli') throw new LogicException('cli_only');
        $pending=array_filter($rows,static fn(array $row)=>$work[$row['id']]['needed'] ?? false);
        $inputs=self::load($pdo,$actor,array_values($pending),$role);
        $photos=array_filter($inputs,static fn(array $i)=>!empty($i['plain_photo']) && isset($i['input_at']));
        if ($photos) self::beforePhoto($pdo,$photos,$inputs);
        $inputs+=self::interrupted($pdo,array_filter($pending,static fn(array $row)=>!isset($inputs[$row['id']])));
        $tails=array_filter($inputs,static fn(array $i)=>isset($i['input_id'])
            && (!empty($i['courtesy']) || !empty($i['continuation'])));
        if ($tails) self::priorIntent($pdo,$tails,$inputs,$work);
        foreach ($work as $id=>$item) {
            if ($item['restricted']) $inputs[$id]=['restricted'=>true];
            elseif (!empty($item['new_handoff'])) {
                // Contact was requested again. No previous draft, Sol estimate,
                // standalone thank-you or earlier promise can own the new request.
                $inputs[$id]=[];
                unset($work[$id]['series_reason']);
            }
            elseif (isset($item['evidence'])) $inputs[$id]['evidence']=$item['evidence'];
        }
        self::formDispatches($pdo,$actor,$role,$pending,$inputs,$work);
        return $inputs;
    }

    /** A committed dispatch can be recorded without the request-local Ghost
     * token. Never turn this separate proof into a draft, Sol or deferral ID. */
    private static function formDispatches(PDO $pdo,?int $actor,string $role,array $pending,array &$inputs,array $work): void
    {
        $allowed=[];
        foreach ($pending as $row) {
            $id=(int)$row['id'];
            $i=$inputs[$id] ?? [];
            if (isset($i['input_id']) || isset($i['idea_preview']) || !empty($i['restricted']) || !empty($i['support'])
                || !isset($i['input_at'],$i['evidence']['id'],$work[$id]['since'])
                || $i['input_at']!==($i['evidence']['at'] ?? null) || ($i['evidence']['interest'] ?? null)!==null
                || !in_array($row['channel'],['telegram','max'],true)) continue;
            $allowed[$id]=$row;
        }
        if (!$allowed) return;
        $ids=self::slots($allowed);
        $open=Manager3ReadAccess::openPredicate($pdo);
        $args=array_keys($allowed);
        if ($role!=='admin') {
            $open.=' AND (c.manager_id=? OR c.manager_id IS NULL)';
            $args[]=$actor;
        }
        try {
            $q=$pdo->prepare("SELECT c.id,c.channel,c.manager_id,c.status,c.source_id,c.customer_id,c.customer_channel_id,
                t.id latest_message_id,SUBSTR(t.text,1,512) body,SUBSTR(t.metadata_json,1,4097) ack,
                (SELECT m.id FROM messages m WHERE m.conversation_id=c.id AND m.id<t.id ORDER BY m.id DESC LIMIT 1) previous_id,
                SUBSTR(e.payload_json,1,4097) dispatch_json
                FROM conversations c JOIN messages t ON t.id=(SELECT l.id FROM messages l WHERE l.conversation_id=c.id
                    ORDER BY l.id DESC LIMIT 1)
                JOIN conversation_events e ON e.id=(SELECT x.id FROM conversation_events x WHERE x.conversation_id=c.id
                    AND x.event_type IN ('waiting_manager','ai_resumed','conversation_closed','conversation_reopened')
                    ORDER BY x.id DESC LIMIT 1)
                WHERE c.id IN ($ids) AND $open AND t.channel=c.channel AND t.sender_type='ai' AND t.sender_id IS NULL
                    AND t.direction='outbound' AND e.event_type='waiting_manager' AND e.actor_type='customer'");
            $q->execute($args);
            while ($r=$q->fetch(PDO::FETCH_ASSOC)) {
                $id=(int)$r['id'];
                foreach (['channel','manager_id','status','source_id','customer_id','customer_channel_id','latest_message_id'] as $key) {
                    if ((string)$allowed[$id][$key] !== (string)$r[$key]) continue 2;
                }
                $input=$inputs[$id]['evidence']['id'];
                $ack=json_decode($r['ack'] ?? '',true,32);
                $at=ConversationRecordClock::read($r['ack']);
                $sent=ConversationRecordClock::read($r['dispatch_json']);
                if (!is_array($ack) || array_key_exists('ghost_handoff_ack_for',$ack) || array_key_exists('ghost_bot_reply_for',$ack)
                    || ($ack['has_buttons'] ?? null)!==true || ($ack['type'] ?? 'message')!=='message'
                    || !empty($ack['attachments']) || !empty($ack['linked_message']) || !empty($ack['forward_origin'])
                    || !in_array($r['body'],[ManagerRequestService::onlineMessageText(),ManagerRequestService::outsideHoursMessageText()],true)
                    || $input!==(int)$r['previous_id'] || !ManagerGhostHandoff::dispatched($r['dispatch_json'],$input)
                    || $sent!==$work[$id]['since'] || $sent<$inputs[$id]['input_at'] || $at===null || $at<$sent) continue;
                $inputs[$id]['form_dispatch']=['id'=>$input,'at'=>$at];
            }
        } catch (PDOException $unavailable) {
            // No event proof, no extra signal. Preserve the ordinary pending entry.
        }
    }

    /** A burst ending in one uncaptioned photo can retain a dated commitment.
     * Only the adjacent customer turn, never a draft, preview or estimate. */
    private static function beforePhoto(PDO $pdo,array $photos,array &$inputs): void
    {
        $driver=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $answer=ManagerReplyQueueService::answeredThroughSql('c',$driver==='mysql');
        $human=ManagerPreparationEligibility::customerSql('p',$driver);
        foreach (array_chunk($photos,200,true) as $page) {
            $ids=self::slots($page);
            $q=$pdo->prepare("SELECT c.id,m.id AS input_id,SUBSTR(p.text,1,241) AS text,
                    SUBSTR(p.metadata_json,1,4097) AS meta
                FROM conversations c JOIN messages m ON m.conversation_id=c.id AND m.id IN ($ids)
                JOIN messages p ON p.id=(SELECT l.id FROM messages l WHERE l.conversation_id=c.id
                    AND l.id<m.id ORDER BY l.id DESC LIMIT 1)
                WHERE c.id IN ($ids) AND p.channel=c.channel AND $human AND p.id>($answer)");
            $q->execute([...array_column($page,'input_id'),...array_keys($page)]);
            while ($r=$q->fetch(PDO::FETCH_ASSOC)) {
                $id=$r['id'];
                if ((int)$r['input_id']!==$page[$id]['input_id']) continue;
                $at=ConversationRecordClock::read($r['meta']);
                $delta=$page[$id]['input_at']-($at ?? 0);
                $meta=json_decode($r['meta'] ?? '',true,32);
                $text=(string)$r['text'];
                if (!$at || $delta<0 || $delta>120 || !is_array($meta) || !empty($meta['attachments'])
                    || !empty($meta['linked_message']) || !empty($meta['is_hidden']) || !empty($meta['is_spam'])
                    || isset($meta['edited_at']) || mb_strlen($text,'UTF-8')>240 || !self::datedDecision($text,$when)) continue;
                $intent=self::intent($text,$meta);
                if ($intent['ready_to_book'] && !$intent['support'] && empty($meta['is_deleted'])) {
                    $inputs[$id]['photo_decision']=true;
                    $inputs[$id]['booking_day']=self::decisionDay($when,$at);
                }
            }
        }
    }

    private static function priorIntent(PDO $pdo,array $tails,array &$inputs,array &$work): void
    {
        $ids=self::slots($tails);
        $answer=ManagerReplyQueueService::answeredThroughSql('c',$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql');
        $query=$pdo->prepare("SELECT c.id,1 AS needed,$answer AS answered,m.id AS input_id,
                SUBSTR(m.text,1,241) AS text,SUBSTR(m.metadata_json,1,4097) AS metadata_json
            FROM conversations c JOIN messages m ON m.conversation_id=c.id AND m.id IN ($ids)
            WHERE c.id IN ($ids)");
        $query->execute([...array_column($tails,'input_id'),...array_keys($tails)]);
        $rows=array_column($query->fetchAll(PDO::FETCH_ASSOC),null,'id');
        Manager3InboxPriority::beforeCourtesy($pdo,$rows);
        foreach ($rows as $id=>$row) {
            if ((int)$row['input_id']!==$tails[$id]['input_id']) continue;
            if ($prev=$row['previous'] ?? null) {
                $text=(string)$prev['text'];
                if (Manager3IdeaObligations::declined($text,$prev['metadata_json'])) {
                    $work[$id]['restricted']=true;
                    $work[$id]['needed']=false;
                    $work[$id]['since']=null;
                    continue;
                }
                $meta=json_decode($prev['metadata_json'] ?? '{}',true,32);
                if (!is_array($meta) || !empty($meta['is_deleted']) || !empty($meta['is_bot'])) continue;
                // Do not carry a later Sol signal, a draft or any shortcut onto an earlier message.
                $inputs[$id]=self::timedIntent($text,$meta,ConversationRecordClock::read($prev['metadata_json']))
                    + ['idea_preview'=>mb_substr($text,0,240,'UTF-8')];
            }
            // A clarification keeps its own input, clock, evidence and links.
            // Only the compatible priority can cross the previous turn.
            $prior=$row['prior_signal'] ?? null;
            if ($prior==='support') $inputs[$id]['support']=true;
            if ($prior==='booking') $inputs[$id]['ready_to_book']=true;
        }
    }

    private static function slots(array $ids): string
    {
        return implode(',', array_fill(0, count($ids), '?'));
    }

    /** Only for admitted pending rows without a verified tail. A later
     *  callback or a reply already in flight cannot resolve a new question.
     *  This evidence cannot authorize a draft, a shortcut or a deferral. */
    public static function interrupted(PDO $pdo, array $rows): array
    {
        if (!$rows) return [];
        $allowed = array_column($rows,null,'id');
        $ids = self::slots($allowed);
        $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
        $human = ManagerReplyQueueService::humanSql('h',$mysql).' AND '.Manager3TurnSignals::notRestartSql('h');
        $ordinary = Manager3TurnSignals::notRestartSql('t');
        $resolved = ManagerReplyQueueService::answeredThroughSql('c',$mysql);
        $open = Manager3ReadAccess::openPredicate($pdo);
        $q = $pdo->prepare("SELECT c.id,c.manager_id,c.customer_id,c.channel,c.source_id,c.customer_channel_id,
                CASE WHEN t.direction='inbound' AND t.sender_type='customer' AND NOT $ordinary THEN 1 ELSE 0 END AS restart,
                t.id latest_message_id,SUBSTR(m.text,1,241) input_prefix,SUBSTR(m.metadata_json,1,16385) metadata_json
            FROM conversations c JOIN messages t ON t.id=(SELECT l.id FROM messages l
                WHERE l.conversation_id=c.id ORDER BY l.id DESC LIMIT 1)
            JOIN messages m ON m.id=(SELECT h.id FROM messages h WHERE h.conversation_id=c.id AND $human
                ORDER BY h.id DESC LIMIT 1)
            WHERE c.id IN ($ids) AND $open AND t.id>m.id AND c.channel=m.channel AND m.id>$resolved");
        $q->execute(array_keys($allowed));
        $out = [];
        while ($row = $q->fetch(PDO::FETCH_ASSOC)) {
            $id = (int)$row['id'];
            foreach (['manager_id','customer_id','channel','source_id','customer_channel_id','latest_message_id'] as $field) {
                if ($allowed[$id][$field] !== $row[$field]) continue 2;
            }
            $meta = json_decode($row['metadata_json'] ?? '{}',true,32);
            if (!is_array($meta)) continue;
            $out[$id] = self::timedIntent((string)$row['input_prefix'],$meta,ConversationRecordClock::read($row['metadata_json']));
            if ($row['restart'] && ($meta['type']??'message')==='message' && empty($meta['is_deleted']) && empty($meta['is_bot'])) {
                $out[$id]['idea_preview']=mb_substr((string)$row['input_prefix'],0,240,'UTF-8');
            }
        }
        return $out;
    }

    /** Only the actual tail or the customer immediately before a proven handoff can qualify.
     *  In particular, never search backwards for a previous turn with a prediction. */
    private static function inputs(PDO $pdo, ?int $actor, array $allowed, string $role): array
    {
        $ids = self::slots($allowed);
        $open = Manager3ReadAccess::openPredicate($pdo);
        $args = array_keys($allowed);
        // The Feed supplies authorized rows and the authenticated role.
        // Admin oversight includes live customer intent. Ghost stays owner-only.
        if ($role !== 'admin') {
            $open .= ' AND (c.manager_id=? OR c.manager_id IS NULL)';
            $args[] = $actor;
        }
        $customer = ManagerPreparationEligibility::customerSql('m', $pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        $q = $pdo->prepare("SELECT c.id,c.manager_id,c.status,c.channel,c.project_key,c.source_id,c.customer_id,
                c.customer_channel_id,t.id latest_message_id,m.id input_id,SUBSTR(m.metadata_json,1,16385) metadata_json,
                SUBSTR(m.text,1,241) input_prefix,
                CASE WHEN t.id<>m.id THEN SUBSTR(t.metadata_json,1,16385) END ack
            FROM conversations c
            JOIN messages t ON t.id=(SELECT l.id FROM messages l WHERE l.conversation_id=c.id ORDER BY l.id DESC LIMIT 1)
            JOIN messages m ON m.id=CASE WHEN t.direction='inbound' THEN t.id ELSE
                (SELECT p.id FROM messages p WHERE p.conversation_id=c.id AND p.id<t.id ORDER BY p.id DESC LIMIT 1) END
            WHERE c.id IN ($ids) AND $open AND $customer
                AND m.channel=c.channel AND t.channel=m.channel AND (t.id=m.id OR
                    (t.direction='outbound' AND t.sender_type='ai' AND t.sender_id IS NULL AND t.channel IN ('telegram','max')))");
        $q->execute($args);
        $signals = $bursts = [];
        while ($row = $q->fetch(PDO::FETCH_ASSOC)) {
            $cid = (int)$row['id'];
            $current = $allowed[$cid];
            foreach (['manager_id','status','channel','project_key','source_id','customer_id','customer_channel_id','latest_message_id'] as $field) {
                if ((string)$current[$field] !== (string)$row[$field]) continue 2;
            }
            $json = $row['metadata_json'];
            $meta = json_decode($json ?? '{}', true, 32);
            // SUBSTR counts characters in both engines. MySQL LENGTH counts bytes.
            $prefix = (string)$row['input_prefix'];
            $text = mb_strlen($prefix,'UTF-8') <= 240 ? $prefix : '';
            if (!is_array($meta) || !empty($meta['is_deleted']) || !empty($meta['is_bot'])
                || preg_match('~\A\s*/start(?:\s+\S+)?\s*\z~iu', $text)) continue;
            $input = (int)$row['input_id'];
            $tail = (int)$row['latest_message_id'];
            if ($tail !== $input) {
                $target = ManagerGhostHandoff::target($row['ack'], $tail);
                if ($target === null || $target > $input) continue;
                if ($target < $input) $bursts[$cid] = $target;
            }
            $courtesy = Manager3TurnSignals::classify($text,$meta)==='courtesy';
            $signals[$cid] = ['input_id'=>$input,'courtesy'=>$courtesy,'sol'=>null,'ghost_ready'=>false,'next_action'=>null]
                + self::timedIntent($prefix,$meta,ConversationRecordClock::read($json));
            if ($tail===$input && in_array(trim($prefix),['','📎 Фото'],true)
                && ($meta['type'] ?? 'message')==='message' && empty($meta['is_spam']) && empty($meta['is_hidden'])
                && !isset($meta['edited_at']) && empty($meta['forwarded']) && empty($meta['is_forwarded'])
                && empty($meta['forward_origin']) && empty($meta['linked_message'])
                && is_array($meta['attachments'] ?? null) && count($meta['attachments'])===1
                && in_array($meta['attachments'][0]['type'] ?? null,['photo','image'],true)) $signals[$cid]['plain_photo']=true;
            if (!$courtesy && Manager3TurnSignals::continuation($text,$meta)!==null) $signals[$cid]['continuation']=true;
        }
        if ($bursts) self::verifyBursts($pdo, $allowed, $bursts, $signals);
        return $signals;
    }

    /** A restored customer turn keeps the same calendar as a direct one. */
    private static function timedIntent(string $text,array $meta,?int $at): array
    {
        $intent=self::intent($text,$meta)+['input_at'=>$at];
        if ($at && $intent['ready_to_book'] && self::datedDecision($text,$when)) {
            $intent['booking_day']=self::decisionDay($when,$at);
        }
        return $intent;
    }

    /** A clipped question can contain a travel emergency, never a proven buying decision. */
    public static function intent(string $prefix, array $meta): array
    {
        $type = Manager3TurnSignals::classify($prefix,$meta);
        $direct = empty($meta['is_forwarded']) && empty($meta['forwarded']) && empty($meta['forward_origin'])
            && empty($meta['is_deleted']) && empty($meta['is_bot']) && ($meta['type'] ?? 'message') === 'message'
            && (empty($meta['linked_message']) || ($meta['linked_message']['type'] ?? null) === 'reply');
        return [
            'ready_to_book'=>$direct && empty($meta['is_hidden']) && empty($meta['is_spam']) && !isset($meta['edited_at'])
                && mb_strlen($prefix,'UTF-8') <= 240 && ($type==='booking' || self::bookingRequest($prefix)),
            'support'=>$type==='support',
        ];
    }

    // Most turns after handoff have no pre-handoff Sol forecast. Accept only
    // direct decisions, never a click, a hypothetical price or a quoted offer.
    private static function bookingRequest(string $text): bool
    {
        if (self::datedDecision($text)) return true;
        return preg_match('~\A\s*(?:(?:да|хорошо|мы|я|тогда)[,\s]+){0,2}(?:
            (?:готов[аы]?|хочу|хотим|давайте)\s+(?:за)?бронировать
            |(?:давайте\s+)?(?:за)?бронируем|(?:за)?бронируйте|забронируй(?:те)?
            |готов[аы]?\s+(?:оплатить|внести\s+предоплату)
            |(?:давайте\s+)?оформ(?:ляем|ляйте|лять)(?=\s+(?:этот\s+)?тур\b)
        )(?:\s+(?:(?:этот|первый|второй|третий)\s+)?(?:тур|вариант|отель))?
        (?:[,\s]+пожалуйста)?(?:[.!…,]\s*(?:как\s+(?:оплатить|внести\s+предоплату)|куда\s+платить)\s*\?)?
        [.!…\s]*\z~iuxD',$text) === 1;
    }

    /** A dated commitment must be a complete first-person sentence.
     * Other clauses may describe the trip, but must not qualify the decision. */
    private static function datedDecision(string $text,?string &$when=null): bool
    {
        $text=trim(preg_replace('~\s+~u',' ',$text) ?? '');
        if (preg_match('~[«»"“”„>?？:]|https?|(?:^| )/|\b(?:не|нет|если|но|пока|может|возможно|наверное|подума\pL*'
            .'|передумал\pL*|отмен\pL*|вместо|вчера|хотел\pL*|раньше|уже|сам[аи]?|у других|сказал\pL*'
            .'|написал\pL*|говор\pL*|ответил\pL*|пиш\pL*|при условии|пришлось|бы)\b~iu',$text)) return false;
        if (!preg_match('~(?:^|[.!] +)(сегодня|завтра|в (?:понедельник|среду|четверг|пятницу|субботу|воскресенье)'
            .'|во вторник) (?:я |мы )?(?:забронирую|забронируем|(?:хочу|хотим) забронировать)'
            .'(?: (?:этот )?(?:тур|вариант|отель))?(?:[.!]|$)~iuD',$text,$match)) return false;
        $when=mb_strtolower($match[1],'UTF-8');
        return true;
    }

    /** Relative to the customer's recorded text, never to the refresh or attachment. */
    private static function decisionDay(string $when,int $at): int
    {
        $day=(new DateTimeImmutable('@'.$at))->setTimezone(new DateTimeZone('Europe/Moscow'))->setTime(0,0);
        $weekday=['в понедельник'=>1,'во вторник'=>2,'в среду'=>3,'в четверг'=>4,
            'в пятницу'=>5,'в субботу'=>6,'в воскресенье'=>7];
        $offset=match ($when) {
            'сегодня'=>0,'завтра'=>1,
            default=>($weekday[$when]+7-(int)$day->format('N'))%7,
        };
        return $day->modify("+$offset days")->getTimestamp();
    }

    /** Delayed greeting after a burst. Require the exact queue boundary and at most
     *  120 uninterrupted customer messages, as in ManagerGhostHandoff::input(). */
    private static function verifyBursts(PDO $pdo, array $allowed, array $bursts, array &$signals): void
    {
        $ids = self::slots($bursts);
        $customer = ManagerPreparationEligibility::customerSql('m', $pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        $q = $pdo->prepare("SELECT a.id,a.conversation_id,a.channel,
                (SELECT e.payload_json FROM conversation_events e WHERE e.conversation_id=a.conversation_id
                    AND e.event_type IN ('waiting_manager','ai_resumed','conversation_closed','conversation_reopened')
                    ORDER BY e.id DESC LIMIT 1) boundary_json,
                (SELECT m.id FROM messages m WHERE m.conversation_id=a.conversation_id AND m.id>=a.id
                    AND (m.channel<>a.channel OR NOT ($customer)) ORDER BY m.id LIMIT 1) interrupted,
                (SELECT m.id FROM messages m WHERE m.conversation_id=a.conversation_id AND m.id>=a.id
                    ORDER BY m.id LIMIT 1 OFFSET 120) overflow_id
            FROM messages a WHERE a.id IN ($ids) AND a.conversation_id IN ($ids)");
        $q->execute([...array_values($bursts), ...array_keys($bursts)]);
        while ($row = $q->fetch(PDO::FETCH_ASSOC)) {
            $cid = (int)$row['conversation_id'];
            $tail = (int)$allowed[$cid]['latest_message_id'];
            if ((int)$row['id'] === ($bursts[$cid] ?? null) && $row['channel'] === $allowed[$cid]['channel']
                && (int)$row['interrupted'] === $tail && ($row['overflow_id'] === null || (int)$row['overflow_id'] >= $tail)
                && ManagerGhostHandoff::dispatched($row['boundary_json'], (int)$row['id'])) unset($bursts[$cid]);
        }
        $signals = array_diff_key($signals, $bursts);
    }

    private static function assessments(PDO $pdo, array &$signals): void
    {
        $ids = self::slots($signals);
        $q = $pdo->prepare("SELECT s.input_message_id,s.conversation_id,s.recorded_at_unix,s.version,s.purchase_30d_pct,
                s.priority,s.reason_code
            FROM sol_dialogue_assessments s
            JOIN messages m ON m.id=s.input_message_id AND m.conversation_id=s.conversation_id
            WHERE s.input_message_id IN ($ids)");
        $q->execute(array_column($signals, 'input_id'));
        $now = time();
        while ($row = $q->fetch(PDO::FETCH_ASSOC)) {
            $cid = (int)$row['conversation_id'];
            $source = $signals[$cid] ?? null;
            if (!$source || $source['input_id'] !== (int)$row['input_message_id']) continue;
            $signals[$cid]['sol'] = self::currentAssessment($row,$source['input_at'],$now);
        }
    }

    public static function currentAssessment(array $row, ?int $at, int $now): ?array
    {
        if ($at === null || (string)$row['version'] !== (string)SolAssessment::VERSION) return null;
        foreach (['recorded_at_unix','purchase_30d_pct'] as $field) {
            if ((string)(int)$row[$field] !== (string)$row[$field]) return null;
            $row[$field] = (int)$row[$field];
        }
        if ($row['recorded_at_unix'] < $at || $row['recorded_at_unix'] > $now || !SolAssessment::valid($row)) return null;
        return array_intersect_key($row, array_flip(['priority','purchase_30d_pct','reason_code']));
    }

    /** A direct buying decision may still have a separate urgent service signal. */
    public static function blocksDeferral(?array $sol): bool
    {
        return $sol && $sol['reason_code'] !== 'booking'
            && ($sol['priority'] === 'high' || in_array($sol['reason_code'], ['urgent','support'], true));
    }

    /** Owner only. Filter policy and exact waiting takes before fetching any proposal or customer text. */
    private static function receipts(PDO $pdo, int $actor, array $allowed, array &$signals): void
    {
        $jobs = [];
        foreach ($signals as $cid=>$signal) {
            if ((int)$allowed[$cid]['manager_id'] === $actor) {
                $jobs[$cid] = ManagerPreparedReplyService::automaticJobId($cid, $signal['input_id']);
            }
        }
        if (!$jobs) return;
        $ids = self::slots($jobs);
        $open = Manager3ReadAccess::openPredicate($pdo);
        $events = ManagerPreparedReplyService::TAKE_EVENTS_SQL;
        $q = $pdo->prepare("SELECT j.job_id,j.conversation_id,j.manager_id,j.preparation_policy_revision,
                e.event_type,e.actor_id,SUBSTR(e.payload_json,1,16385) payload_json
            FROM manager_prepared_replies j JOIN conversations c ON c.id=j.conversation_id
            LEFT JOIN conversation_events e ON j.manager_id=0 AND e.id=(
                SELECT x.id FROM conversation_events x WHERE x.conversation_id=c.id
                    AND x.event_type IN ($events) ORDER BY x.id DESC LIMIT 1)
            WHERE j.job_id IN ($ids) AND c.manager_id=? AND j.manager_id IN (0,?) AND $open
                AND j.project_key='anytour' AND j.status='ready' AND j.purpose='background'");
        $q->execute([...array_values($jobs),$actor,$actor]);
        $receipts = $q->fetchAll(PDO::FETCH_ASSOC);
        if (!$receipts) return;
        $q = $pdo->prepare("SELECT (SELECT state_json FROM manager_personal_workspace_states WHERE manager_id=?) personal,
            (SELECT rule_json FROM manager_preparation_queue_policies WHERE project_key='anytour') queue_rule");
        $q->execute([$actor]);
        $rules = $q->fetch(PDO::FETCH_ASSOC);
        $personal = ManagerPreparationPolicy::personalPolicy($rules['personal']);
        $queue = $rules['queue_rule'] === null ? null : json_decode($rules['queue_rule'],true,32,JSON_THROW_ON_ERROR);
        $eligible = [];
        foreach ($receipts as $row) {
            $cid = (int)$row['conversation_id'];
            if (($jobs[$cid] ?? null) !== $row['job_id']) continue;
            $policy = ManagerPreparationPolicy::resolve($personal,$actor,$cid,'anytour');
            if (!$policy['allowed']) continue;
            if ((int)$row['manager_id'] === 0) {
                if (($rules['queue_rule'] !== null && !is_array($queue))
                    || !ManagerPreparedReplyService::matchesTakeReceipt($row,$actor,$row['job_id'])) continue;
                $policy = ManagerPreparationPolicy::resolve($queue,0,$cid,'anytour');
            }
            if ($policy['allowed'] && $policy['binding'] === $row['preparation_policy_revision']) $eligible[$cid] = $row;
        }
        if (!$eligible) return;
        $ids = self::slots($eligible);
        $q = $pdo->prepare("SELECT j.job_id,j.conversation_id,j.manager_id,j.preparation_policy_revision,j.project_key,
                j.context_revision,j.instruction_revision,j.latest_message_id,j.status,j.purpose,j.requested_by_manager_id,
                j.viewer_access_revision,j.proposal_json,j.proposal_sha256,j.ghost_id,j.created_at,j.prepared_at,j.expires_at,
                j.customer_input_revision,m.id,m.text,m.created_at input_created_at,m.channel,m.metadata_json,
                (SELECT l.id FROM messages l WHERE l.conversation_id=c.id ORDER BY l.id DESC LIMIT 1) tail
            FROM manager_prepared_replies j JOIN conversations c ON c.id=j.conversation_id
            JOIN messages m ON m.conversation_id=c.id AND m.id IN ($ids)
            WHERE j.job_id IN ($ids) AND c.manager_id=? AND j.manager_id IN (0,?) AND $open
                AND COALESCE(LENGTH(m.text),0)<=65536 AND COALESCE(LENGTH(m.metadata_json),0)<=65536");
        $q->execute([...array_column(array_intersect_key($signals,$eligible),'input_id'), ...array_column($eligible,'job_id'),$actor,$actor]);
        while ($row = $q->fetch(PDO::FETCH_ASSOC)) {
            $cid = (int)$row['conversation_id'];
            $header = $eligible[$cid] ?? null;
            if (!$header || $row['job_id'] !== $header['job_id'] || $row['manager_id'] !== $header['manager_id']
                || $row['preparation_policy_revision'] !== $header['preparation_policy_revision']
                || (int)$row['tail'] !== (int)$allowed[$cid]['latest_message_id'] || (int)$row['id'] !== $signals[$cid]['input_id']
                || !in_array((int)$row['latest_message_id'], [(int)$row['id'], (int)$row['tail']], true)
                || $row['customer_input_revision'] !== ManagerPreparationEligibility::inputRevision(
                    ['created_at'=>$row['input_created_at']] + $row)) continue;
            $action = ManagerPreparedReplyService::ghostReceiptAction($row);
            $signals[$cid]['next_action'] = $action;
            $signals[$cid]['ghost_ready'] = $action !== null && $action !== 'no_contact';
        }
    }
}
