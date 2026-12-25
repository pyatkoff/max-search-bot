<?php

declare(strict_types=1);

/** Private timings. A missing telemetry table or a failed write cannot stop draft preparation. */
final class ManagerGhostTriggerLatency
{
    // Persist only fixed transport codes, never an exception or an upstream response.
    public const PROVIDER_ERRORS=['provider_timeout','provider_unavailable','provider_refused',
        'provider_incomplete','provider_not_configured'];

    /** @var list<Closure>|null */
    private static ?array $pending = null;

    public static function deferWrites(): void
    {
        self::$pending = [];
    }

    public static function flushWrites(): void
    {
        $pending = self::$pending ?? [];
        self::$pending = null;
        foreach ($pending as $write) self::write($write);
    }

    private static function write(Closure $write): void
    {
        if (self::$pending !== null) {
            self::$pending[] = $write;
            return;
        }
        try {
            $write();
        } catch (Throwable $ignored) {
            // Draft processing is independent of telemetry.
        }
    }

    public static function now(): int
    {
        return (int)(microtime(true)*1000);
    }

    public static function attempt(int $message, string $source, int $attempt, ?int $entered=null, ?int $saved=null, ?string $lane=null): void
    {
        self::write(static function () use ($message,$source,$attempt,$entered,$saved,$lane): void {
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
        });
    }

    public static function input(array $gate, string $source, int $attempt): void
    {
        self::write(static function () use ($gate,$source,$attempt): void {
            $q=ConversationDb::connection()->prepare('UPDATE manager_ghost_trigger_latency
                SET series_end_ms=?,queue_lane=COALESCE(queue_lane,?)
                WHERE incoming_message_id=? AND trigger_source=? AND trigger_attempt_ms=? AND series_end_ms IS NULL');
            // Event lane comes from the inbound routing decision, even if the worker starts first.
            $q->execute([$gate['series_end_ms'],$source==='cron'?$gate['queue_lane']:null,
                $gate['message'],$source,$attempt]);
        });
    }

    public static function decision(int $message, string $source, int $attempt, ?string $stop,
        ?int $lookupStarted=null, ?int $lookupFinished=null): void
    {
        self::write(static function () use ($message,$source,$attempt,$stop,$lookupStarted,$lookupFinished): void {
            $q=ConversationDb::connection()->prepare('UPDATE manager_ghost_trigger_latency SET
                stop_stage=COALESCE(stop_stage,?),job_lookup_started_ms=COALESCE(job_lookup_started_ms,?),
                job_lookup_finished_ms=COALESCE(job_lookup_finished_ms,?)
                WHERE incoming_message_id=? AND trigger_source=? AND trigger_attempt_ms=?');
            $q->execute([$stop,$lookupStarted,$lookupFinished,$message,$source,$attempt]);
        });
    }

    public static function claimed(string $job, array $gate, string $source, int $attempt, int $claimed): void
    {
        self::write(static function () use ($job,$gate,$source,$attempt,$claimed): void {
            $q=ConversationDb::connection()->prepare('UPDATE manager_ghost_trigger_latency SET job_id=?,claimed_ms=?
                WHERE incoming_message_id=? AND trigger_source=? AND trigger_attempt_ms=? AND job_id IS NULL');
            $q->execute([$job,$claimed,$gate['message'],$source,$attempt]);
        });
    }

    public static function outcome(string $job, ?int $request, ?int $ready, bool $draft): void
    {
        self::write(static function () use ($job,$request,$ready,$draft): void {
            $q=ConversationDb::connection()->prepare('UPDATE manager_ghost_trigger_latency SET sol_request_ms=?,ready_ms=?,has_draft=? WHERE job_id=?');
            $q->execute([$request,$ready,$ready===null?null:(int)$draft,$job]);
        });
    }

    private static function shownByJob(PDO $pdo, array $attempts): array
    {
        $claims = [];
        foreach ($attempts as $attempt) {
            if ($attempt['job_id'] === null || $attempt['claimed_ms'] === null) continue;
            $claims[] = [(int)$attempt['conversation_id'], $attempt['job_id'], (int)$attempt['claimed_ms']];
        }

        $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $payload = "CASE WHEN JSON_VALID(e.payload_json) THEN e.payload_json ELSE '{}' END";
        $job = "JSON_EXTRACT($payload,'$.job_id')";
        $stamp = "JSON_EXTRACT($payload,'$.shown_ms')";
        if ($mysql) {
            $job = "CASE WHEN JSON_TYPE($job)='STRING' THEN CAST(JSON_UNQUOTE($job) AS BINARY) END";
            $stamp = "CASE WHEN JSON_TYPE($stamp) IN ('INTEGER','UNSIGNED INTEGER')
                THEN CAST(JSON_UNQUOTE($stamp) AS DECIMAL(20,0)) END";
        } else {
            $job = "CASE WHEN TYPEOF($job)='text' THEN $job COLLATE BINARY END";
            $stamp = "CASE WHEN JSON_TYPE($payload,'$.shown_ms')='integer' AND TYPEOF($stamp)='integer' THEN $stamp END";
        }
        $numberType = $mysql ? 'UNSIGNED' : 'INTEGER';
        $jobType = $mysql ? 'BINARY' : 'TEXT';
        $claimRow = "SELECT CAST(? AS $numberType) AS conversation_id, CAST(? AS $jobType) AS job_id,
            CAST(? AS $numberType) AS claimed_ms";
        $shown = [];
        foreach (array_chunk($claims, 250) as $batch) {
            // Return at most one row per claim, even with repeated or late impressions.
            $cohort = implode(' UNION ALL ', array_fill(0, count($batch), $claimRow));
            $events = $pdo->prepare("SELECT c.job_id, MIN($stamp) AS shown_ms
                FROM ($cohort) c
                JOIN conversation_events e ON e.conversation_id=c.conversation_id AND $job=c.job_id
                WHERE e.actor_type='manager' AND e.event_type='manager_ghost_shown'
                AND $stamp>=c.claimed_ms AND $stamp<=".PHP_INT_MAX."
                GROUP BY c.job_id");
            $events->execute(array_merge(...$batch));
            while ($event = $events->fetch(PDO::FETCH_ASSOC)) {
                $shown[$event['job_id']] = (int)$event['shown_ms'];
            }
            $events->closeCursor();
        }
        return $shown;
    }

    private static function percentiles(array $values): array
    {
        sort($values,SORT_NUMERIC);$n=count($values);
        return ['n'=>$n,'p50'=>$n?$values[(int)ceil(.50*$n)-1]:null,
            'p90'=>$n?$values[(int)ceil(.90*$n)-1]:null,'p95'=>$n?$values[(int)ceil(.95*$n)-1]:null];
    }

    /** Separate strictly-bounded wake and display evidence, retaining the sample size.
     * An empty or unobserved phase is not a successful phase.
     * No message or job identifiers, texts or provider payloads leave this aggregate.
     */
    private static function sloEvidence(array $intervals, string $source): array
    {
        $phases=['ready_to_shown'=>100];
        if($source==='event')$phases['trigger_to_worker']=100;
        $evidence=[];
        foreach($phases as $phase=>$limit){
            $values=$intervals[$phase]??[];
            $n=count($values);
            $violations=0;
            foreach($values as $ms){
                // Wake is strictly <100; display is <=100.
                if($phase==='trigger_to_worker'?$ms>=$limit:$ms>$limit)++$violations;
            }
            $evidence[$phase]=['n'=>$n,'max_ms'=>$n?max($values):null,
                'violations'=>$n?$violations:null];
        }
        return $evidence;
    }

    /** One row per claimed job. A requested tier does not prove which service the provider delivered. */
    private static function collectMode(array &$modes, array $row): void
    {
        if($row['job_id']===null||$row['claimed_ms']===null)return;
        $tier=in_array($row['requested_tier'],['fast','default','none'],true)?$row['requested_tier']:'unknown';
        $mode=&$modes[$tier];
        $mode??=['claimed'=>0,'fallback_observed'=>0,'fallback_attempted'=>0,
            'intervals_ms'=>['ttfb'=>[],'total'=>[],
                'sol_http_cached'=>[],'sol_http_uncached'=>[],'sol_outside_http'=>[],
                'sol_ready_to_shown'=>[],'webhook_to_draft_ready'=>[],'webhook_to_shown'=>[]]];
        ++$mode['claimed'];
        $mode['fallback_observed']+=(int)($row['fallback_attempted']!==null);
        $mode['fallback_attempted']+=(int)((int)$row['fallback_attempted']===1);
        foreach([
            'served_tier'=>['fast','default','priority','ultrafast','flex','scale'],
            'result_kind'=>['sol','local','fallback','no_draft','stale','failed'],
            'focus_cabinet'=>['manager2','manager3'],
        ] as $field=>$allowed){
            $key=in_array($row[$field],$allowed,true)?$row[$field]:'unknown';
            $mode[$field][$key]=($mode[$field][$key]??0)+1;
        }
        foreach(['input_tokens','output_tokens'] as $field){
            $mode[$field]??=['known'=>0,'sum'=>null];
            if($row[$field]===null||(int)$row[$field]<0)continue;
            ++$mode[$field]['known'];
            $mode[$field]['sum']=($mode[$field]['sum']??0)+(int)$row[$field];
        }
        foreach(['ttfb','total'] as $name){
            $value=$row[$name.'_ms'];
            if($value!==null&&(int)$value>=0)$mode['intervals_ms'][$name][]=(int)$value;
        }
        // Non-streaming HTTP. TTFB is not time to first token. Subtract paired
        // durations per successful draft, never aggregate percentiles.
        if($row['result_kind']==='sol' && $row['draft_ready_ms']!==null
            && $row['fallback_attempted']!==null && (int)$row['fallback_attempted']===0){
            $ready=(int)$row['draft_ready_ms'];
            if($row['shown_ms']!==null && (int)$row['shown_ms']>=$ready)
                $mode['intervals_ms']['sol_ready_to_shown'][]=(int)$row['shown_ms']-$ready;
            if($row['total_ms']!==null && (int)$row['total_ms']>=0){
                $http=(int)$row['total_ms'];
                if($row['sol_request_ms']!==null && $ready-(int)$row['sol_request_ms']>=$http)
                    $mode['intervals_ms']['sol_outside_http'][]=$ready-(int)$row['sol_request_ms']-$http;
                if($row['input_tokens']!==null && $row['cached_tokens']!==null
                    && (int)$row['cached_tokens']>=0 && (int)$row['cached_tokens']<=(int)$row['input_tokens']){
                    $key=(int)$row['cached_tokens']>0?'sol_http_cached':'sol_http_uncached';
                    $mode['intervals_ms'][$key][]=$http;
                }
            }
        }
        foreach(['draft_ready','shown'] as $stage){
            $end=$row[$stage.'_ms'];
            if($row['webhook_ms']===null||$end===null||(int)$end<(int)$row['claimed_ms'])continue;
            $elapsed=(int)$end-$row['webhook_ms'];
            if($elapsed>=0)$mode['intervals_ms']['webhook_to_'.$stage][]=$elapsed;
        }
    }

    /** Aggregate only. The window is an attempt cohort and includes attempts without a claim or a render. */
    public static function stats(PDO $pdo, int $from, int $until): array
    {
        if($from<1||$until<=$from||$until-$from>86400)throw new InvalidArgumentException('invalid_window');
        $q=$pdo->prepare("SELECT t.*,m.conversation_id,m.channel,m.metadata_json,s.input_tokens,s.cached_tokens,s.fallback_attempted,
                s.ttfb_ms,s.total_ms,g.requested_tier,g.served_tier,g.focus_cabinet,g.result_kind,g.output_tokens,
                COALESCE(t.saved_ms,(SELECT MIN(e.saved_ms) FROM manager_ghost_trigger_latency e
                    WHERE e.incoming_message_id=t.incoming_message_id AND e.trigger_source='event')) AS observed_saved_ms
            FROM manager_ghost_trigger_latency t
            JOIN messages m ON m.id=t.incoming_message_id
            LEFT JOIN manager_ghost_sol_metrics s ON s.job_id=t.job_id
            LEFT JOIN manager_ghost_modes g ON g.job_id=t.job_id
            WHERE t.trigger_attempt_ms>=? AND t.trigger_attempt_ms<?
            ORDER BY t.trigger_attempt_ms,t.incoming_message_id,t.trigger_source LIMIT 2001");
        $q->execute([$from*1000,$until*1000]);
        $attempts=$q->fetchAll(PDO::FETCH_ASSOC);
        $q->closeCursor();
        $covered=count($attempts)<=2000;
        if(!$covered)array_pop($attempts);
        $shown=self::shownByJob($pdo,$attempts);
        $groups=[];$modes=[];
        foreach($attempts as $r){
            $r['shown_ms']=$shown[$r['job_id']]??null;
            $channel=in_array($r['channel'],['max','telegram'],true)?$r['channel']:'other';
            $lane=$r['queue_lane']??'unknown';
            $group=&$groups[$channel][$lane][$r['trigger_source']];
            $group['attempts']=($group['attempts']??0)+1;
            if($r['stop_stage']!==null){
                $stop=$r['stop_stage'];
                $group['stopped'][$stop]=($group['stopped'][$stop]??0)+1;
            }
            // One unique job per trace. A missing cache measurement is not a cache miss.
            $usage=&$group['sol_input_tokens'];
            $usage??=['input_observed'=>0,'input_sum'=>null,'cache_known_input_sum'=>null,
                'cached_sum'=>null,'uncached_sum'=>null];
            $input=$r['input_tokens']===null?null:(int)$r['input_tokens'];
            $cached=$r['cached_tokens']===null?null:(int)$r['cached_tokens'];
            $cacheKnown=$input!==null&&$cached!==null&&$cached>=0&&$cached<=$input;
            if($input!==null&&$input>=0){
                ++$usage['input_observed'];
                $usage['input_sum']=($usage['input_sum']??0)+$input;
            }
            if($cacheKnown){
                $usage['cache_known_input_sum']=($usage['cache_known_input_sum']??0)+$input;
                $usage['cached_sum']=($usage['cached_sum']??0)+$cached;
                $usage['uncached_sum']=($usage['uncached_sum']??0)+$input-$cached;
            }
            unset($usage);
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
            self::collectMode($modes,$r);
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
                'saved_to_ready'=>['saved_ms','ready_ms'],
                'saved_to_draft_ready'=>['saved_ms','draft_ready_ms'],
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
        foreach($groups as &$lanes)foreach($lanes as &$sources)foreach($sources as $source=>&$group){
            $group['slo_evidence']=self::sloEvidence($group['intervals_ms'],(string)$source);
            foreach($group['intervals_ms'] as &$values){
                $values=self::percentiles($values);
            }
            unset($values);
        }
        unset($lanes,$sources,$group);
        foreach($modes as &$mode){
            // Confirmed successes over all claims, including missing timestamps, failures and unshown drafts.
            foreach(['draft_ready','shown'] as $stage){
                $values=$mode['intervals_ms']['webhook_to_'.$stage];
                foreach([1500,2000,3000,5000] as $limit){
                    $hits=count(array_filter($values,static fn(int $ms):bool=>$ms<=$limit));
                    $key=$limit===1500?'within_1500ms':'within_'.intdiv($limit,1000).'s';
                    $mode[$key][$stage]=['confirmed'=>$hits,'claimed'=>$mode['claimed'],'share'=>$hits/$mode['claimed']];
                }
            }
            $mode['intervals_ms']=array_map(self::percentiles(...),$mode['intervals_ms']);
        }
        unset($mode);
        return ['from'=>$from,'until'=>$until,'lower_boundary_covered'=>$covered,'resolution_ms'=>1,'groups'=>$groups,
            'by_requested_tier'=>$modes];
    }
}
