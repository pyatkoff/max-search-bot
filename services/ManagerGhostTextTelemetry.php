<?php

declare(strict_types=1);

require_once __DIR__.'/ManagerAutomaticDraftService.php';

/** Private event metadata only. Browser reports do not send a draft or an edit. */
final class ManagerGhostTextTelemetry
{
    private const TAKE='manager_waiting_ghost_at_take';
    private const UI=['shown','accepted','edited'];
    private const DELIVERY=['open','refresh','status','preview'];

    /** Browser saw a pending marker or received a draft with the visible question.
     * This is neither a Ghost impression nor permission to accept/edit it. */
    public static function receivedOnRead(int $cid,int $manager,int $message,array $receipt): void
    {
        $via=$receipt['via']??null;
        $pending=array_key_exists('pending_version',$receipt);
        if($pending&&(array_key_exists('version',$receipt)||!in_array($via,['open','refresh'],true)))return;
        $version=$receipt[$pending?'pending_version':'version']??null;
        if(ProjectConfig::projectId()!=='anytour'||$manager<1||$message<1||$cid<1
            ||($receipt['message_id']??null)!==$message||!in_array($via,self::DELIVERY,true)
            ||!is_string($version)||!preg_match('/^[a-f0-9]{64}$/D',$version))return;
        $pdo=ConversationDb::connection();
        if($pdo->inTransaction())return;
        $job=ManagerPreparedReplyService::automaticJobId($cid,$message);
        $expected=$pending?ManagerAutomaticDraftService::pendingReadVersion($job):ManagerAutomaticDraftService::ghostVersion($job);
        if(!hash_equals($expected,$version))return;
        // The worker may have finished while the acknowledgement was in flight.
        // Keep the state the browser received, even when the same job is now ready.
        $event=$pending?'manager_ghost_pending_read':'manager_ghost_received';
        $state=$pending?"j.status IN ('pending','ready')":"j.status='ready'";
        $payload=ConversationRecordClock::stamp(['job_id'=>$job,'delivery_via'=>$via,
            'read_ack_ms'=>ManagerGhostTriggerLatency::now()]);
        $q=$pdo->prepare("INSERT INTO conversation_events (conversation_id,event_type,actor_type,payload_json)
            SELECT c.id,?,'system',?
            FROM conversations c JOIN manager_prepared_replies j ON j.conversation_id=c.id
            WHERE c.id=? AND c.manager_id=? AND c.project_key='anytour' AND c.is_test=0 AND c.status='manager'
                AND j.job_id=? AND $state AND j.project_key=c.project_key AND j.manager_id IN (0,?)");
        $q->execute([$event,json_encode($payload,JSON_THROW_ON_ERROR),$cid,$manager,$job,$manager]);
    }

    public static function record(int $cid,int $manager,int $message,string $event,?string $version=null,mixed $delivery=null): bool
    {
        if(ProjectConfig::projectId()!=='anytour'||!in_array($event,self::UI,true)||$cid<1||$manager<1||$message<1)return false;
        $pdo=ConversationDb::connection();
        if($pdo->inTransaction())return false;
        $latest=$pdo->prepare('SELECT MAX(id) FROM messages WHERE conversation_id=?');
        $latest->execute([$cid]);$displayedLatest=(int)$latest->fetchColumn();$latest->closeCursor();
        $suggestion=ManagerAutomaticDraftService::suggestion($cid,$manager,$displayedLatest);
        if(($suggestion['last_tourist_message_id']??null)!==$message)return false;
        if($version!==null&&$version!==$suggestion['ghost_version'])return false;
        $type='manager_ghost_'.$event;

        $pdo->beginTransaction();
        try {
            $suffix=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
            $q=$pdo->prepare("SELECT id FROM conversations WHERE id=? AND manager_id=? AND project_key='anytour'
                AND is_test=0 AND status='manager'".$suffix);
            $q->execute([$cid,$manager]);$owned=$q->fetchColumn()!==false;$q->closeCursor();
            if(!$owned)return false;

            // A same-ID edit may have replaced the job since the authorized read.
            // Legacy tabs can identify only the original attempt.
            $job=ManagerPreparedReplyService::automaticJobId($cid,$message);
            if($suggestion['ghost_version']!==ManagerAutomaticDraftService::ghostVersion($job)
                ||($version===null&&$job!==ManagerPreparedReplyService::automaticBaseId($cid,$message)))return false;

            $q=$pdo->prepare('SELECT MAX(id) FROM messages WHERE conversation_id=?');
            $q->execute([$cid]);$latest=(int)$q->fetchColumn();$q->closeCursor();
            if($latest!==$displayedLatest||!ManagerPreparationPolicy::effective($pdo,$manager,$cid,'anytour')['allowed'])return false;

            $q=$pdo->prepare("SELECT event_type,payload_json FROM conversation_events WHERE conversation_id=?
                AND actor_type='manager' AND actor_id=? AND event_type IN ('manager_ghost_shown','manager_ghost_accepted','manager_ghost_edited')
                ORDER BY id DESC LIMIT 96");
            $q->execute([$cid,(string)$manager]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);$q->closeCursor();
            $seen=[];
            foreach($rows as $row){
                $payload=json_decode($row['payload_json'],true,16);
                if(($payload['job_id']??null)===$job)$seen[$row['event_type']]=true;
            }
            if(isset($seen[$type]))return true;
            if($event==='accepted'&&!isset($seen['manager_ghost_shown']))return false;
            if($event==='edited'&&!isset($seen['manager_ghost_accepted']))return false;

            $metadata=['job_id'=>$job];
            if($event==='shown'){
                $metadata['shown_ms']=ManagerGhostTriggerLatency::now();
                // Optional browser diagnostics for a confirmed version. Never store
                // arbitrary fields or mix the client's duration with server timestamps.
                if($version!==null&&is_array($delivery)
                    &&in_array($delivery['via']??null,self::DELIVERY,true)
                    &&is_int($delivery['to_visible_ms']??null)
                    &&$delivery['to_visible_ms']>=0&&$delivery['to_visible_ms']<=86400000){
                    $metadata['delivery_via']=$delivery['via'];
                    $metadata['received_to_visible_ms']=$delivery['to_visible_ms'];
                }
            }
            ConversationControlService::event($cid,$type,'manager',$manager,$metadata);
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
