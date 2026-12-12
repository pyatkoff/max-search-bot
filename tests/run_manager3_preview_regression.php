<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root=dirname(__DIR__);
require_once $root.'/services/Manager3WorkspaceAssets.php';
$tmp=sys_get_temp_dir().'/manager3-preview-'.bin2hex(random_bytes(6));
$app=$tmp.'/app';$private=$tmp.'/max-search-bot-private-logs';
$allow=$private.'/manager3-preview-allowlist.json';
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
    // Only the account/project database is synthetic. The HTTP session, cookie,
    // entrypoint, admission, allowlist, assets and HTML are production source.
    file_put_contents($app.'/services/ManagerAuthService.php', <<<'PHP'
<?php
final class ManagerAuthService {
    public static function byId(int $id):?array {
        if(session_status()!==PHP_SESSION_ACTIVE)throw new RuntimeException('fixture_session_closed_before_identity');
        if(!in_array($id,[7,8,9,10],true))return null;
        return ['id'=>$id,'is_active'=>$id!==10,'role'=>$id===8?'admin':'manager',
            'display_name'=>'PRIVATE_FIXTURE_IDENTITY','projects'=>$id===9?[]:[['project_key'=>'anytour']]];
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
    $server=proc_open([PHP_BINARY,'-d','session.save_path='.$tmp.'/sessions','-d','display_errors=0','-S',$address,'-t',$app,$app.'/router.php'],[0=>['pipe','r'],1=>['file',$tmp.'/server.log','a'],2=>['file',$tmp.'/server.log','a']],$pipes,$app);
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
    $admitted=static fn(array $r):bool=>$r['status']===200&&str_contains($r['body'],'class="manager3"')&&str_contains($r['body'],'Предпросмотр · демоданные');
    $refused=static fn(array $r):bool=>$r['status']===302&&$r['location']==='/manager/'&&!str_contains($r['body'],'class="manager3"');
    $writeAllow=static fn(array $ids)=>file_put_contents($allow,json_encode(['schema'=>'anytour.manager3-preview.v1','manager_ids'=>$ids],JSON_THROW_ON_ERROR));
    $r=$request('/manager3/');
    m3check($r['status']===302&&$r['location']==='/manager/manager3-preview.php'&&$r['set']===[],'identity-free entry redirects without session mint');
    m3check($refused($enter())&&$cookie==='','anonymous protected entry refuses without cookie');
    m3check($request('/manager3/workspace.php')['status']===404,'direct template refuses');
    m3check($request('/manager3/','POST')['status']===405,'entry refuses POST');
    m3check($request('/manager/manager3-preview.php','POST')['status']===405,'protected entry refuses POST');
    $r=$login(7);$csrf=$r['json']['csrf']??'';$originalCookie=$cookie;
    $cookieHeaders=implode("\n",$r['set']);
    m3check($r['status']===200&&strlen($csrf)===48&&stripos($cookieHeaders,'path=/manager/')!==false&&stripos($cookieHeaders,'secure')!==false&&stripos($cookieHeaders,'httponly')!==false&&stripos($cookieHeaders,'samesite=Lax')!==false,'canonical session cookie and CSRF');
    m3check($refused($enter()),'missing allowlist fails closed');
    // Synthetic identity only. Exercise the exact install file with the real HTTP session.
    require_once $root.'/tools/install_manager3_owner_preview.php';
    $owner=['id'=>'8','login'=>'Manager','is_active'=>1,'role'=>'admin','projects'=>[['project_key'=>'anytour']]];
    $source=static fn():bool=>true;
    foreach([['id'=>'0'],['id'=>'18446744073709551615'],['role'=>'manager'],['is_active'=>0],
        ['projects'=>[]],['login'=>'manager'],['login'=>'other','display_name'=>'Manager']] as $bad){
        m3check(!Manager3OwnerGrant::publish($app,array_replace($owner,$bad),$source)&&!file_exists($allow),'non-owner or invalid identity refused');
    }
    m3check(!Manager3OwnerGrant::publish($app,$owner,static fn():bool=>false)&&!file_exists($allow),'source drift refuses');
    $writeAllow([7]);
    m3check(!Manager3OwnerGrant::publish($app,$owner,$source)&&$admitted($enter()),'existing configuration preserved');
    unlink($allow);
    symlink($private.'/missing',$allow);
    m3check(!Manager3OwnerGrant::publish($app,$owner,$source)&&is_link($allow),'broken link preserved');
    unlink($allow);
    m3check(Manager3OwnerGrant::publish($app,$owner,$source),'fresh single owner grant verified');
    m3check($refused($enter()),'other employee still refused');
    $login(8);
    m3check($admitted($enter()),'owner enters from existing session');
    unlink($allow);
    m3check(!Manager3OwnerGrant::publish($app,$owner,$source)&&$refused($enter()),'revocation cannot be replayed');
    $again=$login(7);$csrf=$again['json']['csrf'];$originalCookie=$cookie;
    $writeAllow([]);
    m3check($refused($enter()),'empty allowlist fails closed');
    $writeAllow([7,9,10]);
    $r=$request('/manager3/index.php');
    m3check($r['status']===302&&$r['set']===[]&&$cookie===$originalCookie,'alternate entry does not replace existing login');
    $r=$enter();
    m3check($admitted($r)&&$r['set']===[]&&$cookie===$originalCookie,'admitted active employee sees real preview without replacing cookie');
    m3check($released($r),'shared session released before reading bundled assets');
    $head=$request('/manager/manager3-preview.php','HEAD');
    m3check($head['status']===200&&$head['body']===''&&$released($head)&&$head['set']===[]
        &&in_array('Cache-Control: no-store',$head['headers'],true),'HEAD releases the same session and keeps no-store');
    m3check(!str_contains($r['body'],'PRIVATE_FIXTURE_IDENTITY'),'admitted HTML excludes private fixture identity');
    m3check(!str_contains($r['body'],$csrf),'admitted HTML excludes canonical session CSRF');
    $cacheHeaders=array_values(array_filter($r['headers'],static fn(string $line):bool=>stripos($line,'Cache-Control:')===0));
    m3check($cacheHeaders===['Cache-Control: no-store'],'admitted HTML has exactly one no-store cache policy after session start');
    m3check($request('/manager/fixture.php','POST',['csrf'=>$csrf])['json']['id']===7,'canonical protected session survives preview');
    m3check($request('/manager/fixture.php','POST',['csrf'=>'wrong'])['status']===403,'canonical CSRF still rejects');
    $login(8);m3check($refused($enter()),'unlisted administrator has no automatic exception');
    $login(9);m3check($refused($enter()),'listed account without AnyTour membership refuses');
    $login(10);m3check($refused($enter()),'listed inactive account refuses');
    $again=$login(7);$csrf=$again['json']['csrf'];$originalCookie=$cookie;
    $writeAllow(['7']);m3check($refused($enter()),'non-integer allowlist refuses');
    $writeAllow([7,7]);m3check($refused($enter()),'duplicate allowlist refuses');
    file_put_contents($allow,'broken');m3check($refused($enter()),'malformed allowlist refuses');
    file_put_contents($allow,str_repeat('x',8193));m3check($refused($enter()),'oversized allowlist refuses');
    unlink($allow);file_put_contents($private.'/fixture.json','{"schema":"anytour.manager3-preview.v1","manager_ids":[7]}');symlink($private.'/fixture.json',$allow);
    m3check($refused($enter()),'symlink allowlist refuses');unlink($allow);
    $writeAllow([7]);m3check($admitted($enter()),'valid grant rechecked');
    $writeAllow([]);m3check($refused($enter()),'revocation rechecked on next navigation');
    $writeAllow([7]);
    $css=Manager3WorkspaceAssets::href($app,'manager3.css',null);
    $r=$request($css);
    m3check($r['status']===200&&$r['body']===file_get_contents($app.'/manager3/assets/manager3.css'),'bundled static asset pinned to exact bytes');
    m3check($request(str_replace('sha=','sha=0',$css))['status']===404,'incorrect bundled digest refuses');
    m3check($request('/manager3/assets/release.php?release=bundled&asset=../config.php&sha='.str_repeat('a',64))['status']===404,'asset allowlist refuses traversal');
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
    $v1url=Manager3WorkspaceAssets::href($app,'manager3.css',$v1);
    unlink($releaseRoot.'/current');symlink($releaseRoot.'/'.$v2,$releaseRoot.'/current');
    m3check(Manager3WorkspaceAssets::active($app)===$v2&&$request($v1url)['body']==='body{color:black}','old immutable URL survives current switch');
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
    echo "MANAGER3 PREVIEW: $passed passed\n";
}finally{
    if(is_resource($server)){proc_terminate($server);foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);proc_close($server);}
    m3clean($tmp);
}
