<?php
declare(strict_types=1);
// No application connection, Telegram calls or production files. Use the actual SQL on a private in-memory fixture.
require __DIR__.'/monitor-price-hook-contract.php';
require __DIR__.'/../../../integrations/ChannelPostIncomingAdapter.php';
final class ConversationDb {
    public static PDO $db;
    public static function connection():PDO{return self::$db;}
}
function check(bool $ok,string $label):void{
    if(!$ok)throw new RuntimeException($label);
    $GLOBALS['checks']++;
}
function need(bool $ok,string $why):void{monitor_price_require($ok,$why);}
function section(string $source,string $a,string $b):string{
    $i=strpos($source,$a);$j=strpos($source,$b,$i);
    check($i!==false&&$j!==false&&$j>$i,'missing_source');
    return substr($source,$i,$j-$i);
}
function iso(int $at):string{return gmdate('Y-m-d\TH:i:s\Z',$at);}
function observation(int $tv,string $record,int $t):array{
    $o=['recordId'=>$record,'tourvisorHotelId'=>$tv,'price'=>148090,'tourId'=>'t1','departureId'=>1,
        'departureDate'=>'2027-04-04','nights'=>6,'adults'=>2,'childrenCount'=>0,'currency'=>'RUB','roomType'=>'sea view',
        'mealId'=>3,'currentPriceVerified'=>false,'fullPackagePriceVerified'=>false,'availabilityVerified'=>false,
        'fuelIncluded'=>null,'source'=>'scheduled_monitor','priceKind'=>'listing_observation','ageSecondsAtExport'=>0,'expiresAt'=>iso($t+850)];
    return ['format'=>'anytour-hotel-monitor-prices-v1','observationWindowHours'=>36,'identityNamespace'=>'tourvisor',
        'source'=>'scheduled_monitor','supplierRequests'=>0,'writes'=>0,'timeBasis'=>'database-relative; stored observation timezone is not asserted',
        'sourceUrl'=>'https://anytoour.ru/data/hotel-monitor-prices-read-v1.php','scope'=>['tourvisorHotelIds'=>[$tv],
            'departureId'=>1,'adults'=>2,'childrenCount'=>0,'currency'=>'RUB','nightsFrom'=>5,'nightsTo'=>14,
            'dateFrom'=>'2027-01-01','dateTo'=>'2027-09-25'],
        'item'=>['tourvisorHotelId'=>$tv,'state'=>'observed','offers'=>[$o]],'generatedAt'=>iso($t)];
}
$checks=0;
$contract=file_get_contents(__DIR__.'/monitor-price-contract.php');
$helper=substr($contract,strpos($contract,'function monitor_price_observed_prior('));
$editor=file_get_contents(__DIR__.'/update-commercial-price-20261104-remaining1.php');
$transport=file_get_contents(__DIR__.'/../../../services/ChannelPostButtonTransport.php');
eval('declare(strict_types=1);'.section($editor,'function monitorEditorPriceLink(','// END MONITOR_PRICE_LINK_V1')
    .'final class ChannelPostButtonTransport {'.section($transport,'public static function buttonUrl(','private function identity(').'}');
$gate=section($editor,'$acceptVersion=static function(','            $p=$registry->publication($id);need(');
check(substr_count($editor,'$acceptVersion($p,$platform,')===2
    && str_contains($editor,"need(\$p['state']==='sent'&&\$p['platform']===\$platform")
    && str_contains($editor,"need(is_array(\$p)&&\$p['state']==='sent','telegram_registry_not_confirmed')"),'editor_gates');
check(!preg_match('/curl_|proc_open|\b(?:UPDATE|DELETE|INSERT|REPLACE)\b|file_put_contents/i',$helper),'read_only');
$roster=array_column(json_decode(gzdecode(file_get_contents(__DIR__.'/monitor-price-expanded-roster-20261111.json.gz')),
    true,64,JSON_THROW_ON_ERROR)['rows'],null,'tourvisor_hotel_id');
$dir=sys_get_temp_dir().'/tg-prior-'.bin2hex(random_bytes(10));
check(mkdir($dir,0700),'dir');
try{
foreach([2591=>'775',66860=>'827'] as $tv=>$mid){
    $record=$tv===2591?'a791a7471d91f67b290d8698c363d96c8d574d29831fb4775009bed6d2eeba56':str_repeat('c',64);
    $op='commercial-monitor-price-h'.$tv.'-'.$record;
    $now=time();$first=$now-7200;$obs=observation($tv,$record,$first);
    $old=monitor_price_observation($obs,$tv,$first);
    $price=monitor_price_observation(observation($tv,str_repeat('b',64),$now-5),$tv,$now);
    $row=$roster[$tv];$key=$row['logical_id'];$url=$row['posts']['telegram'];
    $text=monitor_hook_draft($row['templates']['telegram'],$old);
    $next=monitor_hook_draft($row['templates']['telegram'],$price);
    $token='p_'.str_repeat('T',24);$bot='https://t.me/anyru_bot';
    $label='✈️ Узнать стоимость тура';$link=monitorEditorPriceLink($text,'telegram',$bot.'?start='.$token);
    $msg=['chat'=>['id'=>-1002262666616,'type'=>'channel','username'=>'any_toour'],'message_id'=>(int)$mid,
        'caption'=>$text,'caption_entities'=>$link['telegram_entities'],'edit_date'=>$first+1,
        'photo'=>[['width'=>100,'height'=>100,'file_unique_id'=>'stable','file_id'=>'img']],
        'reply_markup'=>['inline_keyboard'=>[[['url'=>$link['url'],'text'=>$label]]]]];
    $snap=ChannelPostIncomingAdapter::telegramSnapshot($msg);
    $snap['metadata']+=['monitor_price_record_id'=>$record,'monitor_price_basis'=>$old['price_basis'],
        'monitor_price_observed_at_relative'=>$old['observed_at'],'source_event_id'=>$op.':telegram:'.$mid,
        'observation_kind'=>'authorized_admin_content_edit'];
    $p=['publication_id'=>501,'version_id'=>512,'state'=>'requires_attention','error_reason'=>'provider_read_failed',
        'receipt'=>['write_attempts'=>0],'write_attempts'=>0,'claim_token'=>null,'claimed_at'=>null,
        'project_key'=>'anytour','platform'=>'telegram','bot_key'=>'anyru_bot','source_key'=>'tg_anytour_msk',
        'channel_id'=>'-1002262666616','external_message_id'=>$mid,'start_payload'=>$token,'snapshot'=>$snap,
        'content_hash'=>ChannelPostIncomingAdapter::contentFingerprint($snap,'',$bot),
        'channel'=>['id'=>10,'config_version'=>2,'button_text'=>$label,'bot_url'=>$bot,'canonical_bot_username'=>'anyru_bot']];
    $plan=['platform'=>'telegram','logical_id'=>$key,'post_url'=>$url,'message_id'=>$mid,'publication_id'=>501,
        'old_version_id'=>511,'token'=>$token,'text'=>$text,'price_link'=>$link,'monitor_price'=>$old,'photo_signature'=>'telegram:stable'];
    $entry=['state'=>'provider_response_recorded','provider_write_attempts'=>1,'plan'=>$plan,
        'button_result'=>['state'=>'requires_attention','publication_id'=>501,'version_id'=>512,'reconcile_only'=>false,
            'reason'=>'provider_read_failed','receipt'=>['write_attempts'=>0]],
        'provider_response'=>['http'=>200,'data'=>['ok'=>true,'result'=>$msg]]];
    $child=['operation'=>$op,'feed_binding'=>$row['feed_binding'],'monitor_snapshot'=>$obs,'posts'=>['telegram:'.$key=>$entry]];
    $raw="{}\n".json_encode($child,JSON_THROW_ON_ERROR)."\n";
    $hash=hash('sha256',$raw);
    $name='prior_fixture_'.$tv;
    $test=str_replace(['monitor_price_observed_prior','/var/www/anytoour/data/channel-post-operations/',
        '5e82812a2164b28a8fd558da078b2e0b1bbdf0812d1a638da59605f2a607edb6',
        '4f41aaca1dc78b36352921264c307a616604f74f061b8c7c0b6fbc455c1d6b75'],
        [$name,$dir.'/',$hash,hash('sha256',$op.'|'.$hash)],$helper,$count);
    check($count===4 && !str_contains($test,'/var/www/'),'fixture_pins');
    eval('declare(strict_types=1);'.$test);
    $db=ConversationDb::$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $db->exec('CREATE TABLE post_publications(id INTEGER,post_channel_id INTEGER,external_message_id TEXT,start_payload TEXT,current_version_id INTEGER)');
    $db->exec('CREATE TABLE post_versions(id INTEGER,publication_id INTEGER,snapshot_json TEXT,state TEXT,error_reason TEXT,write_attempts INTEGER,claim_token TEXT,claimed_at TEXT)');
    $db->prepare('INSERT INTO post_publications VALUES(501,10,?,?,512)')->execute([$mid,$token]);
    $insert=$db->prepare('INSERT INTO post_versions VALUES(?,?,?,?,?,?,?,?)');
    $insert->execute([512,501,json_encode($snap,JSON_THROW_ON_ERROR),'requires_attention','provider_read_failed',0,null,null]);
    $insert->execute([420,400,'{}','unknown','',0,null,null]);
    $path=$dir.'/'.$op.'/receipt.jsonl';check(mkdir(dirname($path),0700),'child_dir');
    try{
        check(!file_exists($path) && !$name($tv,$p,$price),'missing');
        check(file_put_contents($path,$raw)===strlen($raw) && $name($tv,$p,$price),'known_receipt_'.$tv);
        foreach([" \n".$raw,$raw."{}\n",substr($raw,0,-1),str_replace('stable','broken',$raw)] as $changed){
            file_put_contents($path,$changed);check(!$name($tv,$p,$price),'all_bytes');
        }
        file_put_contents($path,$raw);
        $lock=fopen($path,'rb');check(flock($lock,LOCK_EX|LOCK_NB) && !$name($tv,$p,$price),'live_receipt');fclose($lock);
        foreach(['version_id'=>513,'publication_id'=>502,'platform'=>'max','write_attempts'=>1,'receipt'=>['write_attempts'=>1],
            'state'=>'sent','error_reason'=>'provider_rejected','claim_token'=>'active','claimed_at'=>'old','content_hash'=>'x',
            'channel_id'=>'-2','external_message_id'=>'1000','source_key'=>'other','start_payload'=>'p_'.str_repeat('Q',24)] as $k=>$v)
            check(!$name($tv,array_replace($p,[$k=>$v]),$price),'publication_'.$k);
        foreach(['text'=>'changed','markup'=>[],'attachments'=>[],'keyboard'=>[],'raw_body'=>[],'metadata'=>[],'post_url'=>'other'] as $k=>$v){
            $bad=$p;$bad['snapshot'][$k]=$v;check(!$name($tv,$bad,$price),'snapshot_'.$k);
        }
        foreach(['record_id'=>$record,'observed_at'=>iso($first+1),'tourvisor_hotel_id'=>200] as $k=>$v)
            check(!$name($tv,$p,array_replace($price,[$k=>$v])),'price_'.$k);
        $bad=$price;$bad['offer']['expiresAt']=iso($now-1);check(!$name($tv,$p,$bad),'expiry');
        check(!$name(200,$p,$price) && !$name($tv,$p,$old),'scope');
        foreach([['pending',null,null],['claimed',null,null],['write_started',null,null],['unknown',null,null],
            ['sent','orphan',null],['requires_attention',null,'orphan']] as [$state,$claim,$at]){
            $db->exec('SAVEPOINT before_insert');
            $insert->execute([511,501,'{}',$state,'',0,$claim,$at]);
            check(!$name($tv,$p,$price),'old_claims_'.$state);
            $db->exec('ROLLBACK TO before_insert');$db->exec('RELEASE before_insert');
        }
        $monitorMode=$telegramDelivery=true;$receiptExisted=false;$monitorPrice=$price;
        $pins=['APPROVED_MANIFEST_SHA256','APPROVED_PRICE_TELEGRAM_MANIFEST','APPROVED_TG_OBSERVED_PRIOR','APPROVED_UPDATE_TOURVISOR_ID'];
        foreach(['ordinary','missing','mismatch','mismatch_manifest','matched'] as $mode){
            $alias=array_map(fn($k)=>$k.'_'.$tv.'_'.$mode,$pins);
            define($alias[0],$hash);define($alias[3],$tv);
            if($mode!=='missing')define($alias[1],$mode==='mismatch_manifest'?'wrong':$hash);
            if($mode!=='ordinary')define($alias[2],$mode==='mismatch'?'wrong':$hash);
            eval(str_replace([...$pins,'monitor_price_observed_prior'],[...$alias,$name],$gate));
            check($acceptVersion($p,'telegram',$next)===($mode==='matched'),'manifest_'.$mode);
            check($acceptVersion(array_replace($p,['state'=>'sent']),'telegram',$next)===($mode==='ordinary'),'ordinary_'.$mode);
            check(!$acceptVersion($p,'max',$next)&&!$acceptVersion($p,'telegram',$text),'address_scope');
        }
        $receiptExisted=true;eval(str_replace([...$pins,'monitor_price_observed_prior'],[...$alias,$name],$gate));
        check(!$acceptVersion($p,'telegram',$next),'never_restart');
        check($name($tv,$p,$price) && hash_file('sha256',$path)===$hash,'read_only');
    }finally{if(is_file($path))unlink($path);rmdir(dirname($path));}
}
}finally{rmdir($dir);}
echo 'Observed Telegram prior: ',$checks," checks, two synthetic receipts, no provider or production access\n";
