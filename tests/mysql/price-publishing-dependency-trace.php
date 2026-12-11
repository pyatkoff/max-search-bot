<?php
declare(strict_types=1);
// Exercise the common PRICE registry/button/readback boundary, not the live
// caption writer. Run after the native registry fixture on its isolated DB.
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$dsn=getenv('CHANNEL_POST_TEST_MYSQL_DSN');
$user=getenv('CHANNEL_POST_TEST_MYSQL_USER');
$password=getenv('CHANNEL_POST_TEST_MYSQL_PASSWORD');
if($dsn!=='mysql:host=127.0.0.1;port=3306;dbname=channel_post_registry_test;charset=utf8mb4'
    ||$user!=='root'||$password!=='post-context-test-only'||function_exists('curl_init')
    ||ini_get('allow_url_fopen')!=='0')throw new RuntimeException('isolated_native_trace_required');
foreach(['CONVERSATION_DB_HOST'=>'127.0.0.1','CONVERSATION_DB_NAME'=>'channel_post_registry_test',
    'CONVERSATION_DB_USER'=>$user,'CONVERSATION_DB_PASS'=>$password] as $key=>$value){
    if(defined($key))throw new RuntimeException('unexpected_configuration');
    define($key,$value);
}
$root=dirname(__DIR__,2);
$checks=0;$phases=[];
function traceCheck(bool $ok,string $name):void {
    global $checks;
    if(!$ok)throw new RuntimeException('FAIL '.$name);
    $checks++;echo 'PASS '.$name.PHP_EOL;
}
function tracePhase(string $phase):void {
    global $root,$phases;
    $paths=[];
    foreach(get_included_files() as $file){
        $absolute=realpath($file);
        if($absolute===false||!str_starts_with($absolute,$root.'/'))throw new RuntimeException('foreign_include');
        $path=substr($absolute,strlen($root)+1);
        if($path==='tests/mysql/price-publishing-dependency-trace.php')continue;
        if(!preg_match('~\A(?:services|integrations)/[A-Za-z0-9_]+\.php\z~D',$path))
            throw new RuntimeException('unexpected_include:'.$path);
        $bytes=file_get_contents($absolute);
        if(!is_string($bytes))throw new RuntimeException('include_read_failed');
        $paths[$path]=sha1('blob '.strlen($bytes)."\0".$bytes);
    }
    ksort($paths);
    $prior=$phases===[]?[]:end($phases);
    $phases[$phase]=$paths;
    echo 'PRICE_NATIVE_INCLUDE_PHASE '.json_encode(['phase'=>$phase,'count'=>count($paths),
        'added'=>array_diff_key($paths,$prior)],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES).PHP_EOL;
}
// Mirror the explicit editor imports. The server config is deliberately
// absent; the only configuration here is local fixture constants and data.
foreach(['services/ChannelPostRuntime.php','services/ChannelPostAdminService.php',
    'services/ChannelPostEntryService.php','services/MaxTransport.php',
    'integrations/ChannelPostApiTransport.php','services/ChannelPostButtonTransport.php'] as $path)
    require_once $root.'/'.$path;
tracePhase('editor_bootstrap');
$pdo=ConversationDb::connection();
traceCheck($pdo->query('SELECT DATABASE()')->fetchColumn()==='channel_post_registry_test'
    &&(int)$pdo->query("SELECT COUNT(*) FROM projects WHERE (id=1 AND project_key='anytour') OR (id=95001 AND project_key='post_recovery_test')")->fetchColumn()===2,
    'existing isolated native fixture schema');
$otherPdo=new PDO($dsn,$user,$password,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
$registry=new ChannelPostRegistryService($pdo);
$other=new ChannelPostRegistryService($otherPdo);
$pdo->exec("INSERT INTO conversation_sources (id,project_id,source_key,display_name,channel,is_active,handling_mode) VALUES
    (95101,1,'price_trace_max','Price trace MAX','max',1,'manager'),
    (95102,1,'price_trace_tg','Price trace TG','telegram',1,'manager')");
$platforms=[
    'max'=>['bot_key'=>'price_trace_max_bot','channel_id'=>'-98765432101','source_key'=>'price_trace_max','bot_url'=>'https://max.ru/price_trace_max_bot'],
    'telegram'=>['bot_key'=>'price_trace_tg_bot','channel_id'=>'-100987654321','source_key'=>'price_trace_tg','bot_url'=>'https://t.me/price_trace_tg_bot'],
];
ProjectConfig::resetForTests(['id'=>'anytour','channel_posts'=>$platforms]);
$label='✈️ Узнать стоимость тура';
foreach($platforms as $platform=>$cfg){
    $bot=$cfg['bot_key'];$channel=$cfg['channel_id'];
    $config=['project_key'=>'anytour','platform'=>$platform,'display_name'=>'PRICE fixture','button_text'=>$label]+$cfg;
    $registry->configureChannel($config);
    $ch=$registry->configureChannel($config+['is_enabled'=>true,'expected_version'=>1]);
    traceCheck((int)$ch['config_version']===2&&ChannelPostRuntime::identity($platform)['bot_key']===$bot,$platform.' exact fixture identity');
    $message=[];$mid='';$currentId=0;$lost=false;$denied=false;$writes=0;$violations=0;$guardOk=true;
    // All provider requests are answered in memory. No live credentials or
    // provider client is used, including on failed/reconciliation paths.
    $request=static function(string $p,string $method,string $path,array $query,?array $body)
        use($platform,$bot,$channel,$registry,$other,&$message,&$mid,&$currentId,&$lost,&$denied,&$writes,&$violations,&$guardOk):array {
        $bad=static function()use(&$violations):array{$violations++;return ['http'=>0,'transport_error'=>true];};
        if($p!==$platform)return $bad();
        if($p==='max'){
            if($method==='GET'){
                $identity=['is_bot'=>true,'username'=>$bot,'user_id'=>7001];
                if($path==='/me')$data=$identity;
                elseif($path==='/chats/'.$channel.'/members/me')$data=$identity+['is_admin'=>true,'permissions'=>$denied?['read_all_messages']:['read_all_messages','edit']];
                elseif($path==='/chats/'.$channel)$data=['chat_id'=>$channel,'type'=>'channel'];
                elseif($path==='/messages/'.rawurlencode($mid))$data=$message;
                else return $bad();
                return ['http'=>200,'data'=>$data];
            }
            if($method!=='PUT'||$path!=='/messages'||($query['message_id']??null)!==$mid||!is_array($body['attachments']??null))return $bad();
        }else{
            if($method!=='POST')return $bad();
            $identity=['id'=>7002,'is_bot'=>true,'username'=>$bot];
            if($path==='getMe')$data=$identity;
            elseif($path==='getChatMember')$data=['user'=>$identity,'status'=>'administrator','can_edit_messages'=>!$denied];
            elseif($path==='getChat')$data=['id'=>$channel,'type'=>'channel'];
            elseif($path!=='editMessageReplyMarkup')return $bad();
            if($path!=='editMessageReplyMarkup')return ['http'=>200,'data'=>['ok'=>true,'result'=>$data]];
            if((string)($body['chat_id']??'')!==$channel||(string)($body['message_id']??'')!==$mid||!is_array($body['reply_markup']??null))return $bad();
        }
        $writes++;
        $active=$registry->publication($currentId);
        $guardOk=$guardOk&&is_array($active)&&$active['state']==='write_started'&&$active['write_attempts']===1
            &&!$other->markExternalWriteStarted($currentId,$active['version_id'],(string)$active['claim_token']);
        if($lost)return ['http'=>0,'transport_error'=>true];
        if($p==='max'){
            // Preserve the stable native photo id as a readback would.
            $keyboard=end($body['attachments']);
            if(($keyboard['type']??null)!=='inline_keyboard')return $bad();
            $message['body']['attachments']=[$message['body']['attachments'][0],$keyboard];
            return ['http'=>200,'data'=>['success'=>true]];
        }
        $message['reply_markup']=$body['reply_markup'];$message['edit_date']=1796000001;
        return ['http'=>200,'data'=>['ok'=>true,'result'=>$message]];
    };
    $transport=new ChannelPostButtonTransport($request);
    $worker=new ChannelPostAutomationService($registry,$transport);
    $ready=$transport->verifyChannel($ch);
    $denied=true;$blocked=$transport->verifyChannel($ch);$denied=false;
    traceCheck($ready['state']==='ready'&&$blocked['state']==='requires_attention'&&$writes===0,$platform.' verify channel with denied edit rights');
    tracePhase($platform.'_channel_preflight');
    $makeMessage=static function(string $id,string $text)use($platform,$channel):array {
        if($platform==='max')return ['recipient'=>['chat_id'=>$channel,'chat_type'=>'channel'],
            'timestamp'=>1796000000000,'url'=>'https://max.ru/c/'.$channel.'/'.$id,
            'body'=>['mid'=>$id,'text'=>$text,'markup'=>[],
                'attachments'=>[['type'=>'image','payload'=>['photo_id'=>'90101','token'=>'fixture-photo']]]]];
        return ['message_id'=>(int)$id,'date'=>1796000000,'chat'=>['id'=>$channel,'type'=>'channel','username'=>'price_trace_fixture'],
            'caption'=>$text,'photo'=>[['file_id'=>'fixture-photo','file_unique_id'=>'fixture-stable','width'=>800,'height'=>600]]];
    };
    $register=static function(string $event,int $revision,bool $price=false)
        use($platform,$channel,$bot,$cfg,$registry,&$message,&$mid):array {
        $snapshot=$platform==='max'?ChannelPostIncomingAdapter::maxSnapshot($message):ChannelPostIncomingAdapter::telegramSnapshot($message);
        if(!is_array($snapshot))throw new RuntimeException('fixture_snapshot_failed');
        $snapshot['content_hash']=ChannelPostIncomingAdapter::contentFingerprint($snapshot,'',$cfg['bot_url']);
        $snapshot['metadata']['source_event_id']='price-trace-'.$platform.'-'.$event;
        $snapshot['metadata']['source_revision_ms']=(string)$revision;
        if($price){
            $snapshot['metadata']['observation_kind']='authorized_admin_content_edit';
            $snapshot['metadata']['monitor_price_record_id']=hash('sha256','price-trace-record');
        }
        return $registry->registerPublication('anytour',$platform,$bot,$channel,$mid,$snapshot);
    };
    $mid=$platform==='max'?'PriceTraceNormal':'99101';$message=$makeMessage($mid,'Fixture old price 100000');
    $first=$register('normal',1796000000000);$currentId=$first['publication_id'];
    $done=$worker->processPublication('anytour',$platform,$bot,$currentId,$first['version_id']);
    $sent=$registry->publication($currentId);
    traceCheck($done['state']==='sent'&&$sent['state']==='sent'&&$sent['write_attempts']===1
        &&$writes===1&&($sent['receipt']['button_verified']??false)===true
        &&($sent['receipt']['content_preserved']??false)===true,$platform.' ordinary button claim and exact readback');
    tracePhase($platform.'_ordinary_write_readback');
    // Supply a simulated confirmed caption edit, not a real caption request.
    if($platform==='max')$message['body']['text']='Fixture new price 90000';
    else {$message['caption']='Fixture new price 90000';$message['edit_date']=1796000002;}
    $price=$register('price-successor',1796000002000,true);
    $worker->processPublication('anytour',$platform,$bot,$currentId,$price['version_id']);
    $current=$registry->publication($currentId);
    $resolved=ChannelPostEntryService::resolve($platform,$first['start_payload'],$registry);
    traceCheck($current['state']==='sent'&&$current['version_id']!==$sent['version_id']
        &&$current['start_payload']===$sent['start_payload']&&$current['snapshot']['text']==='Fixture new price 90000'
        &&$current['snapshot']['attachments']===$sent['snapshot']['attachments']
        &&($current['publication_button_text']??$current['channel']['button_text'])===$label
        &&ChannelPostIncomingAdapter::containsOnlyButton($current['snapshot'],ChannelPostButtonTransport::buttonUrl($current),$label)
        &&$current['write_attempts']===0&&$writes===1
        &&is_array($resolved)&&$resolved['version_id']===$current['version_id']
        &&$registry->versionForPublication($currentId,$sent['version_id'])['snapshot']['text']==='Fixture old price 100000',
        $platform.' PRICE successor preserves MID/photo/CTA/token and resolves exact new version without second button write');
    tracePhase($platform.'_price_successor_entry');
    $mid=$platform==='max'?'PriceTraceUnknown':'99102';$message=$makeMessage($mid,'Fixture ambiguous outcome');
    $lost=true;$ambiguous=$register('unknown',1796000000000);$currentId=$ambiguous['publication_id'];
    $worker->processPublication('anytour',$platform,$bot,$currentId,$ambiguous['version_id']);
    $unknown=$registry->publication($currentId);
    traceCheck($unknown['state']==='unknown'&&$unknown['write_attempts']===1&&$writes===2,$platform.' ambiguous outcome recorded');
    $worker->processPublication('anytour',$platform,$bot,$currentId,$unknown['version_id']);
    $after=$registry->publication($currentId);
    traceCheck($after['state']==='unknown'&&$after['write_attempts']===1&&$writes===2
        &&$other->claimPublication($currentId,$after['version_id'])===null,
        $platform.' reconciliation cannot replay an ambiguous write');
    traceCheck($guardOk&&$violations===0,$platform.' exact native CAS and only expected fixture transport calls');
    tracePhase($platform.'_unknown_no_replay');
}
$loaded=end($phases);
foreach(array_keys($loaded) as $path)
    traceCheck(!preg_match('~/(?:Max2|Manager|AppleService39|PromotedHotelPriceWriter)~',$path),'not unrelated '.$path);
echo 'PRICE_NATIVE_DEPENDENCY_TRACE '.json_encode(['files'=>$loaded,'count'=>count($loaded),'phases'=>array_keys($phases),
    'provider_network_calls'=>0,'production_writes'=>0,'server_config_loaded'=>false,'caption_transport_exercised'=>false,
    'complete_executed_closure'=>false],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES).PHP_EOL;
echo 'PRICE_NATIVE_DEPENDENCY_TRACE_OK checks='.$checks.' production_writes=0'.PHP_EOL;
