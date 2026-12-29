<?php
declare(strict_types=1);

if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once dirname(__DIR__).'/services/ManagerPreparationMcpService.php';
require_once dirname(__DIR__).'/services/SeparatedMcpService.php';

/** Synthetic race signal: marks an actual canonical message payload read. */
final class DialogueSelectionGrantStatement extends PDOStatement
{
    public static bool $payloadRead=false;
    public static $withdrawAfterSnapshot=null;
    protected function __construct(private PDO $fixturePdo){}
    public function execute(?array $params=null):bool
    {
        if(self::$payloadRead&&!$this->fixturePdo->inTransaction()&&is_callable(self::$withdrawAfterSnapshot)){
            $withdraw=self::$withdrawAfterSnapshot;self::$withdrawAfterSnapshot=null;$withdraw();
        }
        return parent::execute($params);
    }
    public function fetchAll(int $mode=PDO::FETCH_DEFAULT,mixed ...$args):array
    {
        $rows=parent::fetchAll($mode,...$args);
        if(str_contains($this->queryString,'AS metadata_json FROM messages m '))self::$payloadRead=true;
        return$rows;
    }
}

$passed=0;
function dialogueMcpCheck(string $name,bool $ok): void
{
    global $passed;
    if(!$ok)throw new RuntimeException('FAIL '.$name);
    ++$passed;echo 'PASS '.$name."\n";
}
function dialogueMcpRpc(string $name,array $args=[],int|string $id=1): array
{
    return ['jsonrpc'=>'2.0','id'=>$id,'method'=>'tools/call','params'=>['name'=>$name,'arguments'=>$args]];
}
function dialogueMcpGrant(ManagerPreparationOAuth $oauth,string $client,string $scope,string $profile=ManagerPreparationOAuth::PROFILE_LEGACY): array
{
    $resource=ManagerPreparationOAuth::profileDefinition($profile)['resource'];
    $verifier=str_repeat('v',43);$session=['csrf'=>'synthetic-dialogue-csrf'];
    $pending=$oauth->beginAuthorization($session,['client_id'=>$client,'redirect_uri'=>ManagerPreparationOAuth::REDIRECT_URI,
        'response_type'=>'code','resource'=>$resource,'scope'=>$scope,'state'=>'synthetic-dialogue-state',
        'code_challenge_method'=>'S256','code_challenge'=>rtrim(strtr(base64_encode(hash('sha256',$verifier,true)),'+/','-_'),'=')]);
    $redirect=$oauth->completeAuthorization($session,$pending,1,$session['csrf'],true);
    parse_str((string)parse_url($redirect,PHP_URL_QUERY),$query);
    $token=$oauth->exchange(['grant_type'=>'authorization_code','client_id'=>$client,'redirect_uri'=>ManagerPreparationOAuth::REDIRECT_URI,
        'resource'=>$resource,'code'=>$query['code'],'code_verifier'=>$verifier]);
    $context=$oauth->contextForBearer('Bearer '.$token['access_token']);
    if(!is_array($context))throw new RuntimeException('FAIL real consent did not produce a bearer context');
    return [$token,$context];
}
function dialogueMcpChallenge(array $response): string
{
    return (string)($response['result']['_meta']['mcp/www_authenticate'][0]??'');
}
function dialogueMcpCredentialRows(PDO $pdo): array
{
    return [
        $pdo->query('SELECT * FROM manager_preparation_oauth_grants ORDER BY grant_id')->fetchAll(),
        $pdo->query('SELECT * FROM manager_preparation_oauth_codes ORDER BY code_hash')->fetchAll(),
        $pdo->query('SELECT * FROM manager_preparation_oauth_tokens ORDER BY token_hash')->fetchAll(),
    ];
}

try{
    $pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    (new ReflectionProperty(ConversationDb::class,'pdo'))->setValue(null,$pdo);
    (new ReflectionProperty(ProjectAccessService::class,'schemaReady'))->setValue(null,false);
    ProjectConfig::resetForTests(['id'=>'anytour','brand'=>['name'=>'Synthetic dialogue review']]);
    $pdo->exec("CREATE TABLE projects(id INTEGER PRIMARY KEY,project_key TEXT,display_name TEXT,is_active INTEGER);
        CREATE TABLE managers(id INTEGER PRIMARY KEY,role TEXT,is_active INTEGER,is_working INTEGER);
        CREATE TABLE manager_projects(manager_id INTEGER,project_id INTEGER);
        CREATE TABLE manager_preparation_oauth_clients(client_id TEXT PRIMARY KEY,redirect_uri TEXT,registration_bucket TEXT,created_at INTEGER);
        CREATE TABLE manager_preparation_oauth_grants(grant_id TEXT PRIMARY KEY,client_id TEXT,admin_id INTEGER,project_key TEXT,resource TEXT,scopes TEXT CHECK(length(scopes)<=160),created_at INTEGER,expires_at INTEGER,revoked_at INTEGER);
        CREATE TABLE manager_preparation_oauth_codes(code_hash TEXT PRIMARY KEY,grant_id TEXT,redirect_uri TEXT,code_challenge TEXT,expires_at INTEGER,consumed_at INTEGER);
        CREATE TABLE manager_preparation_oauth_tokens(token_hash TEXT PRIMARY KEY,grant_id TEXT,token_kind TEXT,expires_at INTEGER,consumed_at INTEGER);
        INSERT INTO projects VALUES(1,'anytour','Synthetic dialogue review',1),(2,'other','Other',1);
        INSERT INTO managers VALUES(1,'admin',1,0),(2,'manager',1,1),(3,'admin',1,0),(4,'admin',0,0);
        INSERT INTO manager_projects VALUES(1,1),(2,1),(3,2),(4,1);
        CREATE TABLE messages(id INTEGER PRIMARY KEY,text TEXT);
        INSERT INTO messages VALUES(1,'Synthetic stored customer text');
        CREATE TABLE manager_conversation_reads(manager_id INTEGER,conversation_id INTEGER,last_read_id INTEGER);
        INSERT INTO manager_conversation_reads VALUES(1,5,1);
        CREATE TABLE manager_preparation_events(subscription_id TEXT PRIMARY KEY,pending_body TEXT);
        INSERT INTO manager_preparation_events VALUES('existing-event','unchanged');
        CREATE TABLE manager_prepared_replies(job_id TEXT PRIMARY KEY,status TEXT);
        INSERT INTO manager_prepared_replies VALUES('existing-job','pending');");
    $now=1793790000;$clock=static function()use(&$now):int{return $now;};
    $oauth=new ManagerPreparationOAuth($pdo,$clock);
    $registration=$oauth->registerClient(['redirect_uris'=>[ManagerPreparationOAuth::REDIRECT_URI]],'synthetic-dialogue-client');
    $client=$registration['client_id'];
    $legacyScope=implode(' ',ManagerPreparationOAuth::SCOPES);
    $archiveScope=ManagerPreparationOAuth::ARCHIVE_SCOPE;
    $forecastScope=ManagerPreparationOAuth::FORECAST_SCOPE;
    $dialogueScope=ManagerPreparationOAuth::DIALOGUE_SCOPE;
    $qualityScope=ManagerPreparationOAuth::QUALITY_SCOPE;
    $allScope=implode(' ',ManagerPreparationOAuth::SUPPORTED_SCOPES);
    $profiles=[$legacyScope,$archiveScope,$forecastScope,$dialogueScope,
        $legacyScope.' '.$dialogueScope,$archiveScope.' '.$dialogueScope,$forecastScope.' '.$dialogueScope,$qualityScope,$dialogueScope.' '.$qualityScope,$allScope];
    $tokens=[];$contexts=[];
    foreach($profiles as $scope){
        [$tokens[$scope],$contexts[$scope]]=dialogueMcpGrant($oauth,$client,$scope);
        dialogueMcpCheck('explicit consent stores exactly its requested canonical scopes '.$scope,
            $tokens[$scope]['scope']===$scope&&$contexts[$scope]['scopes']===explode(' ',$scope));
    }
    $connection=$contexts[$dialogueScope]['connection_id'];$legacy=$contexts[$legacyScope]['connection_id'];
    dialogueMcpCheck('ordinary registration and defaults grant no live transcript access',
        $registration['scope']===$legacyScope&&ManagerPreparationOAuth::SCOPES===['queue:read','prepared:write']
        &&!$oauth->connectionAuthorized($legacy,1,[$dialogueScope]));
    $previousAllScope=implode(' ',array_values(array_filter(ManagerPreparationOAuth::SUPPORTED_SCOPES,static fn(string $scope):bool=>$scope!==$qualityScope&&$scope!==ManagerPreparationOAuth::BOOKING_SCOPE)));
    dialogueMcpCheck('existing explicit rights remain the same125-byte sequence',strlen($previousAllScope)===125&&strlen($previousAllScope)<=128);
    dialogueMcpCheck('optional history and booking rights fit forward160-byte storage',strlen($allScope)===152&&strlen($allScope)<=160);
    $historyBefore=dialogueMcpCredentialRows($pdo);
    try{
        $oauth->exchange(['grant_type'=>'refresh_token','client_id'=>$client,'resource'=>ManagerPreparationOAuth::RESOURCE,
            'refresh_token'=>$tokens[$dialogueScope]['refresh_token'],'scope'=>$dialogueScope.' '.$qualityScope]);
        throw new RuntimeException('FAIL refresh added historical scope');
    }catch(InvalidArgumentException $error){
        dialogueMcpCheck('existing transcript refresh cannot silently add closed dialogue or proposal history',
            $error->getMessage()==='invalid_scope'&&dialogueMcpCredentialRows($pdo)===$historyBefore);
    }
    $oversizedScopeBefore=dialogueMcpCredentialRows($pdo);
    try{$oauth->registerClient(['redirect_uris'=>[ManagerPreparationOAuth::REDIRECT_URI],'scope'=>str_repeat('x',161)],'synthetic-history-overflow');throw new RuntimeException('FAIL oversized scope accepted');}
    catch(InvalidArgumentException $error){dialogueMcpCheck('forward160-byte scope parser still rejects oversized input without credential mutation',$error->getMessage()==='invalid_scope'&&dialogueMcpCredentialRows($pdo)===$oversizedScopeBefore);}
    $historyConnection=$contexts[$dialogueScope.' '.$qualityScope]['connection_id'];
    $historyKey=$oauth->qualityCursorKey($historyConnection,1);
    dialogueMcpCheck('history cursor key is separately consented and domain-separated',
        strlen($historyKey)===32&&!hash_equals($historyKey,$oauth->dialogueCursorKey($historyConnection,1)));
    try{$oauth->qualityCursorKey($contexts[$dialogueScope]['connection_id'],1);throw new RuntimeException('FAIL old read grant obtained historical key');}
    catch(DomainException $error){dialogueMcpCheck('old read grant is not silently upgraded to history',true);}
    $before=dialogueMcpCredentialRows($pdo);
    try{
        $oauth->exchange(['grant_type'=>'refresh_token','client_id'=>$client,'resource'=>ManagerPreparationOAuth::RESOURCE,
            'refresh_token'=>$tokens[$legacyScope]['refresh_token'],'scope'=>$legacyScope.' '.$dialogueScope]);
        throw new RuntimeException('FAIL refresh added dialogue scope');
    }catch(InvalidArgumentException $error){
        dialogueMcpCheck('old refresh cannot silently add dialogue access',
            $error->getMessage()==='invalid_scope'&&dialogueMcpCredentialRows($pdo)===$before
            &&!$oauth->connectionAuthorized($legacy,1,[$dialogueScope]));
    }
    $changes=(int)$pdo->query('SELECT total_changes()')->fetchColumn();
    $key=$oauth->dialogueCursorKey($connection,1);
    $both=$contexts[$archiveScope.' '.$dialogueScope]['connection_id'];
    $bothToken=$tokens[$archiveScope.' '.$dialogueScope]['access_token'];
    $archiveKey=$oauth->archiveCursorKey($both,1);
    $expectedArchive=hash_hmac('sha256',"anytour.archive-research.cursor.v1\0".'1'."\0".$both,hash('sha256',$bothToken,true),true);
    dialogueMcpCheck('live cursor keys are private fixed-width projections tied to their family',
        strlen($key)===32&&hash_equals($key,$oauth->dialogueCursorKey($connection,1))
        &&!hash_equals($key,hash('sha256',$tokens[$dialogueScope]['access_token'],true))
        &&!hash_equals($key,$oauth->dialogueCursorKey($both,1)));
    dialogueMcpCheck('archive key bytes remain unchanged and cannot authorize a live cursor',
        hash_equals($archiveKey,$expectedArchive)&&!hash_equals($archiveKey,$oauth->dialogueCursorKey($both,1)));
    foreach([[$legacy,1],[$contexts[$archiveScope]['connection_id'],1],[$contexts[$forecastScope]['connection_id'],1],[$connection,2],[$connection,3],[str_repeat('9',32),1]]as [$family,$actor]){
        try{$oauth->dialogueCursorKey($family,$actor);throw new RuntimeException('FAIL foreign cursor key accepted');}
        catch(DomainException $error){dialogueMcpCheck('cursor key requires its exact active administrator and dialogue grant',true);}
    }
    dialogueMcpCheck('cursor authorization and derivation perform no writes',(int)$pdo->query('SELECT total_changes()')->fetchColumn()===$changes);
    $pdo->beginTransaction();
    try{$oauth->dialogueCursorKey($connection,1);throw new RuntimeException('FAIL borrowed transaction authorized a cursor');}
    catch(DomainException $error){dialogueMcpCheck('cursor authorization refuses a borrowed transaction without ending it',$pdo->inTransaction());}
    finally{$pdo->rollBack();}

    $calls=[];$ordinaryCalls=0;$hook=null;$override=null;
    $ordinary=static function()use(&$ordinaryCalls):array{++$ordinaryCalls;return [];};
    $store=static function(string $operation,array $arguments)use(&$calls,&$hook,&$override):mixed{
        $calls[]=[$operation,$arguments];
        if($hook!==null){$run=$hook;$hook=null;$run();}
        if($override!==null)return $override;
        return ['ok'=>true,'project_key'=>'anytour','schema_version'=>1,'operation'=>$operation,
            'dialogues'=>$operation==='inventory'?[['dialogue_ref'=>'synthetic.ref','channel'=>'max','status'=>'ai']]:[],
            'messages'=>$operation==='context'?[['sender_type'=>'customer','text'=>'PRIVATE synthetic dialogue text']]:[],
            'has_more'=>false,'next_cursor'=>null];
    };
    $service=new ManagerPreparationMcpService($pdo,$ordinary,clock:$clock,dialogueStore:$store);
    $invoke=static fn(string $name,array $args=[],int $actor=1,?string $family=null,?array $scopes=null):array=>
        $service->handle(dialogueMcpRpc($name,$args),$actor,$family??$connection,$scopes??[$dialogueScope]);
    $list=static fn(string $family,array $scopes):array=>
        $service->handle(['jsonrpc'=>'2.0','id'=>1,'method'=>'tools/list'],1,$family,$scopes)['result']['tools'];
    $before=dialogueMcpCredentialRows($pdo);$changes=(int)$pdo->query('SELECT total_changes()')->fetchColumn();
    $dialogueTools=$list($connection,[$dialogueScope]);
    dialogueMcpCheck('dialogue-only discovery exposes two readers and separate aggregate forecast consent',
        array_column($dialogueTools,'name')===array_merge([ModeledConversionStatusMcpAdapter::NAME],DialogueReviewMcpAdapter::allNames(),ManagerTourSelectionMcpAdapter::NAMES)
        &&$calls===[]&&$ordinaryCalls===0);
    foreach($dialogueTools as $tool){
        if(!in_array($tool['name'],DialogueReviewMcpAdapter::NAMES,true)||in_array($tool['name'],DialogueReviewMcpAdapter::RETAINED_NAMES,true))continue;
        dialogueMcpCheck('review tool declares bounded readonly explicit dialogue permission '.$tool['name'],
            $tool['inputSchema']['additionalProperties']===false&&$tool['annotations']['readOnlyHint']===true
            &&$tool['annotations']['destructiveHint']===false&&$tool['annotations']['idempotentHint']===true
            &&$tool['annotations']['openWorldHint']===false
            &&$tool['securitySchemes']===[['type'=>'oauth2','scopes'=>[$dialogueScope]]]
            &&$tool['_meta']['securitySchemes']===$tool['securitySchemes']);
    }

    foreach(DialogueReviewMcpAdapter::RETAINED_NAMES as$name){
        $tool=array_column($dialogueTools,null,'name')[$name]??[];
        dialogueMcpCheck('retained tool advertises both exact read permissions '.$name,
            ($tool['securitySchemes']??null)===[['type'=>'oauth2','scopes'=>[$qualityScope,$forecastScope]]]
            &&$tool['_meta']['securitySchemes']===$tool['securitySchemes']
            &&$tool['annotations']['readOnlyHint']===true&&$tool['annotations']['destructiveHint']===false
            &&$tool['inputSchema']['additionalProperties']===false);
    }
    $retainedBefore=dialogueMcpCredentialRows($pdo);$retainedCalls=count($calls);
    foreach([$dialogueScope,$forecastScope,$qualityScope,$legacyScope]as$scope){
        $family=$contexts[$scope]['connection_id'];$scopes=explode(' ',$scope);
        $response=$invoke('list_retained_dialogues',[],1,$family,$scopes);
        $wanted=implode(' ',array_values(array_intersect(ManagerPreparationOAuth::SUPPORTED_SCOPES,
            array_unique([...$scopes,$qualityScope,$forecastScope]))));
        $challenge=dialogueMcpChallenge($response);
        dialogueMcpCheck('retained step-up requests the missing permission and preserves existing rights '.$scope,
            str_contains($challenge,'scope="'.$wanted.'"')&&str_contains($challenge,'error="insufficient_scope"')
            &&count($calls)===$retainedCalls&&dialogueMcpCredentialRows($pdo)===$retainedBefore);
    }

    $byName=array_column($dialogueTools,null,'name');
    dialogueMcpCheck('metadata and transcript have independent bounded pages and opaque references',
        $byName['list_current_dialogues']['inputSchema']['properties']['limit']['maximum']===50
        &&$byName['get_dialogue_review_context']['inputSchema']['properties']['limit']['maximum']===100
        &&$byName['get_dialogue_review_context']['inputSchema']['required']===['dialogue_ref']);
    dialogueMcpCheck('newest traversal uses only the existing bounded inventory inputs',
        array_keys($byName['list_current_dialogues']['inputSchema']['properties'])===['limit','cursor']
        &&$byName['list_current_dialogues']['inputSchema']['required']===[]);
    foreach([$legacyScope,$forecastScope]as $scope){
        $family=$contexts[$scope]['connection_id'];$scopes=explode(' ',$scope);
        dialogueMcpCheck('existing capability discovers live review without gaining it '.$scope,
            array_values(array_intersect(array_column($list($family,$scopes),'name'),DialogueReviewMcpAdapter::NAMES))===DialogueReviewMcpAdapter::NAMES
            &&!$oauth->connectionAuthorized($family,1,[$dialogueScope]));
        $response=$invoke('get_dialogue_review_context',['dialogue_ref'=>'PRIVATE.synthetic.ref'],1,$family,$scopes);
        $challenge=dialogueMcpChallenge($response);
        dialogueMcpCheck('explicit step-up precedes every transcript read '.$scope,
            ($response['result']['isError']??false)===true&&str_contains($challenge,'error="insufficient_scope"')
            &&str_contains($challenge,'scope="'.$scope.' '.$dialogueScope.'"')
            &&$calls===[]&&!str_contains(json_encode($response),'PRIVATE.synthetic.ref'));
    }
    dialogueMcpCheck('advertising and requesting live review do not mutate existing credentials',
        dialogueMcpCredentialRows($pdo)===$before&&(int)$pdo->query('SELECT total_changes()')->fetchColumn()===$changes);
    $historyCalls=count($calls);
    $historyStepUp=$invoke('list_current_dialogues',['cursor'=>'qh.manual.start']);
    dialogueMcpCheck('history descriptor requires explicit separate consent before any source read',
        str_contains(dialogueMcpChallenge($historyStepUp),'scope="'.$dialogueScope.' '.$qualityScope.'"')
        &&count($calls)===$historyCalls&&dialogueMcpCredentialRows($pdo)===$before);
    $historyTools=$list($contexts[$qualityScope]['connection_id'],[$qualityScope]);
    dialogueMcpCheck('explicit history-only grant discovers existing readers without adding other rights',
        array_values(array_intersect(array_column($historyTools,'name'),DialogueReviewMcpAdapter::NAMES))===DialogueReviewMcpAdapter::NAMES);
    $inventory=$invoke('list_current_dialogues',['limit'=>3]);
    dialogueMcpCheck('inventory dispatch uses trusted actor and connection with no arbitrary account selector',
        ($inventory['result']['structuredContent']['operation']??null)==='inventory'
        &&end($calls)===['inventory',[1,$connection,['limit'=>3]]]);
    dialogueMcpCheck('ordinary inventory advertises separately consented monthly lanes without payload',
        ($inventory['result']['structuredContent']['quality_history']['scope']??null)===$qualityScope
        &&array_keys($inventory['result']['structuredContent']['quality_history']['lanes'])===['native','archive','manual','prepared','virtual']);
    $ghostDescriptor=$inventory['result']['structuredContent']['quality_history']['lanes']['prepared']['ghost_usage']??[];
    dialogueMcpCheck('the Ghost usage descriptor exposes only an optional aggregate selector',
        ($ghostDescriptor['required_scopes']??null)===[$qualityScope]
        &&$ghostDescriptor['text_materialized']===false&&$ghostDescriptor['window_seconds']===7*86400
        &&!isset($ghostDescriptor['counts']));
    $ghostStepUp=$invoke('list_current_dialogues',['cursor'=>$ghostDescriptor['start_cursor']]);
    dialogueMcpCheck('a dialogue grant alone never discloses Ghost usage',
        str_contains(dialogueMcpChallenge($ghostStepUp),'scope="'.$dialogueScope.' '.$qualityScope.'"')
        &&count($calls)===$historyCalls+1&&dialogueMcpCredentialRows($pdo)===$before);
    $diff=$inventory['result']['structuredContent']['quality_history']['lanes']['prepared']['ghost_differences'];
    $diffChallenge=$invoke('list_current_dialogues',['cursor'=>$diff['start_cursor']]);
    dialogueMcpCheck('a dialogue grant cannot read reviewer feedback or infer which cases differ',
        $diff['required_scopes']===[$qualityScope]&&$diff['text_materialized']===true
        &&!array_intersect(['votes','astra','records'],array_keys($diff))
        &&str_contains(dialogueMcpChallenge($diffChallenge),'scope="'.$dialogueScope.' '.$qualityScope.'"')
        &&count($calls)===$historyCalls+1&&dialogueMcpCredentialRows($pdo)===$before);
    $pendingAnalysis=$inventory['result']['structuredContent']['quality_history']['lanes']['prepared']['ghost_analysis_pending'];
    $pendingChallenge=$invoke('list_current_dialogues',['cursor'=>$pendingAnalysis['start_cursor']]);
    dialogueMcpCheck('the analysis backlog requires separate quality consent and has no inline results',
        $pendingAnalysis['required_scopes']===[$qualityScope]&&$pendingAnalysis['text_materialized']===true
        &&!array_intersect(['votes','astra','records','analysis'],array_keys($pendingAnalysis))
        &&str_contains(dialogueMcpChallenge($pendingChallenge),'scope="'.$dialogueScope.' '.$qualityScope.'"')
        &&count($calls)===$historyCalls+1&&dialogueMcpCredentialRows($pdo)===$before);
    $identityDescriptor=$inventory['result']['structuredContent']['quality_history']['lanes']['archive']['business_identity']??[];
    $identityArgs=['cursor'=>$identityDescriptor['start_cursor']??''];
    dialogueMcpCheck('finite Business overlap descriptor fixes the cohort and three independent grants',
        $identityArgs['cursor']===DialogueReviewMcpAdapter::BUSINESS_IDENTITY_CURSOR
        &&$identityDescriptor['selection_fence']===DialogueReviewMcpAdapter::BUSINESS_IDENTITY_FENCE
        &&$identityDescriptor['cutoff_at_unix']===DialogueReviewMcpAdapter::BUSINESS_IDENTITY_CUTOFF
        &&$identityDescriptor['selection_limit']===25&&$identityDescriptor['historical_snapshot']===false
        &&$identityDescriptor['text_materialized']===false
        &&$identityDescriptor['required_scopes']===[$qualityScope,$archiveScope,$forecastScope]);
    $weekDescriptor=$inventory['result']['structuredContent']['quality_history']['lanes']['archive']['business_identity_week']??[];
    $weekArgs=['cursor'=>$weekDescriptor['start_cursor']??''];
    dialogueMcpCheck('weekly descriptor advertises actual created-time bounds and a finite complete-cohort strategy',
        $weekArgs['cursor']===DialogueReviewMcpAdapter::BUSINESS_WEEK_CURSOR
        &&$weekDescriptor['selection_fence']===$identityDescriptor['selection_fence']
        &&$weekDescriptor['from_unix']===DialogueReviewMcpAdapter::BUSINESS_WEEK_FROM
        &&$weekDescriptor['cutoff_at_unix']===$identityDescriptor['cutoff_at_unix']
        &&$weekDescriptor['cutoff_at_unix']-$weekDescriptor['from_unix']===7*86400
        &&$weekDescriptor['request_limit']===25&&!isset($weekDescriptor['selection_limit'])
        &&$weekDescriptor['max_total_calls']===111&&$weekDescriptor['max_leaf_partitions']===100
        &&$weekDescriptor['required_scopes']===$identityDescriptor['required_scopes']);
    $monthDescriptor=$inventory['result']['structuredContent']['quality_history']['lanes']['archive']['business_identity_month']??[];
    $monthArgs=['cursor'=>$monthDescriptor['start_cursor']??''];
    dialogueMcpCheck('monthly descriptor fixes thirty days with the same fence cutoff permissions and finite budgets',
        $monthArgs['cursor']==='qh.archive.business_identity30d.20261126'
        &&$monthArgs['cursor']===DialogueReviewMcpAdapter::BUSINESS_MONTH_CURSOR
        &&$monthDescriptor['operation']==='business_identity_window_summary'
        &&$monthDescriptor['selection_fence']===$identityDescriptor['selection_fence']
        &&$monthDescriptor['from_unix']===1793099100
        &&$monthDescriptor['from_unix']===DialogueReviewMcpAdapter::BUSINESS_MONTH_FROM
        &&$monthDescriptor['cutoff_at_unix']===$identityDescriptor['cutoff_at_unix']
        &&$monthDescriptor['cutoff_at_unix']-$monthDescriptor['from_unix']===30*86400
        &&$monthDescriptor['request_limit']===25&&!isset($monthDescriptor['selection_limit'])
        &&$monthDescriptor['max_total_calls']===111&&$monthDescriptor['max_leaf_partitions']===100
        &&$monthDescriptor['historical_snapshot']===false&&$monthDescriptor['text_materialized']===false
        &&$monthDescriptor['required_scopes']===$identityDescriptor['required_scopes']);
    $identityBefore=dialogueMcpCredentialRows($pdo);$identityCalls=count($calls);
    foreach([$legacyScope,$dialogueScope,$qualityScope,$archiveScope,$forecastScope]as$scope){
        $granted=explode(' ',$scope);
        $response=$invoke('list_current_dialogues',$identityArgs,1,$contexts[$scope]['connection_id'],$granted);
        $wanted=implode(' ',array_values(array_intersect(ManagerPreparationOAuth::SUPPORTED_SCOPES,
            array_unique([...$granted,$qualityScope,$archiveScope,$forecastScope]))));
        dialogueMcpCheck('Business overlap step-up preserves existing rights and requests all missing grants '.$scope,
            str_contains(dialogueMcpChallenge($response),'scope="'.$wanted.'"')
            &&count($calls)===$identityCalls&&dialogueMcpCredentialRows($pdo)===$identityBefore);
    }
    $forgedIdentity=$invoke('list_current_dialogues',$identityArgs,1,$connection,[$qualityScope,$archiveScope,$forecastScope]);
    dialogueMcpCheck('claimed Business permissions cannot replace actual stored grants',
        ($forgedIdentity['error']['code']??null)===-32001&&count($calls)===$identityCalls);
    try{(new DialogueReviewMcpAdapter($pdo,$store,$clock))->call('list_current_dialogues',$identityArgs,1,$contexts[$allScope]['connection_id']);
        throw new RuntimeException('FAIL Business reader admitted without authority callback');}
    catch(DomainException $expected){dialogueMcpCheck('direct adapter requires its real disclosure authority callback',count($calls)===$identityCalls);}
    $badIdentityLimit=$invoke('list_current_dialogues',$identityArgs+['limit'=>1],1,$contexts[$allScope]['connection_id'],explode(' ',$allScope));
    dialogueMcpCheck('fixed Business cohort cannot be resized by the caller',($badIdentityLimit['error']['code']??null)===-32602);
    foreach(['weekly'=>$weekArgs,'monthly'=>$monthArgs]as$label=>$windowArgs){
        foreach([$windowArgs,['cursor'=>$windowArgs['cursor'].'.p3'],['cursor'=>$windowArgs['cursor'].'.p03']]as$partitionArgs){
            $response=$invoke('list_current_dialogues',$partitionArgs,1,$contexts[$qualityScope]['connection_id'],[$qualityScope]);
            dialogueMcpCheck('whole and child '.$label.' requests require the same independently granted archive and forecast rights',
                str_contains(dialogueMcpChallenge($response),'scope="archive:read forecasts:read quality:read"')
                &&count($calls)===$identityCalls&&dialogueMcpCredentialRows($pdo)===$identityBefore);
        }
        $forgedWindow=$invoke('list_current_dialogues',$windowArgs,1,$connection,[$qualityScope,$archiveScope,$forecastScope]);
        dialogueMcpCheck($label.' scope claims cannot replace stored grants',($forgedWindow['error']['code']??null)===-32001&&count($calls)===$identityCalls);
        foreach([['limit'=>1],['from'=>1795086300],['from_unix'=>1793099100],['cutoff_at_unix'=>1795691101],
            ['days'=>30],['peer_suffix'=>'03'],['fence'=>'326089']]as$extra){
            $response=$invoke('list_current_dialogues',$windowArgs+$extra,1,$contexts[$allScope]['connection_id'],explode(' ',$allScope));
            dialogueMcpCheck($label.' protected entry has no caller-selected cohort or arbitrary period '.array_key_first($extra),
                ($response['error']['code']??null)===-32602&&count($calls)===$identityCalls);
        }
    }
    $contextArgs=['dialogue_ref'=>'synthetic.ref','cursor'=>'synthetic.cursor','limit'=>10];
    $context=$invoke('get_dialogue_review_context',$contextArgs);
    dialogueMcpCheck('context dispatch preserves exact arguments and both returned JSON representations',
        ($context['result']['structuredContent']['operation']??null)==='context'
        &&end($calls)===['context',[1,$connection,$contextArgs]]
        &&json_decode($context['result']['content'][0]['text'],true)===$context['result']['structuredContent']);
    $beforeCalls=count($calls);
    $badArgs=[
        ['list_current_dialogues',['limit'=>0]],['list_current_dialogues',['limit'=>51]],
        ['list_current_dialogues',['limit'=>'3']],['list_current_dialogues',['cursor'=>null]],
        ['list_current_dialogues',['cursor'=>'']],['list_current_dialogues',['project_key'=>'other']],
        ['list_current_dialogues',['account_id'=>1]],['list_current_dialogues',['after_id'=>1]],
        ['list_current_dialogues',['order'=>'conversation_id_desc']],['list_current_dialogues',['since'=>'2026-11-04']],
        ['get_dialogue_review_context',[]],['get_dialogue_review_context',['dialogue_ref'=>[]]],
        ['get_dialogue_review_context',['dialogue_ref'=>'bad/route']],['get_dialogue_review_context',['dialogue_ref'=>'synthetic.ref','limit'=>101]],
        ['get_dialogue_review_context',['dialogue_ref'=>'synthetic.ref','limit'=>0]],['get_dialogue_review_context',['dialogue_ref'=>'synthetic.ref','limit'=>'3']],
        ['get_dialogue_review_context',['dialogue_ref'=>'synthetic.ref','cursor'=>str_repeat('a',2049)]],
        ['get_dialogue_review_context',['dialogue_ref'=>'synthetic.ref','conversation_id'=>9]],
        ['get_dialogue_review_context',['dialogue_ref'=>'synthetic.ref','admin_id'=>2]],
        ['get_dialogue_review_context',['dialogue_ref'=>'synthetic.ref','connection_id'=>$legacy]],
        ['get_dialogue_review_context',['dialogue_ref'=>'synthetic.ref','mark_read'=>true]],
        ['get_dialogue_review_context',['dialogue_ref'=>str_repeat('a',2049)]],
    ];
    foreach($badArgs as [$name,$args]){
        $denied=$invoke($name,$args);
        dialogueMcpCheck('invalid or caller-selected source argument is refused before the reader '.$name,
            ($denied['error']['code']??null)===-32602&&count($calls)===$beforeCalls);
    }
    foreach([0,2,3,4]as $actor){
        $denied=$invoke('list_current_dialogues',[],$actor);
        dialogueMcpCheck('current active project administrator is required '.$actor,
            ($denied['error']['code']??null)===-32001&&count($calls)===$beforeCalls);
    }
    foreach([null,$legacy,str_repeat('9',32)]as $family){
        $denied=$service->handle(dialogueMcpRpc('list_current_dialogues'),1,$family,[$dialogueScope]);
        dialogueMcpCheck('missing foreign and caller-forged dialogue grants cannot reach the reader',
            ($denied['error']['code']??null)===-32001&&count($calls)===$beforeCalls);
    }
    $oversized=$service->handle(dialogueMcpRpc('list_current_dialogues',[],str_repeat('x',129)),1,$connection,[$dialogueScope]);
    dialogueMcpCheck('oversized direct RPC identifier is rejected without reflection or a source read',
        ($oversized['error']['code']??null)===-32600&&array_key_exists('id',$oversized)&&$oversized['id']===null
        &&count($calls)===$beforeCalls&&strlen(json_encode($oversized))<512);
    foreach(['list_pending_replies','get_reply_context','save_prepared_reply','capture_virtual_replies','customers/send']as $name){
        $denied=$invoke($name);
        dialogueMcpCheck('dialogue-only grant cannot prepare learn or send '.$name,
            ($denied['error']['code']??null)===-32001&&$ordinaryCalls===0&&count($calls)===$beforeCalls);
    }
    dialogueMcpCheck('successful reads and rejected calls do not write source jobs read markers or credentials',
        (int)$pdo->query('SELECT total_changes()')->fetchColumn()===$changes&&dialogueMcpCredentialRows($pdo)===$before
        &&$pdo->query('SELECT text FROM messages WHERE id=1')->fetchColumn()==='Synthetic stored customer text'
        &&(int)$pdo->query('SELECT last_read_id FROM manager_conversation_reads')->fetchColumn()===1
        &&$pdo->query('SELECT status FROM manager_prepared_replies')->fetchColumn()==='pending'
        &&$pdo->query('SELECT pending_body FROM manager_preparation_events')->fetchColumn()==='unchanged'
        &&(int)$pdo->query('SELECT is_working FROM managers WHERE id=1')->fetchColumn()===0);
    $pdo->prepare('UPDATE manager_preparation_oauth_grants SET revoked_at=? WHERE grant_id=?')->execute([$now,$legacy]);
    $revokedStepUp=$invoke('list_current_dialogues',[],1,$legacy,ManagerPreparationOAuth::SCOPES);
    dialogueMcpCheck('revoked old connection is denied instead of receiving dialogue step-up',
        ($revokedStepUp['error']['code']??null)===-32001&&dialogueMcpChallenge($revokedStepUp)===''
        &&count($calls)===$beforeCalls);
    $pdo->prepare('UPDATE manager_preparation_oauth_grants SET revoked_at=NULL WHERE grant_id=?')->execute([$legacy]);

    // Use actual audience-bound grants, not caller-provided scope stand-ins.
    foreach([ManagerPreparationOAuth::PROFILE_REPLIES,ManagerPreparationOAuth::PROFILE_HOTELS]as $profile){
        $profileOauth=new ManagerPreparationOAuth($pdo,$clock,$profile);
        $registered=$profileOauth->registerClient(['redirect_uris'=>[ManagerPreparationOAuth::REDIRECT_URI]],'synthetic-dialogue-'.$profile);
        [$profileToken,$profileContext]=dialogueMcpGrant($profileOauth,$registered['client_id'],$registered['scope'],$profile);
        $surface=new SeparatedMcpService($profile,$pdo,$ordinary,$clock);
        $listed=$surface->handle(['jsonrpc'=>'2.0','id'=>1,'method'=>'tools/list'],1,$profileContext['connection_id'],$profileContext['scopes']);
        dialogueMcpCheck('dedicated audience never advertises live-dialogue readers '.$profile,
            isset($listed['result']['tools'])&&array_intersect(array_column($listed['result']['tools'],'name'),DialogueReviewMcpAdapter::NAMES)===[]);
        foreach(DialogueReviewMcpAdapter::NAMES as $name){
            $denied=$surface->handle(dialogueMcpRpc($name,['dialogue_ref'=>'PRIVATE.synthetic.ref']),1,$profileContext['connection_id'],$profileContext['scopes']);
            dialogueMcpCheck('dedicated audience refuses live-dialogue dispatch and step-up '.$profile.'/'.$name,
                ($denied['error']['code']??null)===-32601&&!isset($denied['result'])
                &&$ordinaryCalls===0&&count($calls)===$beforeCalls);
        }
        $denied=$surface->handle(dialogueMcpRpc('list_current_dialogues'),1,$connection,[$dialogueScope]);
        dialogueMcpCheck('legacy dialogue grant cannot cross a dedicated audience '.$profile,
            ($denied['error']['code']??null)===-32001&&count($calls)===$beforeCalls);
        try{
            $profileOauth->registerClient(['redirect_uris'=>[ManagerPreparationOAuth::REDIRECT_URI],'scope'=>$dialogueScope],'synthetic-dialogue-rejected');
            throw new RuntimeException('FAIL dedicated issuer accepted dialogue scope');
        }catch(InvalidArgumentException $error){dialogueMcpCheck('dedicated issuer cannot register live access '.$profile,$error->getMessage()==='invalid_scope');}
    }

    $withdrawals=[
        ["UPDATE managers SET is_active=0 WHERE id=1","UPDATE managers SET is_active=1 WHERE id=1"],
        ["UPDATE managers SET role='manager' WHERE id=1","UPDATE managers SET role='admin' WHERE id=1"],
        ["DELETE FROM manager_projects WHERE manager_id=1 AND project_id=1","INSERT INTO manager_projects VALUES(1,1)"],
        ["UPDATE projects SET is_active=0 WHERE id=1","UPDATE projects SET is_active=1 WHERE id=1"],
    ];
    foreach($withdrawals as [$withdraw,$restore]){
        $hook=static function()use($pdo,$withdraw):void{$pdo->exec($withdraw);};
        $denied=$invoke('get_dialogue_review_context',['dialogue_ref'=>'synthetic.ref']);
        dialogueMcpCheck('authorization withdrawn during context reading withholds the complete result',
            ($denied['error']['code']??null)===-32001&&!isset($denied['result'])&&!str_contains(json_encode($denied),'PRIVATE'));
        $pdo->exec($restore);
    }
    foreach(['revoked_at','scopes']as $withdraw){
        $hook=static function()use($pdo,$connection,$now,$legacyScope,$withdraw):void{
            $pdo->prepare('UPDATE manager_preparation_oauth_grants SET '.$withdraw.'=? WHERE grant_id=?')
                ->execute([$withdraw==='revoked_at'?$now:$legacyScope,$connection]);
        };
        $denied=$invoke('get_dialogue_review_context',['dialogue_ref'=>'synthetic.ref']);
        dialogueMcpCheck('withdrawn connection or capability cannot disclose a completed context '.$withdraw,
            ($denied['error']['code']??null)===-32001&&!isset($denied['result'])&&!str_contains(json_encode($denied),'PRIVATE'));
        $pdo->prepare('UPDATE manager_preparation_oauth_grants SET revoked_at=NULL,scopes=? WHERE grant_id=?')->execute([$dialogueScope,$connection]);
    }
    $hook=static function():void{throw new RuntimeException('PRIVATE SQL and token details');};
    $failure=$invoke('list_current_dialogues');
    dialogueMcpCheck('unexpected reader errors never expose source or credential details',
        ($failure['error']['code']??null)===-32603&&!str_contains(json_encode($failure),'PRIVATE'));
    $bounded=['ok'=>true,'payload'=>''];
    $payloadBytes=65536-strlen(json_encode($bounded,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
    $bounded['payload']=str_repeat('"',intdiv($payloadBytes,2)).str_repeat('x',$payloadBytes%2);
    $override=$bounded;
    $boundedResponse=$service->handle(dialogueMcpRpc('list_current_dialogues',[],str_repeat('i',128)),1,$connection,[$dialogueScope]);
    dialogueMcpCheck('exact64KiB structured data and128-byte identifier remain within complete256KiB wire bound',
        strlen(json_encode($bounded,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR))===65536
        &&($boundedResponse['result']['structuredContent']??null)===$bounded
        &&json_decode($boundedResponse['result']['content'][0]['text'],true)===$bounded
        &&strlen(json_encode($boundedResponse,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR))<=262144);
    $oneByteOver=$bounded;$oneByteOver['payload'].='x';
    foreach([[],$oneByteOver,['ok'=>true,'payload'=>"\xff"]]as $invalid){
        $override=$invalid;$failure=$invoke('list_current_dialogues');
        dialogueMcpCheck('invalid oversized and non-UTF8 reader responses are wholly refused',
            ($failure['error']['code']??null)===-32603&&!isset($failure['result']));
    }
    $override=null;
    $beforeRefreshKey=$oauth->dialogueCursorKey($connection,1);$now+=60;
    $rotated=$oauth->exchange(['grant_type'=>'refresh_token','client_id'=>$client,'resource'=>ManagerPreparationOAuth::RESOURCE,
        'refresh_token'=>$tokens[$dialogueScope]['refresh_token']]);
    dialogueMcpCheck('ordinary token refresh retains exact rights and stales previous cursor key',
        $rotated['scope']===$dialogueScope&&$oauth->contextForBearer('Bearer '.$rotated['access_token'])['connection_id']===$connection
        &&!hash_equals($beforeRefreshKey,$oauth->dialogueCursorKey($connection,1)));
    // Exercise the production adapter/store factory with actual grants and native
    // source rows, rather than supplying a caller-controlled projection flag.
    $pdo->exec("DROP TABLE messages;
        CREATE TABLE customer_channels(id INTEGER PRIMARY KEY,customer_id INTEGER,project_key TEXT,channel TEXT,external_user_id TEXT,external_chat_id TEXT);
        CREATE TABLE conversations(id INTEGER PRIMARY KEY,customer_id INTEGER,customer_channel_id INTEGER,project_key TEXT,channel TEXT,external_chat_id TEXT,status TEXT,manager_id INTEGER,source_id INTEGER,is_test INTEGER,started_at TEXT,last_message_at TEXT,updated_at TEXT);
        CREATE TABLE messages(id INTEGER PRIMARY KEY,conversation_id INTEGER,direction TEXT,sender_type TEXT,channel TEXT,text TEXT,metadata_json TEXT,created_at TEXT);
        CREATE TABLE conversation_events(id INTEGER PRIMARY KEY,conversation_id INTEGER,event_type TEXT);
        INSERT INTO customer_channels VALUES(10,1010,'anytour','max','synthetic-source-user','synthetic-source-chat');
        INSERT INTO customer_channels VALUES(11,1011,'anytour','telegram','synthetic-new-user','synthetic-new-chat');
        INSERT INTO conversations VALUES(10,1010,10,'anytour','max','synthetic-source-chat','manager',1,1,0,'2026-11-04 09:00:00','2026-11-04 09:00:00','2026-11-04 09:00:00');
        INSERT INTO conversations VALUES(11,1011,11,'anytour','telegram','synthetic-new-chat','ai',NULL,1,0,'2026-11-04 10:00:00','2026-11-04 10:00:00','2026-11-04 10:00:00');");
    $sourceText='Варианты https://qui-quo.ru/AB12-CD34 и https://example.test/PRIVATE_SOURCE';
    $pdo->prepare('INSERT INTO messages VALUES(?,?,?,?,?,?,?,?)')
        ->execute([501,10,'outbound','manager','max',$sourceText,'{"type":"message"}','2026-11-04 09:00:00']);
    $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS,[DialogueSelectionGrantStatement::class,[$pdo]]);
    $pairScope=$dialogueScope.' '.ManagerPreparationOAuth::SELECTION_SCOPE;
    [, $pairContext]=dialogueMcpGrant($oauth,$client,$pairScope);
    [, $selectionContext]=dialogueMcpGrant($oauth,$client,ManagerPreparationOAuth::SELECTION_SCOPE);
    $native=new ManagerPreparationMcpService($pdo,clock:$clock);
    $nativeCall=static fn(ManagerPreparationMcpService $target,array $context,string $name,array $arguments=[]):array=>
        $target->handle(dialogueMcpRpc($name,$arguments),1,$context['connection_id'],$context['scopes']);
    $nativeInventory=$nativeCall($native,$pairContext,'list_current_dialogues');
    $ghostArgs=['cursor'=>$nativeInventory['result']['structuredContent']['quality_history']['lanes']['prepared']['ghost_usage']['start_cursor']];
    $ghostGrant=$contexts[$dialogueScope.' '.$qualityScope];
    $missingAudit=$nativeCall($native,$ghostGrant,'list_current_dialogues',$ghostArgs);
    dialogueMcpCheck('missing Ghost sources do not masquerade as zero usage',
        ($missingAudit['result']['structuredContent']['reason']??null)==='unavailable'
        &&!isset($missingAudit['result']['structuredContent']['counts']));
    $pdo->exec("ALTER TABLE messages ADD COLUMN sender_id TEXT;
        ALTER TABLE conversation_events ADD COLUMN actor_type TEXT;
        ALTER TABLE conversation_events ADD COLUMN actor_id TEXT;
        ALTER TABLE conversation_events ADD COLUMN payload_json TEXT;
        CREATE TABLE manager_ghost_audit_pairs(message_id INTEGER PRIMARY KEY,job_id TEXT UNIQUE,disposition TEXT,saved_at TEXT)");
    $ghostJob='a620d2af8afe'.str_repeat('a',52);
    $payload=json_encode(ConversationRecordClock::stamp(['job_id'=>$ghostJob],$now-1),JSON_THROW_ON_ERROR);
    $pdo->prepare("INSERT INTO conversation_events VALUES(501,10,'manager_ghost_shown','manager','1',?)")->execute([$payload]);
    $ghostChanges=(int)$pdo->query('SELECT total_changes()')->fetchColumn();
    $ghostCall=$nativeCall($native,$ghostGrant,'list_current_dialogues',$ghostArgs);
    $ghostResult=$ghostCall['result']['structuredContent']??[];
    dialogueMcpCheck('the real review adapter returns aggregate Ghost usage without private rows or writes',
        ($ghostResult['operation']??null)==='quality_history_ghost_usage'
        &&$ghostResult['counts']===['shown'=>1,'accepted'=>0,'sent_exact'=>0,'sent_edited'=>0]
        &&json_decode($ghostCall['result']['content'][0]['text'],true)===$ghostResult
        &&!str_contains(json_encode($ghostCall),$ghostJob)
        &&(int)$pdo->query('SELECT total_changes()')->fetchColumn()===$ghostChanges);
    $eventsDescriptor=$nativeInventory['result']['structuredContent']['quality_history']['lanes']['prepared']['ghost_events'];
    $eventsArgs=['cursor'=>$eventsDescriptor['start_cursor']];
    $eventsDenied=$nativeCall($native,$pairContext,'list_current_dialogues',$eventsArgs);
    dialogueMcpCheck('Ghost event totals require quality consent even for a current-dialogue reviewer',
        str_contains(dialogueMcpChallenge($eventsDenied),$qualityScope)&&!isset($eventsDenied['result']['structuredContent']['counts']));
    $missingEvents=$nativeCall($native,$ghostGrant,'list_current_dialogues',$eventsArgs);
    dialogueMcpCheck('an incomplete Ghost events schema is unavailable, never a zero',
        ($missingEvents['result']['structuredContent']['reason']??null)==='unavailable');
    $pdo->exec("ALTER TABLE manager_prepared_replies ADD COLUMN conversation_id INTEGER;
        ALTER TABLE manager_prepared_replies ADD COLUMN manager_id INTEGER;
        ALTER TABLE manager_prepared_replies ADD COLUMN project_key TEXT;
        ALTER TABLE manager_prepared_replies ADD COLUMN purpose TEXT;
        ALTER TABLE manager_prepared_replies ADD COLUMN proposal_json BLOB;
        ALTER TABLE manager_prepared_replies ADD COLUMN proposal_sha256 TEXT;
        ALTER TABLE manager_prepared_replies ADD COLUMN prepared_at TEXT;
        ALTER TABLE manager_prepared_replies ADD COLUMN ghost_id TEXT;
        ALTER TABLE manager_prepared_replies ADD COLUMN latest_message_id INTEGER;
        CREATE TABLE manager_ghost_trigger_latency(job_id TEXT PRIMARY KEY,incoming_message_id INTEGER,has_draft INTEGER,saved_ms INTEGER,
            ready_ms INTEGER,trigger_source TEXT,trigger_attempt_ms INTEGER,worker_enter_ms INTEGER,sol_request_ms INTEGER);
        CREATE TABLE manager_ghost_modes(job_id TEXT PRIMARY KEY,requested_tier TEXT,served_tier TEXT,result_kind TEXT,focus_cabinet TEXT)");
    $proposal=json_encode(['draft'=>'PRIVATE_DRAFT_CANARY','next_action'=>'clarify','should_draft'=>true],JSON_THROW_ON_ERROR);
    $insert=$pdo->prepare("INSERT INTO manager_prepared_replies VALUES(?,'ready',10,?,'anytour','background',CAST(? AS BLOB),?,?,?,NULL)");
    $insert->execute([$ghostJob,1,$proposal,hash('sha256',$proposal),gmdate('Y-m-d H:i:s',$now-10),null]);
    $ghostChanges=(int)$pdo->query('SELECT total_changes()')->fetchColumn();
    $eventsResponse=$nativeCall($native,$contexts[$qualityScope],'list_current_dialogues',$eventsArgs);
    $eventsResult=$eventsResponse['result']['structuredContent']??[];
    $wire=json_encode($eventsResponse,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    dialogueMcpCheck('quality-only admin can reach deduplicated Ghost events within both response byte limits',
        ($eventsResult['operation']??null)==='quality_history_ghost_events'&&$eventsResult['counts']['generated']===1
        &&$eventsResult['counts']['shown']===1&&$eventsResult['by_manager'][0]['manager_id']===1
        &&$eventsResult['by_requested_tier']['unknown']['shown']===1
        &&($eventsResult['by_requested_tier']['fast']['stages_seconds']['measured']??null)===0
        &&$eventsResult['by_cabinet']['manager3']['by_requested_tier']['default']['input_saved_to_first_shown_seconds']['measured']===0
        &&json_decode($eventsResponse['result']['content'][0]['text'],true)==$eventsResult
        &&strlen($wire)<=262144&&strlen(json_encode($eventsResult))<=DialogueReviewMcpAdapter::MAX_OUTPUT_BYTES
        &&!str_contains($wire,'PRIVATE_')&&!str_contains($wire,$ghostJob)
        &&(int)$pdo->query('SELECT total_changes()')->fetchColumn()===$ghostChanges);
    for($i=2;$i<=360;++$i){
        $testJob='a620d2af8afe'.substr(hash('sha256','fixture'.$i),12);
        $insert->execute([$testJob,$i,$proposal,hash('sha256',$proposal),gmdate('Y-m-d H:i:s',$now-10),null]);
    }
    $tooLarge=$nativeCall($native,$ghostGrant,'list_current_dialogues',$eventsArgs);
    dialogueMcpCheck('oversized Ghost events breakdowns fail closed without partial counts',
        ($tooLarge['result']['structuredContent']['reason']??null)==='response_limit'
        &&!isset($tooLarge['result']['structuredContent']['counts']));
    $args=['cursor'=>$eventsDescriptor['delivery_cursor']];
    $deniedDelivery=$nativeCall($native,$pairContext,'list_current_dialogues',$args);
    dialogueMcpCheck('private delivery stages require quality consent',
        str_contains(dialogueMcpChallenge($deniedDelivery),$qualityScope)&&!isset($deniedDelivery['result']['structuredContent']['by_cabinet']));
    $beforeDelivery=(int)$pdo->query('SELECT total_changes()')->fetchColumn();
    $result=$nativeCall($native,$contexts[$qualityScope],'list_current_dialogues',$args);
    $delivery=$result['result']['structuredContent']??[];
    $wire=json_encode($result,JSON_THROW_ON_ERROR);
    $effects=['database_writes','read_markers_changed','customer_sends','model_calls','external_fetches'];
    dialogueMcpCheck('bounded delivery summary survives a large manager cohort without leaking identities or writing',
        ($delivery['generated']??null)===360&&$delivery['generated_without_ui_evidence']===359
        &&$delivery['by_cabinet']['manager3']['visible']===0&&$delivery['by_cabinet']['manager2']['received']===0
        &&!array_filter($effects,static fn($k)=>($delivery[$k]??null)!==0)
        &&!str_contains($wire,'PRIVATE_')&&!str_contains($wire,$ghostJob)&&!str_contains($wire,'manager_id')
        &&(int)$pdo->query('SELECT total_changes()')->fetchColumn()===$beforeDelivery);
    $comparisonArgs=['cursor'=>'qh.prepared.ghost_comparisons.start'];
    $denied=$nativeCall($native,$pairContext,'list_current_dialogues',$comparisonArgs);
    dialogueMcpCheck('Ghost comparisons require quality consent before any source read',
        str_contains(dialogueMcpChallenge($denied),$qualityScope)&&!isset($denied['result']['structuredContent']['records']));
    $pdo->exec("ALTER TABLE manager_prepared_replies ADD COLUMN context_revision TEXT;
        ALTER TABLE manager_prepared_replies ADD COLUMN instruction_revision TEXT;
        UPDATE messages SET sender_id='1' WHERE id=501");
    $pdo->prepare('UPDATE manager_prepared_replies SET prepared_at=? WHERE job_id=?')
        ->execute([gmdate('Y-m-d H:i:s',$now-20),$ghostJob]);
    $version=ManagerPreparedReplyService::ghostId($ghostJob,hash('sha256',$proposal));
    foreach(['shown'=>[],'sent_diff'=>['result'=>'replaced','accepted'=>false,'message_id'=>501]] as $kind=>$fields){
        $receipt=ConversationRecordClock::stamp($fields+['job_id'=>$ghostJob,'cabinet'=>'manager2','ghost_id'=>$version],$now-1);
        $pdo->prepare("INSERT INTO conversation_events VALUES(?,10,?,'manager','1',?)")
            ->execute([$kind==='shown'?502:503,'manager_ghost_'.$kind,json_encode($receipt,JSON_THROW_ON_ERROR)]);
    }
    $beforeComparisons=(int)$pdo->query('SELECT total_changes()')->fetchColumn();
    $response=$nativeCall($native,$contexts[$qualityScope],'list_current_dialogues',$comparisonArgs);
    $comparison=$response['result']['structuredContent']??[];
    $link=$comparison['records'][0]['ghost_comparison']??[];
    dialogueMcpCheck('quality-only comparison exposes a retained native link without new text or sender identity',
        ($link['message_id']??null)==='501'&&$link['result']==='replaced'&&$comparison['has_more']
        &&$comparison['returned']===1&&$comparison['examined_records']===25
        &&json_decode($response['result']['content'][0]['text'],true)===$comparison
        &&!preg_match('/PRIVATE_|manager_id|sender_id|actor_id|ghost_id/',json_encode($response,JSON_THROW_ON_ERROR))
        &&(int)$pdo->query('SELECT total_changes()')->fetchColumn()===$beforeComparisons);
    $sourceRef=$nativeInventory['result']['structuredContent']['dialogues'][0]['dialogue_ref']??null;
    dialogueMcpCheck('actual dual grant reaches a canonical current source reference',is_string($sourceRef));
    DialogueSelectionGrantStatement::$payloadRead=false;
    $nativePacket=$nativeCall($native,$pairContext,'get_dialogue_review_context',['dialogue_ref'=>$sourceRef]);
    $nativeRow=$nativePacket['result']['structuredContent']['messages'][0]??[];
    $nativeSources=$nativeRow['selection_sources']['references']??[];
    dialogueMcpCheck('actual dual OAuth grant and production factory expose only the canonical public source',
        DialogueSelectionGrantStatement::$payloadRead&&count($nativeSources)===1
        &&$nativeSources[0]['url']==='https://qui-quo.ru/AB12-CD34'
        &&$nativeSources[0]['message_id']==='501'&&$nativeSources[0]['source_ref']==='message:501'
        &&$nativeSources[0]['message_revision']===$nativeRow['revision']
        &&!str_contains($nativeRow['text'],'https://')&&!str_contains(json_encode($nativePacket),'PRIVATE_SOURCE'));
    $dialogueContext=$oauth->contextForBearer('Bearer '.$rotated['access_token']);
    $ordinaryInventory=$nativeCall($native,$dialogueContext,'list_current_dialogues');
    $newestStart=$ordinaryInventory['result']['structuredContent']['newest_open']['start_cursor']??null;
    dialogueMcpCheck('real dialogue-only inventory supplies newest start without historical consent',
        is_string($newestStart)&&!DialogueReviewMcpAdapter::isHistory(['cursor'=>$newestStart])
        &&$ordinaryInventory['result']['structuredContent']['newest_open']['order']==='conversation_id_desc'
        &&$ordinaryInventory['result']['structuredContent']['newest_open']['latest_activity_inventory']===false
        &&$ordinaryInventory['result']['structuredContent']['newest_open']['all_today_coverage']===false);
    $newestChanges=(int)$pdo->query('SELECT total_changes()')->fetchColumn();
    $newestCredentials=dialogueMcpCredentialRows($pdo);
    $newestPacket=$nativeCall($native,$dialogueContext,'list_current_dialogues',['cursor'=>$newestStart,'limit'=>1]);
    $newestData=$newestPacket['result']['structuredContent']??[];
    $newestTail=$nativeCall($native,$dialogueContext,'list_current_dialogues',['cursor'=>$newestData['next_cursor'],'limit'=>1]);
    $newestTailData=$newestTail['result']['structuredContent']??[];
    dialogueMcpCheck('actual adapter returns descending pages and ordinary scoped references',
        array_column($newestData['dialogues'],'dialogue_id')===['11']&&$newestData['has_more']
        &&array_column($newestTailData['dialogues'],'dialogue_id')===['10']&&!$newestTailData['has_more']
        &&$newestTailData['next_cursor']===null&&$newestData['coverage']['order']==='conversation_id_desc'
        &&json_decode($newestPacket['result']['content'][0]['text'],true)===$newestData);
    $newestContext=$nativeCall($native,$dialogueContext,'get_dialogue_review_context',[
        'dialogue_ref'=>$newestData['dialogues'][0]['dialogue_ref']]);
    dialogueMcpCheck('newest native reference reads its empty stored dialogue without writes',
        ($newestContext['result']['structuredContent']['ok']??false)===true
        &&$newestContext['result']['structuredContent']['messages']===[]
        &&(int)$pdo->query('SELECT total_changes()')->fetchColumn()===$newestChanges
        &&dialogueMcpCredentialRows($pdo)===$newestCredentials);
    foreach([$contexts[$legacyScope],$contexts[$qualityScope]]as$withoutDialogue){
        $denied=$nativeCall($native,$withoutDialogue,'list_current_dialogues',['cursor'=>$newestStart]);
        dialogueMcpCheck('newest cursor requires dialogue consent and is never a history lane',
            str_contains(dialogueMcpChallenge($denied),'error="insufficient_scope"')
            &&str_contains(dialogueMcpChallenge($denied),$dialogueScope)
            &&!isset($denied['result']['structuredContent']['dialogues']));
    }
    foreach([$pairContext,$dialogueContext]as$cursorContext){
        $cursor=$cursorContext===$pairContext?$newestStart:substr($newestStart,0,-1).(str_ends_with($newestStart,'0')?'1':'0');
        $denied=$nativeCall($native,$cursorContext,'list_current_dialogues',['cursor'=>$cursor]);
        dialogueMcpCheck('newest native cursor rejects another connection and signature tampering',
            ($denied['result']['structuredContent']['reason']??null)==='stale_cursor'
            &&($denied['result']['structuredContent']['recovery']??null)==='restart_inventory'
            &&!isset($denied['result']['structuredContent']['dialogues']));
    }
    $pdo->prepare('UPDATE manager_preparation_oauth_grants SET revoked_at=? WHERE grant_id=?')->execute([$now,$dialogueContext['connection_id']]);
    $newestRevoked=$nativeCall($native,$dialogueContext,'list_current_dialogues',['cursor'=>$newestStart]);
    dialogueMcpCheck('newest native cursor is unusable after real grant revocation',
        ($newestRevoked['error']['code']??null)===-32001&&!isset($newestRevoked['result']));
    $pdo->prepare('UPDATE manager_preparation_oauth_grants SET revoked_at=NULL WHERE grant_id=?')->execute([$dialogueContext['connection_id']]);
    $ordinaryRef=$ordinaryInventory['result']['structuredContent']['dialogues'][0]['dialogue_ref'];
    $ordinaryPacket=$nativeCall($native,$dialogueContext,'get_dialogue_review_context',['dialogue_ref'=>$ordinaryRef]);
    dialogueMcpCheck('real dialogue-only grant keeps the previous fully redacted transcript',
        ($ordinaryPacket['result']['structuredContent']['ok']??false)===true
        &&!isset($ordinaryPacket['result']['structuredContent']['messages'][0]['selection_sources'])
        &&!str_contains(json_encode($ordinaryPacket),'qui-quo.ru'));
    $forgedContext=$dialogueContext;$forgedContext['scopes']=[$dialogueScope,ManagerPreparationOAuth::SELECTION_SCOPE];
    DialogueSelectionGrantStatement::$payloadRead=false;
    $forgedGrant=$nativeCall($native,$forgedContext,'get_dialogue_review_context',['dialogue_ref'=>$ordinaryRef]);
    dialogueMcpCheck('claimed paired flags without an actual stored grant cannot read a source row',
        ($forgedGrant['error']['code']??null)===-32001&&!DialogueSelectionGrantStatement::$payloadRead
        &&!str_contains(json_encode($forgedGrant),'qui-quo.ru'));
    foreach([$contexts[$legacyScope],$selectionContext]as$withoutDialogue){
        $denied=$nativeCall($native,$withoutDialogue,'get_dialogue_review_context',['dialogue_ref'=>$sourceRef]);
        dialogueMcpCheck('real grant without dialogue read cannot reveal a selection reference',
            (($denied['error']['code']??null)===-32001||($denied['result']['isError']??false)===true)
            &&!str_contains(json_encode($denied),'qui-quo.ru'));
    }
    $foreignReference=$nativeCall($native,$dialogueContext,'get_dialogue_review_context',['dialogue_ref'=>$sourceRef]);
    dialogueMcpCheck('public source reference cannot cross the consented connection cursor family',
        ($foreignReference['result']['isError']??false)===true&&!str_contains(json_encode($foreignReference),'qui-quo.ru'));
    DialogueSelectionGrantStatement::$payloadRead=false;
    $forgedOption=$nativeCall($native,$pairContext,'get_dialogue_review_context',
        ['dialogue_ref'=>$sourceRef,'include_selection_sources'=>true]);
    dialogueMcpCheck('model cannot select the extra capability or alter the unchanged tool input',
        ($forgedOption['error']['code']??null)===-32602&&!DialogueSelectionGrantStatement::$payloadRead);
    $pairFamily=$pairContext['connection_id'];
    $sourceWithdrawals=[
        ['selection_scope',static function()use($pdo,$pairFamily,$dialogueScope):void{
            $pdo->prepare('UPDATE manager_preparation_oauth_grants SET scopes=? WHERE grant_id=?')->execute([$dialogueScope,$pairFamily]);
        },static function()use($pdo,$pairFamily,$pairScope):void{
            $pdo->prepare('UPDATE manager_preparation_oauth_grants SET scopes=? WHERE grant_id=?')->execute([$pairScope,$pairFamily]);
        }],
        ['connection',static function()use($pdo,$pairFamily,$now):void{
            $pdo->prepare('UPDATE manager_preparation_oauth_grants SET revoked_at=? WHERE grant_id=?')->execute([$now,$pairFamily]);
        },static function()use($pdo,$pairFamily):void{
            $pdo->prepare('UPDATE manager_preparation_oauth_grants SET revoked_at=NULL WHERE grant_id=?')->execute([$pairFamily]);
        }],
        ['administrator',static function()use($pdo):void{$pdo->exec('UPDATE managers SET is_active=0 WHERE id=1');},
            static function()use($pdo):void{$pdo->exec('UPDATE managers SET is_active=1 WHERE id=1');}],
        ['project',static function()use($pdo):void{$pdo->exec('UPDATE projects SET is_active=0 WHERE id=1');},
            static function()use($pdo):void{$pdo->exec('UPDATE projects SET is_active=1 WHERE id=1');}],
        ['membership',static function()use($pdo):void{$pdo->exec('DELETE FROM manager_projects WHERE manager_id=1 AND project_id=1');},
            static function()use($pdo):void{$pdo->exec('INSERT INTO manager_projects VALUES(1,1)');}],
        ['conversation',static function()use($pdo):void{$pdo->exec('UPDATE customer_channels SET customer_id=9999 WHERE id=10');},
            static function()use($pdo):void{$pdo->exec('UPDATE customer_channels SET customer_id=1010 WHERE id=10');}],
    ];
    foreach($sourceWithdrawals as[$label,$withdraw,$restore]){
        DialogueSelectionGrantStatement::$payloadRead=false;$withdrawn=false;
        DialogueSelectionGrantStatement::$withdrawAfterSnapshot=static function()use($withdraw,&$withdrawn):void{
            $withdraw();$withdrawn=true;
        };
        $denied=$nativeCall($native,$pairContext,'get_dialogue_review_context',['dialogue_ref'=>$sourceRef]);
        dialogueMcpCheck('late real authorization loss suppresses the entire source projection '.$label,
            $withdrawn&&DialogueSelectionGrantStatement::$payloadRead
            &&(($denied['error']['code']??null)===-32001||($denied['result']['isError']??false)===true)
            &&!str_contains(json_encode($denied),'qui-quo.ru')&&!$pdo->inTransaction());
        DialogueSelectionGrantStatement::$withdrawAfterSnapshot=null;
        $restore();
    }
    $nativeChanges=(int)$pdo->query('SELECT total_changes()')->fetchColumn();
    $nativeCall($native,$pairContext,'get_dialogue_review_context',['dialogue_ref'=>$sourceRef]);
    dialogueMcpCheck('canonical paired-scope source read changes no source draft event or read marker rows',
        (int)$pdo->query('SELECT total_changes()')->fetchColumn()===$nativeChanges);
    // Exercise the fixed Business entry through the real grant boundary and reader.
    // The shared disposable fixture supplies only synthetic metadata and visits.
    require_once __DIR__.'/telegram_business_identity_summary_fixture.php';
    telegramBusinessIdentityAssertions($pdo,static function(array $f)use($pdo,$oauth,$client,$qualityScope,$archiveScope,$forecastScope,$clock,&$now):void{
        $now=$f['now'];
        $pdo->exec('ALTER TABLE projects ADD COLUMN display_name TEXT');
        $pdo->prepare('UPDATE projects SET display_name=? WHERE project_key=?')->execute(['Synthetic dialogue review','anytour']);
        $f['message']((int)DialogueReviewMcpAdapter::BUSINESS_IDENTITY_FENCE);$f['visit'](1);
        $rights=$qualityScope.' '.$archiveScope.' '.$forecastScope;
        [, $ctx]=dialogueMcpGrant($oauth,$client,$rights);
        $entry=new ManagerPreparationMcpService($pdo,clock:$clock);
        $call=static fn(string $cursor=DialogueReviewMcpAdapter::BUSINESS_IDENTITY_CURSOR):array=>$entry->handle(dialogueMcpRpc('list_current_dialogues',
            ['cursor'=>$cursor]),1,$ctx['connection_id'],$ctx['scopes']);
        $before=(int)$pdo->query('SELECT total_changes()')->fetchColumn();
        $packet=$call();$data=$packet['result']['structuredContent']??[];
        if(($data['operation']??null)!=='business_identity_summary')throw new RuntimeException('Business MCP fixture result '.json_encode([
            'error'=>$packet['error']??null,'status'=>$data['status']??null,'reason'=>$data['reason']??null]));
        if(($data['counts']['verified_inbound_records']??null)!==1||($data['identities']['events']['same_observation_pair']??null)!==1)
            throw new RuntimeException('Business MCP fixture counts '.json_encode(['counts'=>$data['counts']??null,'metrics'=>$data['identities']['events']??null]));
        dialogueMcpCheck('real triple grant executes finite Business reader and both anonymous MCP representations',
            ($data['operation']??null)==='business_identity_summary'
            &&($data['counts']['verified_inbound_records']??null)===1
            &&($data['identities']['events']['same_observation_pair']??null)===1
            &&json_encode(json_decode($packet['result']['content'][0]['text'],true))===json_encode($data)
            &&(int)$pdo->query('SELECT total_changes()')->fetchColumn()===$before
            &&!str_contains(json_encode($packet),$f['peer'])&&!str_contains(json_encode($packet),$f['client_id']));
        $windows=['weekly'=>[DialogueReviewMcpAdapter::BUSINESS_WEEK_CURSOR,DialogueReviewMcpAdapter::BUSINESS_WEEK_FROM],
            'monthly'=>[DialogueReviewMcpAdapter::BUSINESS_MONTH_CURSOR,DialogueReviewMcpAdapter::BUSINESS_MONTH_FROM]];
        $windowResults=[];
        foreach($windows as$label=>[$prefix,$from]){
            $packet=$call($prefix);$window=$packet['result']['structuredContent']??[];
            if(($window['operation']??null)!=='business_identity_window_summary')throw new RuntimeException($label.' fixture response '.json_encode([
                'error'=>$packet['error']??null,'reason'=>$window['reason']??null,'operation'=>$window['operation']??null]));
            $windowResults[$label]=$window;
            dialogueMcpCheck('actual '.$label.' MCP read uses the complete bounded date cohort and private wire representation',
                ($window['operation']??null)==='business_identity_window_summary'
                &&($window['period']['from_unix']??null)===$from
                &&($window['period']['until_unix']??null)===DialogueReviewMcpAdapter::BUSINESS_IDENTITY_CUTOFF
                &&($window['counts']['verified_inbound_records']??null)===1
                &&($window['selection']['complete']??null)===true&&($window['partition']['peer_suffix']??null)===null
                &&strlen($window['scope_fingerprint']??'')===64&&!isset($window['continuation'])
                &&($packet['result']['isError']??null)===false
                &&json_encode(json_decode($packet['result']['content'][0]['text'],true))===json_encode($window)
                &&(int)$pdo->query('SELECT total_changes()')->fetchColumn()===$before
                &&!str_contains(json_encode($packet),$f['peer'])&&!str_contains(json_encode($packet),$f['client_id']));
            foreach(['1'=>1,'01'=>1,'2'=>0]as$suffix=>$expected){
                $part=$call($prefix.'.p'.$suffix)['result']['structuredContent']??[];
                dialogueMcpCheck('actual '.$label.' child selection preserves scope period and its disjoint peer group',
                    ($part['counts']['verified_inbound_records']??null)===$expected
                    &&($part['partition']['peer_suffix']??null)===(string)$suffix
                    &&($part['period']['from_unix']??null)===$from
                    &&($part['period']['until_unix']??null)===DialogueReviewMcpAdapter::BUSINESS_IDENTITY_CUTOFF
                    &&($part['scope_fingerprint']??null)===$window['scope_fingerprint']&&!isset($part['continuation']));
            }
            foreach(['.p','.p001','.p-1','.p1x']as$bad){
                $denied=$call($prefix.$bad);
                dialogueMcpCheck('malformed partition cursor cannot execute or widen the '.$label.' reader',
                    !isset($denied['result']['structuredContent']['identities'])
                    &&($denied['result']['structuredContent']['operation']??null)!=='business_identity_window_summary');
            }
        }
        foreach([$qualityScope,$archiveScope,$forecastScope]as$missingScope){
            $pairedRights=implode(' ',array_values(array_diff($ctx['scopes'],[$missingScope])));
            [, $pairedContext]=dialogueMcpGrant($oauth,$client,$pairedRights);
            $credentialBefore=dialogueMcpCredentialRows($pdo);
            $sourceReads=count(array_filter(TelegramBusinessIdentityTraceStatement::$queries,static fn(string $sql):bool=>str_contains($sql,'AS selected_created_at')));
            $denied=$entry->handle(dialogueMcpRpc('list_current_dialogues',['cursor'=>DialogueReviewMcpAdapter::BUSINESS_MONTH_CURSOR]),
                1,$pairedContext['connection_id'],$pairedContext['scopes']);
            dialogueMcpCheck('monthly data stays unread when one actual independently granted right is missing '.$missingScope,
                str_contains(dialogueMcpChallenge($denied),'scope="archive:read forecasts:read quality:read"')
                &&!isset($denied['result']['structuredContent']['identities'])
                &&count(array_filter(TelegramBusinessIdentityTraceStatement::$queries,static fn(string $sql):bool=>str_contains($sql,'AS selected_created_at')))===$sourceReads
                &&dialogueMcpCredentialRows($pdo)===$credentialBefore);
        }
        // Dispatch must bind real stored creation clocks to thirty days, not reuse the seven-day from value.
        $monthFrom=1793099100;$weekFrom=1795086300;$cutoff=1795691100;
        $f['message'](1,['created_at'=>$monthFrom,'version_at'=>$monthFrom]);
        $f['message'](2,['created_at'=>$monthFrom-1,'version_at'=>$cutoff-1]);
        $f['message'](3,['created_at'=>$weekFrom-1,'version_at'=>$weekFrom-1]);
        $f['message'](4,['created_at'=>$cutoff,'version_at'=>$cutoff]);
        $f['message'](5,['created_at'=>$cutoff+1,'version_at'=>$cutoff+1]);
        $f['message'](6,['created_at'=>null]);
        $f['message'](7,['created_at'=>$monthFrom+1,'version_at'=>$cutoff+1]);
        $f['visit'](2,['visit_at_unix'=>$monthFrom-300,'observed_at_unix'=>$monthFrom-299,'received_at_unix'=>$monthFrom-298]);
        $boundaryBefore=(int)$pdo->query('SELECT total_changes()')->fetchColumn();
        $month=$call(DialogueReviewMcpAdapter::BUSINESS_MONTH_CURSOR)['result']['structuredContent']??[];
        $monthLeaf=$call(DialogueReviewMcpAdapter::BUSINESS_MONTH_CURSOR.'.p01')['result']['structuredContent']??[];
        $week=$call(DialogueReviewMcpAdapter::BUSINESS_WEEK_CURSOR)['result']['structuredContent']??[];
        $fixed=$call()['result']['structuredContent']??[];
        dialogueMcpCheck('monthly MCP includes its exact start and cutoff plus older month records while excluding outside creation clocks',
            ($month['counts']['verified_inbound_records']??null)===4&&($month['counts']['selected_records']??null)===6
            &&($month['period']['dated_candidate_records']??null)===5&&($month['period']['from_unix']??null)===$monthFrom
            &&($month['period']['until_unix']??null)===$cutoff&&($month['period']['bounds']??null)==='inclusive');
        dialogueMcpCheck('monthly MCP preserves unknown membership later-edit exclusion and the twenty-one-day identity diagnostic',
            ($month['counts']['excluded_metadata_records']??null)===1&&($month['counts']['cutoff_advanced_records']??null)===1
            &&($month['period']['unknown_created_at_records']??null)===1
            &&($month['period']['unknown_clock_scope']??null)==='retained_business_records_in_partition_not_proven_in_period'
            &&($month['identities']['events']['verified_prior_match']??null)===4
            &&($month['identities']['window_days']??null)===21&&($month['distinct']['telegram_peers']??null)===1);
        dialogueMcpCheck('monthly child uses the monthly boundary and leaves the old weekly and fixed cohorts intact',
            ($monthLeaf['counts']??null)===($month['counts']??null)&&($monthLeaf['period']??null)===($month['period']??null)
            &&($monthLeaf['scope_fingerprint']??null)===($month['scope_fingerprint']??null)
            &&($week['counts']['verified_inbound_records']??null)===2&&($week['period']['from_unix']??null)===$weekFrom
            &&($fixed['counts']['verified_inbound_records']??null)===5&&($fixed['selection']['limit']??null)===25
            &&($fixed['operation']??null)==='business_identity_summary'&&!isset($fixed['period'])
            &&(int)$pdo->query('SELECT total_changes()')->fetchColumn()===$boundaryBefore);
        $f['run']('DELETE FROM telegram_dialogue_messages WHERE id<?',[(int)DialogueReviewMcpAdapter::BUSINESS_IDENTITY_FENCE]);
        $f['run']('DELETE FROM advertising_visit_observations WHERE source_cursor=?',['2']);
        foreach([DialogueReviewMcpAdapter::BUSINESS_IDENTITY_CURSOR,DialogueReviewMcpAdapter::BUSINESS_WEEK_CURSOR,
            DialogueReviewMcpAdapter::BUSINESS_WEEK_CURSOR.'.p01',DialogueReviewMcpAdapter::BUSINESS_MONTH_CURSOR,
            DialogueReviewMcpAdapter::BUSINESS_MONTH_CURSOR.'.p01']as$cursor)
        foreach([$qualityScope,$archiveScope,$forecastScope]as$withdrawnScope){
            $sawSnapshot=false;$revoked=false;
            TelegramBusinessIdentityTraceStatement::$duringExecute=static function(string $sql)use($pdo,$ctx,$withdrawnScope,&$sawSnapshot,&$revoked):void{
                if($pdo->inTransaction()&&str_contains($sql,'advertising_visit_observations'))$sawSnapshot=true;
                if($sawSnapshot&&!$pdo->inTransaction()&&!$revoked){
                    $revoked=true;
                    $pdo->prepare('UPDATE manager_preparation_oauth_grants SET scopes=? WHERE grant_id=?')
                        ->execute([implode(' ',array_values(array_diff($ctx['scopes'],[$withdrawnScope]))),$ctx['connection_id']]);
                }
            };
            $denied=$call($cursor);TelegramBusinessIdentityTraceStatement::$duringExecute=null;
            dialogueMcpCheck('Business aggregate suppressed after actual grant withdrawal '.$withdrawnScope,
                $sawSnapshot&&$revoked&&($denied['error']['code']??null)===-32001
                &&!isset($denied['result'])&&!str_contains(json_encode($denied),'same_observation_pair')&&!$pdo->inTransaction());
            $pdo->prepare('UPDATE manager_preparation_oauth_grants SET scopes=? WHERE grant_id=?')
                ->execute([implode(' ',$ctx['scopes']),$ctx['connection_id']]);
        }
        // A whole-window source overflow returns only a finite manifest, never a partial count.
        for($i=1;$i<=500;$i++)$f['message']($i);
        $before=(int)$pdo->query('SELECT total_changes()')->fetchColumn();
        foreach($windows as$label=>[$prefix,$from]){
            $window=$windowResults[$label];$packet=$call($prefix);$overflow=$packet['result']['structuredContent']??[];
            $children=$overflow['continuation']['child_cursors']??[];
            dialogueMcpCheck($label.' overflow returns ten disjoint child cursors without partial identity totals',
                ($overflow['ok']??null)===false&&($overflow['reason']??null)==='source_limit'
                &&($packet['result']['isError']??null)===true
                &&($overflow['selection']['fence']??null)===$window['selection']['fence']
                &&($overflow['selection']['complete']??null)===false
                &&($overflow['period']['from_unix']??null)===$from
                &&($overflow['period']['until_unix']??null)===$window['period']['until_unix']
                &&($overflow['partition']['basis']??null)===$window['partition']['basis']
                &&$children===array_map(static fn(int $digit):string=>$prefix.'.p'.$digit,range(0,9))
                &&($overflow['continuation']['max_total_calls']??null)===111
                &&($overflow['continuation']['max_leaf_partitions']??null)===100
                &&!isset($overflow['counts'])&&!isset($overflow['identities'])
                &&json_encode(json_decode($packet['result']['content'][0]['text'],true))===json_encode($overflow)
                &&(int)$pdo->query('SELECT total_changes()')->fetchColumn()===$before);
            $overflowChild=$call($children[1])['result']['structuredContent']??[];
            $leaves=$overflowChild['continuation']['child_cursors']??[];
            dialogueMcpCheck($label.' suffix refinement prepends a digit and keeps its exact period and prefix',
                $leaves===array_map(static fn(int $digit):string=>$prefix.'.p'.$digit.'1',range(0,9))
                &&($overflowChild['period']['from_unix']??null)===$from
                &&($overflowChild['continuation']['parent_suffix']??null)==='1');
            $failedLeaf=$call($leaves[0])['result']['structuredContent']??[];
            dialogueMcpCheck($label.' irreducible overflow terminates with explicitly unknown coverage',
                ($failedLeaf['ok']??null)===false&&($failedLeaf['continuation']['child_cursors']??null)===[]
                &&($failedLeaf['period']['from_unix']??null)===$from
                &&($failedLeaf['partition']['peer_suffix']??null)==='01'
                &&($failedLeaf['continuation']['recovery']??null)==='terminal_partition_unavailable'
                &&($failedLeaf['continuation']['complete_retained_window']??null)===false
                &&!isset($failedLeaf['counts'])&&!isset($failedLeaf['identities']));
        }
        foreach($windows as$label=>[$prefix,$from])foreach([$qualityScope,$archiveScope,$forecastScope]as$withdrawnScope){
            $sawWindow=false;$revoked=false;
            TelegramBusinessIdentityTraceStatement::$duringExecute=static function(string $sql)use($pdo,$ctx,$withdrawnScope,&$sawWindow,&$revoked):void{
                if($pdo->inTransaction()&&str_contains($sql,'AS selected_created_at'))$sawWindow=true;
                if($sawWindow&&!$pdo->inTransaction()&&!$revoked){
                    $revoked=true;$pdo->prepare('UPDATE manager_preparation_oauth_grants SET scopes=? WHERE grant_id=?')
                        ->execute([implode(' ',array_values(array_diff($ctx['scopes'],[$withdrawnScope]))),$ctx['connection_id']]);
                }
            };
            $denied=$call($prefix);TelegramBusinessIdentityTraceStatement::$duringExecute=null;
            dialogueMcpCheck($label.' partition manifest rechecks each real grant after the failed snapshot '.$withdrawnScope,
                $sawWindow&&$revoked&&($denied['error']['code']??null)===-32001&&!isset($denied['result'])&&!$pdo->inTransaction());
            $pdo->prepare('UPDATE manager_preparation_oauth_grants SET scopes=? WHERE grant_id=?')->execute([implode(' ',$ctx['scopes']),$ctx['connection_id']]);
        }
        foreach($windows as$label=>[$prefix,$from]){
            TelegramBusinessIdentityTraceStatement::$duringExecute=static function(string $sql):void{
                if(str_contains($sql,'AS selected_created_at'))throw new ArchiveResearchReadException('time_limit');
            };
            $timedOut=$call($prefix)['result']['structuredContent']??[];
            TelegramBusinessIdentityTraceStatement::$duringExecute=null;
            dialogueMcpCheck($label.' time limit never expands into more window requests',
                ($timedOut['reason']??null)==='time_limit'&&!isset($timedOut['continuation'])&&!$pdo->inTransaction());
        }
        for($i=0;$i<99;$i++){
            $account='6100000'.str_pad((string)$i,5,'0',STR_PAD_LEFT);$bot='ExtraFixture'.$i;$connection='extra-fixture-'.$i;
            $f['run']('INSERT INTO telegram_archive_accounts VALUES(?,?,?,?,1,1,NULL)',['anytour',$bot,$account,$connection]);
            $f['run']('INSERT INTO telegram_dialogue_connections VALUES(?,?,?,?,1)',['anytour',$bot,$connection,$account]);
        }
        foreach($windows as$label=>[$prefix,$from]){
            $global=$call($prefix)['result']['structuredContent']??[];
            dialogueMcpCheck($label.' global permission overflow has no ineffective partition fallback',
                ($global['reason']??null)==='source_limit'&&!isset($global['continuation'])&&!isset($global['counts']));
        }
    });
    echo 'Dialogue review MCP regression: '.$passed." checks passed\n";
}catch(Throwable $error){fwrite(STDERR,$error->getMessage()."\n");exit(1);}
