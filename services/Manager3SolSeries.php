<?php
declare(strict_types=1);

require_once __DIR__.'/ManagerPreparationEligibility.php';
require_once __DIR__.'/Manager3TurnSignals.php';

/** Read-only projection. A hint is valid only for this exact series, recipient and policy. */
final class Manager3SolSeries
{
    public const REASONS=['support','booking','reply','resolved','unclear'];

    public static function apply(PDO $pdo,array &$rows,int $now): void
    {
        $inputs=[];
        foreach($rows as $id=>$row){
            if($row['needed']&&$row['input_id']>$row['answered'])$inputs[$id]=(int)$row['input_id'];
        }
        if(!$inputs)return;
        try{
            $slots=implode(',',array_fill(0,count($inputs),'?'));
            $q=$pdo->prepare("SELECT conversation_id,input_message_id,revision,reason FROM manager3_sol_turns
                WHERE conversation_id IN ($slots) AND input_message_id IN ($slots) AND reason IS NOT NULL AND reason<>'unclear'");
            $q->execute([...array_keys($inputs),...array_values($inputs)]);
            $cache=[];
            while($hint=$q->fetch(PDO::FETCH_ASSOC)){
                $id=$hint['conversation_id'];
                if(($inputs[$id]??null)===(int)$hint['input_message_id']&&in_array($hint['reason'],self::REASONS,true))
                    $cache[$id][$hint['revision']]=$hint['reason'];
            }
            if(!$cache)return;
            $owners=[];
            foreach($cache as $id=>$_)$owners[$id]=(int)$rows[$id]['manager_id'];
            $bindings=ManagerPreparationPolicy::inboxBindings($pdo,$owners,'anytour',$now);
            foreach(array_chunk($bindings,12,true) as $batch){
                foreach(self::snapshots($pdo,$rows,$batch,$now) as $id=>$snapshot){
                    $reason=$cache[$id][$snapshot['revision']]??null;
                    if($reason===null)continue;
                    $last=$snapshot['series'][$inputs[$id]];
                    $direct=Manager3TurnSignals::classify($last['text']??'',json_decode($last['metadata_json']??'{}',true));
                    // A plain reply or sale cannot suppress a direct emergency on either page.
                    if($direct!=='declined')$rows[$id]['series_reason']=$direct==='support'&&$reason!=='resolved'?'support':$reason;
                }
            }
        }catch(Throwable $ignored){/* Optional migration or unavailable policy. Keep local ranking. */}
    }

    /** Caller supplies authorized conversations, the canonical reply frontier and allowed bindings.
     * Read every pending customer input, including the input that requested the manager.
     * An oversized or ambiguous series gets no hint, never a classification of a clipped suffix. */
    public static function snapshots(PDO $pdo,array $rows,array $bindings,int $now): array
    {
        if(!$bindings)return [];
        $driver=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $binary=$driver==='mysql'?'BINARY':'BLOB';
        $events=$driver==='mysql'?' FORCE INDEX (idx_conversation_events_conversation)':'';
        $index=$driver==='mysql'?' FORCE INDEX (idx_messages_conversation)':'';
        $slots=implode(',',array_fill(0,count($bindings),'?'));
        $q=$pdo->prepare("SELECT c.id,c.customer_id,c.source_id,c.channel,c.manager_id,c.status,
            e.id AS event_id,e.event_type,e.payload_json
            FROM conversations c LEFT JOIN conversation_events e ON e.id=(
                SELECT x.id FROM conversation_events x$events WHERE x.conversation_id=c.id AND
                x.event_type IN ('waiting_manager','ai_resumed','conversation_closed','conversation_reopened')
                ORDER BY x.id DESC LIMIT 1)
            WHERE c.id IN ($slots) AND c.project_key='anytour' AND c.is_test=0 AND c.closed_at IS NULL
            AND c.channel IN ('telegram','max')");
        $q->execute(array_keys($bindings));
        $parts=$params=$contexts=[];
        $customer=ManagerPreparationEligibility::customerSql('m',$driver).' AND '.Manager3TurnSignals::notRestartSql('m');
        while($c=$q->fetch(PDO::FETCH_ASSOC)){
            $id=(int)$c['id'];
            $row=$rows[$id];
            $input=(int)$row['input_id'];
            $answered=(int)$row['answered'];
            if(!$row['needed']||$input<=$answered||$row['status']!==$c['status']||$row['manager_id']!==$c['manager_id']
                ||$c['status']!==($c['manager_id']===null?'waiting_manager':'manager')
                ||$c['event_type']==='conversation_closed')continue;
            $event=json_decode($c['payload_json']??'{}',true);
            if(!is_array($event))continue;
            $anchor=$event['trip_after_message_id']??0;
            if(!is_int($anchor)||$anchor<0||$anchor>$input)continue;
            // An unbound event can separate a previous bot session. Only use
            // inputs provably recorded after it, never a guessed local timestamp.
            $afterEvent=$c['event_id']!==null&&!$anchor?ConversationRecordClock::read($c['payload_json']):0;
            if($afterEvent===null)continue;
            $lower=max($answered,$anchor-1);
            $contexts[$id]=[$c,$bindings[$id],$answered,$input,$anchor,$afterEvent];
            // Fetch sizes and IDs first. A large old attachment cannot fill the
            // driver's buffered result before PHP gets to check the series budget.
            $parts[]="SELECT * FROM (
                SELECT m.conversation_id,m.id,m.channel,LENGTH(CAST(m.text AS $binary)) AS body_size,
                    LENGTH(CAST(m.metadata_json AS $binary)) AS meta_size
                FROM messages m$index WHERE m.conversation_id=? AND m.id>? AND m.id<=?
                    AND (($customer) OR (m.id=? AND m.direction='inbound' AND m.sender_type='customer'))
                ORDER BY m.id LIMIT 258
            ) series";
            array_push($params,$id,$lower,$input,$anchor);
        }
        if(!$parts)return [];
        $q=$pdo->prepare(implode(' UNION ALL ',$parts));
        $q->execute($params);
        $ids=$bytes=$turns=$result=[];
        while($m=$q->fetch(PDO::FETCH_ASSOC)){
            $id=(int)$m['conversation_id'];
            $bytes[$id]=($bytes[$id]??0)+$m['body_size']+$m['meta_size'];
            if($m['body_size']>65536||$m['meta_size']>65536||$m['channel']!==$contexts[$id][0]['channel'])
                $bytes[$id]=524289;
            $ids[$id][(int)$m['id']]=$id;
        }
        $wanted=[];
        foreach($ids as $id=>$list){
            [,,$answered,$input,$anchor]=$contexts[$id];
            if($bytes[$id]>524288||count($list)>257||!isset($list[$input])||($anchor>$answered&&!isset($list[$anchor])))continue;
            $wanted+=$list;
        }
        foreach(array_chunk($wanted,256,true) as $group){
            $slots=implode(',',array_fill(0,count($group),'?'));
            $q=$pdo->prepare("SELECT m.conversation_id,m.id,m.channel,SUBSTR(m.text,1,65537) AS text,
                SUBSTR(m.metadata_json,1,65537) AS metadata_json FROM messages m WHERE m.id IN ($slots)
                AND m.direction='inbound' AND m.sender_type='customer'");
            $q->execute(array_keys($group));
            while($m=$q->fetch(PDO::FETCH_ASSOC)){
                $id=(int)$m['conversation_id'];
                if($id===$group[$m['id']]&&$m['channel']===$contexts[$id][0]['channel']
                    &&strlen($m['text']??'')<=65536&&strlen($m['metadata_json']??'')<=65536)
                    $turns[$id][(int)$m['id']]=$m;
            }
        }
        foreach($turns as $id=>$series){
            [,,,$input,$anchor,$afterEvent]=$contexts[$id];
            if(count($series)!==count($ids[$id]))continue;
            if(isset($series[$anchor])&&(json_decode($series[$anchor]['metadata_json']??'{}',true)['type']??null)==='callback')
                unset($series[$anchor]);
            if($afterEvent){
                foreach($series as $key=>$m){
                    $receipt=ConversationRecordClock::read($m['metadata_json']);
                    if($receipt===null||$receipt===$afterEvent)continue 2;
                    if($receipt<$afterEvent)unset($series[$key]);
                }
            }
            if(count($series)>256||!isset($series[$input]))continue;
            $time=ConversationRecordClock::read($series[$input]['metadata_json']);
            if($time===null||$time>$now||$time<$now-ManagerPreparationEligibility::WINDOW_SECONDS)continue;
            ksort($series,SORT_NUMERIC);
            $revision=hash('sha256',serialize(['manager3_sol_v1',$contexts[$id],$series]));
            $result[$id]=['revision'=>$revision,'series'=>$series];
        }
        return $result;
    }
}
