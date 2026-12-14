<?php

declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__.'/fixtures/manager_ai_draft_http_fixture.php';

// Execute unmodified endpoint/HTTP/session source in a temporary app. No real
// bootstrap, configuration, database, model or customer transport is loaded.
$root = dirname(__DIR__);
$fixture = __DIR__.'/fixtures/manager_ai_draft_http_fixture.php';
$tmp = sys_get_temp_dir().'/manager-ai-http-'.bin2hex(random_bytes(6));
$server = null;
$children = [];
$passed = 0;

function managerAiEndpointCheck(string $name, bool $ok): void
{
    global $passed;
    if (!$ok) throw new RuntimeException('FAIL '.$name);
    $passed++;
    echo 'PASS '.$name."\n";
}

try {
    foreach ([$tmp,$tmp.'/manager',$tmp.'/manager/lib',$tmp.'/services',$tmp.'/sessions'] as $directory) mkdir($directory,0700);
    $loader = "<?php\nrequire_once ".var_export($fixture,true).";\n";
    file_put_contents($tmp.'/config.php', $loader.'$GLOBALS["manager_ai_http_fixture_directory"] = '.var_export($tmp,true).";\n");
    foreach (['ManagerAuthService','ManagerConversationAccessPolicy','ManagerAiDraftContextService','ManagerAiDraftService','ManagerAiDraftFeedbackService','ManagerPreparedReplyService','ManagerAutomaticDraftService','ManagerPreparationMcpService'] as $service) file_put_contents($tmp.'/services/'.$service.'.php',$loader);
    foreach (['manager/ai-draft.php','manager/lib/ManagerHttp.php','services/ManagerRequestContext.php','services/ManagerAiReplyAdmission.php','services/ManagerAiDraftInputEvidence.php','services/ManagerAiDraftProposal.php','services/ManagerPromiseCandidates.php'] as $source) copy($root.'/'.$source,$tmp.'/'.$source);
    managerAiEndpointCheck('isolated app executes exact current endpoint bytes',hash_file('sha256',$root.'/manager/ai-draft.php') === hash_file('sha256',$tmp.'/manager/ai-draft.php'));
    file_put_contents($tmp.'/manager/fixture-session.php', '<?php require dirname(__DIR__)."/config.php";require __DIR__."/lib/ManagerHttp.php";ManagerHttp::startJson();$_SESSION["manager_id"]=7;$_SESSION["csrf"]="synthetic-csrf";ManagerHttp::respond(["ok"=>true]);');
    $proposal = ['ok'=>true,'should_draft'=>true,'draft'=>'Здравствуйте! Какие даты вылета вам подходят?',
        'next_action'=>'clarify','reason'=>'Нужно уточнить даты.','checks'=>[],
        'evidence_message_ids'=>[10],'history_incomplete'=>false];
    $baseState = ['active'=>true,'access'=>true,'context_error'=>'','latest_message_id'=>10,
        'revision'=>hash('sha256','synthetic-revision-1'),'provider_mode'=>'normal','proposal'=>$proposal];
    $writeState = static function(array $changes = []) use ($tmp,$baseState): array {
        $state = array_replace($baseState,$changes);
        file_put_contents($tmp.'/state.json',json_encode($state),LOCK_EX);
        return $state;
    };
    $clearEvents = static function() use ($tmp): void { file_put_contents($tmp.'/events.jsonl',''); };
    $events = static function() use ($tmp): array {
        return array_map(static fn(string $line): array=>json_decode($line,true),file($tmp.'/events.jsonl',FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES) ?: []);
    };
    $legacyPolicy=['allowed'=>true,'binding'=>null,'mode'=>'legacy','scope'=>'legacy','until_utc'=>null];
    $policyProjection=['preparation_policy'=>$legacyPolicy];
    $writeState(); $clearEvents();
    $socket = stream_socket_server('tcp://127.0.0.1:0',$errno,$error);
    if (!$socket) throw new RuntimeException('Cannot allocate loopback fixture');
    $address = (string) stream_socket_get_name($socket,false); fclose($socket);
    $server = proc_open([PHP_BINARY,'-d','session.save_path='.$tmp.'/sessions','-d','display_errors=0','-S',$address,'-t',$tmp],
        [0=>['pipe','r'],1=>['file',$tmp.'/server.log','a'],2=>['file',$tmp.'/server.log','a']],$pipes);
    if (!is_resource($server)) throw new RuntimeException('Cannot start loopback fixture');
    fclose($pipes[0]);
    $ready = false;
    for ($i=0;$i<100;$i++) {
        if ($probe = @stream_socket_client('tcp://'.$address,$e,$s,.05)) { fclose($probe); $ready = true; break; }
        usleep(10000);
    }
    if (!$ready) throw new RuntimeException('Loopback fixture did not start');
    $request = static function(array $data = [],string $cookie = '',string $method = 'POST')use($address):array{
        $response=managerAiHttpFixtureRequest($address,'/manager/ai-draft.php',$data,$cookie,$method);
        $json=$response['json'];$full=($json['ok']??false)===true&&array_key_exists('draft',$json);
        if($full){
            $a=$json['admission']??null;
            if(!is_array($a)||($a['decision']??null)!=='manager_review'||($a['actual_send_allowed']??null)!==false
                ||array_keys($a['criteria']??[])!==['last_customer_question','context_currentness','answer_completeness','material_conditions'])throw new RuntimeException('FAIL additive admission contract');
            foreach($a['criteria']as$key=>$criterion)if(!in_array($criterion['status']??null,$key==='context_currentness'?['pass','fail','unknown']:['unknown','fail'],true)||!is_string($criterion['message']??null)||$criterion['message']==='')throw new RuntimeException('FAIL admission cannot invent semantic approval');
            // Keep every existing exact proposal/metadata assertion. Only the
            // separately checked additive decision is projected alongside it.
            $response['admission']=$a;unset($response['json']['admission']);
            // Candidate hints are a separate HTTP projection, never an appended
            // field in the historical eight-field proposal or its saved hash.
            if(!array_key_exists('promise_candidates',$json)||!is_array($json['promise_candidates'])
                ||!array_is_list($json['promise_candidates']))throw new RuntimeException('FAIL promise candidate projection must be an explicit list');
            if(!array_key_exists('manager_promises',$json)&&$json['promise_candidates']!==[])
                throw new RuntimeException('FAIL legacy proposal cannot invent promise candidates');
            $response['promise_candidates']=$json['promise_candidates'];unset($response['json']['promise_candidates']);
        }else{
            if(isset($json['admission']))throw new RuntimeException('FAIL admission leaked into error or lightweight readiness');
            if(is_array($json)&&array_key_exists('promise_candidates',$json))throw new RuntimeException('FAIL promise candidates leaked into error or lightweight readiness');
        }
        return $response;
    };
    $login = static fn(): string=>managerAiHttpFixtureRequest($address,'/manager/fixture-session.php',[],'','GET')['cookie'];
    $body = ['action'=>'generate','csrf'=>'synthetic-csrf','conversation_id'=>42,'latest_message_id'=>10];
    $expectError = static function(string $name,array $response,int $status,string $error): void {
        managerAiEndpointCheck($name,$response['status'] === $status && $response['json'] === ['ok'=>false,'error'=>$error]);
    };
    $assertNoProvider = static function(string $name) use ($events): void {
        managerAiEndpointCheck($name,!in_array('provider',array_column($events(),'event'),true));
    };
    foreach (['GET','PUT','DELETE'] as $method) {
        $clearEvents(); $expectError($method.' cannot invoke drafting',$request([], '', $method),405,'method_not_allowed');
        managerAiEndpointCheck($method.' rejects before auth and context',$events() === []);
    }
    $clearEvents(); $expectError('anonymous POST is unauthorized',$request($body),401,'unauthorized');
    $assertNoProvider('anonymous POST never calls provider');
    $cookie = $login(); managerAiEndpointCheck('uses real canonical manager session cookie',$cookie !== '');
    foreach (['', 'wrong-csrf'] as $csrf) {
        $clearEvents(); $expectError('missing or invalid CSRF is forbidden',$request(array_replace($body,['csrf'=>$csrf]),$cookie),403,'csrf');
        managerAiEndpointCheck('CSRF rejection precedes context lookup',!in_array('snapshot',array_column($events(),'event'),true));
    }
    $clearEvents(); $expectError('unknown action rejected',$request(array_replace($body,['action'=>'send']),$cookie),400,'unknown_action');
    $assertNoProvider('unknown action never calls provider');
    foreach (['conversation_id'=>[null,0,-1,'42',42.5,true,[]], 'latest_message_id'=>[null,-1,'10',10.5,true,[]]] as $field=>$values) {
        foreach ($values as $value) {
            $clearEvents(); $response = $request(array_replace($body,[$field=>$value]),$cookie);
            $expectError('strict '.$field.' type '.json_encode($value),$response,400,'invalid_request');
            $assertNoProvider('invalid request does not invoke provider');
        }
    }
    $clearEvents(); $expectError('unknown conversation remains 404',$request(array_replace($body,['conversation_id'=>404]),$cookie),404,'not_found');
    $assertNoProvider('missing conversation does not invoke provider');
    foreach (['forbidden'=>403,'reply_not_allowed'=>403,'suspended'=>409,'context_unavailable'=>503] as $errorCode=>$status) {
        $writeState(['context_error'=>$errorCode]); $clearEvents();
        $expectError('snapshot '.$errorCode.' fails closed',$request($body,$cookie),$status,$errorCode);
        $assertNoProvider('snapshot error does not invoke provider');
    }
    $writeState(); $clearEvents();
    $expectError('latest message mismatch rejects before generation',$request(array_replace($body,['latest_message_id'=>9]),$cookie),409,'context_stale');
    $assertNoProvider('latest mismatch does not invoke provider');
    $prepared=array_replace($body,['action'=>'prepared']);
    $writeState();$clearEvents();
    $missingPrepared=$request($prepared,$cookie);
    managerAiEndpointCheck('prepared cache miss is explicit and never generates',
        $missingPrepared['status']===200&&$missingPrepared['json']===['ok'=>true,'prepared'=>false]
        &&in_array('prepared_read',array_column($events(),'event'),true));
    $assertNoProvider('prepared cache miss has zero provider calls');
    managerAiEndpointCheck('prepared lookup makes no feedback observation',
        !array_intersect(['feedback_record','feedback_insert_request'],array_column($events(),'event')));
    $cached=$proposal+['prepared'=>true,'revision'=>$baseState['revision'],'latest_message_id'=>10,'source'=>'chatgpt','prepared_at'=>'2026-10-19 10:00:00','job_id'=>str_repeat('a',64),'draft_id'=>str_repeat('d',32)];
    $stored=array_diff_key($cached,$proposal)+['ok'=>true,'proposal'=>$proposal];

    $fallback=$body+['prefer_prepared'=>'explicit'];
    $waiting=['ok'=>true,'prepared'=>false,'preparation_state'=>'pending','revision'=>$baseState['revision'],'latest_message_id'=>10];
    $writeState(['preparation_pending'=>true,'preparation_started'=>true]);$clearEvents();
    $joined=$request($fallback,$cookie);
    managerAiEndpointCheck('manual fallback joins exact connected preparation without calling API',
        $joined['status']===200&&$joined['json']===$waiting
        &&!array_intersect(['provider','preparation_requested','preparation_event','feedback_record'],array_column($events(),'event')));
    $clearEvents();
    $peek=$request(array_replace($prepared,['action'=>'prepared_preview','check_preparation'=>true]),$cookie);
    managerAiEndpointCheck('a manual recheck exposes only waiting metadata while the same job is pending',
        $peek['json']===$waiting&&!array_intersect(['provider','preparation_requested','preparation_event','feedback_record'],array_column($events(),'event')));
    $writeState(['preparation_pending'=>true,'preparation_started'=>false]);$clearEvents();
    managerAiEndpointCheck('a queued job with an active subscription yields to the explicit button',
        $request($fallback,$cookie)['status']===200&&count(array_keys(array_column($events(),'event'),'provider'))===1);
    $writeState(['preparation_pending'=>true,'preparation_connected'=>false]);$clearEvents();
    managerAiEndpointCheck('a disconnected worker cannot hold an explicit manual request',
        $request($fallback,$cookie)['status']===200&&count(array_keys(array_column($events(),'event'),'provider'))===1);
    $writeState(['preparation_pending'=>true,'preparation_connection_throws'=>true]);$clearEvents();
    managerAiEndpointCheck('a subscription read outage preserves authorized manual generation',
        $request($fallback,$cookie)['status']===200&&count(array_keys(array_column($events(),'event'),'provider'))===1);
    $writeState(['prepared_result'=>$stored]);$clearEvents();
    managerAiEndpointCheck('a completion racing the preview miss is reused without a manual model call',
        $request($fallback,$cookie)['json']===array_replace($waiting,['preparation_state'=>'ready'])
        &&!in_array('provider',array_column($events(),'event'),true));
    $clearEvents();
    managerAiEndpointCheck('explicit another variant remains available after completion',
        $request($body,$cookie)['status']===200&&count(array_keys(array_column($events(),'event'),'provider'))===1);
    $writeState(['prepared_result'=>$stored,'preparation_policy'=>['allowed'=>false]]);$clearEvents();
    managerAiEndpointCheck('a cache available only to explicit reads does not delay a passive-preview fallback',
        $request($body+['prefer_prepared'=>'preview'],$cookie)['status']===200
        &&count(array_keys(array_column($events(),'event'),'provider'))===1);

    $writeState(['prepared_result'=>$stored]);$clearEvents();
    $ready=$request($prepared,$cookie);
    managerAiEndpointCheck('prepared action returns only current owner cache result',
        $ready['status']===200&&$ready['json']===$cached);
    managerAiEndpointCheck('legacy prepared reply has a separate empty candidate list without an appended model field',
        $ready['promise_candidates']===[]&&!array_key_exists('manager_promises',$ready['json']));
    managerAiEndpointCheck('selected prepared reply carries a separate closed admission decision',$ready['admission']['actual_send_allowed']===false&&$ready['admission']['decision']==='manager_review');
    $assertNoProvider('prepared hit has zero provider calls');
    managerAiEndpointCheck('explicit preview records the exact prepared job after fresh authorization',
        (array_reverse($events())[0]??null)===['event'=>'feedback_record','conversation_id'=>42,'manager_id'=>7,'revision'=>$baseState['revision'],'latest_message_id'=>10,'preparation_job_id'=>str_repeat('a',64)]);
    $writeState(['prepared_result'=>$stored,'feedback_available'=>false]);$clearEvents();
    managerAiEndpointCheck('feedback outage preserves the prepared reply with unavailable attribution',
        $request($prepared,$cookie)['json']===array_replace($cached,['draft_id'=>null]));
    $statusRequest=array_replace($body,['action'=>'prepared_status']);
    $statusStored=$stored+['expires_at'=>'2026-10-19 11:00:00','preparation_source'=>'chatgpt_assistant','job_id'=>str_repeat('a',64)];
    $writeState(['prepared_result'=>$statusStored]);$clearEvents();
    $readyStatus=$request($statusRequest,$cookie);
    managerAiEndpointCheck('readiness returns current metadata without proposal, job ID or customer text',
        $readyStatus['status']===200&&$readyStatus['json']===['ok'=>true,'prepared'=>true,'should_draft'=>true,
            'revision'=>$baseState['revision'],'latest_message_id'=>10,'prepared_at'=>'2026-10-19 10:00:00',
            'expires_at'=>'2026-10-19 11:00:00','preparation_source'=>'chatgpt_assistant','automatic_preparation'=>true]+$policyProjection);
    $assertNoProvider('automatic readiness never calls the provider');
    managerAiEndpointCheck('automatic readiness never records feedback',!in_array('feedback_record',array_column($events(),'event'),true));
    $previewRequest=array_replace($body,['action'=>'prepared_preview']);
    $writeState(['prepared_result'=>['ok'=>false,'error'=>'prepared_unavailable']]);$clearEvents();
    foreach([$statusRequest,$previewRequest,$prepared] as $read){
        $expectError($read['action'].' distinguishes an outage from an empty cache',
            $request($read,$cookie),503,'prepared_unavailable');
    }
    managerAiEndpointCheck('unavailable reads do not enqueue, generate or register an insertion',
        !array_intersect(['provider','native_preparation_requested','feedback_record','feedback_insert_request'],array_column($events(),'event')));
    foreach(['preview','explicit'] as $mode){
        $clearEvents();
        $expectError("a failed $mode recheck cannot start a second generation",
            $request($body+['prefer_prepared'=>$mode],$cookie),503,'prepared_unavailable');
        managerAiEndpointCheck("an uncertain $mode result releases its slot without provider or feedback",
            in_array('released_after_failure',array_column($events(),'event'),true)
            && !array_intersect(['provider','feedback_record','native_preparation_requested'],array_column($events(),'event')));
    }
    $writeState(['prepared_result'=>$statusStored]);$clearEvents();
    $inlinePreview=$request($previewRequest,$cookie);
    managerAiEndpointCheck('passive preview returns full current proposal without private job identity',
        $inlinePreview['status']===200&&$inlinePreview['json']===array_replace(array_diff_key($cached,['job_id'=>true]),
            ['draft_id'=>null,'expires_at'=>'2026-10-19 11:00:00','preparation_source'=>'chatgpt_assistant'])+$policyProjection);
    managerAiEndpointCheck('legacy passive preview keeps the candidate projection empty and outside the saved model proposal',
        $inlinePreview['promise_candidates']===[]&&!array_key_exists('manager_promises',$inlinePreview['json']));
    $assertNoProvider('passive full-text preview never calls provider');
    managerAiEndpointCheck('passive full-text preview never records use or insertion feedback',
        !array_intersect(['feedback_record','feedback_insert_request'],array_column($events(),'event')));
    managerAiEndpointCheck('passive preview rechecks current authorized context after releasing session',
        count(array_filter($events(),static fn(array $event):bool=>$event['event']==='snapshot'))===2
        &&(array_values(array_filter($events(),static fn(array $event):bool=>$event['event']==='prepared_read'))[0]['session_closed']??false));
    $writeState();$clearEvents();
    managerAiEndpointCheck('passive cache miss stays explicit with no feedback',
        $request($previewRequest,$cookie)['json']===(['ok'=>true,'prepared'=>false]+$policyProjection)
        &&!array_intersect(['provider','feedback_record','feedback_insert_request'],array_column($events(),'event')));
    $writeState(['context_error'=>'reply_not_allowed']);$clearEvents();
    $expectError('passive preview refuses unauthorized foreign chat',$request($previewRequest,$cookie),403,'reply_not_allowed');
    managerAiEndpointCheck('unauthorized passive preview never reads cache',!in_array('prepared_read',array_column($events(),'event'),true));
    $statusStored['proposal']['should_draft']=false;$statusStored['proposal']['draft']=null;
    $writeState(['prepared_result'=>$statusStored]);
    managerAiEndpointCheck('readiness distinguishes recommendations without a customer draft',$request($statusRequest,$cookie)['json']['should_draft']===false);
    $writeState(['context_error'=>'reply_not_allowed']);$clearEvents();
    $expectError('readiness keeps strict current reply ownership',$request($statusRequest,$cookie),403,'reply_not_allowed');
    managerAiEndpointCheck('forbidden readiness never reads cache',!in_array('prepared_read',array_column($events(),'event'),true));
    $writeState(['prepared_result'=>$stored]);$clearEvents();$request($prepared,$cookie);
    $readEvents=array_values(array_filter($events(),static fn(array $e):bool=>$e['event']==='prepared_read'));
    managerAiEndpointCheck('prepared cache receives session actor and released session',
        count($readEvents)===1&&$readEvents[0]['manager_id']===7&&$readEvents[0]['session_closed']===true
        &&$readEvents[0]['poll_policy']===null);
    $writeState(['context_error'=>'reply_not_allowed']);$clearEvents();
    $expectError('reassigned prepared conversation is refused before cache',$request($prepared,$cookie),403,'reply_not_allowed');
    managerAiEndpointCheck('unauthorized prepared lookup does not reach cache',!in_array('prepared_read',array_column($events(),'event'),true));
    $writeState();$clearEvents();
    $expectError('prepared request also checks latest message',$request(array_replace($prepared,['latest_message_id'=>9]),$cookie),409,'context_stale');
    managerAiEndpointCheck('stale prepared request does not reach cache',!in_array('prepared_read',array_column($events(),'event'),true));
    $ensure=array_replace($body,['action'=>'ensure_prepared']);
    $writeState();$clearEvents();
    $expectError('automatic request requires current CSRF',$request(array_replace($ensure,['csrf'=>'wrong-csrf']),$cookie),403,'csrf');
    managerAiEndpointCheck('rejected automatic request cannot reach connection or queue',
        !array_intersect(['preparation_connection','preparation_requested','preparation_event'],array_column($events(),'event')));
    $writeState();$clearEvents();
    $missingStatus=$request($statusRequest,$cookie);
    managerAiEndpointCheck('cache miss advertises automatic preparation without queuing on passive read',
        $missingStatus['json']===(['ok'=>true,'prepared'=>false,'automatic_preparation'=>true]+$policyProjection)
        &&!array_intersect(['preparation_requested','preparation_event','provider'],array_column($events(),'event')));
    foreach(['disabled','expired'] as $mode){
        $pausedPolicy=['allowed'=>false,'binding'=>str_repeat('f',64),'mode'=>$mode,'scope'=>'conversation','until_utc'=>$mode==='expired'?'2020-01-01 00:00:00':null];
        $writeState(['preparation_policy'=>$pausedPolicy,'prepared_result'=>$statusStored]);$clearEvents();
        $paused=$request($ensure,$cookie);
        managerAiEndpointCheck($mode.' policy pauses automatic queueing before subscription or provider work',
            $paused['status']===200&&$paused['json']===(['ok'=>true,'requested'=>false,'queued'=>false,'preparation_state'=>'paused','preparation_policy'=>$pausedPolicy])
            &&!array_intersect(['preparation_connection','preparation_requested','preparation_event','provider'],array_column($events(),'event')));
        $clearEvents();$pausedStatus=$request($statusRequest,$cookie);
        managerAiEndpointCheck($mode.' policy exposes exact paused metadata without passive text or feedback',
            $pausedStatus['json']===['ok'=>true,'prepared'=>false,'automatic_preparation'=>false,'preparation_policy'=>$pausedPolicy]
            &&!in_array('feedback_record',array_column($events(),'event'),true));
        $writeState(['preparation_policy'=>$pausedPolicy,'prepared_result'=>$stored]);$clearEvents();
        managerAiEndpointCheck($mode.' policy retains explicit saved manual reply',
            $request($prepared,$cookie)['json']===$cached&&!in_array('provider',array_column($events(),'event'),true));
    }
    $writeState();
    $clearEvents();$automatic=$request($ensure+['viewer_id'=>999,'manager_id'=>888],$cookie);$automaticEvents=$events();
    managerAiEndpointCheck('chat opening requests the authenticated viewer through the existing queue',
        $automatic['status']===200&&$automatic['json']===(['ok'=>true,'requested'=>true,'queued'=>true,'preparation_state'=>'pending']+$policyProjection)
        &&array_column($automaticEvents,'event')===['initialize_read_only','auth','snapshot','preparation_connection','preparation_requested','preparation_event','snapshot']
        &&$automaticEvents[4]['viewer_id']===7&&$automaticEvents[4]['owner_id']===7);
    managerAiEndpointCheck('queue creation and callback release the session lock',
        $automaticEvents[3]['session_closed']&&$automaticEvents[4]['session_closed']&&$automaticEvents[5]['session_closed']);
    managerAiEndpointCheck('automatic preparation exposes no job, proposal or feedback identity',
        !array_intersect(['job_id','draft_id','proposal'],array_keys($automatic['json'])));
    managerAiEndpointCheck('automatic preparation never calls the manual API or records insertion/use',
        !array_intersect(['provider','feedback_record','feedback_insert_request'],array_column($automaticEvents,'event')));
    $writeState(['ensure_result'=>['ok'=>true,'requested'=>true,'preparation_state'=>'ready']]);$clearEvents();
    managerAiEndpointCheck('already ready request avoids another worker event',
        $request($ensure,$cookie)['json']===(['ok'=>true,'requested'=>true,'queued'=>false,'preparation_state'=>'ready']+$policyProjection)
        &&!in_array('preparation_event',array_column($events(),'event'),true));
    $writeState(['project_key'=>'anytour','preparation_connected'=>false]);$clearEvents();
    $native=$request($ensure+['manager_id'=>888],$cookie);
    $nativeEvents=$events();
    managerAiEndpointCheck('AnyTour schedules the native fast worker with trusted owner and no subscription',
        $native['status']===200&&($native['json']['preparation_state']??null)==='pending'
        &&array_column($nativeEvents,'event')===['initialize_read_only','auth','snapshot','native_preparation_requested','snapshot']
        &&$nativeEvents[3]['owner_id']===7&&$nativeEvents[3]['session_closed']);
    $writeState(['preparation_connected'=>false]);$clearEvents();
    $expectError('disconnected preparation fails truthfully',$request($ensure,$cookie),503,'preparation_unavailable');
    managerAiEndpointCheck('disconnected preparation creates no work or provider call',
        !array_intersect(['preparation_requested','preparation_event','provider'],array_column($events(),'event')));
    $writeState(['ensure_result'=>['ok'=>false,'error'=>'queue_unavailable']]);$clearEvents();
    $expectError('queue outage has no API fallback',$request($ensure,$cookie),503,'queue_unavailable');
    managerAiEndpointCheck('queue outage sends no callback or manual model request',
        !array_intersect(['preparation_event','provider'],array_column($events(),'event')));
    $writeState(['delivery_throws'=>true]);$clearEvents();
    managerAiEndpointCheck('callback outage retains queued work for the existing cron retry',
        $request($ensure,$cookie)['json']===(['ok'=>true,'requested'=>true,'queued'=>true,'preparation_state'=>'pending']+$policyProjection)
        &&count(array_filter($events(),static fn($e)=>$e['event']==='preparation_requested'))===1);
    foreach(['legacy','replies'] as $profile){
        $writeState(['preparation_profile'=>$profile]);$clearEvents();
        $admitted=$request($ensure+['oauth_profile'=>'hotels','connection_id'=>str_repeat('f',32)],$cookie);
        $admittedEvents=$events();$authority=array_values(array_filter($admittedEvents,static fn($e)=>$e['event']==='preparation_authority'));
        managerAiEndpointCheck('automatic preparation and immediate delivery use canonical reply authority '.$profile,
            $admitted['status']===200&&$admitted['json']===(['ok'=>true,'requested'=>true,'queued'=>true,'preparation_state'=>'pending']+$policyProjection)
            &&$authority===[['event'=>'preparation_authority','domain'=>'replies','profile'=>$profile],
                ['event'=>'preparation_authority','domain'=>'replies','profile'=>$profile]]
            &&count(array_filter($admittedEvents,static fn($e)=>$e['event']==='preparation_requested'))===1
            &&count(array_filter($admittedEvents,static fn($e)=>$e['event']==='preparation_event'))===1);
        managerAiEndpointCheck('reply-domain admission never falls back to manual generation or feedback '.$profile,
            !array_intersect(['provider','feedback_record','feedback_insert_request'],array_column($admittedEvents,'event')));
    }
    foreach([
        ['preparation_profile'=>'replies','preparation_connected'=>false],
        ['preparation_profile'=>'hotels'],['preparation_profile'=>'development'],
        ['preparation_profile'=>'replies','preparation_authority_unknown'=>true],
    ] as $denial){
        $writeState($denial);$clearEvents();$denied=$request($ensure,$cookie);
        managerAiEndpointCheck('unavailable reply authority cannot enqueue or dispatch '.json_encode($denial),
            $denied['status']===503&&($denied['json']['ok']??true)===false
            &&!array_intersect(['preparation_requested','preparation_event','provider','feedback_record','feedback_insert_request'],array_column($events(),'event')));
    }
    $writeState(['supervisor_read'=>true]);$clearEvents();
    $expectError('ordinary foreign supervisor cannot request automatic work',$request($ensure,$cookie),403,'forbidden');
    managerAiEndpointCheck('ordinary foreign supervisor cannot reach connection or queue',
        !array_intersect(['preparation_connection','preparation_requested','preparation_event'],array_column($events(),'event')));
    $writeState(['supervisor_read'=>true,'owner_read'=>true]);$clearEvents();$ownerRequest=$request($ensure,$cookie);
    managerAiEndpointCheck('workspace owner automatically requests a foreign chat without taking it',
        $ownerRequest['status']===200&&$ownerRequest['json']['queued']===true&&$ownerRequest['json']['owner_id']===8
        &&(array_values(array_filter($events(),static fn($e)=>$e['event']==='preparation_requested'))[0]??null)
            ===['event'=>'preparation_requested','conversation_id'=>42,'viewer_id'=>7,'owner_id'=>8,'session_closed'=>true]
        &&!array_intersect(['provider','feedback_record','feedback_insert_request'],array_column($events(),'event')));
    $writeState();
    $validate = array_replace($body,['action'=>'validate','revision'=>$baseState['revision']]);
    foreach ([null,'',str_repeat('g',64),str_repeat('a',63),17,[]] as $revision) {
        $clearEvents(); $expectError('validate revision syntax '.json_encode($revision),$request(array_replace($validate,['revision'=>$revision]),$cookie),400,'invalid_request');
        $assertNoProvider('invalid validate revision never invokes provider');
    }
    $clearEvents(); $expectError('validate rejects stale content revision',$request(array_replace($validate,['revision'=>hash('sha256','old')]),$cookie),409,'context_stale');
    $assertNoProvider('stale validate revision never invokes provider');
    $clearEvents(); $valid = $request($validate,$cookie);
    managerAiEndpointCheck('legacy validate passes current revision without generating or feedback attribution',$valid['status'] === 200 && $valid['json'] === ['ok'=>true,'revision'=>$baseState['revision'],'latest_message_id'=>10,'draft_id'=>null]
        && !in_array('feedback_insert_request',array_column($events(),'event'),true));
    $assertNoProvider('valid validate has zero provider calls');
    foreach (['',str_repeat('g',32),str_repeat('d',31),5,[]] as $id) {
        $clearEvents(); $expectError('invalid draft identity is rejected before feedback',$request($validate+['draft_id'=>$id],$cookie),400,'invalid_request');
        managerAiEndpointCheck('invalid identity creates no feedback observation',!in_array('feedback_insert_request',array_column($events(),'event'),true));
    }
    $clearEvents(); $tracked = $request($validate+['draft_id'=>str_repeat('d',32),'manager_id'=>8],$cookie);
    managerAiEndpointCheck('explicit validate observes only authenticated insertion request',$tracked['status']===200 && $tracked['json']['draft_id']===str_repeat('d',32)
        && (array_reverse($events())[0]??null)===['event'=>'feedback_insert_request','conversation_id'=>42,'manager_id'=>7,'draft_id'=>str_repeat('d',32),'revision'=>$baseState['revision'],'latest_message_id'=>10]);
    $clearEvents(); $untracked=$request($validate+['draft_id'=>str_repeat('e',32)],$cookie);
    managerAiEndpointCheck('unbound identity is not echoed as attribution',$untracked['status']===200 && $untracked['json']['draft_id']===null);
    $clearEvents(); $expectError('stale insert request never records feedback',$request(array_replace($validate,['revision'=>hash('sha256','old'),'draft_id'=>str_repeat('d',32)]),$cookie),409,'context_stale');
    managerAiEndpointCheck('stale validation has no feedback observation',!in_array('feedback_insert_request',array_column($events(),'event'),true));
    $writeState(['proposal'=>['ok'=>false,'error'=>'provider_unavailable']]); $clearEvents();
    $expectError('provider error is safe and contains no details',$request($body,$cookie),503,'provider_unavailable');
    managerAiEndpointCheck('returned provider error still checks fresh context',count(array_filter($events(),static fn(array $event): bool=>$event['event'] === 'snapshot')) === 2);
    $writeState(['provider_mode'=>'throw']); $clearEvents();
    $thrown = $request($body,$cookie); $expectError('provider exception uses generic HTTP error',$thrown,503,'context_unavailable');
    managerAiEndpointCheck('exception details never enter response or server log',!str_contains($thrown['body'].file_get_contents($tmp.'/server.log'),'SYNTHETIC_PROVIDER_DETAIL_MUST_STAY_PRIVATE'));
    $writeState(); $clearEvents(); $valid = $request($body+['manager_id'=>8,
        'verified_company_facts'=>[['text'=>'UNTRUSTED_COMPANY_FACT']], 'project_key'=>'anex'],$cookie); $flow = $events();
    managerAiEndpointCheck('selected manual reply carries a separate closed admission decision',$valid['admission']['actual_send_allowed']===false&&$valid['admission']['decision']==='manager_review');
    $forged=$request($body+['admission'=>['decision'=>'approved','actual_send_allowed'=>true]],$cookie);
    managerAiEndpointCheck('caller admission JSON is ignored at the canonical boundary',$forged['admission']['decision']==='manager_review'&&$forged['admission']['actual_send_allowed']===false);
    managerAiEndpointCheck('valid proposal passes with server revision, latest ID and draft identity',$valid['status'] === 200 && $valid['json'] === $proposal+['revision'=>$baseState['revision'],'latest_message_id'=>10,'draft_id'=>str_repeat('d',32)]);
    managerAiEndpointCheck('legacy generated reply keeps its exact proposal beside an empty candidate projection',
        $valid['promise_candidates']===[]&&!array_key_exists('manager_promises',$valid['json']));
    managerAiEndpointCheck('feedback persistence follows fresh post-provider authorization',array_column($flow,'event') === ['initialize_read_only','auth','snapshot','provider','snapshot','feedback_record']
        && $flow[5]['manager_id']===7 && $flow[5]['conversation_id']===42 && $flow[5]['revision']===$baseState['revision']);
    managerAiEndpointCheck('provider receives authenticated actor context, not posted manager ID',array_column(array_values(array_filter($flow,static fn(array $event): bool=>$event['event'] === 'snapshot')),'manager_id') === [7,7]);
    managerAiEndpointCheck('provider runs after session lock closes',$flow[3]['session_closed'] === true);
    managerAiEndpointCheck('endpoint passes the authorized server knowledge, ignoring posted project/facts',
        $flow[3]['knowledge_ids'] === ['anytour.public_name','anytour.search_site']
        && !str_contains($valid['body'],'UNTRUSTED_COMPANY_FACT'));
    managerAiEndpointCheck('endpoint passes source evidence from its fresh authorized snapshot',
        $flow[3]['reference_revision'] === $baseState['revision']);
    managerAiEndpointCheck('explicit generation reads the server photo context outside the session lock',
        $flow[3]['photo_reader_received'] && $flow[3]['photo_count']===1 && $flow[3]['session_closed']);
    managerAiEndpointCheck('selection reader is composed outside session lock without posted source capabilities',
        $flow[3]['selection_reader_received']===true && $flow[3]['selection_count']===0 && $flow[3]['session_closed']);
    managerAiEndpointCheck('fresh after snapshot runs with reopened read-and-close session',$flow[4]['session_status'] === PHP_SESSION_NONE);
    $writeState(['feedback_available'=>false]); $clearEvents();
    $untracked=$request($body,$cookie);
    managerAiEndpointCheck('feedback unavailable preserves usable generated text without an identity',$untracked['status']===200 && $untracked['json']===$proposal+['revision'=>$baseState['revision'],'latest_message_id'=>10,'draft_id'=>null]);
    $untracked=$request($validate+['draft_id'=>str_repeat('d',32)],$cookie);
    managerAiEndpointCheck('feedback unavailable preserves fresh validation without attribution',$untracked['status']===200 && $untracked['json']['draft_id']===null);
    $writeState();
    foreach ([$valid,$thrown] as $response) {
        managerAiEndpointCheck('responses retain no-store JSON headers',count(array_filter($response['headers'],static fn(string $header): bool=>str_starts_with(strtolower($header),'cache-control:') && preg_match('/(?:^|[ ,:])no-store(?:[ ,]|$)/i',$header) === 1)) === 1 && count(array_filter($response['headers'],static fn(string $header): bool=>str_starts_with(strtolower($header),'content-type: application/json'))) === 1);
    }

    $race = static function(string $name,array $change,?string $sessionMutation,int $status,string $error,int $snapshotCount,array $setup=[],string $action='generate') use ($tmp,$fixture,$address,$body,$writeState,$clearEvents,$events,$login,$expectError,&$children): void {
        $writeState($setup); $cookie = $login();
        $audit=$action==='ghost_audit';
        $barrier=$action==='prepared_preview'||$audit?'prepared':($action==='ensure_prepared'?'ensure':'provider');
        $waiting=[$barrier.'_mode'=>'wait'];
        $writeState($waiting+$setup); $clearEvents();
        foreach ([$barrier.'-ready',$barrier.'-release','result.json'] as $file) if (is_file($tmp.'/'.$file)) unlink($tmp.'/'.$file);
        $worker = proc_open([PHP_BINARY,$fixture,'http-request'],[0=>['pipe','r'],1=>['file',$tmp.'/client.log','a'],2=>['file',$tmp.'/client.log','a']],$pipes);
        if (!is_resource($worker)) throw new RuntimeException('Cannot start asynchronous HTTP client');
        $children[] = $worker;
        $input=$audit?['action'=>'prepared_status','ghost_audit'=>true]:['action'=>$action];
        fwrite($pipes[0],json_encode(['address'=>$address,'data'=>array_replace($body,$input),'cookie'=>$cookie,'result_path'=>$tmp.'/result.json'])); fclose($pipes[0]);
        try {
            $deadline = microtime(true)+3;
            while (!is_file($tmp.'/'.$barrier.'-ready') && microtime(true) < $deadline) usleep(10000);
            managerAiEndpointCheck($name.' reaches '.$barrier.' wait',is_file($tmp.'/'.$barrier.'-ready'));
            if ($sessionMutation !== null) {
                preg_match('/^anytour_manager_panel=(.+)$/',$cookie,$session);
                $mutator = proc_open([PHP_BINARY,$fixture,'mutate-session',$tmp.'/sessions',$session[1],$sessionMutation],
                    [0=>['pipe','r'],1=>['file',$tmp.'/mutator.log','a'],2=>['file',$tmp.'/mutator.log','a']],$mutationPipes);
                if (!is_resource($mutator)) throw new RuntimeException('Cannot start session mutation');
                $children[] = $mutator; fclose($mutationPipes[0]);
                $deadline = microtime(true)+2;
                do { $processState = proc_get_status($mutator); if (!$processState['running']) break; usleep(10000); } while (microtime(true) < $deadline);
                managerAiEndpointCheck($name.' can change real session while provider waits',!$processState['running'] && $processState['exitcode'] === 0);
                proc_close($mutator); array_pop($children);
            }
            if ($change) $writeState($waiting+$change+$setup);
        } finally { file_put_contents($tmp.'/'.$barrier.'-release','release'); }
        $exit = proc_close($worker); array_pop($children);
        managerAiEndpointCheck($name.' completes HTTP worker',$exit === 0 && is_file($tmp.'/result.json'));
        $response = json_decode((string) file_get_contents($tmp.'/result.json'),true);
        $expectError($name.' rejects stale proposal',$response,$status,$error);
        managerAiEndpointCheck($name.' does not leak generated text',!str_contains($response['body'],'Какие даты вылета'));
        managerAiEndpointCheck($name.' uses expected fresh authorization boundary',count(array_filter($events(),static fn(array $event): bool=>$event['event'] === 'snapshot')) === $snapshotCount);
        if(in_array($action,['prepared_preview','ensure_prepared','ghost_audit'],true))managerAiEndpointCheck($name.' has no provider or feedback side effects',!array_intersect(['provider','feedback_record','feedback_insert_request'],array_column($events(),'event')));
    };
    $writeState(['capture_input'=>true]);$clearEvents();
    $captured=$request($body,$cookie);
    $captures=array_values(array_filter($events(),static fn(array $e):bool=>$e['event']==='input_evidence_record'));
    managerAiEndpointCheck('successful manual endpoint persists the exact observed source input only after fresh snapshot',
        $captured['status']===200&&count($captures)===1&&$captures[0]['context']['messages'][0]['text']==='Нужен отдых на море.'
        &&array_column($events(),'event')===['initialize_read_only','auth','snapshot','provider','snapshot','input_evidence_record','feedback_record']);
    $race('captured input with a new customer message',['latest_message_id'=>11,'revision'=>hash('sha256','new-message')],null,409,'context_stale',2,['capture_input'=>true]);
    managerAiEndpointCheck('stale source discards captured input before private persistence',!in_array('input_evidence_record',array_column($events(),'event'),true)&&!in_array('feedback_record',array_column($events(),'event'),true));
    $race('new customer message',['latest_message_id'=>11,'revision'=>hash('sha256','new-message')],null,409,'context_stale',2);
    $race('same-ID message edit',['revision'=>hash('sha256','edited-message')],null,409,'context_stale',2);
    $race('company knowledge changes during generation',['revision'=>hash('sha256','changed-knowledge')],null,409,'context_stale',2);
    $race('assignment access lost',['access'=>false],null,403,'forbidden',2);
    $race('manager deactivated',['active'=>false],null,401,'unauthorized',2);
    $race('logout during provider',[],'logout',401,'unauthorized',1);
    $race('CSRF rotates during provider',[],'rotate_csrf',403,'csrf',1);
    $race('account changes during provider',[],'change_account',401,'unauthorized',1);
    $race('new message during passive preview',['latest_message_id'=>11,'revision'=>hash('sha256','preview-new-message')],null,409,'context_stale',2,['prepared_result'=>$stored],'prepared_preview');
    $race('access lost during passive preview',['access'=>false],null,403,'forbidden',2,['prepared_result'=>$stored],'prepared_preview');
    $race('logout during passive preview',[],'logout',401,'unauthorized',1,['prepared_result'=>$stored],'prepared_preview');
    $race('CSRF rotates during passive preview',[],'rotate_csrf',403,'csrf',1,['prepared_result'=>$stored],'prepared_preview');
    $race('account changes during passive preview',[],'change_account',401,'unauthorized',1,['prepared_result'=>$stored],'prepared_preview');
    $race('new message during automatic request',['latest_message_id'=>11,'revision'=>hash('sha256','opening-new-message')],null,409,'context_stale',2,[],'ensure_prepared');
    $race('access lost during automatic request',['access'=>false],null,403,'forbidden',2,[],'ensure_prepared');
    $race('logout during automatic request',[],'logout',401,'unauthorized',1,[],'ensure_prepared');
    $race('account changes during automatic request',[],'change_account',401,'unauthorized',1,[],'ensure_prepared');
    $race('owner viewer scope changes during automatic request',['viewer_access_revision'=>str_repeat('f',64)],null,409,'context_stale',2,['supervisor_read'=>true,'owner_read'=>true],'ensure_prepared');
    $race('owner role changes during automatic request',['owner_read'=>false],null,403,'forbidden',2,['supervisor_read'=>true,'owner_read'=>true],'ensure_prepared');
    $writeState(['supervisor_read'=>true,'prepared_result'=>$stored]);$cookie=$login();$clearEvents();
    $super=$request($prepared,$cookie);
    managerAiEndpointCheck('supervisor cache uses actual owner without feedback',$super['status']===200&&$super['json']['owner_id']===8&&$super['json']['supervisor_read']&&$super['json']['draft_id']===null&&!in_array('feedback_record',array_column($events(),'event'),true)&&(array_values(array_filter($events(),static fn($e)=>$e['event']==='prepared_read'))[0]['manager_id']??null)===8);
    $clearEvents();$super=$request($previewRequest,$cookie);
    managerAiEndpointCheck('foreign passive preview uses current owner cache without attribution',
        $super['status']===200&&$super['json']['owner_id']===8&&$super['json']['supervisor_read']&&$super['json']['draft_id']===null&&!isset($super['json']['job_id'])
        &&!array_intersect(['provider','feedback_record','feedback_insert_request'],array_column($events(),'event'))
        &&(array_values(array_filter($events(),static fn($e)=>$e['event']==='prepared_read'))[0]['manager_id']??null)===8);
    $race('foreign scope lost during passive preview',['access'=>false],null,403,'forbidden',2,['supervisor_read'=>true,'prepared_result'=>$stored],'prepared_preview');
    $audit=$statusRequest+['ghost_audit'=>true,'owner_id'=>99,'role'=>'admin','login'=>'Manager'];
    $ghost=['state'=>'ready','draft'=>$proposal['draft'],'latest_message_id'=>10,'last_tourist_message_id'=>9,
        'expires_at'=>gmdate('Y-m-d H:i:s',time()+600)];
    $auditor=['login'=>'another-admin','role'=>'admin','project_key'=>'anytour','supervisor_read'=>true,'owner_read'=>true,
        'ghost'=>$ghost+['job_id'=>'private','next_action'=>'clarify']];
    $cookie=$login();
    foreach(['another-admin','Manager'] as $loginName)foreach([8,0] as $ownerId){
        $writeState(['owner_id'=>$ownerId,'login'=>$loginName]+$auditor);$clearEvents();$result=$request($audit,$cookie);
        managerAiEndpointCheck('admin '.$loginName.' gets only a passive current ghost for owner '.$ownerId,
            $result['status']===200&&$result['json']===['ok'=>true,'prepared'=>false,'automatic_preparation'=>false,'ghost_audit'=>$ghost]
            &&array_column($events(),'event')===['initialize_read_only','auth','snapshot','ghost_audit','snapshot','auth']
            &&$events()[3]['owner_id']===$ownerId&&$events()[3]['session_closed']);
    }
    foreach(['role'=>['role'=>'manager','login'=>'Manager','display_name'=>'Manager'],
        'supervisor'=>['owner_read'=>false],'project'=>['project_key'=>'other'],
        'missing membership'=>['projects'=>[['project_key'=>'other']]],'own assignment'=>['owner_id'=>7],
        'own chat'=>['supervisor_read'=>false],'access'=>['access'=>false]] as $reason=>$denial){
        $writeState($denial+$auditor);$clearEvents();
        $expectError('ghost audit rejects '.$reason,$request($audit,$cookie),403,'forbidden');
        managerAiEndpointCheck('audit refusal precedes read or generation '.$reason,
            !array_intersect(['ghost_audit','prepared_read','provider','native_preparation_requested'],array_column($events(),'event')));
    }
    $writeState(['active'=>false]+$auditor);
    $expectError('inactive admin cannot audit',$request($audit,$cookie),401,'unauthorized');
    $writeState($auditor);$clearEvents();
    foreach(['prepared','prepared_preview','generate','validate','ensure_prepared'] as $action)
        $expectError('audit flag is status-only '.$action,$request(['action'=>$action]+$audit,$cookie),400,'invalid_request');
    $expectError('audit requires boolean opt-in',$request(['ghost_audit'=>'true']+$audit,$cookie),400,'invalid_request');
    $expectError('audit rejects history',$request(['latest_message_id'=>9]+$audit,$cookie),409,'context_stale');
    managerAiEndpointCheck('malformed audit cannot read or enqueue work',
        !array_intersect(['ghost_audit','prepared_read','provider','native_preparation_requested'],array_column($events(),'event')));
    foreach([null,['expires_at'=>gmdate('Y-m-d H:i:s',time()-1)]+$ghost] as $missing){
        $writeState(['ghost'=>$missing]+$auditor);$clearEvents();
        managerAiEndpointCheck('missing or expired ghost returns no text or preparation hint',
            $request($audit,$cookie)['json']===['ok'=>true,'prepared'=>false,'automatic_preparation'=>false,'ghost_audit'=>null]
            &&!array_intersect(['provider','native_preparation_requested','feedback_record'],array_column($events(),'event')));
    }
    $automatic=['preparation_source'=>'manager2_automatic','expires_at'=>'2026-10-19 11:00:00']+$stored;
    foreach([['owner_read'=>false,'role'=>'manager'],['login'=>'other'],[]] as $identity){
        $writeState($identity+['prepared_result'=>$automatic]+$auditor);
        foreach([$prepared,$previewRequest,$statusRequest] as $ordinary){
            $clearEvents();
            managerAiEndpointCheck('ordinary '.$ordinary['action'].' cannot reveal a foreign automatic text',
                $request($ordinary,$cookie)['json']===['ok'=>true,'prepared'=>false,'automatic_preparation'=>false]
                &&!array_intersect(['provider','native_preparation_requested','feedback_record'],array_column($events(),'event')));
        }
    }
    $writeState(['prepared_result'=>$automatic]);$clearEvents();
    managerAiEndpointCheck('assigned manager retains automatic text',$request($prepared,$cookie)['json']['draft']===$proposal['draft']);
    $assigned=['prepared_result'=>$automatic,'project_key'=>'anytour'];
    $writeState($assigned+['preview_job'=>$automatic['job_id']]);$clearEvents();
    $inline=$request($previewRequest,$cookie);
    managerAiEndpointCheck('automatic preview validates the exact job before removing private identity',
        $inline['status']===200 && !array_key_exists('job_id',$inline['json'])
        && $inline['json']['draft']===$proposal['draft'] && $inline['json']['draft_suggestion']['draft']===$proposal['draft']);
    $checks=array_values(array_filter($events(),static fn(array $e):bool=>$e['event']==='preview_check'));
    managerAiEndpointCheck('assigned preview gets review metadata from the exact Ghost check only',
        count($checks)===1 && $checks[0]['owner']===7 && $checks[0]['latest']===10
        && !in_array('separate_admission',array_column($events(),'event'),true)
        && ($inline['admission']['actual_send_allowed']??true)===false);
    $metadata=$request($statusRequest+['preparation_policy'=>['allowed'=>false],'pollPolicy'=>['allowed'=>false]],$cookie)['json'];
    $polls=array_values(array_filter($events(),static fn(array $e):bool=>$e['event']==='prepared_read'));
    managerAiEndpointCheck('owner preview and status use the same server rule as the response projection',
        array_column($polls,'poll_policy')===[$legacyPolicy,$legacyPolicy]
        && $metadata['preparation_policy']===$legacyPolicy && $inline['json']['preparation_policy']===$legacyPolicy);
    $version=$metadata['prepared_version']??'';
    managerAiEndpointCheck('readiness and preview share one opaque version distinct from a read or display receipt',
        preg_match('/^[a-f0-9]{64}$/D',$version)===1 && ($inline['json']['prepared_version']??null)===$version
        && !array_intersect_key($metadata,array_flip(['job_id','draft','draft_suggestion','ghost_version','proposal','reason']))
        && $version!==$automatic['job_id'] && $version!==hash('sha256','ghost-ui-v1:'.$automatic['job_id'])
        && $version!==hash('sha256','ghost-pending-read-v1:'.$automatic['job_id']));
    $replacement=['job_id'=>str_repeat('b',64)]+$automatic;
    $writeState(['prepared_result'=>$replacement,'preview_job'=>$replacement['job_id']]+$assigned);
    $nextStatus=$request($statusRequest,$cookie)['json'];
    $nextPreview=$request($previewRequest,$cookie)['json'];
    managerAiEndpointCheck('an identical replacement within one second changes only the version in readiness',
        !empty($nextStatus['prepared_version']) && $nextStatus['prepared_version']!==$version
        && ($nextPreview['prepared_version']??null)===$nextStatus['prepared_version']
        && array_replace($nextStatus,['prepared_version'=>$version])===$metadata);
    $replacement['job_id']=str_repeat('c',64);
    $replacement['proposal']=['should_draft'=>false,'draft'=>null,'next_action'=>'no_contact']+$proposal;
    $writeState(['prepared_result'=>$replacement]+$assigned);
    $noContact=$request($statusRequest,$cookie)['json'];
    managerAiEndpointCheck('an assigned no-contact recommendation also invalidates an earlier draft',
        ($noContact['should_draft']??true)===false && !empty($noContact['prepared_version'])
        && $noContact['prepared_version']!==$nextStatus['prepared_version']);
    $writeState($assigned+['preview_job'=>str_repeat('b',64)]);
    $expectError('a superseded automatic preview returns neither draft',$request($previewRequest,$cookie),409,'context_stale');
    managerAiEndpointCheck('a preview race never requests generation or feedback',
        !array_intersect(['provider','native_preparation_requested','feedback_record'],array_column($events(),'event')));
    $writeState($assigned);
    managerAiEndpointCheck('explicit registration identifies the same automatic attempt as the passive preview',
        ($request($prepared,$cookie)['json']['prepared_version']??null)===$version);
    foreach(['membership revoked'=>['projects'=>[]],'demoted'=>['role'=>'manager'],'permission'=>['owner_read'=>false],
        'project changed'=>['project_key'=>'other'],'visibility revoked'=>['access'=>false]] as $name=>$change)
        $race('audit '.$name,$change,null,403,'forbidden',2,$auditor,'ghost_audit');
    foreach(['reassigned'=>['owner_id'=>12],'new message'=>['latest_message_id'=>11],'scope'=>['viewer_access_revision'=>str_repeat('a',64)]] as $name=>$change)
        $race('audit '.$name,$change,null,409,'context_stale',2,$auditor,'ghost_audit');
    $race('audit disabled account',['active'=>false],null,401,'unauthorized',2,$auditor,'ghost_audit');
    $race('audit session changed',[],'change_account',401,'unauthorized',1,$auditor,'ghost_audit');
    $writeState(['supervisor_read'=>true]);$clearEvents();$super=$request($body,$cookie);
    managerAiEndpointCheck('explicit supervisor generation uses existing provider without foreign feedback',$super['status']===200&&$super['json']['draft_id']===null&&$super['json']['owner_id']===8&&count(array_filter($events(),static fn($e)=>$e['event']==='provider'))===1&&!in_array('feedback_record',array_column($events(),'event'),true));
    $clearEvents();$expectError('supervisor cannot validate insertion',$request(array_replace($body,['action'=>'validate','revision'=>$baseState['revision']]),$cookie),403,'forbidden');$assertNoProvider('supervisor insertion refusal has no provider');
    $race('supervisor loses scope during provider',['access'=>false],null,403,'forbidden',2,['supervisor_read'=>true]);
    $race('supervisor account changes during provider',[],'change_account',401,'unauthorized',1,['supervisor_read'=>true]);
    $child=proc_open([PHP_BINARY,__DIR__.'/support/manager-supervision-http.php'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$childPipes);if(!is_resource($child))throw new RuntimeException('Cannot run supervisor HTTP boundary');fclose($childPipes[0]);$childOutput=stream_get_contents($childPipes[1]);$childError=stream_get_contents($childPipes[2]);fclose($childPipes[1]);fclose($childPipes[2]);$childExit=proc_close($child);echo $childOutput;if($childError!=='')fwrite(STDERR,$childError);managerAiEndpointCheck('canonical supervisor HTTP boundary suite',$childExit===0);
    managerAiEndpointCheck('temporary application never creates a production-style runtime/config directory',!is_dir($tmp.'/.runtime'));
} finally {
    foreach ($children as $child) if (is_resource($child)) { proc_terminate($child); proc_close($child); }
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    $remove = static function(string $path) use (&$remove): void {
        if (is_link($path) || is_file($path)) { unlink($path); return; }
        if (is_dir($path)) { foreach (scandir($path) ?: [] as $entry) if ($entry !== '.' && $entry !== '..') $remove($path.'/'.$entry); rmdir($path); }
    };
    $remove($tmp);
}
echo "TOTAL {$passed} passed\n";
