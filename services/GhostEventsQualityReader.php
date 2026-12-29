<?php
declare(strict_types=1);
require_once __DIR__.'/GhostDelivery.php';

/** Private Ghost reports inside the quality reader's bounded, authorized read-only snapshot. */
final class GhostEventsQualityReader
{
    private const WEEK='qh.prepared.ghost_events.start';
    private const SHORT='qh.prepared.ghost_events.3d';
    private const SOL_RECENT='qh.prepared.ghost_events.sol_since2222';
    private const SOL_DAY='qh.prepared.ghost_events.sol_day';
    private const SOL_WEEK='qh.prepared.ghost_events.sol_week';
    private const HOUR='qh.prepared.ghost_events.1h';
    private const DELIVERY='qh.prepared.ghost_events.delivery';
    private const DELIVERY_DAY='qh.prepared.ghost_events.delivery_1d';
    private const DELIVERY_HOUR='qh.prepared.ghost_events.delivery_1h';
    private const DELIVERY_5M='qh.prepared.ghost_events.delivery_5m';
    private const DELIVERY_15M='qh.prepared.ghost_events.delivery_15m';
    private const READY_HOUR='qh.prepared.ghost_events.ready_1h';
    private const SINCE='qh.prepared.ghost_events.since2175';
    private const MARKED='qh.prepared.ghost_events.generation_marked';
    private const RELEASE=1797723041; // #2175, 2026-12-19 23:30:41 UTC
    // Migration 118 completed on APP at 2026-12-20 17:41:18 UTC. Time alone never proves authorship.
    private const MODES_FROM=1797788478;
    private const READY='qh.prepared.ghost_events.ready_since2187';
    private const READY_FROM=1797767240; // #2187, 2026-12-20 11:47:20 UTC
    // Historical reads only, newest first. Prompt changes rotate the automatic job key.
    // Keep the outgoing contract while its jobs are in the reporting window.
    private const HISTORICAL_CONTRACTS=[
        '6365f9dada48dba4f30a156fb8f7891d9528ee8b99d202c5c9882e19a9271c96', // #2320 sales policy
        '474c6906ef4059ccb80e645ed19dd3d2f95736fc678804a3f99f4c52c12243b3', // #2251 through #2318
        '60e6057ebc0d19ecebd6bea3bab339d35393a5a12fc1224f15bdb4ab7f94c977', // #2243
        '94ec80c963248e7b8fedbe035bf32953c305c27ff73d21d9c106d3ab0498c77e', // #2206, including #2226
        '2cbd19159f37c2aa7d9a804e56e49433ea85aa8f53bf22ae9481f9be93ae0cb9', // #2201 and #2207
    ];
    private const ACTIONS=['no_contact','check_offer','prepare_selection','clarify','answer_question'];
    private const STOPS=['input_unavailable','quiet_window_limit','job_lookup_failed','job_unavailable',
        'claim_not_acquired','generation_lock_busy','model_slot_busy','quiet_window_open'];
    private const COUNTS=['shown'=>0,'accepted'=>0,'sent_exact'=>0,'sent_edited'=>0,'sent_replaced'=>0];

    public function __construct(private bool $mysql,private Closure $query,private int $limit) {}

    public static function descriptor(): array
    {
        return ['start_cursor'=>self::WEEK,'three_days_cursor'=>self::SHORT,'since_2175_cursor'=>self::SINCE,
            'sol_since_2222_cursor'=>self::SOL_RECENT,'sol_day_cursor'=>self::SOL_DAY,'sol_week_cursor'=>self::SOL_WEEK,
            'last_hour_cursor'=>self::HOUR,'ready_last_hour_cursor'=>self::READY_HOUR,
            'delivery_cursor'=>self::DELIVERY,'delivery_day_cursor'=>self::DELIVERY_DAY,'delivery_last_hour_cursor'=>self::DELIVERY_HOUR,
            'delivery_last_5m_cursor'=>self::DELIVERY_5M,'delivery_last_15m_cursor'=>self::DELIVERY_15M,
            'generation_marked_cursor'=>self::MARKED,'operation'=>'quality_history_ghost_events','window_seconds'=>7*86400,
            'since_2175_utc'=>gmdate(DATE_ATOM,self::RELEASE),'since_2175_clipped_to_window'=>true,
            'ready_since_2187_cursor'=>self::READY,'ready_since_2187_utc'=>gmdate(DATE_ATOM,self::READY_FROM),
            'text_materialized'=>false,'required_scopes'=>['quality:read']];
    }

    public function period(string $cursor,int $until): array
    {
        $week=$until-7*86400;
        $from=match($cursor){
            self::WEEK,self::MARKED,self::SOL_WEEK,self::DELIVERY=>$week,
            self::SOL_DAY,self::DELIVERY_DAY=>$until-86400,
            self::SOL_RECENT=>max($week,1797887136), // #2222 terminal receipt in UTC
            self::SHORT=>$until-3*86400,
            self::HOUR,self::READY_HOUR,self::DELIVERY_HOUR=>$until-3600,
            self::DELIVERY_5M=>$until-300,
            self::DELIVERY_15M=>$until-900,
            self::SINCE=>max($week,self::RELEASE),
            self::READY=>max($week,self::READY_FROM),
            default=>throw new DialogueReviewReadException('invalid_arguments')
        };
        if($from>=$until)throw new DialogueReviewReadException('invalid_arguments');
        return ['f'=>$from,'t'=>$until];
    }

    public function read(string $cursor,array $period): array
    {
        require_once __DIR__.'/ManagerPreparedReplyService.php';
        if($cursor===self::READY||$cursor===self::READY_HOUR)return $this->registered($period);
        if($cursor===self::SOL_RECENT||$cursor===self::SOL_DAY||$cursor===self::SOL_WEEK)
            return self::solReport($this->generated($period,false,[],true),$period);
        $markedOnly=$cursor===self::MARKED;
        $inbound=$this->inbound($period);
        $jobs=$this->generated($period,$markedOnly);
        $delivery=in_array($cursor,[self::DELIVERY,self::DELIVERY_DAY,self::DELIVERY_HOUR,self::DELIVERY_5M,self::DELIVERY_15M],true);
        $this->events($period,$jobs,$delivery);
        if($delivery)return [
            'from_utc'=>gmdate(DATE_ATOM,$period['f']),'until_utc'=>gmdate(DATE_ATOM,$period['t']),'bounds'=>'[from,until)',
            ...$inbound,
            'generated'=>count($jobs),'input_saved_to_draft_ready_seconds'=>self::timing(array_column($jobs,'duration_ms'),count($jobs)),
            'inputs_saved_before_window'=>count(array_filter(array_column($jobs,'saved_ms'),static fn($ms)=>$ms<$period['f']*1000)),
            'inputs_missing_save_time'=>count($jobs)-count(array_column($jobs,'saved_ms')),
            'has_more'=>false,'next_cursor'=>null
        ]+GhostDelivery::report($jobs,self::timing(...));
        $empty=['generated'=>0]+self::COUNTS;
        $total=$empty;
        $cohorts=array_fill_keys(['pre_2175','since_2175_unmarked','generation_marked'],$empty);
        $tiers=array_fill_keys(['fast','default','none','unknown'],$empty+[
            'served_tier'=>array_fill_keys(['fast','default','priority','ultrafast','flex','scale','none','unknown'],0),
            'result_kind'=>array_fill_keys(['sol','local','fallback','unknown'],0),
            'focus_cabinet'=>array_fill_keys(['manager2','manager3','unknown'],0),
        ]);
        $kinds=array_fill_keys(['sol','local','fallback','unknown'],$empty);
        $modeEvidence=array_fill_keys(['recorded','absent_before_2192','absent_since_2192','invalid'],['generated'=>0,'shown'=>0]);
        $modeBoundary=gmdate('Y-m-d H:i:s',self::MODES_FROM);
        $kindDurations=[];
        $samplesByTier=array_fill_keys(array_keys($tiers),[]);
        $impressions=array_fill_keys(['manager2','manager3'],$samplesByTier);
        $stages=[];
        $managers=[];
        $cabinets=array_fill_keys(['manager2','manager3','unknown'],self::COUNTS);
        $durations=array_fill_keys(array_keys($cabinets),[]);
        $alreadyOpen=$durations;
        foreach($jobs as $job){
            $counts=['generated'=>1,'shown'=>(int)(bool)$job['shown'],'accepted'=>(int)(bool)$job['accepted']]+self::COUNTS;
            $outcome=$job['sent'];
            if($outcome!==null)$counts['sent_'.$outcome['result']]=1;
            $manager=$job['manager'];
            $managers[$manager]??=['manager_id'=>$manager?:null]+$empty;
            $tier=$job['requested_tier']??'unknown';
            if(!isset($tiers[$tier]))$tier='unknown';
            // Count the recorded outcome, never the requested speed or a guessed model.
            $kind=$job['result_kind'];
            $valid=match($kind){
                'sol','fallback'=>in_array($tier,['fast','default'],true),
                'local'=>$tier==='none',
                default=>false,
            };
            $evidence=$job['has_mode']?($valid?'recorded':'invalid'):
                ($job['at']<$modeBoundary?'absent_before_2192':'absent_since_2192');
            if(!$valid)$kind='unknown';
            ++$modeEvidence[$evidence]['generated'];
            $modeEvidence[$evidence]['shown']+=$counts['shown'];
            if(isset($job['duration_ms']))$kindDurations[$kind][]=$job['duration_ms'];
            foreach($counts as $key=>$value){
                $kinds[$kind][$key]+=$value;
                $total[$key]+=$value;
                $cohorts[$job['cohort']][$key]+=$value;
                $managers[$manager][$key]+=$value;
                $tiers[$tier][$key]+=$value;
            }
            foreach(['served_tier','result_kind','focus_cabinet'] as $field){
                $label=$field==='result_kind'?$kind:($job[$field]??'unknown');
                if($field==='served_tier'&&$tier==='none')$label='none';
                if(!isset($tiers[$tier][$field][$label]))$label='unknown';
                ++$tiers[$tier][$field][$label];
            }
            // Count a version once, even when both cabinets report it. A later
            // impression cannot repair the clock of the first receipt.
            self::sample($samplesByTier[$tier],$job,array_key_first($job['shown']),
                empty($job['already_open_ms'])?null:min($job['already_open_ms']));
            if(isset($job['stages']))$stages[$tier][]=$job['stages'];
            // Generation is independent of the UI. An impression in each cabinet
            // counts once in each, while the job contributes only once above.
            foreach($job['shown'] as $cabinet=>$at){
                ++$cabinets[$cabinet]['shown'];
                if(isset($impressions[$cabinet][$tier])){
                    self::sample($impressions[$cabinet][$tier],$job,$cabinet,$job['already_open_ms'][$cabinet]??null);
                }
                if(isset($job['shown_duration_ms'][$cabinet]))$durations[$cabinet][]=$job['shown_duration_ms'][$cabinet];
                if(isset($job['already_open_ms'][$cabinet]))$alreadyOpen[$cabinet][]=$job['already_open_ms'][$cabinet];
                if(isset($job['accepted'][$cabinet]))++$cabinets[$cabinet]['accepted'];
                if($outcome!==null&&$outcome['cabinet']===$cabinet)++$cabinets[$cabinet]['sent_'.$outcome['result']];
            }
        }
        foreach($durations as $cabinet=>$samples){
            $cabinets[$cabinet]['input_saved_to_first_shown_seconds']=self::timing($samples,$cabinets[$cabinet]['shown']);
            $open=$alreadyOpen[$cabinet];
            $cabinets[$cabinet]['already_open_input_to_first_shown_seconds']=self::timing($open,count($open));
            foreach($impressions[$cabinet]??[] as $tier=>$times){
                $n=$times['count']??0;
                $cabinets[$cabinet]['by_requested_tier'][$tier]=['shown'=>$n]+self::timings($times,$n,$n);
            }
        }
        foreach($tiers as $tier=>$counts){
            $tiers[$tier]=self::metrics($counts)+self::timings($samplesByTier[$tier],$counts['generated'],$counts['shown']);
            if(!in_array($tier,['fast','default'],true))continue;
            $rows=$stages[$tier]??[];
            $parts=['measured'=>count($rows),'unmeasured'=>$counts['generated']-count($rows)];
            foreach(['saved_to_trigger','trigger_to_worker','worker_to_request','request_to_ready'] as $i=>$name){
                $parts[$name]=array_intersect_key(self::timing(array_column($rows,$i),count($rows)),array_flip(['p50','p90','max']));
            }
            $tiers[$tier]['stages_seconds']=$parts;
        }
        foreach($kinds as $kind=>$counts){
            $kinds[$kind]=self::metrics($counts);
            $kinds[$kind]['input_saved_to_draft_ready_seconds']=self::timing($kindDurations[$kind]??[],$counts['generated'],true);
        }
        ksort($managers,SORT_NUMERIC);
        return ['from_utc'=>gmdate(DATE_ATOM,$period['f']),'until_utc'=>gmdate(DATE_ATOM,$period['t']),'bounds'=>'[from,until)',
            'unit'=>'unique_ghost_id_by_prepared_at_utc','generation_marked_only'=>$markedOnly,
            ...$inbound,
            'input_saved_to_draft_ready_seconds'=>self::timing(array_column($jobs,'duration_ms'),count($jobs),true),
            'first_shown_scope'=>'First server-confirmed impression per cabinet. Includes waiting for chat opening and reporting. Unmeasured counts shown jobs without valid clocks.',
            'already_open_scope'=>'Subset of measured first impressions where continuous foreground time reported by the client (capped at 60s) covers the entire server interval. Excludes unknown or shorter coverage. Includes reporting time.',
            'counts'=>self::metrics($total),'cohorts'=>array_map(self::metrics(...),$cohorts),
            'by_requested_tier'=>$tiers,'by_result_kind'=>$kinds,'mode_evidence'=>$modeEvidence,
            'mode_scope'=>'Recorded worker outcome per version. Missing rows split by preparation time at '.gmdate(DATE_ATOM,self::MODES_FROM).'. Unknown includes absent and inconsistent records. Fallback does not identify a provider.',
            'timing_scope'=>'Cabinet tiers cover texts shown there only. Stages require a full ordered event trace. Request to ready includes fallback and saving.',
            'tier_scope'=>'Generated texts only. None means no model request. Unknown includes missing telemetry. One first display per text across cabinets, first qualifying display for already-open timings. Last focus measures the current uninterrupted viewing period at first paint, excludes capped values and can include time before arrival. Rates within 5s use measured samples only.',
            'by_manager'=>array_map(self::metrics(...),array_values($managers)),
            'by_cabinet'=>array_map(self::metrics(...),$cabinets),
            'attribution'=>'Preparation manager or first ready take. Null means unassigned. Cabinet impressions overlap.',
            'coverage'=>'Unmarked generations may predate sent diff tracking. Missing events are unknown, never rejections.',
            'has_more'=>false,'next_cursor'=>null];
    }

    private static function sample(array &$times,array $job,?string $cabinet,?int $active): void
    {
        $times['count']=($times['count']??0)+1;
        if(isset($job['duration_ms']))$times['ready'][]=$job['duration_ms'];
        if(isset($job['shown_duration_ms'][$cabinet]))$times['shown'][]=$job['shown_duration_ms'][$cabinet];
        if(isset($job['foreground_age_ms'][$cabinet]))$times['focus'][]=$job['foreground_age_ms'][$cabinet];
        if($active===null)return;
        $times['active'][]=$active;
        $times['delivery'][]=$active-$job['duration_ms'];
    }

    private static function timings(array $times,int $prepared,int $shown): array
    {
        return [
            'input_saved_to_draft_ready_seconds'=>self::tierTiming($times['ready']??[],$prepared),
            'input_saved_to_first_shown_seconds'=>self::tierTiming($times['shown']??[],$shown),
            'last_focus_to_first_shown_seconds'=>self::tierTiming($times['focus']??[],$shown),
            'already_open_input_to_first_shown_seconds'=>self::tierTiming($times['active']??[]),
            'already_open_ready_to_first_shown_seconds'=>self::tierTiming($times['delivery']??[]),
        ];
    }

    private static function tierTiming(array $durations,?int $total=null): array
    {
        $times=self::timing($durations,$total??count($durations));
        return $times+['within_5s_rate'=>$times['measured']?round($times['within_5s']/$times['measured'],4):null];
    }

    private static function timing(array $durations,int $total,bool $targets=false): array
    {
        sort($durations,SORT_NUMERIC);
        $count=count($durations);
        $percentile=static fn(int $p)=>$count?$durations[(int)ceil($count*$p/100)-1]/1000:null;
        $timing=['measured'=>$count,'unmeasured'=>$total-$count,'p50'=>$percentile(50),'p90'=>$percentile(90),
            'max'=>$percentile(100),'within_5s'=>count(array_filter($durations,static fn(int $ms)=>$ms<=5000))];
        if($targets)$timing+=['p95'=>$percentile(95),'within_2s'=>count(array_filter($durations,static fn(int $ms)=>$ms<=2000))];
        return $timing;
    }

    // Some launch commands arrive as ordinary messages with a deep-link argument.
    private static function inputText(): string
    {
        return "LOWER(TRIM(REPLACE(REPLACE(REPLACE(COALESCE(s.text,''),CHAR(9),' '),CHAR(10),' '),CHAR(13),' ')))";
    }

    private function inbound(array $period): array
    {
        $customer=ManagerPreparationEligibility::customerSql('s',$this->mysql?'mysql':'sqlite');
        $clock=ConversationRecordClock::sql('s.metadata_json',$this->mysql);
        $integer=$this->mysql?'SIGNED':'INTEGER';
        $text=self::inputText();
        $bounds=[$period['f'],$period['t']-1];
        // Avoid parsing every field in historical LONGTEXT on MySQL. Keep the
        // canonical typed clock check for every candidate, including backfills.
        $prefilter=$this->mysql?"AND CASE WHEN JSON_VALID(s.metadata_json)
            THEN JSON_EXTRACT(s.metadata_json,'$._recorded_clock.unix') END BETWEEN CAST(? AS SIGNED) AND CAST(? AS SIGNED)":'';
        $stamp=$this->immediateStamp("CASE WHEN JSON_VALID(s.metadata_json) THEN s.metadata_json ELSE '{}' END");
        // Classify only unconfirmed attempts. Never read past the snapshot to infer a late dispatch.
        $q=($this->query)("SELECT channel,receipt,COUNT(*) AS n FROM (
            SELECT c.channel,CASE WHEN EXISTS (SELECT 1 FROM manager_ghost_trigger_latency t
                    WHERE t.incoming_message_id=s.id AND t.trigger_source='event'
                    AND t.trigger_attempt_ms>=($clock)*1000 AND t.trigger_attempt_ms<CAST(? AS $integer))
                THEN 'attempted'
                WHEN $stamp THEN CASE WHEN $text='' THEN 'empty_stamped' ELSE 'text_stamped' END
                WHEN $text='' THEN 'empty_unstamped' ELSE 'text_unstamped' END AS receipt
            FROM messages s
            JOIN conversations c ON c.id=s.conversation_id AND c.channel=s.channel
            JOIN customer_channels cc ON cc.id=c.customer_channel_id AND cc.customer_id=c.customer_id
                AND cc.project_key=c.project_key AND cc.channel=c.channel
            JOIN projects p ON p.project_key=c.project_key
            WHERE c.project_key='anytour' AND p.is_active=1 AND c.is_test=0 AND c.channel IN ('max','telegram')
                AND NOT ".InternalOwnerDialogueScope::conversationSql('c')." $prefilter AND $customer
                AND $clock BETWEEN CAST(? AS $integer) AND CAST(? AS $integer)
                AND $text<>'/start' AND $text NOT LIKE '/start %' AND $text NOT LIKE '/start@%'
            ) AS inputs GROUP BY channel,receipt",[$period['t']*1000,...($this->mysql?$bounds:[]),...$bounds]);
        $counts=['max'=>0,'telegram'=>0];$attempted=0;
        $gaps=array_fill_keys(array_keys($counts),['empty_stamped'=>0,'empty_unstamped'=>0,'text_stamped'=>0,'text_unstamped'=>0]);
        while($row=$q->fetch(PDO::FETCH_ASSOC)){
            $n=(int)$row['n'];
            $counts[$row['channel']]+=$n;
            if($row['receipt']==='attempted')$attempted+=$n;
            else $gaps[$row['channel']][$row['receipt']]=$n;
        }
        $q->closeCursor();
        return [
            'inbound_customer_messages'=>array_sum($counts),'inbound_by_channel'=>$counts,
            'inbound_with_event_attempt'=>$attempted,'inbound_without_event_attempt'=>array_sum($counts)-$attempted,
            'inbound_without_event_attempt_by_channel'=>$gaps,
            'inbound_scope'=>'Full window, including bot stage and media, verified recording times only. Excludes bots, spam, buttons and /start. '
                .'An attempt requires an event from the recorded second until the window closes. Later dispatches and missing telemetry remain unconfirmed. '
                .'Text includes stored attachment labels. Stamped means the recorder marked immediate preparation. Worker entry requires separate evidence.',
        ];
    }

    private static function metrics(array $counts): array
    {
        if(isset($counts['generated']))$counts['shown_per_generated']=$counts['generated']?round($counts['shown']/$counts['generated'],4):null;
        $counts['accepted_per_shown']=$counts['shown']?round($counts['accepted']/$counts['shown'],4):null;
        $counts['shown_without_verified_send']=$counts['shown']-$counts['sent_exact']-$counts['sent_edited']-$counts['sent_replaced'];
        return $counts;
    }

    private static function automaticJobs(int $cid,int $input): array
    {
        $prefix=ManagerPreparedReplyService::AUTOMATIC_JOB_PREFIX;
        $ids=[ManagerPreparedReplyService::automaticJobId($cid,$input)];
        foreach(self::HISTORICAL_CONTRACTS as $contract)
            $ids[]=$prefix.substr(hash('sha256',serialize([$cid,$input,$contract])),strlen($prefix));
        return array_unique($ids);
    }

    private function immediateStamp(string $json): string
    {
        $integer=$this->mysql?" IN ('INTEGER','UNSIGNED INTEGER')":"='integer'";
        return $this->type($json,'_ghost_quiet_ms').$integer.' AND '.$this->field($json,'_ghost_quiet_ms')
            .($this->mysql?"='0'":'=0');
    }

    /** Project two integer stamps and a finite routing hint, never a payload. */
    private function webhookProjection(): string
    {
        $json="CASE WHEN JSON_VALID(s.metadata_json) THEN s.metadata_json ELSE '{}' END";
        $key='_webhook_clock_ms';
        $array=$this->mysql?"JSON_LENGTH($json,'$.$key')=2":"JSON_ARRAY_LENGTH($json,'$.$key')=2";
        $integer=$this->mysql?" IN ('INTEGER','UNSIGNED INTEGER')":"='integer'";
        $valid=$array.' AND '.$this->type($json,$key.'[0]').$integer.' AND '.$this->type($json,$key.'[1]').$integer;
        $type=$this->field($json,'type');
        if($this->mysql)$type="CAST($type AS BINARY)";
        $marker=$this->type($json,'_ghost_before_handoff');
        $early=$this->mysql?"$marker='BOOLEAN' AND ".$this->field($json,'_ghost_before_handoff')."='true'":"$marker='true'";
        $native=$this->immediateStamp($json);
        return 'CASE WHEN '.$valid.' THEN '.$this->field($json,$key.'[0]').' END AS received_ms,'
            .'CASE WHEN '.$valid.' THEN '.$this->field($json,$key.'[1]').' END AS recorded_ms,'
            ."CASE WHEN $native THEN 1 ELSE 0 END AS immediate_input,"
            ."CASE WHEN t.queue_lane='waiting' AND $native THEN CASE
                WHEN $type='contact' THEN 'contact'
                WHEN $type='message' AND $early THEN 'handoff_message'
                WHEN $type='message' AND $marker IS NULL THEN 'waiting_message' END END AS waiting_path";
    }

    // #2194 sync on APP, run 50672658477. Exclude both boundary seconds from inference.
    // Only the original event knows the lane. A worker or retry may see a different owner.
    private static function waitingPath(array $e): string
    {
        $attempt=(int)$e['trigger_attempt_ms'];
        if($attempt<1797797148000)return 'before_2194';
        $received=(int)$e['received_ms'];$recorded=(int)$e['recorded_ms'];
        if($received<1797797170000||$received>$recorded||$recorded-$received>120000
            ||intdiv($recorded,1000)!==(int)$e['recorded']||$recorded>$attempt
            ||($e['saved_ms']!==null&&($recorded>(int)$e['saved_ms']||(int)$e['saved_ms']>$attempt)))return 'unverified';
        return $e['waiting_path']??'unverified';
    }

    private static function dispatchSummary(array $delays,array $slow): array
    {
        return ['registered'=>count($delays),'over_5s_ready'=>count($slow),
            'saved_to_event_seconds'=>self::timing(array_filter($delays,'is_int'),count($delays)),
            'slow_ready_saved_to_event_seconds'=>self::timing(array_filter($slow,'is_int'),count($slow))];
    }

    /** Only explicit false/null outcomes with a known action can explain a missing text. */
    private function actionProjection(): string
    {
        $text=$this->mysql?'CONVERT(r.proposal_json USING utf8mb4)':'CAST(r.proposal_json AS TEXT)';
        $json="CASE WHEN JSON_VALID($text) THEN $text ELSE '{}' END";
        $no=$this->mysql?$this->type($json,'should_draft')."='BOOLEAN' AND ".$this->field($json,'should_draft')."='false'"
            :$this->type($json,'should_draft')."='false'";
        $action=$this->field($json,'next_action');
        return "CASE WHEN $no AND ".$this->type($json,'draft').($this->mysql?"='NULL'":"='null'")
            ." AND $action IN ('".implode("','",self::ACTIONS)."') THEN $action END AS decision";
    }

    /** A cron recovery cannot move a waiting input to the assigned lane. */
    private function registered(array $period): array
    {
        $customer=ManagerPreparationEligibility::customerSql('s',$this->mysql?'mysql':'sqlite');
        $clock=ConversationRecordClock::sql('s.metadata_json',$this->mysql);
        $integer=$this->mysql?'SIGNED':'INTEGER';
        $text=self::inputText();
        // Drive this read from the indexed attempt window and fetch messages only by primary key.
        $join=$this->mysql?'FORCE INDEX (manager_ghost_trigger_window) STRAIGHT_JOIN':'CROSS JOIN';
        $q=($this->query)("SELECT t.incoming_message_id,t.trigger_source,t.trigger_attempt_ms,t.queue_lane,t.stop_stage,
                t.job_id,t.has_draft,t.saved_ms,t.ready_ms,t.worker_enter_ms,t.claimed_ms,t.sol_request_ms,
                t.job_lookup_started_ms,t.job_lookup_finished_ms,g.decided_ms,m.fallback_attempted,m.ttfb_ms,m.total_ms,
                g.result_kind,g.requested_tier,c.id AS cid,$clock AS recorded,
                r.prepared_at,".$this->actionProjection().",".$this->webhookProjection()."
            FROM manager_ghost_trigger_latency t $join messages s ON s.id=t.incoming_message_id
            LEFT JOIN manager_ghost_modes g ON g.job_id=t.job_id
            LEFT JOIN manager_ghost_sol_metrics m ON g.result_kind='failed' AND m.job_id=t.job_id
                AND m.request_started_ms=t.sol_request_ms
            LEFT JOIN manager_prepared_replies r ON t.has_draft=0 AND r.job_id=t.job_id AND r.conversation_id=s.conversation_id
                AND r.project_key='anytour' AND r.status='ready' AND r.purpose='background' AND r.ghost_id IS NULL
            JOIN conversations c ON c.id=s.conversation_id AND c.channel=s.channel
            JOIN customer_channels cc ON cc.id=c.customer_channel_id AND cc.customer_id=c.customer_id
                AND cc.project_key=c.project_key AND cc.channel=c.channel
            JOIN projects p ON p.project_key=c.project_key
            WHERE t.trigger_attempt_ms>=? AND t.trigger_attempt_ms<? AND t.trigger_source IN ('event','cron')
                AND c.project_key='anytour' AND p.is_active=1 AND c.is_test=0 AND c.channel IN ('max','telegram')
                AND NOT ".InternalOwnerDialogueScope::conversationSql('c')." AND $customer
                AND $clock BETWEEN CAST(? AS $integer) AND CAST(? AS $integer)
                AND $text<>'' AND $text<>'/start' AND $text NOT LIKE '/start %' AND $text NOT LIKE '/start@%'
            ORDER BY t.trigger_attempt_ms,t.incoming_message_id LIMIT ".($this->limit+1),[$period['f']*1000,$period['t']*1000,$period['f'],$period['t']-1]);
        $inputs=[];$n=0;
        while($row=$q->fetch(PDO::FETCH_ASSOC)){
            if(++$n>$this->limit)throw new DialogueReviewReadException('source_limit');
            $id=(int)$row['incoming_message_id'];
            $inputs[$id]['candidates']??=self::automaticJobs((int)$row['cid'],$id);
            if($row['trigger_source']==='event')$inputs[$id]['event']??=$row;
            if(in_array($row['job_id'],$inputs[$id]['candidates'],true))
                $inputs[$id]['claims'][$row['job_id']]=$row;
            if(in_array($row['stop_stage'],self::STOPS,true))$inputs[$id]['stop']=$row['stop_stage'];
        }
        $q->closeCursor();
        $lanes=array_fill_keys(['mine','waiting','ai'],['registered'=>0,'ready'=>0,'without_verified_draft_by_reason'=>[],
            'no_draft_by_action'=>[],'failed_by_stage_and_tier'=>[],'failed_by_trace'=>[]]);
        $inputs=array_filter($inputs,static fn($input)=>isset($lanes[$input['event']['queue_lane']??'']));
        // A rollout can leave several valid keys for one input. Text may commit before its trace.
        $selected=[];
        foreach($inputs as $input)foreach($input['candidates'] as $candidate)$selected[]=$candidate;
        $jobs=$inputs?$this->generated($period,true,$selected):[];
        $samples=$webhook=$slow=$dispatch=$late=$paths=$latePaths=[];
        foreach($inputs as $input){
            $event=$input['event'];$lane=$event['queue_lane'];++$lanes[$lane]['registered'];
            $claims=$input['claims']??[];
            $id=null;
            foreach($input['candidates'] as $candidate){
                if(!isset($jobs[$candidate])||$jobs[$candidate]['cid']!==(int)$event['cid']
                    ||$jobs[$candidate]['at']<gmdate('Y-m-d H:i:s',(int)$event['recorded']))continue;
                // Prefer the first verified text. Current key breaks same-second ties.
                if($id===null||$jobs[$candidate]['at']<$jobs[$id]['at'])$id=$candidate;
            }
            // Never attribute another version's clocks to the chosen text.
            $claim=$id===null?($claims[array_key_first($claims)]??null):($claims[$id]??null);
            $saved=(int)$event['saved_ms'];$ready=(int)($claim['ready_ms']??0);
            $attempt=(int)$event['trigger_attempt_ms'];
            $delay=$saved>=(int)$event['recorded']*1000&&$saved<=$attempt
                &&($event['recorded_ms']===null||(int)$event['recorded_ms']<=$saved)?$attempt-$saved:null;
            $dispatch[$lane][]=$delay;
            if($lane==='waiting'){
                $path=self::waitingPath($event);
                $paths[$path][]=$delay;
            }
            $outcome=$claim['has_draft']??null;
            if($id!==null){
                ++$lanes[$lane]['ready'];
                if((int)$outcome!==1||$ready<(int)$claim['trigger_attempt_ms']||$ready>=$period['t']*1000
                    ||gmdate('Y-m-d H:i:s',intdiv($ready,1000))<$jobs[$id]['at'])continue;
                if($delay!==null&&$attempt<=$ready){
                    $samples[$lane][]=$ready-$saved;
                    if($ready-$saved>5000){
                        $late[$lane][]=$delay;
                        if($lane==='waiting')$latePaths[$path][]=$delay;
                        if(($trace=self::slowTrace($event,$claim))!==null)$slow[$lane][]=$trace;
                    }
                }
                $received=(int)$event['received_ms'];$recorded=(int)$event['recorded_ms'];
                if($received>0&&$received<=$recorded&&$recorded-$received<=120000&&intdiv($recorded,1000)===(int)$event['recorded']
                    &&$recorded<=$attempt&&$attempt<=(int)$claim['trigger_attempt_ms']
                    &&($event['saved_ms']===null||($recorded<=$saved&&$saved<=$attempt)))$webhook[$lane][]=$ready-$received;
                continue;
            }
            $reason=match(true){
                (int)$outcome===1=>'draft_unverified',
                $outcome!==null&&(int)$outcome===0&&$ready>=(int)$claim['trigger_attempt_ms']&&$ready<$period['t']*1000=>'no_draft',
                in_array($claim['result_kind']??null,['stale','failed'],true)=>$claim['result_kind'],
                $claim!==null=>'claim_without_confirmed_result',
                isset($input['stop'])=>$input['stop'],
                $event['worker_enter_ms']===null=>'worker_unconfirmed',
                default=>'unknown',
            };
            $counts=&$lanes[$lane]['without_verified_draft_by_reason'];
            $counts[$reason]=($counts[$reason]??0)+1;
            unset($counts);
            if($reason==='failed'){
                // Use the claimed attempt alone. A prior busy worker cannot explain the final failure.
                $stage=match($claim['stop_stage']){
                    'model_deadline_exceeded'=>match(true){
                        $claim['requested_tier']==='none'&&$claim['sol_request_ms']===null=>'deadline_before_request',
                        in_array($claim['requested_tier'],['fast','default'],true)
                            &&(int)$claim['sol_request_ms']>=(int)$claim['trigger_attempt_ms']=>'deadline_after_request',
                        default=>'deadline_unconfirmed_stage',
                    },
                    'context_failed','proposal_invalid','completion_failed'=>$claim['stop_stage'],
                    default=>in_array($claim['stop_stage'],ManagerGhostTriggerLatency::PROVIDER_ERRORS,true)?$claim['stop_stage']:'unknown',
                };
                $tier=in_array($claim['requested_tier'],['none','fast','default'],true)?$claim['requested_tier']:'unknown';
                $bucket=&$lanes[$lane]['failed_by_stage_and_tier'][$stage];
                $bucket[$tier]=($bucket[$tier]??0)+1;
                unset($bucket);
                if(in_array($stage,['deadline_before_request','deadline_after_request','provider_unavailable'],true)){
                    self::countFailure($lanes[$lane]['failed_by_trace'],$stage,$event,$claim,$period['t']*1000);
                }
            }
            if($reason==='no_draft'){
                $valid=(int)$claim['trigger_attempt_ms']>=max((int)$event['trigger_attempt_ms'],(int)$event['recorded']*1000)
                    &&$claim['prepared_at']>=gmdate('Y-m-d H:i:s',intdiv((int)$claim['trigger_attempt_ms'],1000))
                    &&$claim['prepared_at']<=gmdate('Y-m-d H:i:s',intdiv($ready,1000))
                    &&in_array($claim['decision'],self::ACTIONS,true);
                $action=$valid?$claim['decision']:'unknown';
                $lanes[$lane]['no_draft_by_action'][$action]=($lanes[$lane]['no_draft_by_action'][$action]??0)+1;
            }
        }
        foreach($lanes as $lane=>$counts){
            $timing=self::timing($samples[$lane]??[],$counts['ready'],true);
            $elapsed=self::timing($webhook[$lane]??[],$counts['ready']);
            $over=$timing['measured']-$timing['within_5s'];
            $lanes[$lane]+=['ready_per_registered'=>$counts['registered']?round($counts['ready']/$counts['registered'],4):null,
                'without_verified_draft'=>$counts['registered']-$counts['ready'],
                'first_dispatch'=>self::dispatchSummary($dispatch[$lane]??[],$late[$lane]??[]),
                'input_saved_to_draft_ready_seconds'=>$timing+['over_5s'=>$over],
                'over_5s_stages_seconds'=>self::slowStages($slow[$lane]??[],$over),
                'webhook_to_draft_ready_seconds'=>$elapsed+['over_5s'=>$elapsed['measured']-$elapsed['within_5s']]];
        }
        foreach(['before_2194','waiting_message','handoff_message','contact','unverified'] as $path){
            $lanes['waiting']['first_dispatch']['waiting_paths'][$path]=self::dispatchSummary($paths[$path]??[],$latePaths[$path]??[]);
        }
        return ['from_utc'=>gmdate(DATE_ATOM,$period['f']),'until_utc'=>gmdate(DATE_ATOM,$period['t']),'bounds'=>'[from,until)',
            'unit'=>'unique_registered_customer_input','by_lane'=>$lanes,
            'dispatch_scope'=>'Save to first event for all registered inputs, including no draft. Slow subset uses measured save to ready over 5s. Waiting paths split attempts before #2194 from native receipts after sync. Handoff means input stamped in AI. Contact identifies the input type only. Rollout and missing evidence remain unverified.',
            'slow_scope'=>'Saved to ready over 5s. Complete traces use first event and the attempt that prepared the text. Request to ready includes fallback and saving. Stage percentiles are independent.',
            'failure_scope'=>'Confirmed deadline stages and provider_unavailable only. Source and #2240 sync period use the claimed attempt. Before request, first stamp at or past 3500 ms from receipt. After request, age at Sol request plus reported transfer ms. Fallback records the path only. No TTFB means no recorded first byte.',
            'coverage'=>'Text inputs with recorded event lanes in this window. Original routing only. Excludes untracked inputs. Reasons can include unfinished work. Readiness is independent of display.',
            'has_more'=>false,'next_cursor'=>null];
    }

    private static function countFailure(array &$counts,string $stage,array $event,array $claim,int $until): void
    {
        // APP sync #2240, run 51366470130. Include both boundary seconds in the uncertain interval.
        // Attempt time alone cannot identify the worker binary.
        $attempt=(int)$claim['trigger_attempt_ms'];
        $era=$attempt<1798039555000?'before_2240':($attempt<1798039663000?'sync_2240':'after_2240');
        $bucket=&$counts[$stage][$claim['trigger_source']][$era];
        $before=$stage==='deadline_before_request';
        [$phase,$path]=self::failureTrace($event,$claim,$before,$until)??['unverified','unverified'];
        if(!$before)$bucket=&$bucket[$phase];
        $key=$before?$phase:$path;
        $bucket[$key]=($bucket[$key]??0)+1;
    }

    /** The first observed threshold crossing does not identify a lock, a slow query or a provider fault. */
    private static function failureTrace(array $event,array $claim,bool $before,int $until): ?array
    {
        $received=(int)$event['received_ms'];$recorded=(int)$event['recorded_ms'];
        if(!$event['immediate_input']||$received<=0||$recorded-$received>120000
            ||intdiv($recorded,1000)!==(int)$event['recorded']||$claim['ready_ms']!==null||$claim['has_draft']!==null)return null;
        $marks=['recorded'=>$recorded,'saved'=>$event['saved_ms'],'first_event'=>$event['trigger_attempt_ms'],
            'attempt'=>$claim['trigger_attempt_ms'],'worker'=>$claim['worker_enter_ms']];
        if($claim['trigger_source']==='event'){
            $marks+=['lookup_start'=>$claim['job_lookup_started_ms'],'lookup_end'=>$claim['job_lookup_finished_ms']];
        }
        $marks+=['claim'=>$claim['claimed_ms'],'decision'=>$claim['decided_ms']];
        $last=$received;$phase=null;
        foreach($marks as $name=>$stamp){
            $lastStamp=(int)$stamp;
            if($lastStamp<$last||$lastStamp>=$until)return null;
            if($lastStamp-$received>=3500)$phase??=$name;
            $last=$lastStamp;
        }
        if($before)return [$phase??'after_decision',null];

        // The join binds one exact request on this job. Never substitute metrics of a retry or a ready text.
        $request=(int)$claim['sol_request_ms'];
        $fallback=$claim['fallback_attempted'];$ttfb=$claim['ttfb_ms'];$total=$claim['total_ms'];
        if(!in_array($claim['requested_tier'],['fast','default'],true)||$request<$last||$request>=$until
            ||!in_array($fallback,[0,1,'0','1'],true)
            ||($ttfb!==null&&(!ctype_digit((string)$ttfb)||$total===null||(int)$ttfb>(int)$total)))return null;
        $path=((int)$fallback?'fallback':'primary').($ttfb===null?'_no_ttfb':'_ttfb');
        // A matched path flag can survive an unavailable transfer measurement.
        if($total===null)return ['unverified',$path];
        if(!ctype_digit((string)$total)||(int)$total>=$until-$request)return null;
        $age=$request-$received+(int)$total;
        return [$age<3500?'lt_3500':($age<6000?'3500_to_5999':'ge_6000'),$path];
    }

    // Keep the original event clock even after a retry. Only the successful attempt owns the remaining stamps.
    private static function slowTrace(array $event,array $claim): ?array
    {
        $first=(int)$event['trigger_attempt_ms'];$attempt=(int)$claim['trigger_attempt_ms'];
        $worker=(int)$claim['worker_enter_ms'];$claimed=(int)$claim['claimed_ms'];
        $request=(int)$claim['sol_request_ms'];$ready=(int)$claim['ready_ms'];
        if($claim['result_kind']==='local'||$attempt<$first||$worker<$attempt||$claimed<$worker
            ||$request<$claimed||$ready<$request)return null;
        $path=$claim['trigger_source']==='cron'?'cron':($event['job_id']===$claim['job_id']?'first_event':'retry_event');
        return [$first-(int)$event['saved_ms'],$attempt-$first,$worker-$attempt,$request-$worker,$ready-$request,$path];
    }

    private static function slowStages(array $rows,int $over): array
    {
        $paths=['first_event'=>0,'retry_event'=>0,'cron'=>0];
        foreach($rows as $row)++$paths[$row[5]];
        $summary=['measured'=>count($rows),'unmeasured'=>$over-count($rows),'by_attempt'=>$paths];
        foreach(['saved_to_event','event_to_attempt','attempt_to_worker','worker_to_request','request_to_ready'] as $i=>$name){
            $summary[$name]=array_intersect_key(self::timing(array_column($rows,$i),count($rows)),array_flip(['p50','p90','max']));
        }
        return $summary;
    }

    /** Aggregate only verified Sol drafts. Provider time is HTTP wall time, not token latency. */
    private static function solReport(array $jobs,array $period): array
    {
        $tiers=['fast'=>[],'default'=>[]];
        foreach($jobs as $job){
            $tier=$job['requested_tier'];
            if(!isset($tiers[$tier])||$job['result_kind']!=='sol')continue;
            $tiers[$tier][]=$job;
        }
        foreach($tiers as &$rows){
            $groups=[];$served=[];$n=count($rows);
            $known=$tokens=$cached=0;
            foreach($rows as $job){
                $m=$job['transport'];
                $actual=in_array($job['served_tier'],['fast','priority','default','ultrafast','flex','scale'],true)
                    ?$job['served_tier']:'unknown';
                $served[$actual]=($served[$actual]??0)+1;
                if($m['fallback_attempted']===null||(int)$m['fallback_attempted']!==0)continue;
                $input=$m['input_tokens'];$hit=$m['cached_tokens'];$output=$m['output_tokens'];
                $cache='unknown';
                if($input!==null&&$hit!==null&&(int)$hit>=0&&(int)$input>0&&(int)$hit<=(int)$input){
                    ++$known;$tokens+=(int)$input;$cached+=(int)$hit;
                    $cache=(int)$hit===0?'miss':((int)$hit*2>=(int)$input?'at_least_half':'under_half');
                }
                if($m['total_ms']===null||(int)$m['total_ms']<0)continue;
                $http=(int)$m['total_ms'];
                $groups['http'][]=$http;
                $groups['cache_'.$cache][]=$http;
                $groups['served_'.$actual][]=$http;
                if($m['ttfb_ms']!==null&&(int)$m['ttfb_ms']>=0&&(int)$m['ttfb_ms']<=$http)
                    $groups['http_first_byte'][]=(int)$m['ttfb_ms'];
                if(isset($job['stages'])&&$job['stages'][3]>=$http
                    &&(int)$m['request_started_ms']===(int)$m['sol_request_ms'])
                    $groups['outside_http'][]=$job['stages'][3]-$http;
                if($input===null||(int)$input<=0||$output===null||(int)$output<0)continue;
                $in=(int)$input<=4096?'le4096':((int)$input<=8192?'4097_8192':'gt8192');
                $out=(int)$output<=64?'le64':((int)$output<=128?'65_128':'gt128');
                $groups['input_'.$in][]=$http;
                $groups['output_'.$out][]=$http;
                $groups['matched_'.$actual.'_'.$in.'_'.$out.'_'.$cache][]=$http;
            }
            $summary=[];
            foreach($groups as $key=>$values){
                $summary[$key]=array_intersect_key(self::timing($values,count($values),true),
                    array_flip(['measured','p50','p90','within_2s']));
            }
            $rows=['generated'=>$n,'served_tier'=>$served,'cache_known'=>$known,
                'input_tokens_with_known_cache'=>$tokens,'cached_tokens'=>$cached,
                'ready_seconds'=>self::timing(array_column($rows,'duration_ms'),$n,true),
                'seconds'=>$summary];
        }
        unset($rows);
        return ['from_utc'=>gmdate(DATE_ATOM,$period['f']),'until_utc'=>gmdate(DATE_ATOM,$period['t']),
            'bounds'=>'[from,until)','by_requested_tier'=>$tiers,
            'unit'=>'unique_verified_sol_draft_by_prepared_at_utc',
            'coverage'=>'Ready from saved input. HTTP only without fallback. First byte is not first token. Outside HTTP requires paired event clocks. Matched groups use served tier, input tokens, output tokens and cached input share. Missing groups have no samples.',
            'has_more'=>false,'next_cursor'=>null];
    }

    /** Only the prepared page's verified sends. Never expose the event, actor or version key. */
    public function comparisons(array $period,array $selected): array
    {
        // An empty selection means all jobs to generated(), so never forward an empty page.
        if(!$selected)return [];
        if(count($selected)>25)throw new DialogueReviewReadException('source_limit');
        require_once __DIR__.'/ManagerPreparedReplyService.php';
        $jobs=$this->generated($period,false,$selected);
        $this->events($period,$jobs,comparisons:true);
        $links=[];
        foreach($jobs as $id=>$job){
            $sent=$job['sent'];
            if($sent===null)continue;
            $cabinet=$sent['cabinet'];
            $links[$id]=['cabinet'=>$cabinet,'result'=>$sent['result'],'message_id'=>$sent['message_id'],
                'shown_at_utc'=>gmdate(DATE_ATOM,$job['shown'][$cabinet]),'sent_at_utc'=>gmdate(DATE_ATOM,$sent['recorded'])];
        }
        return $links;
    }

    private function generated(array $period,bool $markedOnly,array $selected=[],bool $sol=false): array
    {
        // The proposal is VARBINARY in production. Project only eligibility in
        // SQL, never proposal bytes. Dates here were explicitly written in UTC.
        $text=$this->mysql?'CONVERT(r.proposal_json USING utf8mb4)':'CAST(r.proposal_json AS TEXT)';
        $json="CASE WHEN JSON_VALID($text) THEN $text ELSE '{}' END";
        $draft=$this->field($json,'draft');
        $action=$this->field($json,'next_action');
        $yes=$this->mysql?$this->type($json,'should_draft')."='BOOLEAN' AND ".$this->field($json,'should_draft')."='true'"
            :$this->type($json,'should_draft')."='true'";
        $string=$this->mysql?"'STRING'":"'text'";
        $filter=$markedOnly?' AND r.ghost_id IS NOT NULL':'';
        if($selected)$filter.=' AND r.job_id IN ('.implode(',',array_fill(0,count($selected),'?')).')';
        $columns=$sol?',g.output_tokens,s.input_tokens,s.cached_tokens,s.fallback_attempted,s.ttfb_ms,s.total_ms,s.request_started_ms':'';
        $metrics=$sol?'LEFT JOIN manager_ghost_sol_metrics s ON s.job_id=r.job_id':'';
        $q=($this->query)("SELECT r.job_id,r.ghost_id,r.proposal_sha256,r.conversation_id,r.manager_id,r.prepared_at,
                r.latest_message_id,t.incoming_message_id,t.saved_ms,t.ready_ms,
                t.trigger_source,t.trigger_attempt_ms,t.worker_enter_ms,t.sol_request_ms,
                g.job_id IS NOT NULL AS has_mode,g.requested_tier,g.served_tier,g.result_kind,g.focus_cabinet $columns
            FROM manager_prepared_replies r JOIN conversations c ON c.id=r.conversation_id AND c.project_key=r.project_key
            LEFT JOIN manager_ghost_trigger_latency t ON t.job_id=r.job_id AND t.has_draft=1
            LEFT JOIN manager_ghost_modes g ON g.job_id=r.job_id
            $metrics
            JOIN customer_channels cc ON cc.id=c.customer_channel_id AND cc.customer_id=c.customer_id
                AND cc.project_key=c.project_key AND cc.channel=c.channel
            JOIN projects p ON p.project_key=c.project_key
            WHERE r.project_key='anytour' AND p.is_active=1 AND c.is_test=0 AND c.channel IN ('max','telegram')
                AND NOT ".InternalOwnerDialogueScope::conversationSql('c')."
                AND r.status='ready' AND r.purpose='background' AND r.prepared_at>=? AND r.prepared_at<?
                AND r.job_id LIKE ? $filter AND $yes AND ".$this->type($json,'draft')."=$string
                AND TRIM(REPLACE(REPLACE(REPLACE($draft,CHAR(9),''),CHAR(10),''),CHAR(13),''))<>''
                AND ".$this->type($json,'next_action')."=$string AND $action NOT IN ('','no_contact')
            LIMIT ".($this->limit+1),[gmdate('Y-m-d H:i:s',$period['f']),gmdate('Y-m-d H:i:s',$period['t']),
                ManagerPreparedReplyService::AUTOMATIC_JOB_PREFIX.'%',...$selected]);
        $jobs=[];$n=0;
        while($row=$q->fetch(PDO::FETCH_ASSOC)){
            if(++$n>$this->limit)throw new DialogueReviewReadException('source_limit');
            $id=$row['job_id'];$hash=$row['proposal_sha256'];
            if(!preg_match('/\A[a-f0-9]{64}\z/D',$id)||!ManagerPreparedReplyService::isAutomaticJob($id)
                ||!is_string($hash)||!preg_match('/\A[a-f0-9]{64}\z/D',$hash))continue;
            $ghost=ManagerPreparedReplyService::ghostId($id,$hash);
            $marked=$row['ghost_id']!==null;
            if($marked&&!hash_equals($ghost,$row['ghost_id']))throw new DialogueReviewReadException('source_changed');
            $cohort=$marked?'generation_marked':($row['prepared_at']<gmdate('Y-m-d H:i:s',self::RELEASE)?'pre_2175':'since_2175_unmarked');
            $jobs[$id]=['ghost'=>$ghost,'cid'=>(int)$row['conversation_id'],'manager'=>(int)$row['manager_id'],
                'has_mode'=>(bool)$row['has_mode'],'at'=>$row['prepared_at'],'cohort'=>$cohort,'shown'=>[],'accepted'=>[],'sent'=>null,
                'requested_tier'=>$row['requested_tier'],'served_tier'=>$row['served_tier'],
                'result_kind'=>$row['result_kind'],'focus_cabinet'=>$row['focus_cabinet']];
            if($sol)$jobs[$id]['transport']=$row;
            // A handoff greeting can be the latest message. Require a verified input binding in that case.
            $input=(int)$row['incoming_message_id'];
            $saved=(int)$row['saved_ms'];$ready=(int)$row['ready_ms'];
            if($input>0&&$saved>0&&$ready>=$saved&&($input===(int)$row['latest_message_id']
                ||in_array($id,self::automaticJobs((int)$row['conversation_id'],$input),true))){
                $jobs[$id]['saved_ms']=$saved;
                $jobs[$id]['duration_ms']=$ready-$saved;
                $trigger=(int)$row['trigger_attempt_ms'];$worker=(int)$row['worker_enter_ms'];$request=(int)$row['sol_request_ms'];
                if($row['trigger_source']==='event'&&$saved<=$trigger&&$trigger<=$worker&&$worker<=$request&&$request<=$ready
                    &&$ready<$period['t']*1000&&gmdate('Y-m-d H:i:s',intdiv($ready,1000))>=$row['prepared_at']){
                    $jobs[$id]['stages']=[$trigger-$saved,$worker-$trigger,$request-$worker,$ready-$request];
                }
            }
        }
        $q->closeCursor();
        return $jobs;
    }

    private function field(string $json,string $key): string
    {
        $value="JSON_EXTRACT($json,'$.$key')";
        return $this->mysql?"JSON_UNQUOTE($value)":$value;
    }

    private function type(string $json,string $key): string
    {
        return $this->mysql?"JSON_TYPE(JSON_EXTRACT($json,'$.$key'))":"JSON_TYPE($json,'$.$key')";
    }

    private function events(array $period,array &$jobs,bool $delivery=false,bool $comparisons=false): void
    {
        if(!$jobs)return;
        $ids=array_values(array_unique(array_column($jobs,'cid')));
        $scope=implode(',',array_fill(0,count($ids),'?'));
        $clock=ConversationRecordClock::sql('s.payload_json',$this->mysql);
        $json="CASE WHEN JSON_VALID(s.payload_json) THEN s.payload_json ELSE '{}' END";
        $job=$this->field($json,'job_id');
        // A busy conversation's unrelated jobs must not exhaust the page's event budget.
        $selected=$comparisons?array_keys($jobs):[];
        $filter=$selected?' AND '.$job.' IN ('.implode(',',array_fill(0,count($selected),'?')).')':'';
        $message=$this->field($json,'message_id');
        $integer=$this->mysql?'SIGNED':'INTEGER';
        $ready=$this->mysql?$this->type($json,'ready')."='BOOLEAN' AND ".$this->field($json,'ready')."='true'"
            :$this->type($json,'ready')."='true'";
        $accepted=$this->field($json,'accepted');
        $shown=$this->field($json,'shown_ms');
        $foreground=$this->field($json,'foreground_ms');
        // MySQL reports positive epoch milliseconds parsed from JSON as UNSIGNED INTEGER.
        $intType=$this->mysql?" IN ('INTEGER','UNSIGNED INTEGER')":"='integer'";
        $bool=$this->mysql?"='BOOLEAN'":" IN ('true','false')";
        // Keep the historical row budget and projection unchanged for other reports.
        $stages="'manager_ghost_accepted','manager_ghost_sent_diff'";
        $extra='';
        if($delivery){
            $stages="'manager_ghost_observed','manager_ghost_received','manager_ghost_blocked','manager_ghost_visible'";
            $reason=$this->field($json,'reason');
            $extra="CASE WHEN $reason IN ('".implode("','",GhostDelivery::REASONS)."') THEN $reason END AS obstacle,
                CASE WHEN ".$this->type($json,'stage_ms')."$intType THEN ".$this->field($json,'stage_ms')." END AS stage_ms,
                CASE WHEN ".$this->type($json,'render_ms')."$intType THEN ".$this->field($json,'render_ms')." END AS render_ms,";
        }
        $sql="SELECT s.conversation_id,s.actor_id,s.event_type,$job AS job_id,$clock AS recorded,
                ".$this->field($json,'ghost_id')." AS ghost_id,".$this->field($json,'cabinet')." AS cabinet,
                ".$this->field($json,'result')." AS outcome,($ready) AS ready,
                CASE WHEN ".$this->type($json,'accepted')."$bool THEN $accepted END AS accepted,
                CASE WHEN ".$this->type($json,'message_id')."$intType THEN $message END AS message_id,
                CASE WHEN ".$this->type($json,'shown_ms')."$intType THEN $shown END AS shown_ms,
                CASE WHEN ".$this->type($json,'foreground_ms')."$intType THEN $foreground END AS foreground_ms,
                $extra m.id AS outbound_id,m.sender_id
            FROM conversation_events s JOIN conversations c ON c.id=s.conversation_id
            LEFT JOIN messages m ON s.event_type='manager_ghost_sent_diff' AND m.id=$message
                AND m.conversation_id=c.id AND m.channel=c.channel AND m.direction='outbound' AND m.sender_type='manager'
            WHERE s.conversation_id IN ($scope) AND s.actor_type='manager' $filter
                AND s.event_type IN ('manager_waiting_ghost_at_take','manager_ghost_shown',$stages)
                AND $clock>=CAST(? AS $integer) AND $clock<CAST(? AS $integer)
            ORDER BY s.id LIMIT ".($this->limit+1);
        $q=($this->query)($sql,[...$ids,...$selected,$period['f'],$period['t']]);
        $n=0;
        while($row=$q->fetch(PDO::FETCH_ASSOC)){
            if(++$n>$this->limit)throw new DialogueReviewReadException('source_limit');
            $id=$row['job_id'];
            if(!is_string($id)||!isset($jobs[$id])||$jobs[$id]['cid']!==(int)$row['conversation_id']
                ||($row['event_type']!=='manager_ghost_observed'&&gmdate('Y-m-d H:i:s',(int)$row['recorded'])<$jobs[$id]['at']))continue;
            self::apply($jobs[$id],$row,$comparisons);
        }
        $q->closeCursor();
    }

    private static function apply(array &$job,array $row,bool $comparisons): void
    {
        $actor=(int)$row['actor_id'];
        if($actor<1||(string)$actor!==(string)$row['actor_id'])return;
        $event=$row['event_type'];
        if($event==='manager_waiting_ghost_at_take'){
            if(!$job['manager']&&$row['ready']&&!$job['shown'])$job['manager']=$actor;
            return;
        }
        if(($job['manager']?:($job['observer']??$actor))!==$actor)return;
        $cabinet=$row['cabinet'];
        if($event==='manager_ghost_observed'){
            if($row['ghost_id']===null&&in_array($cabinet,['manager2','manager3'],true))
                GhostDelivery::collect($job,$row,$actor);
            return;
        }
        if($row['ghost_id']===null&&$cabinet===null&&$job['cohort']!=='generation_marked'){
            $cabinet='unknown';
        }elseif($row['ghost_id']!==$job['ghost']||!in_array($cabinet,['manager2','manager3'],true))return;
        $at=(int)$row['recorded'];
        if($cabinet!=='unknown'&&array_key_exists('stage_ms',$row))GhostDelivery::collect($job,$row,$actor);
        if($event==='manager_ghost_shown'){
            if(isset($job['shown'][$cabinet]))return;
            $job['observer']=$actor;
            $job['shown'][$cabinet]=$at;
            $shown=(int)$row['shown_ms'];
            // Browser interval, never subtract it from a server timestamp. The cap is a lower bound.
            $active=(int)($row['foreground_ms']??-1);
            if($active>=0&&$active<60000)$job['foreground_age_ms'][$cabinet]=$active;
            // The millisecond receipt and recording clock are stamped consecutively, possibly across a second boundary.
            if(isset($job['saved_ms'])&&$shown-$job['saved_ms']>=$job['duration_ms']
                &&in_array(intdiv($shown,1000),[$at,$at-1],true)){
                $job['shown_duration_ms'][$cabinet]=$shown-$job['saved_ms'];
                // A short signal cannot distinguish a late opening from time spent reporting.
                // Client observations may only select a subset, never change the server clocks.
                if($active<=60000&&$active>=$shown-$job['saved_ms'])$job['already_open_ms'][$cabinet]=$shown-$job['saved_ms'];
            }
            return;
        }
        if(!isset($job['shown'][$cabinet])||$at<$job['shown'][$cabinet])return;
        if($event==='manager_ghost_accepted'){
            $job['accepted'][$cabinet]??=$at;
            return;
        }
        if($event!=='manager_ghost_sent_diff'||$job['sent']!==null||$cabinet==='unknown'
            ||!in_array($row['outcome'],['exact','edited','replaced'],true)||$row['accepted']===null
            ||$row['message_id']===null||(int)$row['message_id']<1||(string)$row['outbound_id']!==(string)$row['message_id']
            ||(string)$row['sender_id']!==(string)$actor)return;
        // The writer uses the acceptance cabinet before the send fence, or
        // the observed cabinet for a direct manual reply. Late clicks are separate.
        if(in_array($row['accepted'],['true',1,'1'],true)&&($job['accepted'][$cabinet]??PHP_INT_MAX)>$at)return;
        $job['sent']=['cabinet'=>$cabinet,'result'=>$row['outcome']];
        if($comparisons)$job['sent']+=['message_id'=>(string)$row['outbound_id'],'recorded'=>$at];
    }
}
