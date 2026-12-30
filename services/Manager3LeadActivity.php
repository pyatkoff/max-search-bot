<?php
declare(strict_types=1);

require_once __DIR__.'/Manager3DialogueActivity.php';
require_once __DIR__.'/Manager3IdeaObligations.php';

/** Last-resort CRM evidence. No message content, saved estimates, delivery
 * inference, inferred trip, contact permission or new card from these facts. */
final class Manager3LeadActivity
{
    public static function refine(PDO $pdo,array $current,array $inputs,array $values,int $now,array $checks=[]): array
    {
        if (!$current || count($current)>200 || $pdo->inTransaction()) return [];
        $allowed=[];
        foreach ($current as $id=>$item) {
            $value=$values[$id]??null;
            if (!$value || $value['source']!=='baseline' || !empty($value['contextual'])
                || array_diff_key($value,Manager3IdeaValue::general()+array_fill_keys([
                    'aged','offer_status','offer_gap','sent_fit','before_fit','before_sent_fit','offer_evidence','offer_reason',
                    'offer_date_changed','fit','historical_fit'],true))
                || $item['excluded'] || !empty($checks[$id]['excluded']) || ($item['context']['interest'] ?? null)==='decline'
                || (string)$item['inbound_id']!==(string)$item['input_id']
                || ($item['latest_message_id'] && $item['last_channel']!==$item['channel'])
                || $item['input_at']>$now || !empty($item['restart'])) continue;
            if (array_key_exists($id,$inputs)) {
                $input=$inputs[$id];
                // Binding and restrictions matter. Private queue fields and
                // optional comparison diagnostics never enter the estimate.
                if (!is_array($input) || !$input || !$item['input_id'] || isset($input['idea_preview'])
                    || !empty($input['restricted']) || !empty($input['support']) || ($input['evidence']['interest']??'')==='decline'
                    || ($input['sol']['reason_code']??'')==='support' || ($input['next_action']??'')==='no_contact'
                    || !isset($input['input_id']) && !isset($input['evidence']['id'])) continue;
                foreach ([$input['input_id']??null,$input['evidence']['id']??null] as $mid) {
                    if ($mid!==null && $mid!==(int)$item['input_id']) continue 2;
                }
                foreach ([$input['input_at']??null,$input['evidence']['at']??null] as $at) {
                    if ($at!==null && ($item['input_at']===null || $at!==(int)$item['input_at'])) continue 2;
                }
            }
            $allowed[$id]=$item;
        }
        if (!$allowed) return [];
        $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
        // Require independent authorisation, even if the message journal
        // is incomplete. A marker never grants access to message content.
        $markers=[];
        Manager3DialogueActivity::scopes($pdo,$allowed,$mysql,$now,$markers,true);
        $allowed=array_intersect_key($allowed,$markers);
        if (!$allowed) return [];
        $marks=implode(',',array_fill(0,count($allowed),'?'));
        $open=Manager3ReadAccess::openPredicate($pdo);
        $index=$mysql ? ' FORCE INDEX (idx_conversation_events_conversation)' : '';
        $messages=$mysql ? ' FORCE INDEX (idx_messages_conversation)' : '';
        $frontier="(SELECT m.id FROM messages m$messages WHERE m.conversation_id=c.id ORDER BY m.id DESC LIMIT 1)";
        // Event payloads can contain private information. Read just the
        // routing fields and whether a native entry source was recorded.
        $payload="CASE WHEN e.payload_json IS NULL THEN '{}' WHEN LENGTH(e.payload_json)<=8192
            AND JSON_VALID(e.payload_json) THEN e.payload_json END";
        $field=static function(string $name) use($mysql,$payload):string {
            $value="JSON_EXTRACT($payload,'$.$name')";
            return $mysql ? "JSON_UNQUOTE($value)" : $value;
        };
        $source=$field('source_key');
        $sourceIsText=$mysql ? "JSON_TYPE(JSON_EXTRACT($payload,'$.source_key'))='STRING'"
            : "JSON_TYPE($payload,'$.source_key')='text'";
        $project=$field('project_key');
        $channel=$field('channel');
        $to=$field('to_manager_id');
        $referral=$field('manager_id');
        $q=$pdo->prepare("SELECT c.id,c.channel,c.customer_id,c.customer_channel_id,c.status,c.manager_id,c.source_id,
                COALESCE(c.lead_stage_key,'new') stage,
                $frontier frontier,
                e.id event_id,e.event_type,e.actor_type,e.actor_id,e.created_at,
                $project AS event_project,$channel AS event_channel,
                CASE WHEN e.event_type='bot_started' THEN ($sourceIsText AND LENGTH(TRIM($source)) BETWEEN 1 AND 128) END AS sourced,
                CASE WHEN e.event_type='manager_reassigned' THEN $to
                    WHEN e.event_type='manager_selection_referral' THEN $referral END AS target,
                x.source_status,x.platform,x.customer_key,x.conversation_id AS scope_id
            FROM conversations c JOIN conversation_events e$index ON e.conversation_id=c.id
            LEFT JOIN modeled_conversion_profile_sources x ON x.project_key='anytour' AND x.source_kind='event' AND x.source_id=e.id
            WHERE c.id IN ($marks) AND $open AND (c.lead_outcome IS NULL OR c.lead_outcome='open')
                AND e.event_type IN ('waiting_manager','manager_taken','ai_resumed','bot_started',
                    'manager_reassigned','manager_selection_referral','manager_released','manager_message','manager_message_failed',
                    'conversation_closed','conversation_reopened','tour_booking_record')
            ORDER BY c.id,e.id");
        $q->execute(array_keys($allowed));
        $today=(new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone('Europe/Moscow'))->setTime(0,0);
        $todayKey=$today->format('Y-m-d');
        $facts=$entries=$blocked=$boundary=[];
        while ($r=$q->fetch(PDO::FETCH_ASSOC)) {
            $id=(int)$r['id'];
            $item=$allowed[$id];
            if (isset($blocked[$id])) continue;
            foreach (['channel','customer_id','customer_channel_id','status','manager_id','source_id','stage'] as $key) {
                // A failed receipt clears the in-memory sales stage. It
                // cannot restore that stage through an independent event.
                if ($key==='stage' && !empty($item['receipt_failed'])) continue;
                if ((string)$item[$key] !== (string)$r[$key]) continue 2;
            }
            if ((int)$r['frontier']!==(int)$item['latest_message_id']) continue;
            if ($r['event_type']==='tour_booking_record'
                || ($r['source_status']!==null && ($r['source_status']!=='present' || $r['platform']!==$item['channel']
                    || (string)$r['customer_key']!==(string)$item['customer_id'] || (string)$r['scope_id']!==(string)$id))
                || ($r['event_project']!==null && $r['event_project']!=='anytour')
                || ($r['event_channel']!==null && $r['event_channel']!==$item['channel'])) {
                $blocked[$id]=true;
                continue;
            }
            $day=Manager3IdeaObligations::calendarDay($r['created_at']);
            if (!$day || $day<'2000-01-01' || $day>$todayKey) {
                // A future pickup cannot strengthen a valid earlier handoff.
                // Discard the chain if its current boundary is uncertain.
                if (!in_array($r['event_type'],['manager_taken','manager_message','manager_message_failed'],true)) $blocked[$id]=true;
                continue;
            }
            $owned=$r['actor_type']==='manager' && $r['manager_id'] && (string)$r['actor_id']===(string)$r['manager_id'];
            if ($r['event_type']==='waiting_manager' && $r['actor_type']==='customer' && $r['actor_id']===null) {
                $facts[$id]=['requests'=>1+($facts[$id]['requests']??0),'taken'=>false,'day'=>$r['created_at']];
            } elseif ($r['event_type']==='manager_taken' && $r['actor_type']==='manager' && $r['manager_id']
                && ($owned || ($r['actor_id']===null && !empty($facts[$id]['requests'])))) {
                $facts[$id]??=['requests'=>0,'day'=>$r['created_at']];
                $facts[$id]['taken']=true;
            } elseif (in_array($r['event_type'],['manager_message','manager_message_failed'],true)) {
                // Success and failure both describe work by this owner.
                // Neither proves delivery or restarts a customer clock.
                if (!$owned) continue;
                $failed=$r['event_type']==='manager_message_failed';
                if ($failed && !isset($r['event_project'],$r['event_channel'])) continue;
                $facts[$id]??=['requests'=>0,'taken'=>false,'day'=>$r['created_at']];
                $key=$failed || !empty($item['receipt_failed']) ? 'attempts' : 'contacts';
                $facts[$id][$key]=1+($facts[$id][$key]??0);
            } else {
                unset($facts[$id],$entries[$id]);
                // These transitions atomically insert a new assignment.
                // Keep only the routing proof to check against that row.
                $target=$r['manager_id'] && (string)$r['target']===(string)$r['manager_id'];
                $type=match($r['event_type']) {
                    'manager_reassigned'=>$target && $r['actor_type']==='manager'
                        && ctype_digit((string)$r['actor_id']) && (int)$r['actor_id']>0
                        ? 'admin_reassign' : null,
                    'manager_selection_referral'=>$target && $r['actor_type']==='system' && $r['actor_id']===null
                        ? 'selection_referral' : null,
                    'conversation_reopened'=>$owned ? 'reopen' : null,
                    default=>null,
                };
                $boundary[$id]=['id'=>$r['event_id'],'type'=>$type,'day'=>$r['created_at']];
                if ($r['event_type']==='bot_started' && $r['channel']==='max' && $r['actor_type']==='system'
                    && $r['actor_id']===null && $r['sourced']) {
                    $entries[$id]=['requests'=>0,'taken'=>false,'day'=>$r['created_at'],'entry'=>true];
                }
            }
        }
        // Independent assignment history, even if an old transfer did
        // not produce an event. Never infer a response from an assignment.
        $missing=array_diff_key($allowed,$facts,$blocked,array_filter($boundary,static fn($r)=>$r['type']===null));
        if ($missing) {
            $slots=implode(',',array_fill(0,count($missing),'?'));
            try {
                $read=$pdo->prepare("SELECT a.conversation_id,a.manager_id,a.assigned_at,c.customer_id,c.customer_channel_id,
                        c.source_id,c.channel,c.status,COALESCE(c.lead_stage_key,'new') stage,a.assignment_type,
                        $frontier frontier,
                        (SELECT MAX(e.id) FROM conversation_events e$index WHERE e.conversation_id=c.id
                            AND e.event_type IN ('manager_released','manager_reassigned','manager_selection_referral',
                                'bot_started','ai_resumed','conversation_closed','conversation_reopened')) AS transition_id
                    FROM manager_assignments a JOIN conversations c ON c.id=a.conversation_id
                    WHERE a.conversation_id IN ($slots) AND $open AND c.status='manager'
                        AND a.released_at IS NULL AND a.manager_id=c.manager_id
                        AND (c.lead_outcome IS NULL OR c.lead_outcome='open')
                        AND NOT EXISTS (SELECT 1 FROM conversation_events e$index WHERE e.conversation_id=c.id
                            AND e.event_type='tour_booking_record')
                        AND a.assignment_type IN ('manual','selection_referral','admin_reassign','reopen')
                        AND NOT EXISTS (SELECT 1 FROM manager_assignments b WHERE b.conversation_id=a.conversation_id
                            AND b.id<>a.id AND (b.id>a.id OR b.released_at IS NULL))");
                $read->execute(array_keys($missing));
                $assigned=$read->fetchAll(PDO::FETCH_UNIQUE|PDO::FETCH_ASSOC);
                foreach ($assigned as $id=>$row) {
                    $transition=$boundary[$id] ?? null;
                    if ((int)$missing[$id]['latest_message_id']!==(int)$row['frontier']
                        || (int)$row['transition_id']!==(int)($transition['id'] ?? 0)) continue;
                    if ($transition && ($row['assignment_type']!==$transition['type']
                        || Manager3IdeaObligations::calendarDay($row['assigned_at'])!==Manager3IdeaObligations::calendarDay($transition['day']))) continue;
                    foreach (['channel','customer_id','customer_channel_id','status','manager_id','source_id','stage'] as $key) {
                        if ($key==='stage' && !empty($missing[$id]['receipt_failed'])) continue;
                        if ((string)$missing[$id][$key] !== (string)$row[$key]) continue 2;
                    }
                    $facts[$id]=['requests'=>0,'taken'=>false,'day'=>$row['assigned_at'],'assigned'=>true];
                }
            } catch (PDOException $unavailable) {
                // Incomplete assignment storage cannot erase a verified event.
            }
        }
        $out=[];
        foreach (array_diff_key($facts+$entries,$blocked) as $id=>$fact) {
            $day=Manager3IdeaObligations::calendarDay($fact['day']);
            if (!$day || $day<'2000-01-01' || $day>$todayKey) continue;
            // A bare database date gives only a conservative age in days.
            // These are ranking discounts, not calibrated conversion rates.
            $age=max(0,$today->diff(new DateTimeImmutable($day,$today->getTimezone()))->days-1);
            $stage=!isset($boundary[$id]) && empty($allowed[$id]['receipt_failed'])
                && in_array($allowed[$id]['stage'],['selecting','offer_sent','clarifying','follow_up'],true);
            $weight=0.01+min($fact['requests'],3)*0.01+($fact['taken']?0.01:0)+($stage?0.01:0);
            $code=match(true) {
                isset($fact['entry'])=>'entry',
                isset($fact['assigned'])=>'assigned',
                (bool)$fact['requests']=>'history',
                $fact['taken']=>'stage',
                !empty($fact['contacts'])=>'contact',
                default=>'attempt',
            };
            $weight=match($code) {
                'entry'=>0.005,
                'assigned'=>$stage ? 0.008 : 0.005,
                'attempt'=>0.003/min(3,$fact['attempts']),
                'contact'=>0.005+min(3,$fact['contacts'])*0.002,
                default=>$weight,
            };
            $weight/=1+$age/14;
            $check=$checks[$id] ?? [];
            if (!isset($boundary[$id]) && ($check['input_id'] ?? null)===(int)$allowed[$id]['input_id']
                && array_key_exists('at',$check) && (string)$check['at']===(string)$allowed[$id]['input_at']
                && is_float($check['weight'] ?? null) && $check['weight']>0 && $check['weight']<0.20) {
                // Use the customer's own time and interest. The independent
                // CRM anchor cannot raise this weight or freshen the turn.
                $code='inquiry';
                $weight=$check['weight'];
            }
            $value=$values[$id];
            $p=min($value['probability'],Manager3IdeaValue::general()['probability']*$weight);
            if ($p>=$value['probability']) continue;
            $out[$id]=['probability'=>$p,'value_rub'=>(int)round($value['base_rub']*$p),
                'contextual'=>true,'behavioural'=>true,'history_only'=>true,
                'refinement'=>$code]+$value;
        }
        return $out;
    }
}
