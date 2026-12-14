<?php

declare(strict_types=1);

/** Private timings. A missing telemetry table or a failed write cannot stop draft preparation. */
final class ManagerGhostTriggerLatency
{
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

    private static function receiptsByJob(PDO $pdo, array $attempts): array
    {
        $claims = [];
        foreach ($attempts as $attempt) {
            if ($attempt['job_id'] === null || $attempt['claimed_ms'] === null) continue;
            $claims[] = [(int)$attempt['conversation_id'], $attempt['job_id'], (int)$attempt['claimed_ms']];
        }

        $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $payload = "CASE WHEN JSON_VALID(e.payload_json) THEN e.payload_json ELSE '{}' END";
        $job = "JSON_EXTRACT($payload,'$.job_id')";
        if ($mysql) {
            $job = "CASE WHEN JSON_TYPE($job)='STRING' THEN CAST(JSON_UNQUOTE($job) AS BINARY) END";
        } else {
            $job = "CASE WHEN TYPEOF($job)='text' THEN $job COLLATE BINARY END";
        }
        $clock = static function (string $field) use ($payload,$mysql): string {
            $stamp = "JSON_EXTRACT($payload,'$.$field')";
            return $mysql
                ? "CASE WHEN JSON_TYPE($stamp) IN ('INTEGER','UNSIGNED INTEGER')
                    THEN CAST(JSON_UNQUOTE($stamp) AS DECIMAL(20,0)) END"
                : "CASE WHEN JSON_TYPE($payload,'$.$field')='integer' AND TYPEOF($stamp)='integer' THEN $stamp END";
        };
        $shown = $clock('shown_ms');
        $ack = $clock('read_ack_ms');
        $elapsed = $clock('received_to_visible_ms');
        $via = "JSON_EXTRACT($payload,'$.delivery_via')";
        if ($mysql) $via = "JSON_UNQUOTE($via)";
        $pendingVia = $mysql ? "CAST($via AS BINARY)" : "$via COLLATE BINARY";
        $numberType = $mysql ? 'UNSIGNED' : 'INTEGER';
        $jobType = $mysql ? 'BINARY' : 'TEXT';
        $claimRow = "SELECT CAST(? AS $numberType) AS conversation_id, CAST(? AS $jobType) AS job_id,
            CAST(? AS $numberType) AS claimed_ms";
        $receipts = [];
        foreach (array_chunk($claims, 250) as $batch) {
            // Return at most one row per claim, even with repeated or late impressions.
            $cohort = implode(' UNION ALL ', array_fill(0, count($batch), $claimRow));
            // Rank IDs first. A subsequent impression cannot fill in missing
            // diagnostics or supply a shorter duration for the first one.
            // A confirmed pending version can precede the worker claim. Its
            // acknowledgement can also arrive after the draft becomes ready.
            $events = $pdo->prepare("SELECT r.job_id,
                MAX(CASE WHEN e.event_type='manager_ghost_shown' THEN $shown END) AS shown_ms,
                MAX(CASE WHEN e.event_type='manager_ghost_received' THEN $ack END) AS read_ack_ms,
                MAX(CASE WHEN e.event_type='manager_ghost_shown' THEN $via END) AS shown_via,
                MAX(CASE WHEN e.event_type='manager_ghost_received' THEN $via END) AS read_ack_via,
                MAX(CASE WHEN e.event_type='manager_ghost_pending_read' THEN $via END) AS pending_read_via,
                MAX(CASE WHEN e.event_type='manager_ghost_shown' THEN $elapsed END) AS visible_ms
                FROM (
                    SELECT c.job_id,e.id,ROW_NUMBER() OVER (PARTITION BY c.job_id,e.event_type
                        ORDER BY CASE WHEN e.event_type='manager_ghost_shown' THEN $shown ELSE $ack END,e.id) AS pos
                    FROM ($cohort) c
                    JOIN conversation_events e ON e.conversation_id=c.conversation_id AND $job=c.job_id
                    WHERE (e.actor_type='manager' AND e.event_type='manager_ghost_shown'
                        AND $shown BETWEEN c.claimed_ms AND ".PHP_INT_MAX.")
                        OR (e.actor_type='system' AND e.event_type='manager_ghost_received' AND e.actor_id IS NULL
                        AND $ack BETWEEN c.claimed_ms AND ".PHP_INT_MAX.")
                        OR (e.actor_type='system' AND e.event_type='manager_ghost_pending_read' AND e.actor_id IS NULL
                        AND $pendingVia IN ('open','refresh') AND $ack BETWEEN 1 AND ".PHP_INT_MAX.")
                ) r JOIN conversation_events e ON e.id=r.id
                WHERE r.pos=1 GROUP BY r.job_id");
            $events->execute(array_merge(...$batch));
            while ($event = $events->fetch(PDO::FETCH_ASSOC)) {
                $receipts[$event['job_id']] = $event;
            }
            $events->closeCursor();
        }
        return $receipts;
    }

    /** Aggregate only. The window is an attempt cohort and includes attempts without a claim or a render. */
    public static function stats(PDO $pdo, int $from, int $until): array
    {
        if($from<1||$until<=$from||$until-$from>86400)throw new InvalidArgumentException('invalid_window');
        $q=$pdo->prepare("SELECT t.*,m.conversation_id,m.channel,m.metadata_json,s.input_tokens,s.cached_tokens,s.fallback_attempted,
                COALESCE(t.saved_ms,(SELECT MIN(e.saved_ms) FROM manager_ghost_trigger_latency e
                    WHERE e.incoming_message_id=t.incoming_message_id AND e.trigger_source='event')) AS observed_saved_ms
            FROM manager_ghost_trigger_latency t
            JOIN messages m ON m.id=t.incoming_message_id
            LEFT JOIN manager_ghost_sol_metrics s ON s.job_id=t.job_id
            WHERE t.trigger_attempt_ms>=? AND t.trigger_attempt_ms<?
            ORDER BY t.trigger_attempt_ms,t.incoming_message_id,t.trigger_source LIMIT 2001");
        $q->execute([$from*1000,$until*1000]);
        $attempts=$q->fetchAll(PDO::FETCH_ASSOC);
        $q->closeCursor();
        $covered=count($attempts)<=2000;
        if(!$covered)array_pop($attempts);
        $receipts=self::receiptsByJob($pdo,$attempts);
        $groups=[];
        foreach($attempts as $r){
            $receipt=$receipts[$r['job_id']]??[];
            $r['shown_ms']=$receipt['shown_ms']??null;
            $r['read_ack_ms']=$receipt['read_ack_ms']??null;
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
            // The two events can arrive in either order and either may be missing.
            $group['draft_receipts']??=['read_ack_only'=>0,'shown_only'=>0,'both'=>0,'neither_observed'=>0];
            $routes=['open'=>0,'refresh'=>0,'status'=>0,'preview'=>0,'unknown'=>0];
            $group['draft_receipt_via']??=['read_ack'=>$routes,'shown'=>$routes];
            $group['draft_pending_reads']??=['open'=>['shown'=>0,'no_shown_observed'=>0],
                'refresh'=>['shown'=>0,'no_shown_observed'=>0]];
            $group['intervals_ms']['received_to_visible']??=[];
            if($r['draft_ready_ms']!==null){
                $evidence=$r['read_ack_ms']!==null
                    ? ($r['shown_ms']!==null?'both':'read_ack_only')
                    : ($r['shown_ms']!==null?'shown_only':'neither_observed');
                ++$group['draft_receipts'][$evidence];
                // The first observed acknowledgement of a new read while pending
                // cannot establish first opening or receipt of the reply. An
                // impression may arrive in either order or in another session.
                $pendingVia=$receipt['pending_read_via']??null;
                if(isset($group['draft_pending_reads'][$pendingVia])){
                    ++$group['draft_pending_reads'][$pendingVia][$r['shown_ms']!==null?'shown':'no_shown_observed'];
                }
                foreach(['read_ack','shown'] as $kind){
                    if($r[$kind.'_ms']===null)continue;
                    $via=$receipt[$kind.'_via']??null;
                    if(!is_string($via)||!isset($routes[$via]))$via='unknown';
                    ++$group['draft_receipt_via'][$kind][$via];
                    // Browser elapsed time is independent of the server clock.
                    $elapsed=$receipt['visible_ms']??null;
                    if($kind==='shown'&&$via!=='unknown'&&$elapsed!==null&&$elapsed>=0&&$elapsed<=86400000)
                        $group['intervals_ms']['received_to_visible'][]=(int)$elapsed;
                }
            }
            foreach(['worker_enter_ms','claimed_ms','ready_ms','read_ack_ms','shown_ms'] as $stage){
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
                'ready_to_read_ack'=>['draft_ready_ms','read_ack_ms'],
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
