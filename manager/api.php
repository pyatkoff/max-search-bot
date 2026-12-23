<?php
$baseDir = dirname(__DIR__);
require_once $baseDir . '/config.php';
require_once $baseDir . '/maxsearchclass.php';
require_once __DIR__ . '/lib/ManagerHttp.php';
require_once $baseDir . '/services/ManagerAvailabilityService.php';
require_once $baseDir . '/services/ManagerConversationService.php';
require_once $baseDir . '/services/ManagerQueueProjectionService.php';
require_once $baseDir . '/services/ManagerOutboundService.php';
require_once $baseDir . '/services/ManagerMessageEditService.php';
require_once $baseDir . '/services/ManagerDeliveryStateService.php';
require_once $baseDir . '/services/ManagerMessageMediaService.php';
require_once $baseDir . '/services/ManagerHandoffContextService.php';
require_once $baseDir . '/services/ManagerHandoffEventContextService.php';
require_once $baseDir . '/services/ProjectAccessService.php';
require_once $baseDir . '/services/RoutingAdminService.php';
require_once $baseDir . '/services/AdminDirectoryService.php';
require_once $baseDir . '/services/ManagerPriorityService.php';
require_once $baseDir . '/services/ManagerReplyQueueService.php';
ManagerHttp::startJson();

function out(array $data, int $status=200): void { ManagerHttp::respond($data,$status); }
function adminDirectorySaveStatus(array $result): int {
    if(!empty($result['ok']))return 200;
    $error=(string)($result['error']??'save_failed');
    if(in_array($error,['duplicate_project_key','duplicate_login'],true))return 409;
    if(in_array($error,['project_save_failed','manager_save_failed'],true))return 500;
    if($error==='not_found')return 404;
    return 422;
}

$data=ManagerHttp::body(); $action=(string)($data['action']??'');
// Session revalidation may reinstall PHP's cache limiter or a stale cookie.
if(in_array($action,['ghost_watch','ghost_text_status','ghost_text_event'],true)){
    header_register_callback(static function():void{
        header_remove('Set-Cookie');
        header('Cache-Control: no-store');
    });
}
if($action==='login'){
    $m=ManagerAuthService::authenticate((string)($data['login']??''),(string)($data['password']??''));
    if(!$m) out(['ok'=>false,'error'=>'invalid_credentials'],401);
    session_regenerate_id(true); $_SESSION['manager_id']=(int)$m['id'];
    out(['ok'=>true,'manager'=>$m+['supervision_available'=>ManagerSupervisorAccessService::scopes((int)$m['id'])!==[]],'projects'=>$m['projects']??[],'csrf'=>ManagerHttp::csrf(true)]);
}

// Healthy startup and queue polling need only the existing project metadata.
// Preserve the legacy startup recovery if the read-only check refuses.
$startupRead=in_array($action,['me','list','counts'],true);
if(($startupRead||in_array($action,['detail','ghost_text_status','ghost_text_event','ghost_watch','message_target','message_search','message_context','message_materials','reply_queue_resolve','reply_queue_undo','reply_queue_receipt','media_receipt','media_cancel'],true))&&ManagerHttp::managerId()>0){
    try{ProjectAccessService::initializeReadOnly();}
    catch(Throwable $ignored){if(!$startupRead)out(['ok'=>false,'error'=>'project_unavailable'],503);}
}
$m=ManagerHttp::requireManager();
$isAdmin=ManagerHttp::isAdmin($m);
if($action==='me') out(['ok'=>true,'manager'=>$m+['supervision_available'=>ManagerSupervisorAccessService::scopes((int)$m['id'])!==[]],'projects'=>$m['projects']??[],'csrf'=>ManagerHttp::csrf(true)]);
ManagerHttp::requireCsrf($data);

if($action==='logout'){ $_SESSION=[]; session_destroy(); out(['ok'=>true]); }
if($action==='set_working'){
    $ok=ManagerAvailabilityService::setWorking((int)$m['id'],!empty($data['working']));
    $fresh=ManagerAuthService::byId((int)$m['id']);
    out(['ok'=>$ok,'manager'=>$fresh]);
}
if($action==='projects') out(['ok'=>true,'projects'=>ProjectAccessService::projectsForManager((int)$m['id'])]);
if($action==='manager_filters'){ ManagerHttp::requireAdmin($m); out(['ok'=>true,'managers'=>ManagerConversationService::filterManagers((int)$m['id'])]); }
if($action==='admin_snapshot'){
    ManagerHttp::requireAdmin($m);
    $admin=AdminDirectoryService::snapshot();
    try{
        $admin['priority']=ManagerPriorityService::snapshot();
        $admin['priority_available']=true;
    }catch(Throwable $e){
        $admin['priority']=['rules'=>[],'rule_types'=>[]];
        $admin['priority_available']=false;
    }
    out(['ok'=>true,'admin'=>$admin]);
}
if($action==='save_project'){ ManagerHttp::requireAdmin($m); $r=AdminDirectoryService::saveProject($data,(int)$m['id']); out($r,adminDirectorySaveStatus($r)); }
if($action==='save_manager'){ ManagerHttp::requireAdmin($m); $r=AdminDirectoryService::saveManager($data,(int)$m['id']); out($r,adminDirectorySaveStatus($r)); }
if($action==='save_priority_rule'){ ManagerHttp::requireAdmin($m); $r=ManagerPriorityService::saveRule($data,(int)$m['id']); out($r,$r['ok']?200:409); }
if($action==='routing_snapshot') out(['ok'=>true,'routing'=>RoutingAdminService::snapshot((int)$m['id'],(string)($data['project_key']??''))]);
if($action==='save_group'){
    $r=RoutingAdminService::saveGroupResult((int)$m['id'],(string)($data['project_key']??''),(int)($data['group_id']??0),(string)($data['group_key']??''),(string)($data['display_name']??''),(array)($data['member_ids']??[]),array_key_exists('territory_region_ids',$data)?$data['territory_region_ids']:null);
    if(!empty($r['ok']))out($r);
    $error=(string)($r['error']??'save_failed');
    $status=in_array($error,['admin_required','project_access_denied'],true)?403:(in_array($error,['project_not_found','group_not_found'],true)?404:($error==='duplicate_group_key'?409:($error==='save_failed'?500:422)));
    out($r,$status);
}
if($action==='save_source'){
    $r=RoutingAdminService::saveSourceResult((int)$m['id'],(string)($data['project_key']??''),(int)($data['source_id']??0),(string)($data['source_key']??''),(string)($data['display_name']??''),(string)($data['channel']??''),(int)($data['primary_group_id']??0),(string)($data['fallback_mode']??'none'),(int)($data['fallback_group_id']??0),(int)($data['fallback_after_minutes']??0),(string)($data['handling_mode']??'ai'),!empty($data['suppress_channel_offer']));
    if(!empty($r['ok']))out($r);
    $error=(string)($r['error']??'save_failed');
    $status=in_array($error,['admin_required','project_access_denied'],true)?403:(in_array($error,['project_not_found','source_not_found'],true)?404:($error==='duplicate_source_key'?409:($error==='save_failed'?500:422)));
    out($r,$status);
}
if($action==='list'){
    require_once $baseDir.'/services/ManagerAiInboxStatusService.php';
    $queue=(string)($data['queue']??'waiting');
    $actor=(int)$m['id'];
    session_write_close();
    $rows=ManagerConversationService::list($actor,$queue,100,(string)($data['project_key']??'*'),$isAdmin?(string)($data['manager_filter']??''):'');
    $rows=ManagerQueueProjectionService::actionableRows($queue,$rows);
    $rows=ManagerConversationService::displayRows(ManagerAiInboxStatusService::decorate($rows,$actor));
    ManagerHttp::revalidateSession($actor,(string)$data['csrf']);
    out(['ok'=>true,'conversations'=>$rows]);
}
if($action==='counts'){
    $projectKey=(string)($data['project_key']??'*');
    // Auth and CSRF are captured; these read-only projections must not hold
    // the account's session lock while bounded queue lists are loaded.
    session_write_close();
    out(['ok'=>true,'counts'=>ManagerQueueProjectionService::counts((int)$m['id'],$projectKey,($data['scope']??null)==='inbox_tabs',is_string($data['only_tab']??null)?$data['only_tab']:null)]);
}
if($action==='detail'){
    $conversationId=(int)($data['conversation_id']??0);
    $cursor=$data['before_id']??0;
    if((!is_int($cursor)&&!(is_string($cursor)&&preg_match('/^(?:0|[1-9][0-9]*)$/D',$cursor)))
        ||filter_var($cursor,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]])===false)out(['ok'=>false,'error'=>'invalid_history_cursor'],422);
    $beforeId=(int)$cursor;
    $openUnread=array_key_exists('open_unread',$data)?$data['open_unread']:false;
    if(!is_bool($openUnread)||($openUnread&&$beforeId>0))out(['ok'=>false,'error'=>'invalid_unread_open'],422);
    // Identity, CSRF and request arguments are captured. The read-only loaders
    // enforce conversation access; slow history must not lock this session's
    // card, newer transcript or reply requests behind SQL/media hydration.
    session_write_close();
    try{
        $d=ManagerConversationService::detail($conversationId,(int)$m['id'],$beforeId,200,false,$openUnread,$beforeId===0);
        if($d){
            $d['messages']=ManagerMessageMediaService::hydrate((array)($d['messages']??[]));
        }
    }catch(Throwable $e){out(['ok'=>false,'error'=>'conversation_load_failed'],500);}
    if(!$d) out(['ok'=>false,'error'=>'not_found'],404);

    // Project the existing business resolver only from the authorized detail.
    $d['conversation']['request_kind']=ManagerConversationService::requestKind($d['conversation']);

    // This is panel context, not a stored or delivered bot message. Older
    // history pages must not replace the context from the latest detail.
    if ($beforeId===0) $d['handoff_context']=null;
    if ($beforeId===0 && !$d['has_manager_reply']) {
        $chatId=$d['conversation']['external_chat_id']??null;
        // AnyTour's legacy dialogue store also serves Telegram and website IDs.
        if($chatId!==null&&$chatId!==''&&ProjectMaxConnection::isLegacyProject((string)($d['conversation']['project_key']??''))&&class_exists('MaxSearchApi')){
            try{
                $handoffContext=ManagerHandoffEventContextService::latestManagerRequest($conversationId);
                $native = in_array($d['conversation']['channel'] ?? '', ['max','telegram'], true);
                $summary=ManagerHandoffContextService::build((array)MaxSearchApi::getAiSearchContext($chatId),$d['messages'],$handoffContext,$native ? $chatId : null);
                if($summary!==''){
                    $d['handoff_context']=['summary'=>$summary,'guidance'=>ManagerHandoffContextService::firstReplyGuidance(),'attachments'=>ManagerHandoffContextService::customerAttachments($d['messages'])];
                }
            }catch(Throwable $ignored){}
        }elseif(is_array($d['conversation']['repair_context']??null)){
            $repair=$d['conversation']['repair_context'];$summary=[];
            if(!empty($repair['model']))$summary[]='Модель: '.$repair['model'];
            if(!empty($repair['service']))$summary[]='Услуга: '.$repair['service'];
            if($summary)$d['handoff_context']=[
                'summary'=>implode("\n",$summary),
                'guidance'=>'Учитывайте уже указанные модель и услугу. Уточняйте только недостающие детали ремонта.',
                'attachments'=>ManagerHandoffContextService::customerAttachments($d['messages']),
            ];
        }
    }

    $d['delivery_failure']=ManagerDeliveryStateService::activeFailure($conversationId);
    $capturedSupervisor=!empty($d['supervisor_read']);
    if($capturedSupervisor){
        $fresh=ManagerConversationService::visibleConversation($conversationId,(int)$m['id'],true);
        if(!$fresh)out(['ok'=>false,'error'=>'not_found'],404);
        foreach(['manager_id','project_key','source_id','status','channel'] as $key)if($fresh[$key]!==$d['conversation'][$key])out(['ok'=>false,'error'=>'context_stale'],409);
    }
    $supervisor=(int)($d['conversation']['manager_id']??0)!==(int)$m['id']&&ManagerSupervisorAccessService::canRead((int)$m['id'],$d['conversation']);
    $d['supervisor_read']=$supervisor;
    $d['read_state']=ManagerReadService::snapshot((int)$m['id'],$d['conversation']);
    if($beforeId===0){
        $d['edit_candidates']=[];
        if(!$supervisor&&empty($d['owner_read'])&&!empty($d['messages'])&&(int)$d['conversation']['manager_id']===(int)$m['id']&&$d['conversation']['status']==='manager'){
            try{
                $d['edit_candidates']=ManagerMessageEditService::editableForConversation($conversationId,(int)$m['id']);
            }catch(Throwable $ignored){/* Edit hints must never block the transcript. */}
        }
    }
    if($beforeId===0&&($d['conversation']['project_key']??null)==='anytour'){
        $d['draft_suggestion']=null;
        $d['ghost_watch']=!$supervisor&&(int)$d['conversation']['manager_id']===(int)$m['id']&&$d['conversation']['status']==='manager';
        if($d['ghost_watch']&&empty($d['owner_read']))$d['ghost_diagnostics']=true;
        if(!$supervisor&&(int)$d['conversation']['manager_id']===(int)$m['id']&&$d['conversation']['status']==='manager'){
            try {
                require_once dirname(__DIR__).'/services/ManagerAutomaticDraftService.php';
                $latest=end($d['messages']);
                if($latest){
                    $ghost=ManagerAutomaticDraftService::suggestionStatus($conversationId,(int)$m['id'],(int)$latest['id']);
                    if($ghost['draft_suggestion']!==null)ManagerHttp::revalidateSession((int)$m['id'],(string)$data['csrf']);
                    $d=array_replace($d,$ghost);
                }
            }catch(Throwable $ignored){/* Draft lookup must not block chat. */}
        }
    }
    out(['ok'=>true]+$d);
}
if(in_array($action,['ghost_watch','ghost_text_event'],true)
    &&(($data['cabinet']??null)==='manager3'||isset($_SERVER['HTTP_X_MANAGER3_BINDING']))){
    require_once $baseDir.'/services/Manager3ReadApp.php';
    $binding=Manager3ReadApp::binding();
    if(($data['cabinet']??null)!=='manager3'||$binding===null||!hash_equals($binding,$_SERVER['HTTP_X_MANAGER3_BINDING']??''))
        out(['ok'=>false,'error'=>'invalid_manager3_binding'],403);
}
$managerGhostTextStatus=static function(int $cid,int $actor,int $latest): array {
    $c=ManagerConversationService::visibleConversation($cid,$actor);
    if(($c['project_key']??null)!=='anytour'||($c['status']??null)!=='manager'||(int)($c['manager_id']??0)!==$actor)
        out(['ok'=>false,'error'=>'not_found'],404);
    require_once dirname(__DIR__).'/services/ManagerAutomaticDraftService.php';
    return ['ok'=>true]+ManagerAutomaticDraftService::suggestionStatus($cid,$actor,$latest);
};
if($action==='ghost_watch'){
    $cid=$data['conversation_id']??null;$latest=$data['latest_message_id']??null;$cabinet=$data['cabinet']??null;
    if(!is_int($cid)||$cid<1||!is_int($latest)||$latest<0||!in_array($cabinet,['manager2','manager3'],true)
        ||(array_key_exists('foreground',$data)&&($data['foreground']!==true||($_SERVER['REQUEST_METHOD']??'')!=='POST'))
        ||(array_key_exists('await_ready',$data)&&($data['await_ready']!==true||($data['foreground']??null)!==true))
        ||(array_key_exists('include_decision',$data)&&($data['include_decision']!==true||$latest<1||($data['foreground']??null)!==true))
        ||(array_key_exists('include_ghost_status',$data)&&($data['include_ghost_status']!==true
            ||$cabinet!=='manager2'||$latest<1||($data['await_ready']??null)!==true))
        ||(array_key_exists('transcript_digest',$data)&&($cabinet!=='manager3'||$latest<1||($data['await_ready']??null)!==true
            ||!is_string($data['transcript_digest'])||!preg_match('/\A[0-9a-f]{64}\z/D',$data['transcript_digest'])))
        ||(array_key_exists('deadline_hint',$data)&&($data['deadline_hint']!==true
            ||$cabinet!=='manager3'||$latest<1||($data['await_ready']??null)!==true)))
        out(['ok'=>false,'error'=>'invalid_ghost_input'],422);
    try{
        $session=session_id();
        session_write_close();
        require_once $baseDir.'/services/ManagerGhostWatch.php';
        $revalidate=static function()use($session,$m,$data,$cabinet):bool{
            ManagerHttp::start();
            header_remove('Set-Cookie');
            try{
                if(!hash_equals($session,session_id())||ManagerHttp::managerId()!==(int)$m['id'])return false;
                ManagerHttp::requireCsrf($data);
                ManagerHttp::requireManager();
                if($cabinet!=='manager3')return true;
                $current=Manager3ReadApp::binding();
                return $current!==null&&hash_equals($current,$_SERVER['HTTP_X_MANAGER3_BINDING']??'');
            }finally{session_abort();}
        };
        $hint=ManagerGhostWatch::read($cid,(int)$m['id'],$latest,$cabinet,$data['foreground']??false,
            $data['await_ready']??false,$revalidate,$data['deadline_hint']??false,$data['include_decision']??false);
        if(!$hint)out(['ok'=>false,'error'=>'not_found'],404);
        if(isset($data['transcript_digest'])&&!$hint['changed']&&($hint['ready']||isset($hint['decision']))
            &&($_SERVER['HTTP_SEC_FETCH_SITE']??'same-origin')==='same-origin'){
            // Combine the wakeup with the normal private read only for an unchanged transcript.
            // Another profile, an older browser or an earlier edit keeps the ordinary read path.
            require_once $baseDir.'/services/Manager3ReadServer.php';
            require_once $baseDir.'/services/Manager3GhostRead.php';
            try{
                Manager3ReadServer::load();
                $host=new Manager3ReadHost(ManagerHttp::startJson(...));
                $read=Manager3GhostRead::compare($host->connect(),$host->transcriptProfile(),
                    $data['csrf'],$_SERVER['HTTP_X_MANAGER3_BINDING'],$cid,(int)$m['id'],$latest,$data['transcript_digest']);
                if(!empty($read['changed']))$hint=['changed'=>true,'ready'=>false];
                elseif($read!==null&&$hint['ready'])$hint['ghost_read']=$read;
            }catch(Manager3ReadDenied $denied){
                out(['ok'=>false,'error'=>'not_found'],in_array($denied->getCode(),[401,403,404],true)?404:503);
            }
        }
        if(($data['include_ghost_status']??false)&&!$hint['changed']&&$hint['ready']){
            // Read the same authorized projection as a separate status request.
            // The signal itself cannot authorize disclosure of the draft.
            $status=$managerGhostTextStatus($cid,(int)$m['id'],$latest);
            if(!$revalidate())out(['ok'=>false,'error'=>'not_found'],404);
            // Reopening the session may have waited behind another request.
            // Discard the projection if its owner, policy or tip changed meanwhile.
            $current=ManagerGhostWatch::read($cid,(int)$m['id'],$latest,$cabinet);
            if(!$current)out(['ok'=>false,'error'=>'not_found'],404);
            if(!$current['ready']||$current['changed'])out(['ok'=>true]+$current);
            $hint['ghost_status']=$status;
        }
        out(['ok'=>true]+$hint);
    }catch(Throwable $ignored){out(['ok'=>false,'error'=>'ghost_unavailable'],503);}
}
if($action==='ghost_text_status'){
    $cid=$data['conversation_id']??0;$latest=$data['latest_message_id']??0;$actor=(int)$m['id'];
    if(!is_int($cid)||$cid<1||!is_int($latest)||$latest<1)out(['ok'=>false,'error'=>'invalid_ghost_input'],422);
    session_write_close();
    try {
        $ghost=$managerGhostTextStatus($cid,$actor,$latest);
        if($ghost['draft_suggestion']!==null){
            ManagerHttp::revalidateSession($actor,(string)$data['csrf']);
            require_once $baseDir.'/services/ManagerGhostWatch.php';
            $current=ManagerGhostWatch::read($cid,$actor,$latest,'manager2');
            if(!$current)out(['ok'=>false,'error'=>'not_found'],404);
            if($current['changed'])$ghost['draft_suggestion']=null;
            // Legacy jobs may predate the persisted readiness marker.
            elseif(!$current['ready'])$ghost=$managerGhostTextStatus($cid,$actor,$latest);
        }
        out($ghost);
    } catch (Throwable $ignored) { out(['ok'=>false,'error'=>'ghost_unavailable'],503); }
}
if($action==='ghost_text_event'){
    $cid=$data['conversation_id']??null;$mid=$data['message_id']??null;$event=$data['event']??null;
    if(!is_int($cid)||!is_int($mid)||!is_string($event))out(['ok'=>false,'error'=>'invalid_ghost_event'],422);
    $ghostId=$data['ghost_id']??null;$cabinet=$data['cabinet']??null;
    require_once $baseDir.'/services/GhostDelivery.php';
    foreach(['ghost_id','cabinet','reason'] as $name)
        if(array_key_exists($name,$data)&&!is_string($data[$name]))out(['ok'=>false,'error'=>'invalid_ghost_event'],422);
    foreach(['foreground_ms','render_ms'] as $name)
        if(array_key_exists($name,$data)&&!is_int($data[$name]))out(['ok'=>false,'error'=>'invalid_ghost_event'],422);
    $foreground=$data['foreground_ms']??null;$reason=$data['reason']??null;$render=$data['render_ms']??null;
    if(!GhostDelivery::valid($event,$ghostId,$cabinet,$foreground,$reason,$render))
        out(['ok'=>false,'error'=>'invalid_ghost_event'],422);
    session_write_close();
    try{
        require_once dirname(__DIR__).'/services/ManagerGhostTextTelemetry.php';
        ProjectAccessService::initializeReadOnly();
        $recorded=ManagerGhostTextTelemetry::record($cid,(int)$m['id'],$mid,$event,$ghostId,$cabinet,$foreground,$reason,$render);
    }catch(Throwable $ignored){$recorded=false;}
    out(['ok'=>true,'recorded'=>$recorded]);
}
if($action==='message_target'){
    foreach(['conversation_id','source_message_id'] as $field){
        $id=$data[$field]??null;
        if((!is_int($id)&&!(is_string($id)&&preg_match('/^[1-9][0-9]*$/D',$id)))
            ||filter_var($id,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])===false)out(['ok'=>false,'error'=>'invalid_message_target'],422);
    }
    // Session identity/CSRF are captured; the service owns fresh visibility.
    session_write_close();
    try{
        $target=ManagerConversationService::linkedMessageTarget((int)$data['conversation_id'],(int)$m['id'],(int)$data['source_message_id']);
        if($target&&!empty($target['available']))$target['messages']=ManagerMessageMediaService::hydrate($target['messages']);
        if($target&&!ManagerConversationService::visibleConversation((int)$data['conversation_id'],(int)$m['id'],true))$target=null;
    }catch(Throwable $e){out(['ok'=>false,'error'=>'message_target_failed'],500);}
    if(!$target)out(['ok'=>false,'error'=>'not_found'],404);
    out(['ok'=>true]+$target);
}
if($action==='message_search'||$action==='message_context'){
    $fields=$action==='message_search'?['conversation_id'=>1,'before_id'=>0,'snapshot_id'=>0]:['conversation_id'=>1,'target_message_id'=>1];
    foreach($fields as $field=>$minimum){
        $id=$data[$field]??($minimum===0?0:null);
        if((!is_int($id)&&!(is_string($id)&&preg_match('/^(?:0|[1-9][0-9]*)$/D',$id)))
            ||filter_var($id,FILTER_VALIDATE_INT,['options'=>['min_range'=>$minimum]])===false)out(['ok'=>false,'error'=>'invalid_message_search'],422);
    }
    $query=$data['query']??null;
    if($action==='message_search'&&(!is_string($query)||!mb_check_encoding($query,'UTF-8')||trim($query)===''||mb_strlen($query,'UTF-8')>200
        ||((int)($data['before_id']??0)>0&&((int)($data['snapshot_id']??0)===0||(int)$data['before_id']>(int)$data['snapshot_id']))))out(['ok'=>false,'error'=>'invalid_message_search'],422);
    session_write_close();
    try{
        $result=$action==='message_search'
            ?ManagerConversationService::searchMessages((int)$data['conversation_id'],(int)$m['id'],$query,(int)($data['before_id']??0),(int)($data['snapshot_id']??0))
            :ManagerConversationService::messageContext((int)$data['conversation_id'],(int)$m['id'],(int)$data['target_message_id']);
        if($result&&$action==='message_context'&&!empty($result['available']))$result['messages']=ManagerMessageMediaService::hydrate($result['messages']);
        if($result&&(!ManagerAuthService::byId((int)$m['id'])||!ManagerConversationService::visibleConversation((int)$data['conversation_id'],(int)$m['id'],true)))$result=null;
    }catch(Throwable $e){out(['ok'=>false,'error'=>'message_search_failed'],500);}
    if(!$result)out(['ok'=>false,'error'=>'not_found'],404);
    out(['ok'=>true]+$result);
}
if($action==='message_materials'){
    foreach(['conversation_id'=>1,'before_id'=>0,'snapshot_id'=>0] as $field=>$minimum){
        $id=$data[$field]??($minimum===0?0:null);
        if((!is_int($id)&&!(is_string($id)&&preg_match('/^(?:0|[1-9][0-9]*)$/D',$id)))
            ||filter_var($id,FILTER_VALIDATE_INT,['options'=>['min_range'=>$minimum]])===false)out(['ok'=>false,'error'=>'invalid_message_materials'],422);
    }
    $kind=$data['kind']??'all';
    if(!is_string($kind)||!in_array($kind,ManagerMessageMaterials::KINDS,true)
        ||((int)($data['before_id']??0)>0&&((int)($data['snapshot_id']??0)===0||(int)$data['before_id']>(int)$data['snapshot_id'])))out(['ok'=>false,'error'=>'invalid_message_materials'],422);
    session_write_close();
    try{
        $result=ManagerConversationService::messageMaterials((int)$data['conversation_id'],(int)$m['id'],$kind,(int)($data['before_id']??0),(int)($data['snapshot_id']??0));
        if($result&&(!ManagerAuthService::byId((int)$m['id'])||!ManagerConversationService::visibleConversation((int)$data['conversation_id'],(int)$m['id'],true)))$result=null;
    }catch(Throwable $e){out(['ok'=>false,'error'=>'message_materials_failed'],500);}
    if(!$result)out(['ok'=>false,'error'=>'not_found'],404);
    out(['ok'=>true]+$result);
}
if($action==='ack_read'){
    $ids=$data['message_ids']??null;$context=$data['read_context']??null;
    if(!is_array($ids)||!is_string($context))out(['ok'=>false,'error'=>'invalid_read_ack'],422);
    // The actor and CSRF are verified. A row lock must not stall other chats.
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    try{$result=ManagerReadService::acknowledge((int)$m['id'],(int)($data['conversation_id']??0),$ids,$context);}
    catch(Throwable $e){out(['ok'=>false,'error'=>'read_ack_failed'],500);}
    out($result,!empty($result['ok'])?200:($result['error']==='invalid_read_ack'?422:409));
}
if(in_array($action,['reply_queue_resolve','reply_queue_undo','reply_queue_receipt'],true)){
    $conversationId=$data['conversation_id']??null;
    if(!is_int($conversationId)||$conversationId<=0)out(['ok'=>false,'error'=>'invalid_request'],422);
    if($action==='reply_queue_receipt'&&!is_string($data['operation_id']??null))out(['ok'=>false,'error'=>'invalid_request'],422);
    // The service owns fresh access, the conversation lock and the immutable
    // operation receipt. This decision never sends, reads or closes a chat.
    session_write_close();
    try{
        $result=$action==='reply_queue_receipt'
            ?ManagerReplyQueueService::operation((int)$m['id'],$conversationId,$data['operation_id'])
            :ManagerReplyQueueService::mutate((int)$m['id'],$conversationId,$action==='reply_queue_resolve'?'resolve':'undo',$data);
    }catch(Throwable $e){out(['ok'=>false,'error'=>'reply_queue_unconfirmed'],500);}
    $error=(string)($result['error']??'');
    out($result,!empty($result['ok'])?200:($error==='forbidden'?403:(in_array($error,['invalid_request','operation_mismatch'],true)?422:409)));
}
if($action==='take'){
    // The service rechecks visibility and serializes assignment in its transaction.
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    out(ManagerConversationService::takeResult((int)($data['conversation_id']??0),(int)$m['id']));
}
if($action==='reassign_manager'){
    ManagerHttp::requireAdmin($m);
    $ok=ManagerConversationService::reassign((int)($data['conversation_id']??0),(int)$m['id'],(int)($data['manager_id']??0));
    out(['ok'=>$ok],$ok?200:409);
}
if($action==='release') out(ManagerConversationService::releaseResult((int)($data['conversation_id']??0),(int)$m['id']));
if($action==='close') out(ManagerConversationService::closeResult((int)($data['conversation_id']??0),(int)$m['id']));
if($action==='reopen') out(ManagerConversationService::reopenResult((int)($data['conversation_id']??0),(int)$m['id']));
if($action==='lifecycle_state'){
    $id=$data['conversation_id']??0;
    $valid=(is_int($id)||(is_string($id)&&preg_match('/^[1-9][0-9]*$/D',$id)))
        &&filter_var($id,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])!==false;
    $state=$valid?ManagerConversationService::lifecycleState((int)$id,(int)$m['id']):null;
    if(!$state)out(['ok'=>false,'error'=>'unavailable','error_message'=>'Диалог недоступен. Возможно, изменились права доступа. Обновите список диалогов.'],404);
    out(['ok'=>true,'conversation_state'=>$state]);
}
if($action==='media_receipt'||$action==='media_cancel'){
    require_once $baseDir . '/services/ManagerSendAttemptService.php';
    if(!is_int($data['expected_manager_id']??null)||$data['expected_manager_id']<=0||$data['expected_manager_id']!==(int)$m['id'])out(['ok'=>false,'error'=>'actor_changed'],409);
    $id=$data['operation_id']??null;$conversationId=$data['conversation_id']??null;
    if(!is_string($id)||!is_int($conversationId))out(['ok'=>false,'error'=>'invalid_send_attempt'],400);
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    $result=$action==='media_receipt'?ManagerSendAttemptService::mediaReceipt((int)$m['id'],$conversationId,$id):ManagerSendAttemptService::mediaCancel((int)$m['id'],$conversationId,$id);
    out($result,isset($result['attempt'])?200:409);
}
if($action==='send_receipt'||$action==='cancel_send_attempt'){
    require_once $baseDir . '/services/ManagerSendAttemptService.php';
    if(array_key_exists('expected_manager_id',$data)&&(!is_int($data['expected_manager_id'])||$data['expected_manager_id']!==(int)$m['id']))out(['ok'=>false,'error'=>'actor_changed'],409);
    $id=$data['operation_id']??null;$conversationId=$data['conversation_id']??null;
    if(!is_string($id)||!is_int($conversationId))out(['ok'=>false,'error'=>'invalid_send_attempt'],400);
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    $result=$action==='send_receipt'?ManagerSendAttemptService::receipt((int)$m['id'],$conversationId,$id):ManagerSendAttemptService::cancel((int)$m['id'],$conversationId,$id);
    out($result,isset($result['attempt'])?200:409);
}
if($action==='send'){
    $draftId=is_string($data['ai_draft_id']??null)?$data['ai_draft_id']:null;
    $calculation=null;
    if(array_key_exists('calculation_intent_id',$data)||array_key_exists('calculation_part_index',$data)){
        if(!is_int($data['expected_manager_id']??null)||$data['expected_manager_id']!==(int)$m['id'])out(['ok'=>false,'error'=>'actor_changed'],409);
        if(!is_string($data['calculation_intent_id']??null)||!preg_match('/\A[a-f0-9]{32}\z/D',$data['calculation_intent_id'])
            ||!is_int($data['calculation_part_index']??null)||$data['calculation_part_index']<0||$data['calculation_part_index']>9
            ||!array_key_exists('operation_id',$data))out(['ok'=>false,'error'=>'invalid_calculation_reference'],400);
        $calculation=['intent_id'=>$data['calculation_intent_id'],'part_index'=>$data['calculation_part_index']];
    }
    if(array_key_exists('operation_id',$data)){
        if(!is_string($data['operation_id'])||!is_int($data['conversation_id']??null)||!is_string($data['text']??null))out(['ok'=>false,'error'=>'invalid_send_attempt'],400);
        // The operation journal serializes replay. A slow provider must not lock the manager's other requests.
        if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
        $result=ManagerOutboundService::sendAttempt($data['conversation_id'],(int)$m['id'],$data['operation_id'],$data['text'],$draftId,$calculation);
        out($result,isset($result['attempt'])?200:409);
    }
    $ok=ManagerOutboundService::send((int)($data['conversation_id']??0),(int)$m['id'],(string)($data['text']??''),$draftId);
    if($ok) out(['ok'=>true]);
    $failure=ManagerOutboundService::lastFailure();
    out(['ok'=>false,'error'=>'delivery_failed','failure'=>$failure,'error_message'=>$failure?ManagerOutboundService::failureNotice($failure):'Сообщение не доставлено'],409);
}
if($action==='edit_candidates'){
    $conversationId=(int)($data['conversation_id']??0);
    out(['ok'=>true,'messages'=>ManagerMessageEditService::editableForConversation($conversationId,(int)$m['id'])]);
}
if($action==='edit_message'){
    $r=ManagerMessageEditService::edit((int)($data['message_id']??0),(int)$m['id'],(string)($data['text']??''));
    if(!empty($r['ok'])) out($r);
    $error=(string)($r['error']??'edit_failed');
    $status=in_array($error,['not_owner','not_manager_message'],true)?403:(in_array($error,['not_found','conversation_not_found'],true)?404:($error==='empty_text'?422:409));
    out($r,$status);
}
out(['ok'=>false,'error'=>'unknown_action'],400);
