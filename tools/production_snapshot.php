<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$baseDir=dirname(__DIR__);
$profileManagerLists=in_array('--profile-manager-lists',$argv??[],true);
if($profileManagerLists)require_once $baseDir.'/tools/manager-read-profile.php';
require_once $baseDir.'/config.php';
require_once $baseDir.'/services/ConversationDb.php';
require_once $baseDir.'/services/DiagnosticLogger.php';
require_once $baseDir.'/services/ManagerPreparationMcpDiagnostics.php';
require_once $baseDir.'/services/ManagerPreparationMcpService.php';
require_once $baseDir.'/services/PaidDailyReport.php';
require_once $baseDir.'/services/ChannelDailyReport.php';
require_once $baseDir.'/services/ManagerAiDraftFeedbackReport.php';
require_once $baseDir.'/services/LegacyPaidYclidReader.php';
require_once $baseDir.'/services/RuntimeBootstrap.php';
require_once $baseDir.'/services/MigrationRunner.php';
require_once $baseDir.'/services/ManagerConversationService.php';
require_once $baseDir.'/services/ManagerVisibilityHealth.php';
require_once $baseDir.'/services/ManagerDeliveryStateService.php';
require_once $baseDir.'/services/LeadTaskService.php';
require_once $baseDir.'/services/CallbackGeneration.php';
require_once $baseDir.'/services/ManagerResponseHealth.php';
require_once $baseDir.'/services/AppleService39FirstReplyHealth.php';
require_once $baseDir.'/services/ManagerPushHealth.php';
require_once $baseDir.'/services/HandoffIntegrityHealth.php';
require_once $baseDir.'/services/WebsiteAttributionHealth.php';
require_once $baseDir.'/services/AdminProjectAccessHealth.php';
require_once $baseDir.'/services/AiInvocationMetadataSnapshot.php';

function tableExists(PDO $pdo,string $table):bool{
    $q=$pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?');$q->execute([$table]);return(int)$q->fetchColumn()>0;
}
function rows(PDO $pdo,string $sql,array $args=[]):array{$q=$pdo->prepare($sql);$q->execute($args);return$q->fetchAll();}
function redactSnapshotText(string $text):string{
    $text=preg_replace('/(?<!\d)(?:\+7|8)[\s\-\(\)]*(?:\d[\s\-\(\)]*){10}(?!\d)/u','[phone-redacted]',$text)??$text;
    return preg_replace('/\b[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}\b/iu','[email-redacted]',$text)??$text;
}
function compactText(string $text,int $limit=500):string{$text=redactSnapshotText($text);$text=preg_replace('/\s+/u',' ',trim($text))??trim($text);if(function_exists('mb_strlen')&&mb_strlen($text,'UTF-8')>$limit)return mb_substr($text,0,$limit-3,'UTF-8').'...';return strlen($text)>$limit?substr($text,0,$limit-3).'...':$text;}
function recentStructuredEvents(string $path,string $component,string $event,int $limit=30):array{
    if(!is_file($path)||!is_readable($path))return[];
    $raw=(string)@shell_exec('tail -n 500 '.escapeshellarg($path).' 2>/dev/null');
    if($raw==='')return[];
    $matched=[];
    foreach(array_reverse(preg_split('/\R/u',trim($raw))?:[]) as $line){
        $row=json_decode($line,true);
        if(!is_array($row))continue;
        if((string)($row['component']??'')!==$component||(string)($row['event']??'')!==$event)continue;
        $matched[]=$row;
        if(count($matched)>=$limit)break;
    }
    return $matched;
}
function recentStructuredComponentEvents(string $path,string $component,int $limit=50):array{
    if(!is_file($path)||!is_readable($path))return[];
    $raw=(string)@shell_exec('tail -n 800 '.escapeshellarg($path).' 2>/dev/null');
    if($raw==='')return[];
    $matched=[];
    foreach(array_reverse(preg_split('/\R/u',trim($raw))?:[]) as $line){
        $row=json_decode($line,true);
        if(!is_array($row)||(string)($row['component']??'')!==$component)continue;
        $matched[]=$row;
        if(count($matched)>=$limit)break;
    }
    return $matched;
}
function managerLeadDetailFailure(Throwable $e):array{
    $failure=['exception'=>get_class($e),'code'=>(string)$e->getCode()];
    if($e instanceof PDOException&&is_array($e->errorInfo)){$failure['sqlstate']=$e->errorInfo[0]??null;$failure['driver_code']=$e->errorInfo[1]??null;}
    return$failure;
}
function managerLeadDetailHealth(PDO $pdo):array{
    $expected=[
        'conversations'=>['lead_stage_key','lead_outcome','lead_close_reason','lead_outcome_note','lead_sale_amount','lead_sale_date','lead_outcome_updated_at','lead_outcome_manager_id'],
        'lead_stages'=>['stage_key','display_name','color','sort_order','is_active','is_terminal','is_won'],
        'lead_tags'=>['id','tag_key','display_name','color','sort_order','is_active'],
        'conversation_lead_tags'=>['conversation_id','tag_id'],
        'lead_stage_history'=>['id','conversation_id','from_stage_key','to_stage_key','changed_by_manager_id','created_at'],
        'lead_tasks'=>['id','conversation_id','title','due_at_utc','status','is_pinned','assigned_manager_id','created_by_manager_id','completed_at_utc','reminder_attempted_at_utc','reminder_notified_at_utc','created_at','updated_at'],
        'lead_close_reasons'=>['reason_key','display_name','sort_order','is_active'],
    ];
    $missing=[];
    foreach($expected as$table=>$columns){
        if(!tableExists($pdo,$table)){$missing[$table]=['__table__'];continue;}
        $q=$pdo->prepare('SELECT column_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=?');$q->execute([$table]);$actual=array_flip(array_map('strtolower',$q->fetchAll(PDO::FETCH_COLUMN)));
        foreach($columns as$column)if(!isset($actual[strtolower($column)]))$missing[$table][]=$column;
    }
    $ids=array_map('intval',array_column(rows($pdo,'SELECT id FROM conversations WHERE is_test=0 ORDER BY id DESC LIMIT 5'),'id'));
    $components=['pipeline'=>static fn(int$id)=>SalesPipelineService::conversationSnapshot($id),'tasks'=>static fn(int$id)=>LeadTaskService::listForConversation($id),'delivery_failure'=>static fn(int$id)=>ManagerDeliveryStateService::activeFailure($id)];
    $probes=[];
    foreach($components as$name=>$load){$failures=[];foreach($ids as$id){try{$load($id);}catch(Throwable $e){$failure=managerLeadDetailFailure($e);$key=json_encode($failure,JSON_UNESCAPED_SLASHES);$failures[$key]=($failures[$key]??0)+1;}}$probes[$name]=['ok'=>!$failures,'attempts'=>count($ids),'failures'=>array_map(static function($key,$count){return['count'=>$count]+(json_decode($key,true)?:[]);},array_keys($failures),array_values($failures))];}
    $ok=!$missing;foreach($probes as$probe)if(!$probe['ok'])$ok=false;
    return['ok'=>$ok,'sample_size'=>count($ids),'schema'=>['ok'=>!$missing,'missing'=>$missing],'components'=>$probes];
}
function recentTelegramManagerCallback(PDO $pdo,string $structuredPath):array{
    $q=$pdo->query("SELECT m.conversation_id,m.text,m.created_at,c.external_chat_id,c.status,(SELECT COUNT(*) FROM messages o WHERE o.conversation_id=m.conversation_id AND o.direction='outbound' AND o.sender_type='ai' AND o.created_at>=m.created_at) AS ai_outbound_after,(SELECT COUNT(*) FROM conversation_events e WHERE e.conversation_id=m.conversation_id AND e.event_type='waiting_manager' AND e.created_at>=m.created_at) AS waiting_events_after FROM messages m JOIN conversations c ON c.id=m.conversation_id WHERE m.channel='telegram' AND m.direction='inbound' AND m.metadata_json LIKE '%\"type\":\"callback\"%' AND m.text LIKE '%manager_request%' ORDER BY m.id DESC LIMIT 1");
    $row=$q->fetch();if(!$row)return['found'=>false];
    $callbackAt=(string)$row['created_at'];$chatId=(string)$row['external_chat_id'];$events=[];
    foreach(recentStructuredComponentEvents($structuredPath,'interaction_guard',100) as$event){if((string)($event['chat_id']??'')!==$chatId)continue;if(strtotime((string)($event['ts']??''))<strtotime($callbackAt.' UTC')-5)continue;$data=(array)($event['data']??[]);$events[]=['ts'=>$event['ts']??null,'component'=>'interaction_guard','event'=>$event['event']??null,'level'=>$event['level']??null,'data'=>array_intersect_key($data,array_flip(['reason','scope','payload','current_status','expected_status','generation','current_generation']))];}
    foreach(recentStructuredComponentEvents($structuredPath,'telegram_transport',100) as$event){if((string)($event['chat_id']??'')!==$chatId)continue;if(strtotime((string)($event['ts']??''))<strtotime($callbackAt.' UTC')-5)continue;$data=(array)($event['data']??[]);$events[]=['ts'=>$event['ts']??null,'component'=>'telegram_transport','event'=>$event['event']??null,'level'=>$event['level']??null,'data'=>array_intersect_key($data,array_flip(['method','http','ok','curl_errno','description']))];}
    foreach(recentStructuredComponentEvents($structuredPath,'incoming_dispatch',100) as$event){if((string)($event['chat_id']??'')!==$chatId)continue;if(strtotime((string)($event['ts']??''))<strtotime($callbackAt.' UTC')-5)continue;$data=(array)($event['data']??[]);$events[]=['ts'=>$event['ts']??null,'component'=>'incoming_dispatch','event'=>$event['event']??null,'level'=>$event['level']??null,'data'=>array_intersect_key($data,array_flip(['platform','type','status']))];}
    foreach(recentStructuredComponentEvents($structuredPath,'telegram_webhook',100) as$event){$eventName=(string)($event['event']??'');if((string)($event['chat_id']??'')!==$chatId&&$eventName!=='fatal')continue;if(strtotime((string)($event['ts']??''))<strtotime($callbackAt.' UTC')-5)continue;$data=(array)($event['data']??[]);$safe=array_intersect_key($data,array_flip(['update_id','type','source_key','error','file','line']));if(isset($safe['error']))$safe['error']=compactText((string)$safe['error'],500);$events[]=['ts'=>$event['ts']??null,'component'=>'telegram_webhook','event'=>$eventName,'level'=>$event['level']??null,'data'=>$safe];}
    usort($events,static fn(array$a,array$b)=>strcmp((string)($a['ts']??''),(string)($b['ts']??'')));
    return['found'=>true,'conversation_id'=>(int)$row['conversation_id'],'callback_at'=>$callbackAt,'payload'=>CallbackGeneration::base((string)$row['text']),'conversation_status'=>(string)$row['status'],'ai_outbound_after'=>(int)$row['ai_outbound_after'],'waiting_events_after'=>(int)$row['waiting_events_after'],'events'=>array_slice($events,-20)];
}

try{
    $pdo=ConversationDb::connection();
    // Opt-in probes must not enter the legacy project UPSERT bootstrap.
    // Verify existing metadata only; fail closed rather than repair configuration.
    if($profileManagerLists)ProjectAccessService::initializeReadOnly();
    $ping=ConversationDb::ping();
    $root=realpath($baseDir)?:$baseDir;
    $sha=trim((string)@shell_exec('cd '.escapeshellarg($root).' && git rev-parse HEAD 2>/dev/null'));
    $branch=trim((string)@shell_exec('cd '.escapeshellarg($root).' && git rev-parse --abbrev-ref HEAD 2>/dev/null'));
    $snapshot=[
        'ok'=>true,
        'generated_at'=>gmdate('c'),
        'production'=>['sha'=>$sha,'branch'=>$branch],
        // Metadata only. This private collection is never composed/published;
        // the existing encrypted projector supplies independent capture aliases.
        'ai_invocation_metadata_private'=>AiInvocationMetadataSnapshot::collect(),
        'manager_mcp_discovery'=>ManagerPreparationMcpDiagnostics::snapshot(),
        'manager_preparation'=>(new ManagerPreparationMcpService($pdo))->preparationHealth(),
        'database'=>['name'=>$ping['database']??null,'host'=>$ping['host']??null,'latency_ms'=>$ping['latency_ms']??null],
        'migrations'=>(new MigrationRunner())->status(),
        'stats'=>[],
        'managers'=>[],
        'manager_usage'=>[],
        'manager_visibility'=>[],
        'manager_response_health'=>[],
        'appleservice39_first_reply_health'=>['ok'=>false,'error'=>'schema_missing'],
        'manager_push_health'=>[],
        'manager_lead_detail_health'=>[],
        'recent_telegram_manager_callback'=>[],
        'handoff_integrity_health'=>[],
        'admin_project_access_health'=>['ok'=>false,'error'=>'schema_missing'],
        'health'=>[
            'manager_visibility_ok'=>true,
            'manager_visibility_anomalies'=>[],
            'manager_response_ok'=>true,
            'appleservice39_first_reply_ok'=>false,
            'manager_push_ok'=>true,
            'manager_lead_detail_ok'=>true,
            'handoff_integrity_ok'=>true,
            'admin_project_access_ok'=>false,
            'website_attribution_ok'=>true,
            'website_attribution_anomalies'=>[],
        ],
        'projects'=>[],
        'sources'=>[],
        'website_attribution'=>[],
        'recent_entry_attribution'=>[],
        'recent_manager_priority_events'=>[],
        'recent_manager_push_events'=>[],
        'conversation_status'=>[],
        'recent_admin_audit'=>[],
        'recent_messages'=>[],
        'recent_events'=>[],
        'recent_manager_delivery_failures'=>[],
    ];

    foreach(['customers','customer_channels','conversations','messages','managers','manager_assignments','conversation_events','admin_audit_log']as$table){
        if(tableExists($pdo,$table))$snapshot['stats'][$table]=(int)$pdo->query('SELECT COUNT(*) FROM `'.$table.'`')->fetchColumn();
    }
    if(tableExists($pdo,'managers'))$snapshot['managers']=rows($pdo,'SELECT id,login,display_name,role,is_active,is_working,last_login_at FROM managers ORDER BY id');
    if(tableExists($pdo,'manager_assignments'))$snapshot['manager_usage']=rows($pdo,"SELECT m.id AS manager_id,m.login,COUNT(a.id) AS assignments_total,SUM(CASE WHEN a.id IS NOT NULL AND a.released_at IS NULL THEN 1 ELSE 0 END) AS assignments_open FROM managers m LEFT JOIN manager_assignments a ON a.manager_id=m.id GROUP BY m.id,m.login ORDER BY m.id");
    if(tableExists($pdo,'projects'))$snapshot['projects']=rows($pdo,'SELECT id,project_key,display_name,is_active FROM projects ORDER BY id');
    if(tableExists($pdo,'managers')&&tableExists($pdo,'projects')&&tableExists($pdo,'manager_projects')){
        $adminProjectAccessHealth=AdminProjectAccessHealth::collect($pdo);
        $snapshot['admin_project_access_health']=$adminProjectAccessHealth;
        $snapshot['health']['admin_project_access_ok']=$adminProjectAccessHealth['ok'];
    }
    if(tableExists($pdo,'conversation_sources')&&tableExists($pdo,'projects'))$snapshot['sources']=rows($pdo,'SELECT s.id,p.project_key,s.source_key,s.display_name,s.channel,s.is_active,s.primary_group_id,s.fallback_mode,s.fallback_group_id,s.fallback_after_minutes FROM conversation_sources s JOIN projects p ON p.id=s.project_id ORDER BY p.project_key,s.id');
    if(tableExists($pdo,'conversations')){
        $snapshot['conversation_status']=rows($pdo,'SELECT project_key,channel,status,COUNT(*) AS count FROM conversations GROUP BY project_key,channel,status ORDER BY project_key,channel,status');
        $snapshot['recent_entry_attribution']=rows($pdo,"SELECT id AS conversation_id,project_key,channel,source_id,entry_channel,attribution_region,attribution_campaign,status,manager_id,started_at,last_message_at FROM conversations WHERE entry_channel IS NOT NULL AND entry_channel<>'' ORDER BY id DESC LIMIT 50");
    }
    $aiFeedback=ManagerAiDraftFeedbackReport::collect($pdo,ProjectConfig::projectId(),new DateTimeImmutable('now',new DateTimeZone('UTC')));
    $snapshot['manager_ai_feedback']=$aiFeedback['summary'];
    // Never compose or publish this collection. The existing encrypted evidence
    // projector is its sole export path; ordinary public output gets aggregates.
    $snapshot['manager_ai_feedback_private']=$aiFeedback['samples'];
    try {
        $snapshot['channel_daily']=ChannelDailyReport::collect($pdo,ProjectConfig::projectId(),new DateTimeImmutable('now',new DateTimeZone('UTC')));
    } catch (Throwable $e) {
        $snapshot['channel_daily']=['ok'=>false,'error'=>$e->getMessage()==='channel_report_conversation_limit'?'channel_report_conversation_limit':'channel_report_collection_failed'];
    }
    try {
        $paidChatResolver=null;
        $paidAttributionBasis='current_saved_traffic_yclid';
        if(!RuntimeBootstrap::isStandalone()){
            RuntimeBootstrap::boot($baseDir);
            require_once $baseDir.'/maxsearchclass.php';
            $paidChatResolver=static fn(array $chatKeys):array=>LegacyPaidYclidReader::paidChatKeys($chatKeys,(int)MaxSearchApi::$yclidHL);
            $paidAttributionBasis='current_saved_bitrix_yclid';
        }
        $snapshot['paid_daily']=PaidDailyReport::collect(
            $pdo,$baseDir,ProjectConfig::projectId(),new DateTimeImmutable('now',new DateTimeZone('UTC')),
            $paidChatResolver,$paidAttributionBasis
        );
    } catch (Throwable $e) {
        // Reporting failure is explicit and cannot fabricate zero-valued cohorts.
        $reason=$e->getMessage();
        $snapshot['paid_daily']=['ok'=>false,'error'=>preg_match('/\Apaid_report_[a-z_]+\z/',$reason)?$reason:'paid_report_collection_failed'];
    }
    if(tableExists($pdo,'admin_audit_log'))$snapshot['recent_admin_audit']=rows($pdo,'SELECT id,actor_manager_id,action,entity_type,entity_id,project_key,created_at FROM admin_audit_log ORDER BY id DESC LIMIT 80');

    $snapshot['recent_manager_priority_events']=recentStructuredEvents(DiagnosticLogger::filePath(),'manager_priority','push_selected',30);
    $snapshot['recent_manager_push_events']=recentStructuredComponentEvents(DiagnosticLogger::filePath(),'manager_push',50);

    if(tableExists($pdo,'conversations')&&tableExists($pdo,'conversation_sources')&&tableExists($pdo,'projects')){
        $websiteRows=rows($pdo,"SELECT c.id AS conversation_id,c.project_key,c.source_id,c.status,c.manager_id,c.started_at,c.last_message_at,s.source_key,p.project_key AS source_project_key,s.channel AS source_channel FROM conversations c LEFT JOIN conversation_sources s ON s.id=c.source_id LEFT JOIN projects p ON p.id=s.project_id WHERE c.channel='website' ORDER BY c.id DESC LIMIT 50");
        $snapshot['website_attribution']=$websiteRows;
        $websiteHealth=WebsiteAttributionHealth::evaluate($websiteRows);
        $snapshot['health']['website_attribution_ok']=$websiteHealth['ok'];
        $snapshot['health']['website_attribution_anomalies']=$websiteHealth['anomalies'];
    }

    if($profileManagerLists)$managerResourceStart=ManagerReadProfileResources::sample($pdo);
    foreach($snapshot['managers'] as $manager){
        if(!(int)($manager['is_active']??0))continue;
        $id=(int)$manager['id'];
        // Time the existing bounded probes; do not add requests or transcript data.
        $allProfile=$mineProfile=$waitingProfile=null;
        $loadStarted=hrtime(true);
        if($profileManagerLists){$all=ManagerReadProfile::capture($pdo,static fn()=>ManagerConversationService::list($id,'all',200,'*'),$allProfile);}
        else{$all=ManagerConversationService::list($id,'all',200,'*');}
        $allMs=round((hrtime(true)-$loadStarted)/1e6,1);
        if($profileManagerLists)$allMs=$allProfile['load_ms'];
        $loadStarted=hrtime(true);
        if($profileManagerLists){$mine=ManagerReadProfile::capture($pdo,static fn()=>ManagerConversationService::list($id,'mine',200,'*'),$mineProfile);}
        else{$mine=ManagerConversationService::list($id,'mine',200,'*');}
        $mineMs=round((hrtime(true)-$loadStarted)/1e6,1);
        if($profileManagerLists)$mineMs=$mineProfile['load_ms'];
        $loadStarted=hrtime(true);
        if($profileManagerLists){$waiting=ManagerReadProfile::capture($pdo,static fn()=>ManagerConversationService::list($id,'waiting',200,'*'),$waitingProfile);}
        else{$waiting=ManagerConversationService::list($id,'waiting',200,'*');}
        $waitingMs=round((hrtime(true)-$loadStarted)/1e6,1);
        if($profileManagerLists)$waitingMs=$waitingProfile['load_ms'];
        $otherAssigned=0;
        foreach($all as $conversation){$assigned=(int)($conversation['manager_id']??0);if($assigned>0&&$assigned!==$id)$otherAssigned++;}
        $entry=[
            'manager_id'=>$id,
            'login'=>(string)($manager['login']??''),
            'role'=>(string)($manager['role']??'manager'),
            'is_working'=>(bool)($manager['is_working']??false),
            'all'=>count($all),
            'mine'=>count($mine),
            'waiting'=>count($waiting),
            'assigned_to_others'=>$otherAssigned,
            'load_ms'=>['all'=>$allMs,'mine'=>$mineMs,'waiting'=>$waitingMs],
        ];
        if($profileManagerLists)$entry['read_profile']=['all'=>$allProfile,'mine'=>$mineProfile,'waiting'=>$waitingProfile];
        $visibilityCheck=ManagerVisibilityHealth::assess($manager,$all,$mine,$waiting);
        $entry['sample_check']=$visibilityCheck;
        $snapshot['manager_visibility'][]=$entry;
        if(!$visibilityCheck['ok']){
            $snapshot['health']['manager_visibility_ok']=false;
            $snapshot['health']['manager_visibility_anomalies'][]=[
                'manager_id'=>$id,'login'=>$entry['login'],'reason'=>$visibilityCheck['reason'],'all'=>$entry['all'],'mine'=>$entry['mine'],'waiting'=>$entry['waiting']
            ];
        }
    }

    if($profileManagerLists){
        $snapshot['manager_resource_profile']=ManagerReadProfileResources::summarize($managerResourceStart,ManagerReadProfileResources::sample($pdo));
    }

    // Missing response data is different from a verified empty queue.
    $firstReplyIds=null;
    if(tableExists($pdo,'conversations')&&tableExists($pdo,'conversation_events')&&tableExists($pdo,'messages')){
        $managerResponseHealth=ManagerResponseHealth::collect($pdo,firstReplyIds:$firstReplyIds);
        $snapshot['manager_response_health']=$managerResponseHealth;
        $snapshot['health']['manager_response_ok']=$managerResponseHealth['ok'];
        try {
            $replyHealth=AppleService39FirstReplyHealth::collect($pdo);
            $snapshot['appleservice39_first_reply_health']=$replyHealth;
            $snapshot['health']['appleservice39_first_reply_ok']=$replyHealth['ok'];
        } catch (Throwable $unavailable) {
            $snapshot['appleservice39_first_reply_health']=['ok'=>false,'error'=>'read_unavailable'];
        }
    }

    if(tableExists($pdo,'conversations')&&tableExists($pdo,'conversation_events')&&tableExists($pdo,'manager_assignments')){
        $handoffIntegrity=HandoffIntegrityHealth::collect($pdo);
        $snapshot['handoff_integrity_health']=$handoffIntegrity;
        $snapshot['health']['handoff_integrity_ok']=$handoffIntegrity['ok'];
    }

    if(tableExists($pdo,'managers')){
        $managerPushHealth=ManagerPushHealth::collect($pdo);
        $snapshot['manager_push_health']=$managerPushHealth;
        $snapshot['health']['manager_push_ok']=$managerPushHealth['ok'];
    }

    if(tableExists($pdo,'conversations')){
        $managerLeadDetail=managerLeadDetailHealth($pdo);
        $snapshot['manager_lead_detail_health']=$managerLeadDetail;
        $snapshot['health']['manager_lead_detail_ok']=$managerLeadDetail['ok'];
    }

    if(tableExists($pdo,'conversations')&&tableExists($pdo,'messages')&&tableExists($pdo,'conversation_events')){
        $snapshot['recent_telegram_manager_callback']=recentTelegramManagerCallback($pdo,DiagnosticLogger::filePath());
    }

    if(tableExists($pdo,'messages')){
        $messages=rows($pdo,'SELECT id,conversation_id,direction,sender_type,channel,text,created_at FROM messages ORDER BY id DESC LIMIT 60');
        foreach($messages as&$m)$m['text']=compactText((string)$m['text']);unset($m);$snapshot['recent_messages']=$messages;
    }
    if(tableExists($pdo,'conversation_events')){
        $snapshot['recent_events']=rows($pdo,'SELECT id,conversation_id,event_type,actor_type,actor_id,created_at FROM conversation_events ORDER BY id DESC LIMIT 60');
        $failures=rows($pdo,"SELECT id,conversation_id,actor_id,payload_json,created_at FROM conversation_events WHERE event_type='manager_message_failed' ORDER BY id DESC LIMIT 30");
        foreach($failures as &$failure){
            $payload=json_decode((string)($failure['payload_json']??''),true);
            $failure['payload']=is_array($payload)?$payload:[];
            unset($failure['payload_json']);
        }
        unset($failure);
        $snapshot['recent_manager_delivery_failures']=$failures;
    }

    // Keep this aggregate out of the opt-in list profiler. A failed probe
    // must not interrupt the existing snapshot or export exception details.
    if (!$profileManagerLists && ProjectConfig::projectId()==='anytour') {
        $snapshot['manager3_feed']=['ok'=>false];
        if ($snapshot['health']['admin_project_access_ok'] && $snapshot['health']['manager_visibility_ok']
            && isset($snapshot['stats']['conversations']) && is_readable($baseDir.'/services/Manager3FeedHealth.php')) {
            try {
                require_once __DIR__.'/sanitize_public_diagnostics.php';
                require_once $baseDir.'/services/Manager3FeedHealth.php';
                $feed=Manager3FeedHealth::snapshot(static function(string $probe) use ($pdo,$firstReplyIds,$baseDir): array {
                    if ($probe==='inventory') return Manager3FeedHealth::collect($pdo,$firstReplyIds);
                    if ($probe==='observations') {
                        require_once $baseDir.'/services/Manager3DialogueObservations.php';
                        return Manager3DialogueObservations::report($pdo,time());
                    }
                    require_once $baseDir.'/services/Manager3ForecastValidation.php';
                    return Manager3ForecastValidation::$probe($pdo,time());
                });
                $snapshot['manager3_feed']=publicManager3Feed($feed);
                unset($feed);
            } catch (Throwable) {
                $snapshot['manager3_feed']=['ok'=>false];
            }
        }
    }

    unset($firstReplyIds);
    $json=json_encode($snapshot,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT|JSON_INVALID_UTF8_SUBSTITUTE);
    if($json===false)throw new RuntimeException('production_snapshot_json_encode_failed: '.json_last_error_msg());
    echo $json."\n";
}catch(Throwable $e){
    fwrite(STDERR,json_encode(['ok'=>false,'error'=>$e->getMessage()],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE)."\n");exit(1);
}
