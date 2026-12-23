<?php

declare(strict_types=1);

require_once __DIR__.'/ManagerAutomaticDraftService.php';
require_once __DIR__.'/GhostDelivery.php';

/** Private event metadata only. Browser reports do not send a draft or an edit. */
final class ManagerGhostTextTelemetry
{
    private const TAKE='manager_waiting_ghost_at_take';
    private const UI=['shown','accepted','edited'];

    public static function record(int $cid,int $manager,int $message,string $event,?string $ghostId=null,?string $cabinet=null,
        ?int $foregroundMs=null,?string $reason=null,?int $renderMs=null): bool
    {
        if(ProjectConfig::projectId()!=='anytour'||$cid<1||$manager<1||$message<1
            ||!GhostDelivery::valid($event,$ghostId,$cabinet,$foregroundMs,$reason,$renderMs))return false;
        $pdo=ConversationDb::connection();
        if($pdo->inTransaction())return false;
        $latest=$pdo->prepare('SELECT MAX(id) FROM messages WHERE conversation_id=?');
        $latest->execute([$cid]);$displayedLatest=(int)$latest->fetchColumn();$latest->closeCursor();
        if($event!=='observed'){
            $suggestion=ManagerAutomaticDraftService::suggestion($cid,$manager,$displayedLatest);
            if(($suggestion['last_tourist_message_id']??null)!==$message)return false;
            if($ghostId!==null&&($suggestion['ghost_id']??null)!==$ghostId)return false;
        }
        $job=ManagerPreparedReplyService::automaticJobId($cid,$message);
        $type='manager_ghost_'.$event;

        $pdo->beginTransaction();
        try {
            $suffix=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
            $q=$pdo->prepare("SELECT id,manager_id,project_key,source_id,channel,status,started_at,last_message_at,closed_at
                FROM conversations WHERE id=? AND manager_id=? AND project_key='anytour'
                AND is_test=0 AND status='manager'".$suffix);
            $q->execute([$cid,$manager]);$owned=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
            if(!$owned)return false;
            if(in_array($event,GhostDelivery::STAGES,true)&&($owned['closed_at']!==null||$owned['project_key']!=='anytour'
                ||$owned['status']!=='manager'||!in_array($owned['channel'],['telegram','max'],true)))return false;
            if($event==='observed'){
                require_once __DIR__.'/ManagerConversationAccessPolicy.php';
                if($cabinet==='manager3'){
                    require_once __DIR__.'/Manager3ConversationSnapshot.php';
                    if((Manager3ConversationSnapshot::watchAccess($pdo,$cid,$manager)['owner']??0)!==$manager)return false;
                }elseif(!ManagerConversationAccessPolicy::canView($manager,$owned))return false;
                if((ManagerPreparationEligibility::ghostSource($pdo,$cid)['id']??null)!==$message)return false;
            }

            $q=$pdo->prepare('SELECT MAX(id) FROM messages WHERE conversation_id=?');
            $q->execute([$cid]);$latest=(int)$q->fetchColumn();$q->closeCursor();
            if($latest!==$displayedLatest||!ManagerPreparationPolicy::effective($pdo,$manager,$cid,'anytour')['allowed'])return false;

            // Filter before reading the receipts. Other jobs cannot evict this job from a recent-events window.
            $jobField="JSON_EXTRACT(CASE WHEN JSON_VALID(payload_json) THEN payload_json ELSE '{}' END,'$.job_id')";
            if($suffix!=='')$jobField="JSON_UNQUOTE($jobField)";
            $q=$pdo->prepare("SELECT event_type,payload_json FROM conversation_events WHERE conversation_id=?
                AND actor_type='manager' AND actor_id=? AND event_type IN ('manager_ghost_shown','manager_ghost_accepted','manager_ghost_edited',
                    'manager_ghost_observed','manager_ghost_received','manager_ghost_blocked','manager_ghost_visible')
                AND $jobField=?");
            $q->execute([$cid,(string)$manager,$job]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);$q->closeCursor();
            $seen=[];
            foreach($rows as $row){
                $payload=json_decode($row['payload_json'],true,16);
                if(($payload['job_id']??null)===$job&&($payload['ghost_id']??null)===$ghostId
                    &&($payload['cabinet']??null)===$cabinet)$seen[$row['event_type']]=true;
            }
            if(isset($seen[$type]))return true;
            if($event==='accepted'&&!isset($seen['manager_ghost_shown']))return false;
            if($event==='edited'&&!isset($seen['manager_ghost_accepted']))return false;

            $shown=$event==='shown'?ManagerGhostTriggerLatency::now():null;
            $meta=['job_id'=>$job];
            if($cabinet!==null)$meta['cabinet']=$cabinet;
            if($ghostId!==null)$meta['ghost_id']=$ghostId;
            if($shown!==null)$meta['shown_ms']=$shown;
            if(in_array($event,GhostDelivery::STAGES,true))$meta['stage_ms']=ManagerGhostTriggerLatency::now();
            if($foregroundMs!==null)$meta['foreground_ms']=$foregroundMs;
            if($reason!==null)$meta['reason']=$reason;
            if($renderMs!==null)$meta['render_ms']=$renderMs;
            ConversationControlService::event($cid,$type,'manager',$manager,$meta);
            $pdo->commit();
            return true;
        } finally {
            if($pdo->inTransaction())$pdo->rollBack();
        }
    }

    /** At most 2,000 matching events. Truncation leaves coverage indeterminate. */
    public static function stats(PDO $pdo,int $from,int $until): array
    {
        if(ProjectConfig::projectId()!=='anytour'||$until<=$from||$until-$from>86400)throw new InvalidArgumentException('ghost_stats_window');
        $clock=ConversationRecordClock::sql('s.payload_json',$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql');
        $q=$pdo->prepare("SELECT s.conversation_id,s.actor_id,s.event_type,s.payload_json FROM conversation_events s JOIN conversations c ON c.id=s.conversation_id
            WHERE c.project_key='anytour' AND c.is_test=0 AND s.actor_type='manager'
            AND s.event_type IN ('manager_waiting_ghost_at_take','manager_ghost_shown','manager_ghost_accepted','manager_ghost_edited')
            AND ".$clock." >= ? AND ".$clock." < ?
            ORDER BY s.id DESC LIMIT 2001");
        $q->bindValue(1,$from,PDO::PARAM_INT);
        $q->bindValue(2,$until,PDO::PARAM_INT);
        $q->execute();$rows=$q->fetchAll(PDO::FETCH_ASSOC);$q->closeCursor();
        $complete=count($rows)<=2000;
        $takes=[];
        $ui=array_fill_keys(self::UI,[]);
        $impressions=array_fill_keys(self::UI,[]);
        foreach(array_reverse(array_slice($rows,0,2000)) as $row){
            $meta=json_decode($row['payload_json'],true,16);
            $key=$meta['job_id']??null;
            if(!is_string($key)||!ManagerPreparedReplyService::isAutomaticJob($key))continue;
            if($row['event_type']===self::TAKE){
                $takes[(int)$row['conversation_id']]??=($meta['ready']??false)===true;
            }else{
                $event=substr($row['event_type'],strlen('manager_ghost_'));
                if(isset($ui[$event])){
                    $ui[$event][$key]=true;
                    $impressions[$event][$key.':'.$row['actor_id']]=true;
                }
            }
        }
        $eligible=count($takes);
        $ready=count(array_filter($takes));
        $shown=count($impressions['shown']);
        $accepted=array_intersect_key($impressions['accepted'],$impressions['shown']);
        $edited=count(array_intersect_key($impressions['edited'],$accepted));
        return ['from_utc'=>gmdate(DATE_ATOM,$from),'until_utc'=>gmdate(DATE_ATOM,$until),'complete'=>$complete,
            'eligible_waiting_dialogues'=>$eligible,'usable_ready_at_first_take'=>$ready,
            'ready_at_take_ratio'=>$complete&&$eligible>0?$ready/$eligible:null,
            'distinct_jobs_by_ui_event'=>array_map('count',$ui),
            'shown_cohort'=>$complete?[
                'shown'=>$shown,'accepted'=>count($accepted),'edited'=>$edited,
                'no_acceptance_observed_by_end'=>$shown-count($accepted),
                'accepted_ratio'=>$shown>0?count($accepted)/$shown:null,
                'edited_among_accepted_ratio'=>$accepted!==[]?$edited/count($accepted):null,
            ]:null];
    }
}
