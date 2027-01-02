<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root=dirname(__DIR__);
require_once $root.'/services/Manager3WorkspaceAssets.php';
$tmp=sys_get_temp_dir().'/manager3-preview-'.bin2hex(random_bytes(6));
$app=$tmp.'/app';$private=$tmp.'/max-search-bot-private-logs';
$legacyList=$private.'/manager3-preview-allowlist.json';
$server=null;$pipes=[];$passed=0;
function m3check(bool $ok,string $label):void {
    global $passed;
    if(!$ok)throw new RuntimeException('FAIL '.$label);
    ++$passed;echo "PASS $label\n";
}
function m3clean(string $path):void{
    if(is_link($path)||is_file($path)){unlink($path);return;}
    if(!is_dir($path))return;
    foreach(scandir($path) as $name)if($name!=='.'&&$name!=='..')m3clean($path.'/'.$name);
    rmdir($path);
}
try{
    mkdir($tmp,0700);mkdir($app,0700);mkdir($private,0700);mkdir($tmp.'/sessions',0700);
    $paths=['manager/index.php','manager/manager3-preview.php','manager/lib/ManagerHttp.php','services/ManagerRequestContext.php','services/Manager3PreviewAccess.php','services/Manager3WorkspaceAssets.php','manager3/index.php','manager3/workspace.php','manager3/assets/manager3.css','manager3/assets/manager3.js','manager3/assets/release.php'];
    foreach (['reader','session','inbox','transport','start'] as $module) $paths[]='manager3/manager3-'.$module.'.mjs';
    $paths[]='manager3/manager3-inbox.css';
    foreach($paths as $path){
        $dest=$app.'/'.$path;
        if(!is_dir(dirname($dest)))mkdir(dirname($dest),0700,true);
        if(!copy($root.'/'.$path,$dest))throw new RuntimeException('fixture_copy_failed');
    }
    file_put_contents($app.'/config.php',"<?php\n");
    // Observe the real session boundary in the isolated copy, before resolving CSS and JS.
    file_put_contents($app.'/services/Manager3WorkspaceAssets.php', <<<'PHP'

if (($_SERVER['SCRIPT_NAME'] ?? '') === '/manager/manager3-preview.php') {
    header('X-Fixture-Session: '.(session_status() === PHP_SESSION_NONE ? 'released' : 'held'));
}
PHP, FILE_APPEND);
    $released=static fn(array $r):bool=>in_array('X-Fixture-Session: released',$r['headers'],true);
    // Account rows can change between requests while the same session stays open.
    $admin=['id'=>7,'login'=>'admin-one','is_active'=>1,'role'=>'admin','is_working'=>false,
        'display_name'=>'PRIVATE_FIXTURE_IDENTITY','projects'=>[['project_key'=>'other'],['project_key'=>'anytour']]];
    $accounts=static function(?array $current)use($tmp,$admin):void{
        file_put_contents($tmp.'/accounts.json',json_encode([
            7=>$current,
            8=>array_replace($admin,['id'=>'8','login'=>'second-admin']),
            9=>array_replace($admin,['id'=>9,'login'=>'Manager','role'=>'manager']),
        ],JSON_THROW_ON_ERROR));
    };
    $accounts($admin);
    file_put_contents($app.'/services/ManagerAuthService.php', <<<'PHP'
<?php
final class ManagerAuthService {
    public static function byId(int $id):?array {
        if(session_status()!==PHP_SESSION_ACTIVE)throw new RuntimeException('fixture_session_closed_before_identity');
        $rows=json_decode(file_get_contents(dirname(__DIR__,2).'/accounts.json'),true,8,JSON_THROW_ON_ERROR);
        return $rows[$id]??null;
    }
    public static function isAdmin(?array $manager):bool {
        return ($manager['role']??null)==='admin';
    }
}
final class ProjectAccessService { public static function initializeReadOnly():void {} }
PHP);
    file_put_contents($app.'/services/ManagerConversationAccessPolicy.php',"<?php\n");
    file_put_contents($app.'/router.php', <<<'PHP'
<?php
$path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
if($path==='/manager/fixture.php'){
    $_SERVER['SCRIPT_NAME']=$path;
    require __DIR__.'/manager/lib/ManagerHttp.php';
    ManagerHttp::startJson();
    $body=ManagerHttp::body();
    if(($body['action']??'')==='login'){
        session_regenerate_id(true);$_SESSION['manager_id']=(int)$body['id'];
        ManagerHttp::respond(['ok'=>true,'id'=>ManagerHttp::managerId(),'csrf'=>ManagerHttp::csrf(true)]);
    }
    if(!ManagerHttp::managerId())ManagerHttp::respond(['ok'=>false],401);
    ManagerHttp::requireCsrf($body);
    ManagerHttp::respond(['ok'=>true,'id'=>ManagerHttp::managerId(),'csrf'=>ManagerHttp::csrf()]);
}
if($path==='/manager3/'){
    $_SERVER['SCRIPT_NAME']='/manager3/index.php';
    require __DIR__.'/manager3/index.php';return;
}
return false;
PHP);
    $socket=stream_socket_server('tcp://127.0.0.1:0',$errno,$error);
    if(!$socket)throw new RuntimeException('fixture_port_failed');
    $address=stream_socket_get_name($socket,false);fclose($socket);
    $server=proc_open([PHP_BINARY,'-d','session.use_strict_mode=1','-d','session.save_path='.$tmp.'/sessions','-d','display_errors=0','-S',$address,'-t',$app,$app.'/router.php'],[0=>['pipe','r'],1=>['file',$tmp.'/server.log','a'],2=>['file',$tmp.'/server.log','a']],$pipes,$app);
    if(!is_resource($server))throw new RuntimeException('fixture_server_failed');
    $ready=false;
    for($i=0;$i<50;$i++){
        if($probe=@stream_socket_client('tcp://'.$address,$e,$s,.1)){fclose($probe);$ready=true;break;}
        usleep(20000);
    }
    if(!$ready)throw new RuntimeException('fixture_start_timeout');
    $cookie='';
    $request=static function(string $path,string $method='GET',?array $data=null)use($address,&$cookie):array{
        $headers=['Content-Type: application/json'];
        // Path-aware synthetic HTTPS cookie jar; transport itself is loopback.
        if($cookie!==''&&str_starts_with($path,'/manager/'))$headers[]='Cookie: '.$cookie;
        $context=stream_context_create(['http'=>['method'=>$method,'header'=>implode("\r\n",$headers),'content'=>$data===null?'':json_encode($data),'follow_location'=>0,'ignore_errors'=>true,'timeout'=>5]]);
        $body=@file_get_contents('http://'.$address.$path,false,$context);
        $response=$http_response_header??[];$set=[];$location='';
        foreach($response as $line){
            if(preg_match('/^Set-Cookie:\s*([^;]+)/i',$line,$m)){$set[]=$line;$cookie=$m[1];}
            if(preg_match('/^Location:\s*(.+)$/i',$line,$m))$location=$m[1];
        }
        preg_match('/^HTTP\/\S+ (\d+)/',$response[0]??'',$status);
        return ['status'=>(int)($status[1]??0),'body'=>$body===false?'':$body,'headers'=>$response,'set'=>$set,'location'=>$location,'json'=>json_decode($body===false?'':$body,true)];
    };
    $login=static fn(int $id):array=>$request('/manager/fixture.php','POST',['action'=>'login','id'=>$id]);
    $enter=static fn():array=>$request('/manager/manager3-preview.php');
    $admitted=static fn(array $r):bool=>$r['status']===200&&str_contains($r['body'],'class="manager3"')&&str_contains($r['body'],'id="m3-inbox"')
        &&str_contains($r['body'],'asset=reader.js')&&str_contains($r['body'],'asset=reader.css')
        &&!str_contains($r['body'],'/manager2/')&&!str_contains($r['body'],'data-demo-thread')&&!str_contains($r['body'],'демоданные');
    $noStore=static fn(array $r):bool=>array_values(array_filter($r['headers'],
        static fn(string $line):bool=>stripos($line,'Cache-Control:')===0))===['Cache-Control: no-store'];
    $refused=static fn(array $r):bool=>$r['status']===302&&$r['location']==='/manager/'&&$noStore($r)
        &&$r['set']===[]&&!str_contains($r['body'],'class="manager3"');
    $r=$request('/manager3/');
    m3check($r['status']===302&&$r['location']==='/manager/manager3-preview.php'&&$r['set']===[],'identity-free entry redirects without session mint');
    m3check($refused($enter())&&$cookie==='','anonymous protected entry refuses without cookie');
    m3check($request('/manager3/workspace.php')['status']===404,'direct template refuses');
    m3check($request('/manager3/','POST')['status']===405,'entry refuses POST');
    m3check($request('/manager/manager3-preview.php','POST')['status']===405,'protected entry refuses POST');
    $cookie='anytour_manager_panel=expiredtabcookie';
    $expired=$enter();
    m3check($refused($expired)&&$expired['set']===[],'stale navigation cannot overwrite a new login cookie');
    $cookie='';
    $r=$login(7);$csrf=$r['json']['csrf']??'';$originalCookie=$cookie;
    $cookieHeaders=implode("\n",$r['set']);
    m3check($r['status']===200&&strlen($csrf)===48&&stripos($cookieHeaders,'path=/manager/')!==false&&stripos($cookieHeaders,'secure')!==false&&stripos($cookieHeaders,'httponly')!==false&&stripos($cookieHeaders,'samesite=Lax')!==false,'canonical session cookie and CSRF');
    $r=$request('/manager3/index.php');
    m3check($r['status']===302&&$r['set']===[]&&$cookie===$originalCookie,'alternate entry does not replace existing login');
    $r=$enter();
    m3check($admitted($r)&&$r['set']===[]&&$cookie===$originalCookie,'active AnyTour admin enters without a list or a replacement cookie');
    m3check($released($r),'shared session released before reading bundled assets');
    $head=$request('/manager/manager3-preview.php','HEAD');
    m3check($head['status']===200&&$head['body']===''&&$released($head)&&$head['set']===[]
        &&in_array('Cache-Control: no-store',$head['headers'],true),'HEAD releases the same session and keeps no-store');
    m3check(!str_contains($r['body'],'PRIVATE_FIXTURE_IDENTITY'),'admitted HTML excludes private fixture identity');
    m3check(!str_contains($r['body'],$csrf),'admitted HTML excludes canonical session CSRF');
    m3check($noStore($r),'admitted HTML has exactly one no-store cache policy after session start');
    m3check($request('/manager/fixture.php','POST',['csrf'=>$csrf])['json']['id']===7,'canonical protected session survives preview');
    m3check($request('/manager/fixture.php','POST',['csrf'=>'wrong'])['status']===403,'canonical CSRF still rejects');
    foreach([
        'unsupported role'=>['role'=>'other'],
        'missing role'=>['role'=>null],
        'AnyTour membership revoked'=>['projects'=>[['project_key'=>'other']]],
        'no project membership'=>['projects'=>[]],
        'inactive administrator'=>['is_active'=>0],
        'mismatched session identity'=>['id'=>8],
        'missing account'=>null,
    ] as $label=>$change){
        $accounts($change===null?null:array_replace($admin,$change));
        m3check($refused($enter())&&$cookie===$originalCookie,$label.' denies immediately with no-store');
    }
    $accounts($admin);
    m3check($admitted($enter())&&$cookie===$originalCookie&&!file_exists($legacyList),
        'restored access is rechecked on the same session without creating a list');
    m3check($request('/manager/fixture.php','POST',['csrf'=>$csrf])['json']['id']===7,
        'preview denials preserve the original manager session and CSRF');
    $legacy=json_encode(['schema'=>'anytour.manager3-preview.v1','manager_ids'=>[9]],JSON_THROW_ON_ERROR);
    file_put_contents($legacyList,$legacy);
    $login(9);
    m3check($admitted($enter()),'an active AnyTour manager enters without a role change');
    $managerHead=$request('/manager/manager3-preview.php','HEAD');
    m3check($managerHead['status']===200 && $managerHead['body']==='' && $noStore($managerHead),'manager HEAD remains private');
    $login(8);
    m3check($admitted($enter())&&file_get_contents($legacyList)===$legacy,
        'a different admin enters regardless of login or legacy list without modifying it');
    file_put_contents($legacyList,'broken');
    m3check($admitted($enter()),'malformed legacy list has no effect');
    $again=$login(7);$csrf=$again['json']['csrf'];$originalCookie=$cookie;
    // The preview and asset classes can change on separate filesystem reads.
    // Simulate the previous API only in the isolated loopback application.
    $assetClass=$app.'/services/Manager3WorkspaceAssets.php';
    $currentClass=file_get_contents($assetClass);
    $olderApi=str_replace('function previewUrls(', 'function unavailablePreviewUrls(', $currentClass, $renamed);
    m3check($renamed===1,'fixture removes only the new loader entry point');
    $olderApi.="\nheader('X-Fixture-Loader: prior');\n";
    $normalPage=$enter();
    file_put_contents($assetClass,$olderApi);
    try{
        $mixed=$enter();
        m3check(in_array('X-Fixture-Loader: prior',$mixed['headers'],true),'fixture reached the prior API');
        m3check($admitted($mixed)&&$mixed['body']===$normalPage['body']&&$noStore($mixed)&&$released($mixed),
            'prior loader returns identical bundled page under the current preview');
        $head=$request('/manager/manager3-preview.php','HEAD');
        m3check($head['status']===200&&$head['body']===''&&$noStore($head)&&$released($head),'prior loader accepts HEAD');
        $accounts(null);
        m3check($refused($enter()),'prior loader cannot serve a revoked account');
        $accounts($admin);
    }finally{file_put_contents($assetClass,$currentClass);}
    // A refusal by the current resolver must not retry the prior API,
    // even when the bundled assets would otherwise load successfully.
    $throwing=str_replace('function previewUrls(', <<<'PHP'
function previewUrls(string $app):array { throw new RuntimeException('fixture_refusal'); }
    public static function unusedPreviewUrls(
PHP, $currentClass);
    file_put_contents($assetClass,$throwing);
    try{
        $failed=$enter();
        m3check($failed['status']===503&&$released($failed)&&$noStore($failed)
            &&str_contains($failed['body'],'href="/manager3/"')&&!str_contains($failed['body'],'/manager2/')
            &&!str_contains($failed['body'],'asset=reader.js'),'resolver refusal never retries the prior API');
    }finally{file_put_contents($assetClass,$currentClass);}
    $css=Manager3WorkspaceAssets::href($app,'manager3.css',null);
    $r=$request($css);
    m3check($r['status']===200&&$r['body']===file_get_contents($app.'/manager3/assets/manager3.css'),'bundled static asset pinned to exact bytes');
    m3check($request(str_replace('sha=','sha=0',$css))['status']===404,'incorrect bundled digest refuses');
    m3check($request('/manager3/assets/release.php?release=bundled&asset=../config.php&sha='.str_repeat('a',64))['status']===404,'asset allowlist refuses traversal');
    foreach(['reader.js'=>'application/javascript','reader.css'=>'text/css'] as $file=>$type){
        $url=Manager3WorkspaceAssets::href($app,$file,null);
        $bundle=$request($url);
        m3check($bundle['status']===200&&in_array('Content-Type: '.$type.'; charset=utf-8',$bundle['headers'],true)
            &&str_ends_with($url,hash('sha256',$bundle['body'])),'reader delivered with exact type and digest '.$file);
        m3check($request(str_replace('sha=','sha=0',$url))['status']===404,'reader rejects stale digest '.$file);
        if($file==='reader.js'){
            m3check(str_contains($bundle['body'],'startManager3(')&&!preg_match('/^import /m',$bundle['body']),'all reader modules travel together');
            file_put_contents($app.'/manager3/manager3-reader.mjs',"
// updated",FILE_APPEND);
            m3check($request($url)['status']===404,'nested module changes invalidate reader URL');
        }
    }
    $releaseRoot=$private.'/manager3-ui-releases';
    m3check(Manager3WorkspaceAssets::active($app)===null&&!file_exists($releaseRoot),'bundled reads do not create release root or lock');
    mkdir($releaseRoot,0700);file_put_contents($releaseRoot.'/operation.lock','');
    $publish=static function(string $cssBytes,string $jsBytes)use($releaseRoot):string{
        $base=str_repeat('a',40);
        $manifest=json_encode(['schema'=>'anytour.manager3-ui.v1','base'=>$base,'assets'=>['manager3.css'=>hash('sha256',$cssBytes),'manager3.js'=>hash('sha256',$jsBytes)]],JSON_THROW_ON_ERROR);
        $version=hash('sha256',$manifest).'-'.hash('sha256',$base);
        $dir=$releaseRoot.'/'.$version;mkdir($dir,0700);file_put_contents($dir.'/manifest.json',$manifest);
        file_put_contents($dir.'/manager3.css',$cssBytes);file_put_contents($dir.'/manager3.js',$jsBytes);
        return $version;
    };
    $v1=$publish('body{color:black}','void 1;');$v2=$publish('body{color:white}','void 2;');
    symlink($releaseRoot.'/'.$v1,$releaseRoot.'/current');
    m3check(Manager3WorkspaceAssets::active($app)===$v1,'independent current verifies manifest and assets');
    $r=$enter();m3check($admitted($r)&&str_contains($r['body'],$v1),'admitted shell pins active release');
    m3check($released($r),'shared session released before reading an independent release');
    file_put_contents($assetClass,$olderApi);
    try{
        $mixed=$enter();
        m3check($admitted($mixed)&&$mixed['body']===$r['body'],'prior loader keeps both active v1 links');
        $held=fopen($releaseRoot.'/operation.lock','rb');
        if(!$held||!flock($held,LOCK_EX|LOCK_NB))throw new RuntimeException('fixture_lock_failed');
        try{m3check($enter()['status']===503,'prior loader still refuses a busy lock');}finally{fclose($held);}
    }finally{file_put_contents($assetClass,$currentClass);}
    $v1url=Manager3WorkspaceAssets::href($app,'manager3.css',$v1);
    unlink($releaseRoot.'/current');symlink($releaseRoot.'/'.$v2,$releaseRoot.'/current');
    m3check(Manager3WorkspaceAssets::active($app)===$v2&&$request($v1url)['body']==='body{color:black}','old immutable URL survives current switch');
    // A stylesheet package can only be used with the CORE it was tested against.
    $styleFiles=['manager3.css'=>'.shell{color:red}', 'reader.css'=>'.inbox{color:blue}'];
    $core=[];
    foreach(['workspace.php','assets/manager3.js','manager3-reader.mjs','manager3-session.mjs',
             'manager3-transport.mjs','manager3-inbox.mjs','manager3-start.mjs'] as $path){
        $core['manager3/'.$path]=hash_file('sha256',$app.'/manager3/'.$path);
    }
    $styles=['schema'=>'anytour.manager3-ui.v2','base'=>str_repeat('b',40),'core'=>$core,
             'assets'=>array_map(static fn($bytes)=>hash('sha256',$bytes),$styleFiles)];
    $switch=static function(string $version)use($releaseRoot):void{
        unlink($releaseRoot.'/current');
        symlink($releaseRoot.'/'.$version,$releaseRoot.'/current');
    };
    $prepareStyles=static function(array $manifest)use($styleFiles,$releaseRoot,$switch):string{
        $wire=json_encode($manifest,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
        $version=hash('sha256',$wire).'-'.hash('sha256',$manifest['base']);
        $dir=$releaseRoot.'/'.$version;
        mkdir($dir,0700);
        file_put_contents($dir.'/manifest.json',$wire);
        foreach($styleFiles as $name=>$bytes)file_put_contents($dir.'/'.$name,$bytes);
        $switch($version);
        return $version;
    };
    $styleVersion=$prepareStyles($styles);
    $page=$enter();
    m3check($admitted($page)&&$noStore($page)&&$released($page),'style package keeps private admission and releases the session');
    $styleUrls=[];
    foreach($styleFiles as $name=>$bytes){
        $styleUrls[$name]='/manager3/assets/release.php?asset='.$name.'&release='.$styleVersion;
        $response=$request($styleUrls[$name]);
        m3check(str_contains(html_entity_decode($page['body']),$styleUrls[$name])&&$response['status']===200
            &&$response['body']===$bytes&&in_array('Content-Type: text/css; charset=utf-8',$response['headers'],true),
            'the same version serves exact stylesheet '.$name);
    }
    foreach(['manager3.js','reader.js'] as $js){
        $bundled=Manager3WorkspaceAssets::href($app,$js,null);
        m3check(str_contains(html_entity_decode($page['body']),$bundled)&&$request($bundled)['status']===200,
            'styles leave JS on this CORE '.$js);
        m3check($request('/manager3/assets/release.php?asset='.$js.'&release='.$styleVersion)['status']===404,
            'style package cannot select JS '.$js);
    }
    $switch($v1);
    $restored=$enter();
    m3check($admitted($restored)&&str_contains($restored['body'],$v1)&&
        str_contains(html_entity_decode($restored['body']),Manager3WorkspaceAssets::href($app,'reader.css',null)),
        'rollback restores v1 shell and CORE inbox CSS');
    m3check($request('/manager3/assets/release.php?asset=reader.css&release='.$v1)['status']===404,
        'v1 cannot select inbox CSS');
    foreach($styleUrls as $name=>$url){
        m3check($request($url)['body']===$styleFiles[$name],'pinned CSS survives rollback '.$name);
    }
    $switch($styleVersion);
    foreach(array_keys($core) as $path){
        $original=file_get_contents($app.'/'.$path);
        file_put_contents($app.'/'.$path,$original."\n");
        $bad=$enter();
        m3check($bad['status']===503&&$noStore($bad)&&$released($bad),'incompatible CORE refuses styles '.$path);
        file_put_contents($app.'/'.$path,$original);
    }
    m3check($admitted($enter()),'original CORE accepts the same styles again');
    $readerPath=$releaseRoot.'/'.$styleVersion.'/reader.css';
    file_put_contents($readerPath,'changed');
    m3check($enter()['status']===503&&$request($styleUrls['reader.css'])['status']===404,
        'present invalid reader CSS refuses the whole preview');
    $invalid=$styles;
    unset($invalid['core']['manager3/manager3-start.mjs']);
    $prepareStyles($invalid);
    m3check($enter()['status']===503,'incomplete CORE contract refuses');
    $invalid=$styles;
    $invalid['assets']['manager3.js']=hash('sha256','void 0');
    $prepareStyles($invalid);
    m3check($enter()['status']===503,'unexpected script in style manifest refuses');
    $switch($v2);
    file_put_contents($releaseRoot.'/'.$v2.'/manager3.js','tampered');
    $failed=$enter();
    m3check($failed['status']===503,'present corrupt release refuses preview instead of silently switching');
    m3check($released($failed)&&in_array('Cache-Control: no-store',$failed['headers'],true),
        'asset failure keeps no-store without reacquiring the session');
    $afterFailure=$request('/manager/fixture.php','POST',['csrf'=>$csrf]);
    m3check($afterFailure['status']===200&&$afterFailure['json']['id']===7&&$afterFailure['json']['csrf']===$csrf
        &&$cookie===$originalCookie&&$failed['set']===[],'session and CSRF survive a failed preview');
    m3check($request(Manager3WorkspaceAssets::href($app,'manager3.js',$v2))['status']===404,'tampered immutable asset refuses');
    $lock=fopen($releaseRoot.'/operation.lock','rb');
    if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))throw new RuntimeException('fixture_lock_failed');
    try{m3check($enter()['status']===503,'busy independent release lock refuses');}finally{fclose($lock);}
    m3check(!file_exists($private.'/manager2-ui-releases'),'no Manager2 release path was created');
    // The required PHP group exercises the shell. Run the synthetic HTTP
    // boundary here too, including the installation with no legacy workspace.
    require_once $root.'/services/Manager3ReadV1.php';
    $binding = str_repeat('a',64);
    $snapshot = ['ok'=>true,'viewer_id'=>1,'conversation'=>['id'=>7,'project_key'=>'anytour',
        'channel'=>'max','display_name'=>'Имя'],'current_source_id'=>null,
        'ghost_audit'=>null,'history'=>['mode'=>'latest','has_more'=>false],'messages'=>[
            ['id'=>5,'conversation_id'=>7,'sender_type'=>'customer','created_at'=>null,'text'=>'Тур / море',
             'service_action'=>['type'=>'callback','label'=>'Показать'],
             'attachments'=>[['type'=>'image','index'=>0,'revision'=>str_repeat('c',64)]]],
            ['id'=>6,'conversation_id'=>7,'sender_type'=>'customer','created_at'=>null,'text'=>'','attachments'=>[true]],
        ]];
    $transcript = $snapshot;
    unset($transcript['ghost_audit'], $transcript['current_source_id']);
    $prior = hash('sha256',json_encode([$binding,$transcript],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
    $extended = $snapshot + ['future_field'=>'must stay in APP'];
    $extended['conversation']['private'] = 'future';
    $extended['history']['private'] = 'future';
    $extended['messages'][0]['private'] = 'future';
    $extended['messages'][0]['service_action']['private'] = 'future';
    $extended['messages'][0]['attachments'][0]['private'] = 'future';
    [$full,$digest] = Manager3ReadV1::project('conversation',$extended,$binding,'');
    m3check($full === $snapshot && $digest === $prior,'v1 retains the previous tab digest and response fields');
    [$short] = Manager3ReadV1::project('conversation',$extended,$binding,$prior);
    m3check(($short['same_transcript'] ?? null) === true && !isset($short['future_field']),'v1 legacy follow-up');
    [$fresh,$changed] = Manager3ReadV1::project('conversation',$extended,str_repeat('b',64),$prior);
    m3check($fresh === $snapshot && $changed !== $prior,'v1 requires fresh history on session change');
    $extended['ghost_audit'] = ['viewer_id'=>1,'conversation_id'=>7,'state'=>'ready','draft'=>'Ответ',
        'expires_at'=>'2030-01-01 01:00:00','latest_message_id'=>6,'last_tourist_message_id'=>6,'private'=>'future'];
    $extended['current_source_id'] = 6;
    [$delta] = Manager3ReadV1::project('conversation',$extended,$binding,$prior);
    m3check($delta['ghost_audit']['draft'] === 'Ответ' && !isset($delta['ghost_audit']['private']),
        'v1 keeps only the public suggestion fields after a transcript match');
    $inbox = ['ok'=>true,'viewer_id'=>1,'has_more'=>false,'conversations'=>[
        ['id'=>7,'project_key'=>'anytour','channel'=>'max','display_name'=>'Имя','last_preview_text'=>'Тур',
        'priority_reason'=>'recent','next_action'=>'reply','fresh_question'=>true]]];
    $additional = $inbox + ['future_field'=>true];
    $additional['conversations'][0]['private'] = 'future';
    m3check(Manager3ReadV1::project('inbox',$additional,$binding,$prior) === [$inbox,null],
        'v1 inbox excludes additional APP fields and transcript hints');
    $missing = false;
    try { Manager3ReadV1::project('conversation',$inbox,$binding,$prior); }
    catch (UnexpectedValueException) { $missing = true; }
    m3check($missing,'v1 refuses incomplete snapshots');
    // The port test requires a fresh process without APP classes loaded.
    $port = proc_open([PHP_BINARY, 'tests/support/manager3-read-port-regression.php'],
        [0=>['file','/dev/null','r'],1=>STDOUT,2=>STDERR], $portPipes, $root);
    m3check(is_resource($port) && proc_close($port) === 0, 'Manager3 read port and revocation');
    foreach (['idea_obligations', 'idea_signals', 'ideas_wire', 'idea_bookings', 'idea_follow_ups',
        'idea_outreach', 'sale_review', 'trip_fit', 'offer_comparison', 'offer_history', 'idea_value',
        'request_terms', 'sent_terms', 'sent_card', 'sent_request',
        'dialogue_activity', 'idea_priority', 'idea_fairness', 'forecast_observations', 'dialogue_observations', 'idea_calibration'] as $case) {
        $test = proc_open([PHP_BINARY, 'tests/manager3_'.$case.'_test.php'],
            [0=>['file','/dev/null','r'],1=>STDOUT,2=>STDERR], $casePipes, $root);
        m3check(is_resource($test) && proc_close($test) === 0, 'Manager3 '.$case);
    }
    $http=proc_open(['node','--test','tests/manager3-http.test.mjs'],
        [0=>['file','/dev/null','r'],1=>STDOUT,2=>STDERR],$httpPipes,$root);
    m3check(is_resource($http)&&proc_close($http)===0,'Manager3 session, feed and transcript over HTTP');
    // Exercise the trusted PHP loader and real, versioned asset URLs only in a temporary checkout.
    $package=proc_open(['python3','-B','tests/run_manager3_interface_regression.py'],
        [0=>['file','/dev/null','r'],1=>STDOUT,2=>STDERR],$packagePipes,$root);
    m3check(is_resource($package)&&proc_close($package)===0,'Manager3 package switch and rollback');
    // Exercise separate build and receipt processes with disposable repositories only.
    foreach (['build_source', 'ui_pair', 'app_core', 'app_switch', 'app_delivery', 'grant_journal'] as $suite) {
        $test = proc_open(['python3', '-B', 'tests/run_manager3_'.$suite.'.py'],
            [0=>['file','/dev/null','r'],1=>STDOUT,2=>STDERR], $testPipes, $root);
        m3check(is_resource($test) && proc_close($test) === 0, 'Manager3 '.$suite);
    }
    $admission = proc_open(['node', 'tests/run_manager3_app_admission.js'],
        [0=>['file','/dev/null','r'],1=>STDOUT,2=>STDERR], $admissionPipes, $root);
    m3check(is_resource($admission) && proc_close($admission) === 0, 'Manager3 APP admission');
    $guard = proc_open(['python3', '-B', 'tests/run_deploy_manager3_guard.py'],
        [0=>['file','/dev/null','r'],1=>STDOUT,2=>STDERR], $guardPipes, $root);
    m3check(is_resource($guard) && proc_close($guard) === 0, 'APP retains the Manager3 registry');
    $receiver = proc_open(['node', 'tests/run_manager3_build_artifact.js'],
        [0=>['file','/dev/null','r'],1=>['pipe','w'],2=>STDERR], $receiverPipes, $root);
    m3check(is_resource($receiver), 'Manager3 receiver started');
    $output = stream_get_contents($receiverPipes[1]);
    fclose($receiverPipes[1]);
    m3check(proc_close($receiver) === 0, 'Manager3 receipt regression');
    $receipts = json_decode($output, true, 64, JSON_THROW_ON_ERROR);
    $kinds = ['css', 'js', 'css+js'];
    m3check(is_array($receipts) && array_keys($receipts) === array_keys($kinds), 'Manager3 receipt coverage');
    foreach ($kinds as $index => $kind) {
        $receipt = $receipts[$index]['result'] ?? [];
        m3check(($receipt['kind'] ?? null) === $kind && ($receipt['phase'] ?? null) === 'transport_only'
            && ($receipt['manager3_admitted'] ?? null) === false && ($receipt['perform_actions'] ?? null) === false,
            'Manager3 isolated receipt '.$kind);
    }
    echo "MANAGER3 RECEIVER: css, js, css+js verified with rollback in temporary repositories only\n";
    echo "MANAGER3 PREVIEW: $passed passed\n";
}finally{
    if(is_resource($server)){proc_terminate($server);foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);proc_close($server);}
    m3clean($tmp);
}
