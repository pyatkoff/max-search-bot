<?php
declare(strict_types=1);

require_once __DIR__.'/Manager3DialogueActivity.php';
require_once __DIR__.'/Manager3IdeaObligations.php';

/** Last-resort CRM evidence. No message content, saved estimates, delivery
 * inference, inferred trip, contact permission or new card from these facts. */
final class Manager3LeadActivity
{
    public static function refine(PDO $pdo,array $current,array $inputs,array $values,int $now,array $checks=[],?array &$unsupported=null): array
    {
        if (!$current || count($current)>200 || $pdo->inTransaction()) return [];
        $allowed=[];
        foreach ($current as $id=>$item) {
            if ($unsupported!==null && isset($values[$id])) $unsupported[$id]=!empty($item['restart']) ? 'general_restart' : 'general_signal';
            $value=$values[$id]??null;
            if (!$value || $value['source']!=='baseline' || !empty($value['contextual'])
                || array_diff_key($value,Manager3IdeaValue::general()+array_fill_keys([
                    'aged','offer_status','offer_gap','sent_fit','before_fit','before_sent_fit','offer_evidence','offer_reason',
                    'offer_date_changed','fit','historical_fit'],true))
                || $item['excluded'] || !empty($checks[$id]['excluded']) || ($item['context']['interest'] ?? null)==='decline'
                || (string)$item['inbound_id']!==(string)$item['input_id']
                || ($item['latest_message_id'] && $item['last_channel']!==$item['channel'])
                || $item['input_at']>$now || (!empty($item['restart']) && $item['channel']!=='telegram')) continue;
            if (!empty($item['restart'])) $item['control_only']=$item['envelope_only']=true;
            if (array_key_exists($id,$inputs)) {
                $input=$inputs[$id];
                if (is_array($input) && Manager3DialogueActivity::interruptedControl($item,$input,$now)) {
                    $item['control_only']=$item['envelope_only']=true;
                    $allowed[$id]=$item;
                    continue;
                }
                // Binding and restrictions matter. Private queue fields and
                // optional comparison diagnostics never enter the estimate.
                if (!is_array($input) || !$input || !$item['input_id'] || isset($input['idea_preview'])
                    || !empty($input['restricted']) || !empty($input['support']) || ($input['evidence']['interest']??'')==='decline'
                    || ($input['sol']['reason_code']??'')==='support' || ($input['next_action']??'')==='no_contact'
                    || !isset($input['input_id']) && !isset($input['evidence']['id'])) continue;
                // Older standalone evidence may precede the latest navigation.
                // Discard the hint completely. Only the current CRM envelope
                // can be evaluated, never the older turn, price, or stage.
                if (array_keys($input)===['evidence'] && is_int($input['evidence']['id']??null)
                    && $input['evidence']['id']>0 && $input['evidence']['id']<(int)$item['input_id']
                    && is_int($input['evidence']['at']??null) && $input['evidence']['at']>0
                    && $input['evidence']['at']<=($item['input_at']??$now)) {
                    $item['envelope_only']=true;
                    $input=[];
                }
                foreach ([$input['input_id']??null,$input['evidence']['id']??null] as $mid) {
                    if ($mid!==null && $mid!==(int)$item['input_id']) continue 2;
                }
                foreach ([$input['input_at']??null,$input['evidence']['at']??null] as $at) {
                    if ($at!==null && ($item['input_at']===null || $at!==(int)$item['input_at'])) continue 2;
                }
            }
            if ($unsupported!==null) $unsupported[$id]='general_source';
            $allowed[$id]=$item;
        }
        if (!$allowed) return [];
        $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
        // Require independent authorisation, even if the message journal
        // is incomplete. A marker never grants access to message content.
        $markers=[];
        Manager3DialogueActivity::scopes($pdo,$allowed,$mysql,$now,$markers,true,false,$unsupported);
        $allowed=array_intersect_key($allowed,$markers);
        // A restart is a hard boundary. Only its own independently
        // authenticated age can be used, never a previous CRM stage.
        $out=[];
        foreach ($allowed as $id=>$item) {
            if (empty($item['restart']) || empty($checks[$id]['control'])) continue;
            $value=self::controlValue($item,$checks[$id],$values[$id]);
            if ($value) $out[$id]=$value;
            unset($allowed[$id]);
        }
        if (!$allowed) return $out;
        if ($unsupported!==null) foreach ($allowed as $id=>$item) $unsupported[$id]='general_event';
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
        $reason=$field('reason');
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
                CASE WHEN e.event_type='ai_resumed' THEN $reason END AS resume_reason,
                CASE WHEN e.event_type='ai_resumed' THEN JSON_EXTRACT($payload,'$._recorded_clock') END AS resume_clock,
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
                $resumeAt=$r['resume_clock']===null ? null
                    : ConversationRecordClock::read('{"_recorded_clock":'.$r['resume_clock'].'}');
                $boundary[$id]=['id'=>$r['event_id'],'type'=>$type,'day'=>$r['created_at'],
                    'resumed'=>$r['event_type']==='ai_resumed' && $r['actor_type']==='customer' && $r['actor_id']===null
                        && in_array($r['resume_reason'],['handoff_cancelled','customer_cancelled_handoff'],true)
                        && ($r['resume_clock']===null || ($resumeAt && $resumeAt<=$item['input_at'])),
                    'start'=>$r['event_type']==='bot_started' && $r['actor_type']==='system' && $r['actor_id']===null];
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
        foreach (array_diff_key($facts+$entries,$blocked) as $id=>$fact) {
            if (!empty($allowed[$id]['envelope_only'])) continue;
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
            $afterStart=false;
            if (!empty($boundary[$id]['start']) && $check) {
                $customerDay=isset($check['at'])
                    ? (new DateTimeImmutable('@'.$check['at']))->setTimezone($today->getTimezone())->format('Y-m-d')
                    : ($check['local_date']??null);
                $started=Manager3IdeaObligations::calendarDay($boundary[$id]['day']);
                // Bare dates can straddle UTC midnight. A same-day start
                // cannot authenticate a message from an earlier session.
                $afterStart=$customerDay && $started && $customerDay>(new DateTimeImmutable($started,$today->getTimezone()))
                    ->modify('+1 day')->format('Y-m-d');
            }
            if ((!isset($boundary[$id]) || $afterStart) && ($check['input_id'] ?? null)===(int)$allowed[$id]['input_id']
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
        try {
            $out+=self::recency($pdo,array_diff_key($allowed,$out,$blocked),$values,$boundary,$today,$now,$mysql,$unsupported,$checks);
        } catch (PDOException $unavailable) {
            // Missing archive fields leave all existing estimates intact.
        }
        return $out;
    }

    private static function controlValue(array $item,array $check,array $value): ?array
    {
        $weight=$check['control'] ?? null;
        if (!is_float($weight) || !is_finite($weight) || $weight<=0 || $weight>0.005
            || ($check['input_id'] ?? null)!==(int)$item['input_id'] || !array_key_exists('at',$check)
            || (string)$check['at']!==(string)$item['input_at']
            || $item['channel']!==(!empty($item['restart']) ? 'telegram' : 'max')) return null;
        $p=Manager3IdeaValue::general()['probability']*$weight;
        if ($p>=$value['probability']) return null;
        return ['probability'=>$p,'value_rub'=>(int)round($value['base_rub']*$p),
            'contextual'=>true,'behavioural'=>true,'history_only'=>true,'refinement'=>'entry']+$value;
    }

    /** When a journal is incomplete, a received command can only
     * lower the prior. No text, CRM stage or earlier turn is reused. */
    private static function envelopeControl(array $item,array $row,array $meta,?int $at,int $days,int $now): array
    {
        $launch=!empty($item['restart']);
        $source=$meta['source_key']??null;
        if (!$row['received'] || ($row['sender_type']==='manager' && $item['status']!=='manager')
            || !is_string($source) || trim($source)==='' || strlen($source)>128
            || !empty($meta['linked_message']) || !empty($meta['attachments'])
            || !in_array($meta['type']??'message',$launch ? ['message','start'] : ['callback'],true)) return [];
        $tail=json_decode($row['tail_meta']??'',true,32);
        if (!is_array($tail) || !empty($tail['is_bot']) || ($tail['project_key']??'anytour')!=='anytour'
            || !empty($tail['is_hidden']) || !empty($tail['is_deleted']) || !empty($tail['is_spam'])
            || !empty($tail['forwarded']) || !empty($tail['is_forwarded']) || !empty($tail['forward_origin'])
            || !empty($tail['linked_message']) || isset($tail['edited_at'])) return [];
        if (array_key_exists('_recorded_clock',$tail)) {
            $last=ConversationRecordClock::read($row['tail_meta']);
            if (!$last || $last>$now || $last<$at) return [];
        }
        $mid=(int)$item['input_id'];
        if (array_key_exists('_manager_reply_boundary',$tail)) {
            $proof=$tail['_manager_reply_boundary'];
            if ($row['sender_type']!=='manager' || ($proof['version']??null)!==1 || count($proof)!==3
                || !in_array($proof['customer_message_id']??null,[0,$mid],true)
                || !is_int($proof['request_event_id']??null) || $proof['request_event_id']<0) return [];
        }
        $age=$at===null ? max(0,$days-1) : max($days-1,($now-$at)/86400);
        return ['input_id'=>$mid,'at'=>$at,'control'=>($launch ? 0.0005 : 0.000325)/(1+$age/14)];
    }

    /**
     * An incomplete import can have no usable CRM event. Recheck the
     * envelope of the last customer action and the current conversation
     * independently. Never read a body, a price, or infer a receipt here.
     * A manager action may increase the discount but cannot reset the age.
     */
    private static function recency(PDO $pdo,array $cases,array $values,array $boundary,DateTimeImmutable $today,
        int $now,bool $mysql,?array &$unsupported,array $checks): array
    {
        if ($unsupported!==null) foreach ($cases as $id=>$item) $unsupported[$id]='general_link';
        $cases=array_filter($cases,static fn($r)=>!empty($r['input_id']) && !empty($r['latest_message_id']));
        if (!$cases) return [];
        $slots=implode(',',array_fill(0,count($cases),'?'));
        $open=Manager3ReadAccess::openPredicate($pdo);
        $idx=$mysql ? ' FORCE INDEX (idx_messages_conversation)' : '';
        $events=$mysql ? ' FORCE INDEX (idx_conversation_events_conversation)' : '';
        $verified=static fn(string $a)=>"($a.source_id IS NULL OR ($a.source_status='present'
            AND HEX($a.platform)=HEX(c.channel) AND HEX($a.customer_key)=HEX(CAST(c.customer_id AS CHAR))
            AND HEX($a.conversation_id)=HEX(CAST(c.id AS CHAR))))";
        $peerSource=$verified('x');
        $tailSource=$verified('y');
        $sql="SELECT c.id,c.channel,c.customer_id,c.customer_channel_id,c.status,c.manager_id,c.source_id,
                c.started_at,c.last_message_at,i.id input_id,i.created_at action_date,t.id latest_message_id,
                t.created_at tail_date,t.sender_type,TRIM(i.external_message_id)<>'' received,
                CASE WHEN t.metadata_json IS NULL THEN '{}' WHEN LENGTH(t.metadata_json)<=8192 THEN t.metadata_json END tail_meta,
                CASE WHEN i.metadata_json IS NULL THEN '{}' WHEN LENGTH(i.metadata_json)<=8192 THEN i.metadata_json END AS meta,
                (SELECT MAX(e.id) FROM conversation_events e$events WHERE e.conversation_id=c.id AND e.event_type IN
                    ('ai_resumed','bot_started','manager_reassigned','manager_selection_referral','manager_released',
                     'conversation_closed','conversation_reopened','tour_booking_record')) last_boundary
            FROM conversations c
            JOIN customer_channels cc ON cc.id=c.customer_channel_id AND cc.customer_id=c.customer_id
                AND HEX(cc.project_key)=HEX(c.project_key) AND HEX(cc.channel)=HEX(c.channel)
                AND HEX(cc.external_chat_id)=HEX(c.external_chat_id) AND TRIM(c.external_chat_id)<>''
            JOIN messages i ON i.id=(SELECT m.id FROM messages m$idx WHERE m.conversation_id=c.id
                AND m.direction='inbound' ORDER BY m.id DESC LIMIT 1)
            JOIN messages t ON t.id=(SELECT m.id FROM messages m$idx WHERE m.conversation_id=c.id
                ORDER BY m.id DESC LIMIT 1)
            LEFT JOIN modeled_conversion_profile_sources x ON x.project_key='anytour' AND x.source_kind='message' AND x.source_id=i.id
            LEFT JOIN modeled_conversion_profile_sources y ON y.project_key='anytour' AND y.source_kind='message' AND y.source_id=t.id
            WHERE c.id IN ($slots) AND $open AND (c.lead_outcome IS NULL OR c.lead_outcome='open')
                AND i.sender_type='customer' AND i.channel=c.channel AND t.channel=c.channel
                AND HEX(i.sender_id)=HEX(cc.external_user_id) AND TRIM(cc.external_user_id)<>''
                AND (t.id=i.id OR (t.direction='outbound' AND (
                    (t.sender_type='manager' AND c.manager_id>0 AND HEX(t.sender_id)=HEX(CAST(c.manager_id AS CHAR)))
                    OR (t.sender_type IN ('system','ai','bot') AND t.sender_id IS NULL))))
                AND $peerSource AND $tailSource";
        $q=$pdo->prepare($sql);
        $q->execute(array_keys($cases));
        $out=[];
        while ($r=$q->fetch(PDO::FETCH_ASSOC)) {
            $id=(int)$r['id'];
            $item=$cases[$id];
            foreach (['channel','customer_id','customer_channel_id','status','manager_id','source_id','input_id','latest_message_id'] as $k) {
                if ((string)$item[$k] !== (string)$r[$k]) continue 2;
            }
            $transition=$boundary[$id]??null;
            if ((int)$r['last_boundary']!==(int)($transition['id']??0)) continue;
            $meta=json_decode($r['meta']??'',true,32);
            if (!is_array($meta) || ($meta['project_key']??'anytour')!=='anytour'
                || !empty($meta['is_deleted']) || !empty($meta['is_hidden']) || !empty($meta['is_bot'])
                || !empty($meta['is_spam']) || isset($meta['edited_at']) || !empty($meta['forwarded'])
                || !empty($meta['is_forwarded']) || !empty($meta['forward_origin'])
                || !in_array($meta['type']??'message',['message','callback','contact','start','bot_started'],true)) continue;
            if ($unsupported!==null) $unsupported[$id]='general_date';
            $at=ConversationRecordClock::read($r['meta']);
            if ((array_key_exists('_recorded_clock',$meta) && $at===null) || $at>$now
                || (string)$at!==(string)$item['input_at']) continue;
            $first=Manager3IdeaObligations::calendarDay($r['started_at']);
            $last=Manager3IdeaObligations::calendarDay($r['last_message_at']);
            $tail=Manager3IdeaObligations::calendarDay($r['tail_date']);
            $day=Manager3IdeaObligations::calendarDay($r['action_date']);
            if (!$day || !$tail || !$first || !$last || $first<'2000-01-01' || $day<$first || $day>$tail
                || $last!==$tail || $last>$today->format('Y-m-d')) continue;
            if ($unsupported!==null) $unsupported[$id]='general_boundary';
            $date=new DateTimeImmutable($day,$today->getTimezone());
            if ($at!==null) {
                $recorded=(new DateTimeImmutable('@'.$at))->setTimezone($today->getTimezone())->setTime(0,0);
                if ($recorded->modify('+1 day')->format('Y-m-d')<$first) continue;
                if ($recorded<$date) $date=$recorded;
            }
            $start=Manager3IdeaObligations::calendarDay($transition['day'] ?? null);
            if (!empty($item['control_only']) || ($transition && (!$transition['start']
                || $date->modify('-1 day')->format('Y-m-d')<=$start))) {
                // A same-day launch cannot date a previous enquiry. The
                // control itself may date navigation. A verified transfer
                // changes ownership without resetting the customer's age.
                $action=$checks[$id] ?? [];
                $resumed=$item['channel']==='max' && !empty($transition['resumed']);
                $sameSession=!$transition || $transition['type']==='admin_reassign'
                    || (($transition['start'] || $resumed) && $start && $date->format('Y-m-d')>=$start && $day>=$start);
                if ($sameSession && !$action && ($resumed || !empty($item['control_only']))) {
                    $action=self::envelopeControl($item,$r,$meta,$at,$today->diff($date)->days,$now);
                }
                if ($sameSession && ($value=self::controlValue($item,$action,$values[$id]))) $out[$id]=$value;
                continue;
            }
            if ($unsupported!==null) $unsupported[$id]='general_signal';
            // Archive dates are not UTC instants. Leave a one-day margin
            // and never promote recency to buying intent or a reminder.
            $age=max(0,$date->diff($today)->days-1);
            $lastInput=(int)$r['input_id']===(int)$r['latest_message_id'];
            $factor=$lastInput ? 0.020 : ($r['sender_type']==='manager' ? 0.012 : 0.008);
            if (!empty($item['receipt_failed'])) $factor=min($factor,0.008);
            $v=$values[$id];
            $p=Manager3IdeaValue::general()['probability']*$factor/(1+$age/14);
            if ($p>=$v['probability']) continue;
            $out[$id]=['probability'=>$p,'value_rub'=>(int)round($v['base_rub']*$p),
                'contextual'=>true,'behavioural'=>true,'history_only'=>true,'refinement'=>'recency']+$v;
        }
        return $out;
    }
}
