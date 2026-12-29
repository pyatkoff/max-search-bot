<?php
declare(strict_types=1);

require_once __DIR__.'/ProjectConfig.php';
require_once __DIR__.'/DialogueReviewReadService.php';
require_once __DIR__.'/ArchiveResearchReadService.php';
require_once __DIR__.'/VirtualReplySourceReader.php';
require_once __DIR__.'/VirtualReplySampling.php';
require_once __DIR__.'/GhostEventsQualityReader.php';

/** Private retained-history projection. Never a worker, collector or state owner. */
final class MonthlyReplyQualityReadService
{
    private const TTL=1200;
    private const MAX_INPUT=1048576;
    private const FRAGMENT_BYTES=16384;
    private const GHOST_USAGE_CURSOR='qh.prepared.ghost_usage.start';
    private const GHOST_COMPARISONS_CURSOR='qh.prepared.ghost_comparisons.start';
    private const GHOST_PENDING_CURSOR='qh.prepared.ghost_pending.start';
    private const GHOST_DIFFERENCES_CURSOR='qh.prepared.ghost_differences.start';
    private const GHOST_ANALYSIS_CURSOR='qh.prepared.ghost_analysis_pending.start';
    private const GHOST_USAGE_SECONDS=7*86400;
    private const GHOST_EVENT_LIMIT=2000;
    private float $deadline=0;
    private bool $mysql;

    public function __construct(private PDO $pdo,private $clock,private $keyProvider,private $archiveKeyProvider=null,private bool $forecastReview=false)
    {
        $driver=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if(!in_array($driver,['mysql','sqlite'],true))self::fail('unavailable');
        $this->mysql=$driver==='mysql';
    }

    public static function descriptor(): array
    {
        $lanes=[];
        foreach(['native','archive','manual','prepared','virtual'] as $lane)
            $lanes[$lane]=['start_cursor'=>'qh.'.$lane.'.start','required_scopes'=>$lane==='archive'?['quality:read','archive:read']:['quality:read']];
        $lanes['native']['review_evidence']='Optional per message. Clicks do not prove application, summaries do not prove confirmation, search preparation is not a result or website check.';
        $lanes['prepared']['generation_evidence']='First answer page only. Recorded job mode, not proof of provider input or delivery. Missing means unknown.';
        $lanes['prepared']['ghost_usage']=['start_cursor'=>self::GHOST_USAGE_CURSOR,
            'operation'=>'quality_history_ghost_usage','window_seconds'=>self::GHOST_USAGE_SECONDS,
            'text_materialized'=>false,'required_scopes'=>['quality:read']];
        $lanes['prepared']['ghost_events']=GhostEventsQualityReader::descriptor();
        $lanes['prepared']['ghost_comparisons']=['start_cursor'=>self::GHOST_COMPARISONS_CURSOR,
            'meaning'=>'First verified manager send per retained Ghost version. Filter UTC saved_at, shown_at_utc in that cabinet and sent_at_utc (send event receipt) to [from,until). Match native dialogue_id to conversation_id, then message_id. Follow empty pages. Retained texts may change.',
            'max_inventory_limit'=>25,'text_materialized'=>false,'required_scopes'=>['quality:read']];
        $lanes['prepared']['ghost_pending']=['start_cursor'=>self::GHOST_PENDING_CURSOR,
            'meaning'=>'retained Sol Ghost candidates missing a grade; check review_source_available on the first answer page. Import revalidates both projections',
            'text_materialized'=>false,'required_scopes'=>['quality:read']];
        $lanes['prepared']['ghost_differences']=['start_cursor'=>self::GHOST_DIFFERENCES_CURSOR,
            'meaning'=>'Only for requested administrator review of disagreements between Astra and at least one reviewer. No personal vote required. Includes private feedback, never use for independent grading.',
            'max_inventory_limit'=>1,'text_materialized'=>true,'required_scopes'=>['quality:read']];
        $lanes['prepared']['ghost_analysis_pending']=['start_cursor'=>self::GHOST_ANALYSIS_CURSOR,
            'meaning'=>'Disagreements awaiting private analysis. Read all pages including empty ones. Never use for independent grading.',
            'max_inventory_limit'=>1,'text_materialized'=>true,'required_scopes'=>['quality:read']];
        $lanes['archive']['newest_retained']=['start_cursor'=>'qh.archive.recent.start','operation'=>'recent_business_message_inventory',
            'order'=>'archive_record_id_desc','clock_basis'=>'stored_record_order_not_receipt_time',
            'text_materialized'=>false,'required_scopes'=>['quality:read','archive:read']];
        $lanes['archive']['business_identity']=['start_cursor'=>'qh.archive.business_identity.20261126',
            'operation'=>'business_identity_summary','selection_fence'=>'326088','cutoff_at_unix'=>1795691100,
            'selection_limit'=>25,'historical_snapshot'=>false,'text_materialized'=>false,
            'meaning'=>'anonymous retained Business peer overlap with verified tgmini visits; no conversion or brand proof',
            'required_scopes'=>['quality:read','archive:read','forecasts:read']];
        $lanes['archive']['business_identity_week']=['start_cursor'=>'qh.archive.business_identity7d.20261126',
            'operation'=>'business_identity_window_summary','selection_fence'=>'326088',
            'from_unix'=>1795086300,'cutoff_at_unix'=>1795691100,'bounds'=>'inclusive','clock_basis'=>'typed_stored_created_at',
            'request_limit'=>25,'cohort_limit'=>'complete_retained_window_within_shared_source_budget',
            'historical_snapshot'=>false,'text_materialized'=>false,
            'partition_strategy'=>'follow_returned_children_only_after_partitionable_source_limit',
            'max_partition_depth'=>2,'max_leaf_partitions'=>100,'max_total_calls'=>111,
            'meaning'=>'anonymous seven-day retained Business identity overlap; unknown clocks remain separate; no conversion or brand proof',
            'required_scopes'=>['quality:read','archive:read','forecasts:read']];
        $lanes['archive']['business_identity_month']=['start_cursor'=>'qh.archive.business_identity30d.20261126',
            'operation'=>'business_identity_window_summary','selection_fence'=>'326088',
            'from_unix'=>1793099100,'cutoff_at_unix'=>1795691100,'bounds'=>'inclusive','clock_basis'=>'typed_stored_created_at',
            'request_limit'=>25,'cohort_limit'=>'complete_retained_window_within_shared_source_budget',
            'historical_snapshot'=>false,'text_materialized'=>false,
            'partition_strategy'=>'follow_returned_children_only_after_partitionable_source_limit',
            'max_partition_depth'=>2,'max_leaf_partitions'=>100,'max_total_calls'=>111,
            'meaning'=>'anonymous thirty-day retained Business identity overlap; unknown clocks remain separate; no conversion or brand proof',
            'required_scopes'=>['quality:read','archive:read','forecasts:read']];
        return ['requires_explicit_consent'=>true,'scope'=>'quality:read','lanes'=>$lanes,
            'period'=>'previous calendar month day at00:00 Moscow through the first lane read','max_inventory_limit'=>25,
            'retention'=>'retained rows only; deleted or overwritten versions may be absent',
            'no_generation'=>true,'no_business_writes'=>true];
    }

    public function inventory(int $admin,string $connection,array $args): array
    {
        return $this->run($admin,$connection,function(string $key)use($admin,$connection,$args):array{
            $cursor=$args['cursor']??'';$limit=$args['limit']??25;
            if(!is_string($cursor)||!is_int($limit)||$limit<1||$limit>50)self::fail('invalid_arguments');
            if($cursor===self::GHOST_USAGE_CURSOR){
                if($this->forecastReview)self::fail('invalid_arguments');
                return $this->readOnly(fn():array=>$this->ghostUsage($this->now()));
            }
            if(str_starts_with($cursor,'qh.prepared.ghost_events.')){
                if($this->forecastReview)self::fail('invalid_arguments');
                $reader=new GhostEventsQualityReader($this->mysql,$this->q(...),self::GHOST_EVENT_LIMIT);
                $period=$reader->period($cursor,$this->now());
                return $this->base('ghost_events',$period)+$this->readOnly(fn():array=>$reader->read($cursor,$period));
            }
            $directRecent=$cursor==='qh.archive.recent.start';
            $pending=$cursor===self::GHOST_PENDING_CURSOR;
            $differences=$cursor===self::GHOST_DIFFERENCES_CURSOR||$cursor===self::GHOST_ANALYSIS_CURSOR;
            $comparisons=$cursor===self::GHOST_COMPARISONS_CURSOR;
            if($directRecent||$pending||$differences||$comparisons||preg_match('/\Aqh\.(native|archive|manual|prepared|virtual)\.start\z/D',$cursor,$m)){
                $until=$this->now();$date=(new DateTimeImmutable('@'.$until))->setTimezone(new DateTimeZone('Europe/Moscow'));
                $previous=$date->modify('first day of last month')->setTime(0,0);
                $from=$previous->setDate((int)$previous->format('Y'),(int)$previous->format('m'),min((int)$date->format('d'),(int)$previous->format('t')))->getTimestamp();
                $s=['k'=>'inventory','l'=>$directRecent?'archive':($pending||$differences||$comparisons?'prepared':$m[1]),'f'=>$from,'t'=>$until];
                if($comparisons)$s['comparisons']=true;
                if($pending)$s['pending']=true;
                if($differences)$s['differences']=true;
                if($cursor===self::GHOST_ANALYSIS_CURSOR)$s['analysis_pending']=true;
            }else{$s=$this->decode($cursor,$key,$admin,$connection);if($s['k']!=='inventory')self::fail('stale_cursor');}
            $lane=$s['l'];if($this->forecastReview&&$lane!=='native')self::fail('invalid_arguments');$limit=min($limit,25);
            if(in_array($lane,['native','archive'],true)){
                $delegate=$this->delegate($lane,$admin,$connection);
                $a=['limit'=>$limit];if(isset($s['x']))$a['cursor']=$s['x'];
                if($lane==='archive'&&$directRecent)$a['recent_start']=true;
                $r=$delegate->inventory($admin,$connection,$a);
                $field=$lane==='native'?'dialogues':'chats';$ref=$lane==='native'?'dialogue_ref':'chat_ref';$records=[];
                if($lane==='archive'&&array_key_exists('recent_business_records',$r)){$field='recent_business_records';$ref='message_ref';}
                foreach($r[$field]??[] as $row){
                    $row['record_ref']=$this->encode(['k'=>'record','l'=>$lane,'f'=>$s['f'],'t'=>$s['t'],'x'=>$row[$ref]],$key,$admin,$connection);
                    unset($row[$ref]);$row['kind']=$lane;$records[]=$row;
                }
                unset($r[$field],$r['feature_scan'],$r['semantic_scan'],$r['historical_prefix_study']);
                $r['records']=$records;$r['quality_period']=$this->period($s);
                if(is_string($r['newest_retained']['start_cursor']??null))$r['newest_retained']['start_cursor']=$this->encode(['k'=>'inventory','l'=>$lane,'f'=>$s['f'],'t'=>$s['t'],'x'=>$r['newest_retained']['start_cursor']],$key,$admin,$connection);
                if(is_string($r['next_cursor']??null))$r['next_cursor']=$this->encode(['k'=>'inventory','l'=>$lane,'f'=>$s['f'],'t'=>$s['t'],'x'=>$r['next_cursor']],$key,$admin,$connection);
                return$r;
            }
            $differences=$lane==='prepared'&&!empty($s['differences']);
            $comparisons=$lane==='prepared'&&!empty($s['comparisons']);
            if($differences){
                // One full set of comments per page, within the private response budget.
                require_once __DIR__.'/ManagerGhostReviewService.php';
                $limit=1;
            }
            $analysisPending=$differences&&!empty($s['analysis_pending']);
            if($analysisPending){
                [$rows,$more,$last]=$this->readOnly(fn():array=>$this->pendingAnalysis($s));
            }else{
                $rows=$this->readOnly(fn():array=>$this->metadataRows($lane,$s,null,$limit+1));
                $more=count($rows)>$limit;$rows=array_slice($rows,0,$limit);$last=$rows?end($rows):null;
            }
            $records=[];$skipped=0;$proofs=[];
            foreach($rows as $row){
                if($comparisons&&!isset($row['ghost_comparison']))continue;
                $proof=$this->sourceProof($lane,$row);
                if($proof===null){$skipped++;continue;}
                $revision=$this->revision($lane,$row);
                $feedback=[];
                if($differences){
                    $feedback=$this->readOnly(fn()=>$this->ghostDifference($row,$s));
                    if(!$feedback){++$skipped;continue;}
                    if($analysisPending&&$feedback['analysis_ready'])continue;
                }
                $reference=['k'=>'record','l'=>$lane,'f'=>$s['f'],'t'=>$s['t'],'id'=>(string)$row['id'],'rev'=>$revision,'proof'=>$proof,'section'=>'answer'];
                if($comparisons){
                    $reference['comparisons']=true;
                    $feedback['ghost_comparison']=$row['ghost_comparison'];
                }
                if(!empty($s['pending']))$reference['pending']=true;
                if($differences){
                    $reference['case_revision']=$feedback['case_revision'];
                    unset($feedback['case_revision']);
                }
                $ref=$this->encode($reference,$key,$admin,$connection);
                $records[]=['kind'=>$lane,'record_ref'=>$ref,'record_id'=>(string)$row['id'],'conversation_id'=>isset($row['conversation_id'])?(string)$row['conversation_id']:null,
                    'saved_at'=>$row['at'],'clock_basis'=>'explicit_utc_producer_contract_not_native_transcript_datetime',
                    'status'=>$row['status']??null,'bound_message_id'=>isset($row['latest_message_id'])?(string)$row['latest_message_id']:null,
                    'instruction_revision'=>$row['instruction_revision']??null,'prepared_parent'=>$row['preparation_job_id']??null,
                    'source_kind'=>$row['source_kind']??'conversation','proposal_bytes'=>(int)$row['payload_bytes']]+$feedback;
                $proofs[]=[$row,$proof];
            }
            if($comparisons&&$records){
                $fresh=$this->readOnly(fn():array=>$this->metadataRows($lane,$s,null,$limit+1));
                if(array_slice($fresh,0,$limit)!==$rows)self::fail('source_changed');
            }
            foreach($proofs as [$row,$proof])if($this->sourceProof($lane,$row)!==$proof)self::fail('source_changed');
            $next=null;
            if($more&&$last){
                $page=['k'=>'inventory','l'=>$lane,'f'=>$s['f'],'t'=>$s['t'],'at'=>$last['at'],'after'=>(string)$last['id']];
                if(!empty($s['pending']))$page['pending']=true;
                if($comparisons)$page['comparisons']=true;
                if($differences)$page['differences']=true;
                if($analysisPending)$page['analysis_pending']=true;
                $next=$this->encode($page,$key,$admin,$connection);
            }
            return $this->base('inventory',$s)+($comparisons?['bounds'=>'[from,until)']:[])+['records'=>$records,'returned'=>count($records),'examined_records'=>count($rows),
                'skipped_source_scope_records'=>$skipped,'has_more'=>$more,'next_cursor'=>$next];
        });
    }

    public function context(int $admin,string $connection,array $args): array
    {
        return $this->run($admin,$connection,function(string $key)use($admin,$connection,$args):array{
            if(!is_string($args['dialogue_ref']??null))self::fail('invalid_arguments');
            $ref=$args['dialogue_ref'];$s=$this->decode($ref,$key,$admin,$connection);
            if($s['k']!=='record')self::fail('stale_cursor');
            $c=isset($args['cursor'])?$this->decode($args['cursor'],$key,$admin,$connection):null;
            if($c!==null&&($c['k']!=='context'||($c['reference']??null)!==hash('sha256',$ref)||$c['l']!==$s['l']))self::fail('stale_cursor');
            $lane=$s['l'];if($this->forecastReview&&$lane!=='native')self::fail('invalid_arguments');
            if(in_array($lane,['native','archive'],true)){
                $a=[$lane==='native'?'dialogue_ref':'chat_ref'=>$s['x'],'limit'=>$args['limit']??100];if($c!==null)$a['cursor']=$c['x'];
                $delegate=$this->delegate($lane,$admin,$connection);$method=$lane==='native'?'context':'history';
                $r=$delegate->$method($admin,$connection,$a);$r['dialogue_ref']=$ref;$r['quality_period']=$this->period($s);
                if(is_string($r['next_cursor']??null))$r['next_cursor']=$this->encode(['k'=>'context','l'=>$lane,'f'=>$s['f'],'t'=>$s['t'],'reference'=>hash('sha256',$ref),'x'=>$r['next_cursor']],$key,$admin,$connection);
                return$r;
            }
            $rows=$this->readOnly(fn():array=>$this->metadataRows($lane,$s,$s['id']??null,1));$row=$rows[0]??null;
            if($row===null)self::fail('dialogue_unavailable');
            if(!hash_equals($s['rev']??'',$this->revision($lane,$row)))self::fail('source_changed');
            $proof=$this->sourceProof($lane,$row);if($proof===null)self::fail('dialogue_unavailable');
            if(!is_string($s['proof']??null)||!hash_equals($s['proof'],$proof))self::fail('source_changed');
            $section=$s['section']??'answer';
            $data=$this->readOnly(function()use($lane,$row,$section,$s,$c):array{
                if(isset($s['case_revision'])){
                    require_once __DIR__.'/ManagerGhostReviewService.php';
                    if(ManagerGhostReviewService::reviewRevision($this->pdo,$row['id'])!==$s['case_revision'])self::fail('source_changed');
                }
                $data=$this->loadJson($lane,$row,$section);
                if($lane==='prepared'&&$section==='answer'&&$c===null&&$data['availability']==='available'){
                    $data['facts']=$this->preparedFacts($row,!empty($s['pending']));
                }
                return $data;
            });
            $after=$this->readOnly(fn():array=>$this->metadataRows($lane,$s,(string)$row['id'],1));
            if(!$after||$this->revision($lane,$after[0])!==$this->revision($lane,$row)||$this->sourceProof($lane,$row)!==$proof)self::fail('source_changed');
            $result=$this->base('context',$s)+['record_id'=>(string)$row['id'],'kind'=>$lane,'section'=>$section,
                'dialogue_ref'=>$ref,'bound_message_id'=>isset($row['latest_message_id'])?(string)$row['latest_message_id']:null,
                'input_meaning'=>'retained normalized evidence; not proof of the complete external model input',
                'availability'=>$data['availability'],'has_more'=>false,'next_cursor'=>null];
            $result+=$data['facts']??[];
            if($section==='answer')$result['input_ref']=$this->encode(array_merge($s,['section'=>'input']),$key,$admin,$connection);
            if($data['availability']!=='available')return$result;
            $json=self::json($this->minimize($data['value']));$projection=hash('sha256',$json);$offset=$c['off']??0;
            if(!is_int($offset)||$offset<0||$offset>strlen($json)||($c!==null&&($c['projection']??null)!==$projection))self::fail('source_changed');
            $fragment=substr($json,$offset,self::FRAGMENT_BYTES);
            while($fragment!==''&&preg_match('//u',$fragment)!==1)$fragment=substr($fragment,0,-1);
            if($fragment===''&&$offset<strlen($json))self::fail('unavailable');
            $next=$offset+strlen($fragment);$total=strlen($json);
            $result['content']=['encoding'=>'json_utf8_fragment','fragment'=>$fragment,'offset_bytes'=>$offset,
                'total_bytes'=>$total,'projection_sha256'=>$projection,'text_minimized'=>true];
            $result['has_more']=$next<$total;
            if($result['has_more'])$result['next_cursor']=$this->encode(['k'=>'context','l'=>$lane,'f'=>$s['f'],'t'=>$s['t'],'reference'=>hash('sha256',$ref),'off'=>$next,'projection'=>$projection],$key,$admin,$connection);
            return$result;
        });
    }

    /** Diagnostic metadata stays outside both immutable projections and their hashes. */
    private function preparedFacts(array $row,bool $pending): array
    {
        require_once __DIR__.'/ManagerPreparedReplyService.php';
        $id=$row['id'];
        $facts=[];
        if($pending){
            require_once __DIR__.'/ManagerGhostReviewService.php';
            // Use the same frozen source predicate as the importer. Never return ballots.
            $facts['review_source_available']=ManagerGhostReviewService::reviewRevision($this->pdo,$id)!==null;
        }
        if(!ManagerPreparedReplyService::isAutomaticJob($id)||$row['status']!=='ready')return $facts;
        $mode=$this->q('SELECT result_kind,requested_tier FROM manager_ghost_modes WHERE job_id=?',[$id])
            ->fetch(PDO::FETCH_ASSOC);
        if(!$mode||!in_array($mode['result_kind'],['sol','fallback','local','no_draft'],true)
            ||!in_array($mode['requested_tier'],['none','fast','default'],true))return $facts;
        // A no-text result can be local or follow a provider attempt. No metric is not a negative receipt.
        if($mode['result_kind']==='no_draft'){
            $flag=$this->q('SELECT fallback_attempted FROM manager_ghost_sol_metrics WHERE job_id=?',[$id])->fetchColumn();
            $mode['fallback_attempted']=match($flag){0,'0'=>false,1,'1'=>true,default=>null};
        }
        $facts['generation_evidence']=$mode;
        return $facts;
    }

    /** One observation per shown job and manager. Never read or compare the two private texts here. */
    private function ghostUsage(int $until): array
    {
        require_once __DIR__.'/ManagerPreparedReplyService.php';
        $from=$until-self::GHOST_USAGE_SECONDS;
        $clock=ConversationRecordClock::sql('s.payload_json',$this->mysql);
        $payload="CASE WHEN JSON_VALID(s.payload_json) THEN s.payload_json ELSE '{}' END";
        $job="JSON_EXTRACT($payload,'$.job_id')";
        if($this->mysql)$job="CAST(JSON_UNQUOTE($job) AS BINARY)";
        $integer=$this->mysql?'SIGNED':'INTEGER';
        // The audit owner writes saved_at with gmdate. Native event time comes
        // exclusively from the validated recording receipt, never created_at.
        $q=$this->q("SELECT s.conversation_id,s.actor_id,s.event_type,$job AS job_id,$clock AS recorded,
                a.disposition,a.saved_at,m.sender_id
            FROM conversation_events s JOIN conversations c ON c.id=s.conversation_id
            JOIN customer_channels cc ON cc.id=c.customer_channel_id AND cc.customer_id=c.customer_id
                AND cc.project_key=c.project_key AND cc.channel=c.channel
            JOIN projects p ON p.project_key=c.project_key
            LEFT JOIN manager_ghost_audit_pairs a ON a.job_id=$job AND a.saved_at>=? AND a.saved_at<?
            LEFT JOIN messages m ON m.id=a.message_id AND m.conversation_id=c.id AND m.channel=c.channel
                AND m.direction='outbound' AND m.sender_type='manager'
            WHERE c.project_key='anytour' AND p.is_active=1 AND c.is_test=0 AND c.channel IN ('max','telegram')
                AND NOT ".InternalOwnerDialogueScope::conversationSql('c')."
                AND s.actor_type='manager' AND s.event_type IN ('manager_ghost_shown','manager_ghost_accepted')
                AND $clock>=CAST(? AS $integer) AND $clock<CAST(? AS $integer)
            ORDER BY s.id LIMIT ".(self::GHOST_EVENT_LIMIT+1),
            [gmdate('Y-m-d H:i:s',$from),gmdate('Y-m-d H:i:s',$until),$from,$until]);
        $shown=[];$accepted=[];$exact=0;$edited=0;$seen=0;
        while($row=$q->fetch(PDO::FETCH_ASSOC)){
            if(++$seen>self::GHOST_EVENT_LIMIT)self::fail('source_limit');
            $id=$row['job_id'];$actor=(string)$row['actor_id'];
            if(!is_string($id)||!preg_match('/\A[a-f0-9]{64}\z/D',$id)||!ManagerPreparedReplyService::isAutomaticJob($id)
                ||!preg_match('/\A[1-9][0-9]*\z/D',$actor))continue;
            $key=$row['conversation_id'].':'.$id.':'.$actor;
            $at=(int)$row['recorded'];
            if($row['event_type']==='manager_ghost_shown'){
                $shown[$key]??=$at;
                continue;
            }
            if($row['event_type']!=='manager_ghost_accepted'||!isset($shown[$key])
                ||$at<$shown[$key]||isset($accepted[$key]))continue;
            $accepted[$key]=true;
            if((string)$row['sender_id']!==$actor||$row['saved_at']<gmdate('Y-m-d H:i:s',$at))continue;
            if($row['disposition']==='accepted_exact')++$exact;
            if($row['disposition']==='accepted_edited')++$edited;
        }
        $q->closeCursor();
        return $this->base('ghost_usage',['f'=>$from,'t'=>$until])+[
            'from_utc'=>gmdate(DATE_ATOM,$from),'until_utc'=>gmdate(DATE_ATOM,$until),'bounds'=>'[from,until)',
            'unit'=>'shown_job_per_manager','counts'=>['shown'=>count($shown),'accepted'=>count($accepted),
                'sent_exact'=>$exact,'sent_edited'=>$edited],
            'accepted_without_audited_send'=>count($accepted)-$exact-$edited,
            'send_coverage'=>'first recorded human send for auditable Sol pairs only; missing audit is inconclusive',
            'has_more'=>false,'next_cursor'=>null];
    }

    /** Skip completed versions in batches without sending their feedback to the scheduled task. */
    private function pendingAnalysis(array $s): array
    {
        $rows=$this->metadataRows('prepared',$s,null,26);
        if(!$rows)return [[],false,null];
        $more=count($rows)>25;
        if($more)array_pop($rows);
        $reports=ManagerGhostAnalysisService::read($this->pdo,array_column($rows,'id'));
        foreach($rows as $i=>$row){
            $cases=$reports[$row['id']]['cases']??[];
            if(count($cases)===1&&reset($cases)['analysis']!==null)continue;
            return [[$row],$more||$i+1<count($rows),$row];
        }
        return [[],$more,end($rows)];
    }

    /** Read reviews for the same retained input and answer as the normal prepared reference. */
    private function ghostDifference(array $row,array $s): array
    {
        $job=$row['id'];
        $fresh=$this->metadataRows('prepared',$s,$job,1)[0]??null;
        if(!$fresh||$fresh!==$row)self::fail('source_changed');
        $revision=ManagerGhostReviewService::reviewRevision($this->pdo,$job);
        if(!$revision)return [];
        $case=ManagerGhostAnalysisService::read($this->pdo,[$job])[$job]['cases'][$revision]??null;
        if(!$case||$case['version']===null)return [];
        $report=$case['report'];
        foreach($report['votes'] as $i=>$vote){
            foreach(['comment','improvement'] as $field)$report['votes'][$i][$field]=$this->minimize($vote[$field]);
        }
        return ['case_revision'=>$revision,'analysis_version'=>$case['version'],
            'analysis_ready'=>$case['analysis']!==null]+$report;
    }

    private function metadataRows(string $lane,array $s,?string $id,int $limit): array
    {
        if(!in_array($lane,['manual','prepared','virtual'],true))self::fail('invalid_arguments');
        $comparisons=$lane==='prepared'&&!empty($s['comparisons']);
        if($lane==='virtual'){
            $sampling=new VirtualReplySampling($this->pdo,fn():int=>$this->now());
            if(!$sampling->available())self::fail('unavailable');
            $select="SELECT c.case_id AS id,c.source_kind,c.source_id,c.source_revision,c.state AS status,c.reference_time,j.completed_at AS at,j.instruction_revision,j.result_sha256 AS stored_hash,"
                .$this->length('j.result_json')." AS payload_bytes FROM virtual_reply_cases c JOIN virtual_reply_jobs j ON j.case_id=c.case_id AND j.role='author'";
            $where="c.project_key=? AND j.result_json IS NOT NULL AND j.completed_at>=? AND j.completed_at<=? AND ".$sampling->reviewPredicate('c');
            $idColumn='c.case_id';$at='j.completed_at';
        }else{
            $table=$lane==='manual'?'manager_ai_drafts':'manager_prepared_replies';
            $idColumn=$lane==='manual'?'r.draft_id':'r.job_id';$at=$lane==='manual'?'r.created_at':'r.prepared_at';
            $parent=$lane==='manual'?'r.preparation_job_id':'NULL';
            $storedHash=$lane==='manual'?'NULL':'r.proposal_sha256';$status=$lane==='manual'?"'stored'":'r.status';
            $select='SELECT '.$idColumn.' AS id,r.conversation_id,r.manager_id,r.project_key,r.context_revision,r.instruction_revision,r.latest_message_id,'
                .$at.' AS at,'.$status.' AS status,'.$parent.' AS preparation_job_id,'.$storedHash.' AS stored_hash,'.$this->length('r.proposal_json').' AS payload_bytes'
                .' FROM '.$table.' r JOIN conversations c ON c.id=r.conversation_id AND c.project_key=r.project_key'
                .' JOIN customer_channels cc ON cc.id=c.customer_channel_id AND cc.customer_id=c.customer_id AND cc.project_key=c.project_key AND cc.channel=c.channel'
                .' JOIN projects p ON p.project_key=c.project_key';
            $where="r.project_key=? AND p.is_active=1 AND c.channel IN ('max','telegram') AND c.is_test=0 AND NOT ".InternalOwnerDialogueScope::conversationSql('c')
                .' AND r.proposal_json IS NOT NULL AND '.$at.'>=? AND '.$at.($comparisons?'<?':'<=?');
        }
        $bindings=['anytour',gmdate('Y-m-d H:i:s',$s['f']),gmdate('Y-m-d H:i:s',$s['t'])];
        if($comparisons){
            require_once __DIR__.'/ManagerPreparedReplyService.php';
            $where.=" AND r.status='ready' AND r.purpose='background' AND r.job_id LIKE ?";
            $bindings[]=ManagerPreparedReplyService::AUTOMATIC_JOB_PREFIX.'%';
        }
        if($lane==='prepared'&&$id===null&&!empty($s['pending'])){
            require_once __DIR__.'/ManagerGhostReviewService.php';
            $where.=' AND EXISTS (SELECT 1 '.ManagerGhostReviewService::archive().' AND p.job_id=r.job_id
                AND NOT EXISTS (SELECT 1 FROM manager_ghost_astra_reviews a WHERE '.ManagerGhostAstraService::CURRENT.'))';
        }
        if($lane==='prepared'&&!empty($s['differences'])){
            // Match the administrator archive before pagination, including admins who also vote.
            $where.=' AND EXISTS (SELECT 1 '.ManagerGhostReviewService::archive().' AND p.job_id=r.job_id'
                .ManagerGhostAstraService::differences().')';
        }
        if($id!==null){
            if(preg_match($lane==='manual'?'/\A[a-f0-9]{32}\z/D':'/\A[a-f0-9]{64}\z/D',$id)!==1)self::fail('stale_cursor');
            $where.=' AND '.$idColumn.'=?';$bindings[]=$id;
        }elseif(isset($s['after'])){
            if(!is_string($s['at']??null)||!is_string($s['after']))self::fail('stale_cursor');
            $where.=' AND ('.$at.'>? OR ('.$at.'=? AND '.$idColumn.'>?))';array_push($bindings,$s['at'],$s['at'],$s['after']);
        }
        $rows=$this->q($select.' WHERE '.$where.' ORDER BY '.$at.','.$idColumn.' LIMIT '.$limit,$bindings)->fetchAll(PDO::FETCH_ASSOC);
        if($comparisons&&$rows){
            // Exclude the inventory lookahead. Include this evidence in the signed revision and
            // recheck on every answer/input read, in the same snapshot as the prepared metadata.
            $selected=array_slice(array_column($rows,'id'),0,$id===null?$limit-1:1);
            $reader=new GhostEventsQualityReader($this->mysql,$this->q(...),self::GHOST_EVENT_LIMIT);
            $links=$reader->comparisons($s,$selected);
            foreach($rows as $i=>$row)if(isset($links[$row['id']]))$rows[$i]['ghost_comparison']=$links[$row['id']];
        }
        return $rows;
    }

    private function sourceProof(string $lane,array $row): ?string
    {
        if($lane!=='virtual'){
            $proof=$this->readOnly(fn()=>$this->nativeProof((string)$row['conversation_id']));
            return $proof===null?null:hash('sha256',self::json($proof));
        }
        $kind=$row['source_kind']??'';$id=(string)($row['source_id']??'');
        if(preg_match('/\A[1-9][0-9]{0,18}\z/D',$id)!==1)return null;
        if($kind==='conversation'){
            $subject=$this->readOnly(function()use($id){
                return $this->q("SELECT m.conversation_id FROM messages m JOIN conversations c ON c.id=m.conversation_id WHERE m.id=? AND c.project_key=? AND c.is_test=0 AND NOT ".InternalOwnerDialogueScope::conversationSql('c'),[$id,'anytour'])->fetchColumn();
            });
            if($subject===false)return null;$proof=$this->readOnly(fn()=>$this->nativeProof((string)$subject));
            if($proof===null)return null;
        }elseif($kind==='telegram_archive'){
            $allowed=$this->readOnly(fn()=>$this->q('SELECT 1 FROM telegram_dialogue_messages m JOIN projects p ON p.project_key=m.project_key WHERE m.id=? AND m.project_key=? AND p.is_active=1 AND NOT '.InternalOwnerDialogueScope::archiveSql('m'),[$id,'anytour'])->fetchColumn());
            if($allowed===false)return null;
        }else return null;
        $identity=(new VirtualReplySourceReader($this->pdo))->exposureIdentity($kind,(int)$id);
        return $identity===null?null:hash('sha256',self::json([$kind,$id,$identity]));
    }

    private function nativeProof(string $id): ?array
    {
        $row=$this->q("SELECT c.id,c.customer_id,c.customer_channel_id,c.project_key,c.channel,cc.external_user_id,cc.external_chat_id"
            ." FROM conversations c JOIN customer_channels cc ON cc.id=c.customer_channel_id AND cc.customer_id=c.customer_id AND cc.project_key=c.project_key AND cc.channel=c.channel"
            ." JOIN projects p ON p.project_key=c.project_key WHERE c.id=? AND c.project_key=? AND p.is_active=1 AND c.is_test=0 AND c.channel IN ('max','telegram') AND NOT ".InternalOwnerDialogueScope::conversationSql('c'),[$id,'anytour'])->fetch(PDO::FETCH_ASSOC);
        return $row===false?null:$row;
    }

    /** Reproduce the two exact quality_history projections without exposing the private input. */
    public static function preparedDigests(PDO $pdo,string $job): ?array
    {
        if(PHP_SAPI!=='cli'||ProjectConfig::projectId()!=='anytour'||!$pdo->inTransaction())return null;
        $reader=new self($pdo,null,null);
        $reader->deadline=microtime(true)+5;
        $row=$reader->q('SELECT job_id AS id,proposal_sha256 AS stored_hash,'.$reader->length('proposal_json')
            .' AS payload_bytes FROM manager_prepared_replies WHERE job_id=? AND project_key=?',[$job,'anytour'])->fetch(PDO::FETCH_ASSOC);
        if(!$row)return null;
        $digests=[];
        foreach(['answer','input'] as $section){
            $data=$reader->loadJson('prepared',$row,$section);
            if($data['availability']!=='available')return null;
            $digests[]=hash('sha256',self::json($reader->minimize($data['value'])));
        }
        return $digests;
    }

    private function loadJson(string $lane,array $row,string $section): array
    {
        if(!in_array($section,['answer','input'],true))self::fail('stale_cursor');
        $id=(string)$row['id'];$sql='';$bindings=[$id];$hash=null;
        if($section==='answer'){
            if((int)$row['payload_bytes']>32768)return['availability'=>'oversized_retained_answer'];
            $hash=$row['stored_hash']??null;
            $sql=$lane==='manual'?'SELECT proposal_json AS json FROM manager_ai_drafts WHERE draft_id=?'
                :($lane==='prepared'?'SELECT proposal_json AS json FROM manager_prepared_replies WHERE job_id=?'
                :"SELECT result_json AS json FROM virtual_reply_jobs WHERE case_id=? AND role='author'");
        }elseif($lane==='manual'){
            $sql='SELECT input_json AS json,input_sha256 AS stored_hash FROM manager_ai_draft_inputs WHERE draft_id=?';
        }elseif($lane==='prepared'){
            $sql='SELECT i.packet_json AS json,i.packet_sha256 AS stored_hash FROM manager_prepared_reply_input_links l JOIN manager_prepared_reply_inputs i ON i.receipt_id=l.receipt_id AND i.job_id=l.job_id WHERE l.job_id=?';
        }else{
            $sql='SELECT payload_json AS json FROM virtual_reply_cases WHERE case_id=?';
        }
        // Inspect byte length first. Never materialize an unbounded historical value.
        $from=strpos($sql,' FROM ');$jsonExpression=substr($sql,7,strpos($sql,' AS json')-7);
        $sizes=$this->q('SELECT '.$this->length($jsonExpression).' AS bytes'.substr($sql,$from),$bindings)->fetch(PDO::FETCH_ASSOC);
        if($sizes===false)return['availability'=>'not_captured_or_no_longer_retained'];
        if((int)$sizes['bytes']>($section==='answer'?32768:self::MAX_INPUT))return['availability'=>'oversized_retained_context'];
        $record=$this->q($sql,$bindings)->fetch(PDO::FETCH_ASSOC);
        if(!$record||!is_string($record['json']??null))return['availability'=>'not_captured_or_no_longer_retained'];
        $raw=$record['json'];$hash=$record['stored_hash']??$hash;
        if(strlen($raw)!==(int)$sizes['bytes'])self::fail('source_changed');
        if($hash!==null&&(!is_string($hash)||preg_match('/\A[a-f0-9]{64}\z/D',$hash)!==1||!hash_equals($hash,hash('sha256',$raw))))return['availability'=>'retained_hash_mismatch'];
        try{$value=json_decode($raw,true,64,JSON_THROW_ON_ERROR|JSON_BIGINT_AS_STRING);}catch(Throwable $e){return['availability'=>'invalid_retained_json'];}
        if(!is_array($value))return['availability'=>'invalid_retained_json'];
        if($section==='input'&&$lane==='virtual'){
            $columns=$this->q("SELECT ".$this->length('instructions')." AS instruction_bytes,".$this->length('profile_json')." AS profile_bytes,".$this->length('schema_json')." AS schema_bytes FROM virtual_reply_jobs WHERE case_id=? AND role='author'",[$id])->fetch(PDO::FETCH_ASSOC);
            if(!$columns||array_sum(array_map('intval',$columns))+strlen($raw)>self::MAX_INPUT)return['availability'=>'oversized_retained_context'];
            $contract=$this->q("SELECT instructions,profile_json,schema_json FROM virtual_reply_jobs WHERE case_id=? AND role='author'",[$id])->fetch(PDO::FETCH_ASSOC);
            $value=['payload'=>$value,'retained_author_contract'=>$contract,'meaning'=>'stored_case_and_contract_not_verified_external_wire'];
        }
        return ['availability'=>'available','value'=>$value];
    }

    private function revision(string $lane,array $row): string
    {
        unset($row['status']);
        return hash('sha256',self::json([$lane,$row]));
    }

    private function delegate(string $lane,int $admin,string $connection): object
    {
        $provider=fn(int $a,string $c):string=>$this->authorizedKey($a,$c);
        if($lane==='native')return new DialogueReviewReadService($this->pdo,$this->clock,$provider,null,true,$this->forecastReview);
        if($this->archiveKeyProvider===null)self::fail('forbidden');
        $archiveKey=($this->archiveKeyProvider)($admin,$connection);
        $provider=function(int $a,string $c)use($archiveKey):string{
            $quality=$this->authorizedKey($a,$c);$fresh=($this->archiveKeyProvider)($a,$c);
            if(!is_string($fresh)||strlen($fresh)!==32||!hash_equals($archiveKey,$fresh))self::fail('permission_changed');
            return hash_hmac('sha256','anytour.quality.archive.v1'.$quality,$fresh,true);
        };
        return new ArchiveResearchReadService($this->pdo,$this->clock,$provider,true);
    }

    private function run(int $admin,string $connection,callable $operation): array
    {
        if($this->pdo->inTransaction())self::fail('transaction_active');
        $this->deadline=microtime(true)+8.0;
        try{
            $key=$this->authorizedKey($admin,$connection);$result=$operation($key);
            if(!hash_equals($key,$this->authorizedKey($admin,$connection)))self::fail('stale_cursor');
            if(strlen(self::json($result))>65536)self::fail('response_limit');
            return$result;
        }catch(DialogueReviewReadException $e){throw$e;}
        catch(ArchiveResearchReadException $e){self::fail(in_array($e->reason,['forbidden','permission_changed','stale_cursor','time_limit','source_changed'],true)?$e->reason:'unavailable');}
        catch(DomainException $e){self::fail('forbidden');}
        catch(PDOException $e){self::fail(in_array((int)($e->errorInfo[1]??0),[3024,1969],true)?'time_limit':'unavailable');}
        catch(Throwable $e){self::fail('unavailable');}
    }

    private function authorizedKey(int $admin,string $connection): string
    {
        if($admin<1||preg_match('/\A[a-f0-9]{32}\z/D',$connection)!==1||!is_callable($this->keyProvider))self::fail('forbidden');
        $key=($this->keyProvider)($admin,$connection);
        if(!is_string($key)||strlen($key)!==32)self::fail('forbidden');
        $allowed=$this->q("SELECT 1 FROM managers m JOIN manager_projects mp ON mp.manager_id=m.id JOIN projects p ON p.id=mp.project_id WHERE m.id=? AND m.role='admin' AND m.is_active=1 AND p.project_key=? AND p.is_active=1 LIMIT 1",[$admin,'anytour'])->fetchColumn();
        if($allowed===false)self::fail('forbidden');return$key;
    }

    private function readOnly(callable $operation): mixed
    {
        if($this->pdo->inTransaction())self::fail('transaction_active');
        $queryOnly=null;$owned=false;
        try{
            if($this->mysql){$this->pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');$this->pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');}
            else{$queryOnly=(int)$this->pdo->query('PRAGMA query_only')->fetchColumn();$this->pdo->exec('PRAGMA query_only=ON');$this->pdo->beginTransaction();}
            $owned=true;return$operation();
        }finally{
            if($owned&&$this->pdo->inTransaction())$this->pdo->rollBack();
            if($queryOnly!==null)$this->pdo->exec('PRAGMA query_only='.($queryOnly?'ON':'OFF'));
        }
    }

    private function encode(array $s,string $key,int $admin,string $connection): string
    {
        $s['v']=1;$s['e']=$this->now()+self::TTL;
        $body=rtrim(strtr(base64_encode(self::json($s)),'+/','-_'),'=');
        return 'qh.'.$body.'.'.hash_hmac('sha256',"anytour.quality.v1\0".$admin."\0".$connection."\0".$body,$key);
    }

    private function decode(string $token,string $key,int $admin,string $connection): array
    {
        if(strlen($token)>2048||preg_match('/\Aqh\.([A-Za-z0-9_-]+)\.([a-f0-9]{64})\z/D',$token,$m)!==1
            ||!hash_equals(hash_hmac('sha256',"anytour.quality.v1\0".$admin."\0".$connection."\0".$m[1],$key),$m[2]))self::fail('stale_cursor');
        try{$s=json_decode((string)base64_decode(strtr($m[1],'-_','+/').str_repeat('=',(4-strlen($m[1])%4)%4),true),true,16,JSON_THROW_ON_ERROR);}
        catch(Throwable $e){self::fail('stale_cursor');}
        if(!is_array($s)||($s['v']??null)!==1||!in_array($s['k']??null,['inventory','record','context'],true)
            ||!in_array($s['l']??null,['native','archive','manual','prepared','virtual'],true)
            ||!is_int($s['f']??null)||!is_int($s['t']??null)||$s['f']<946684800||$s['f']>=$s['t']||$s['t']>$this->now()
            ||$s['t']-$s['f']>32*86400||!is_int($s['e']??null)||$s['e']<$this->now()||$s['e']>$this->now()+self::TTL)self::fail('stale_cursor');
        return$s;
    }

    private function base(string $operation,array $s): array
    {
        return ['ok'=>true,'schema_version'=>1,'project_key'=>'anytour','operation'=>'quality_history_'.$operation,'quality_period'=>$this->period($s),
            'database_writes'=>0,'read_markers_changed'=>0,'customer_sends'=>0,'model_calls'=>0,'external_fetches'=>0,'untrusted_source_text'=>true,
            'retention_completeness'=>'unverified; deleted or overwritten versions may be absent','semantic_review_complete'=>false];
    }
    private function period(array $s): array
    {
        $zone=new DateTimeZone('Europe/Moscow');
        return ['from'=>(new DateTimeImmutable('@'.$s['f']))->setTimezone($zone)->format(DATE_ATOM),
            'until'=>(new DateTimeImmutable('@'.$s['t']))->setTimezone($zone)->format(DATE_ATOM),'timezone'=>'Europe/Moscow',
            'native_legacy_clock_uncertainty_preserved'=>true,'mutable_rows_may_change_between_pages'=>true];
    }
    private function minimize(mixed $value): mixed
    {
        if(is_string($value)){if(str_starts_with($value,'data:'))return'[media bytes not read]';$selection=false;$links=false;return ManagerAiTextRedactor::redact($value,$selection,$links);}
        if(!is_array($value))return$value;
        $out=[];foreach($value as $key=>$item){if(is_string($key)&&preg_match('/\A(?:access_token|refresh_token|authorization|client_secret|signing_secret)\z/i',$key))$out[$key]='[credential omitted]';else$out[$key]=$this->minimize($item);}return$out;
    }
    private function q(string $sql,array $bindings=[]): PDOStatement
    {
        if(microtime(true)>$this->deadline)self::fail('time_limit');
        if(!str_starts_with($sql,'SELECT '))self::fail('unavailable');
        if($this->mysql)$sql='SELECT /*+ MAX_EXECUTION_TIME('.max(1,min(5000,(int)(($this->deadline-microtime(true))*1000))).') */ '.substr($sql,7);
        $q=$this->pdo->prepare($sql);$q->execute($bindings);if(microtime(true)>$this->deadline)self::fail('time_limit');return$q;
    }
    private function length(string $column): string
    {return $this->mysql?'OCTET_LENGTH(COALESCE('.$column.",''))":'LENGTH(CAST(COALESCE('.$column.",'') AS BLOB))";}
    private function now(): int
    {$now=$this->clock!==null?($this->clock)():time();if(!is_int($now)||$now<946684800||$now>4102444800)self::fail('unavailable');return$now;}
    private static function json(mixed $value): string
    {return json_encode($value,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);}
    private static function fail(string $reason): never {throw new DialogueReviewReadException($reason);}
}
