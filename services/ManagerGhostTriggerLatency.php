<?php

declare(strict_types=1);

/** Private timings. A missing telemetry table or a failed write cannot stop draft preparation. */
final class ManagerGhostTriggerLatency
{
    public static function now(): int
    {
        return (int)(microtime(true)*1000);
    }

    public static function attempt(int $message, string $source, int $attempt, ?int $entered=null, ?int $saved=null, ?string $lane=null): void
    {
        try {
            $pdo=ConversationDb::connection();
            $insert=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?'INSERT OR IGNORE':'INSERT IGNORE';
            $q=$pdo->prepare("$insert INTO manager_ghost_trigger_latency
                (incoming_message_id,trigger_source,trigger_attempt_ms) VALUES (?,?,?)");
            $q->execute([$message,$source,$attempt]);
            $q=$pdo->prepare('UPDATE manager_ghost_trigger_latency SET
                worker_enter_ms=COALESCE(worker_enter_ms,?),saved_ms=COALESCE(saved_ms,?),
                queue_lane=COALESCE(queue_lane,?)
                WHERE incoming_message_id=? AND trigger_source=? AND trigger_attempt_ms=?');
            $q->execute([$entered,$saved,$lane,$message,$source,$attempt]);
        }catch(Throwable $ignored){/* Draft processing is independent of telemetry. */}
    }

    public static function input(array $gate, string $source, int $attempt): void
    {
        try {
            $q=ConversationDb::connection()->prepare('UPDATE manager_ghost_trigger_latency
                SET series_end_ms=?,queue_lane=COALESCE(queue_lane,?)
                WHERE incoming_message_id=? AND trigger_source=? AND trigger_attempt_ms=? AND series_end_ms IS NULL');
            $q->execute([$gate['series_end_ms'],$gate['queue_lane'],
                $gate['message'],$source,$attempt]);
        }catch(Throwable $ignored){}
    }

    public static function decision(int $message, string $source, int $attempt, ?string $stop,
        ?int $lookupStarted=null, ?int $lookupFinished=null): void
    {
        try {
            $q=ConversationDb::connection()->prepare('UPDATE manager_ghost_trigger_latency SET
                stop_stage=COALESCE(stop_stage,?),job_lookup_started_ms=COALESCE(job_lookup_started_ms,?),
                job_lookup_finished_ms=COALESCE(job_lookup_finished_ms,?)
                WHERE incoming_message_id=? AND trigger_source=? AND trigger_attempt_ms=?');
            $q->execute([$stop,$lookupStarted,$lookupFinished,$message,$source,$attempt]);
        }catch(Throwable $ignored){}
    }

    public static function claimed(string $job, array $gate, string $source, int $attempt, int $claimed): void
    {
        try {
            $q=ConversationDb::connection()->prepare('UPDATE manager_ghost_trigger_latency SET job_id=?,claimed_ms=?
                WHERE incoming_message_id=? AND trigger_source=? AND trigger_attempt_ms=? AND job_id IS NULL');
            $q->execute([$job,$claimed,$gate['message'],$source,$attempt]);
        }catch(Throwable $ignored){}
    }

    public static function outcome(string $job, ?int $request, ?int $ready, bool $draft): void
    {
        try {
            $q=ConversationDb::connection()->prepare('UPDATE manager_ghost_trigger_latency SET sol_request_ms=?,ready_ms=?,has_draft=? WHERE job_id=?');
            $q->execute([$request,$ready,$ready===null?null:(int)$draft,$job]);
        }catch(Throwable $ignored){}
    }

    public static function shown(string $job, int $shown): void
    {
        try {
            $q=ConversationDb::connection()->prepare('UPDATE manager_ghost_trigger_latency SET shown_ms=?
                WHERE job_id=? AND shown_ms IS NULL');
            $q->execute([$shown,$job]);
        }catch(Throwable $ignored){}
    }

    /** Aggregate only. The window is an attempt cohort and includes attempts without a claim or a render. */
    public static function stats(PDO $pdo, int $from, int $until): array
    {
        if($from<1||$until<=$from||$until-$from>86400)throw new InvalidArgumentException('invalid_window');
        $q=$pdo->prepare("SELECT t.*,m.channel,m.metadata_json,s.input_tokens,s.cached_tokens,s.fallback_attempted,
                COALESCE(t.saved_ms,(SELECT MIN(e.saved_ms) FROM manager_ghost_trigger_latency e
                    WHERE e.incoming_message_id=t.incoming_message_id AND e.trigger_source='event')) AS observed_saved_ms
            FROM manager_ghost_trigger_latency t
            JOIN messages m ON m.id=t.incoming_message_id
            LEFT JOIN manager_ghost_sol_metrics s ON s.job_id=t.job_id
            WHERE t.trigger_attempt_ms>=? AND t.trigger_attempt_ms<?
            ORDER BY t.trigger_attempt_ms,t.incoming_message_id,t.trigger_source LIMIT 2001");
        $q->execute([$from*1000,$until*1000]);
        $groups=[];$count=0;$covered=true;
        while($r=$q->fetch(PDO::FETCH_ASSOC)){
            if(++$count>2000){$covered=false;break;}
            $channel=in_array($r['channel'],['max','telegram'],true)?$r['channel']:'other';
            $lane=$r['queue_lane']??'unknown';
            $group=&$groups[$channel][$lane][$r['trigger_source']];
            $group['attempts']=($group['attempts']??0)+1;
            if($r['stop_stage']!==null){
                $stop=$r['stop_stage'];
                $group['stopped'][$stop]=($group['stopped'][$stop]??0)+1;
            }
            $cacheKnown=$r['input_tokens']!==null&&$r['cached_tokens']!==null;
            $group['counts']['cache_observed']=($group['counts']['cache_observed']??0)+(int)$cacheKnown;
            $group['counts']['cache_hit']=($group['counts']['cache_hit']??0)+(int)($cacheKnown&&(int)$r['cached_tokens']>0);
            $group['counts']['fallback_observed']=($group['counts']['fallback_observed']??0)+(int)($r['fallback_attempted']!==null);
            $group['counts']['fallback_used']=($group['counts']['fallback_used']??0)+(int)((int)$r['fallback_attempted']===1);
            $r['draft_ready_ms']=(int)$r['has_draft']===1?$r['ready_ms']:null;
            $group['counts']['draft_ready_ms']=($group['counts']['draft_ready_ms']??0)+(int)($r['draft_ready_ms']!==null);
            foreach(['worker_enter_ms','claimed_ms','ready_ms','shown_ms'] as $stage){
                $group['counts'][$stage]=($group['counts'][$stage]??0)+(int)($r[$stage]!==null);
            }
            $clock=ManagerAutomaticDraftDispatch::webhookMilliseconds($r['metadata_json']);
            $r['webhook_ms']=$clock['received_ms']??null;
            $r['saved_ms']=$r['observed_saved_ms'];
            $segments=[
                'webhook_to_saved'=>['webhook_ms','saved_ms'],
                'saved_to_series_end'=>['saved_ms','series_end_ms'],
                'saved_to_trigger'=>['saved_ms','trigger_attempt_ms'],
                'trigger_to_worker'=>['trigger_attempt_ms','worker_enter_ms'],
                'worker_to_claim'=>['worker_enter_ms','claimed_ms'],
                'series_end_to_claim'=>['series_end_ms','claimed_ms'],
                'series_end_to_job_lookup'=>['series_end_ms','job_lookup_started_ms'],
                'job_lookup'=>['job_lookup_started_ms','job_lookup_finished_ms'],
                'job_lookup_to_claim'=>['job_lookup_finished_ms','claimed_ms'],
                'claim_to_sol'=>['claimed_ms','sol_request_ms'],
                'sol_to_ready'=>['sol_request_ms','ready_ms'],
                'sol_to_draft_ready'=>['sol_request_ms','draft_ready_ms'],
                'ready_to_shown'=>['ready_ms','shown_ms'],
                'webhook_to_ready'=>['webhook_ms','ready_ms'],
                'webhook_to_draft_ready'=>['webhook_ms','draft_ready_ms'],
                'webhook_to_shown'=>['webhook_ms','shown_ms'],
            ];
            $segments+=$r['trigger_source']==='event'
                ?['trigger_to_series_end'=>['trigger_attempt_ms','series_end_ms'],
                    'worker_to_series_end'=>['worker_enter_ms','series_end_ms'],
                    'series_end_to_worker'=>['series_end_ms','worker_enter_ms']]
                :['series_end_to_trigger'=>['series_end_ms','trigger_attempt_ms']];
            foreach($segments as $name=>[$first,$last]){
                $group['intervals_ms'][$name]??=[];
                if($r[$first]===null||$r[$last]===null)continue;
                $elapsed=(int)$r[$last]-(int)$r[$first];
                if($elapsed>=0)$group['intervals_ms'][$name][]=$elapsed;
            }
            unset($group);
        }
        foreach($groups as &$lanes)foreach($lanes as &$sources)foreach($sources as &$group){
            foreach($group['intervals_ms'] as &$values){
                sort($values,SORT_NUMERIC);$n=count($values);
                $values=['n'=>$n,'p50'=>$n?$values[(int)ceil(.50*$n)-1]:null,
                    'p90'=>$n?$values[(int)ceil(.90*$n)-1]:null,'p95'=>$n?$values[(int)ceil(.95*$n)-1]:null];
            }
            unset($values);
        }
        unset($lanes,$sources,$group);
        return ['from'=>$from,'until'=>$until,'lower_boundary_covered'=>$covered,'resolution_ms'=>1,'groups'=>$groups];
    }
}
