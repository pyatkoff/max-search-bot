<?php
declare(strict_types=1);
// No network or APP. Private synthetic journal, complete roster and simulated SQL.
umask(0077);
$dir=sys_get_temp_dir().'/telegram-history-'.bin2hex(random_bytes(6));
mkdir($dir,0700);
mkdir($rev=$dir.'/promoted-hotel-price-revisions-v1',0700);
$checks=0;
function expectJournal(bool $ok,string $why):void{
    if(!$ok)throw new LogicException($why);
    $GLOBALS['checks']++;
}
function rejectJournal(Closure $test,string $why):void{
    try{$test();}catch(Throwable){expectJournal(true,$why);return;}
    throw new LogicException('accepted '.$why);
}
function srcJournal(string $name):string{return file_get_contents(__DIR__.'/'.$name);}
function storeJournal(string $name,string $raw):void{file_put_contents($GLOBALS['dir'].'/'.$name,$raw);}
function jsonJournal(array $args):string{return json_encode($args,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);}
$target='/var/www/anytoour/data/channel-post-operations';
$local=str_replace($target,$dir,srcJournal('telegram-price-history.php'),$count);
expectJournal($count===1,'isolated root');
storeJournal('telegram-price-history.php',$local);
foreach(['telegram-copy.php','telegram-anytour.php','telegram-218.json','telegram-delivery-journal.php','monitor-price-journal-delta-codec.php','monitor-price-journal-delta-tail.php'] as $name)
    storeJournal($name,srcJournal($name));
// Test captions must not depend on private post bodies. Keep all TV, MID and version pins.
$manifest=srcJournal('telegram-538.json');
$fast=srcJournal('telegram-fastfill.php');
$local=$manifest;
$expiryTest=realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__;
$expiryToken=static fn(int $id):string=>'p_'.str_pad((string)$id,24,'a');
$expiryPins=static fn(int $id):array=>[hash('sha256','Hotel '.$id),
    hash('sha256','https://t.me/anyru_bot?start='.$expiryToken($id)),hash('sha256','12345'.$id)];
if($expiryTest){
    // Replace only editorial hashes, token and photo in the private fixture.
    $copy=srcJournal('telegram-218.json');
    $changed=$copy;
    $legacyText="Hotel 28581\n\n💰 1\n2\n3\n4\n5\nЦена найдена мониторингом 01.01.2024, 03:00 МСК.";
    foreach(json_decode($copy,true,8,JSON_THROW_ON_ERROR) as $entry)if(in_array($entry[0],[106,1429,28581],true)){
        expectJournal(($entry[4]!==$entry[7])===($entry[0]===28581) && $entry[8]===null,'copy signature');
        if($entry[0]===28581)$changed=str_replace($entry[4],hash('sha256',$legacyText),$changed);
        $changed=str_replace([$entry[7],$entry[5],$entry[6]],$expiryPins($entry[0]),$changed);
    }
    storeJournal('telegram-218.json',$changed);
    storeJournal('telegram-copy.php',str_replace(hash('sha256',$copy),hash('sha256',$changed),srcJournal('telegram-copy.php')));
    foreach(json_decode($manifest,true,8,JSON_THROW_ON_ERROR) as $entry)if(in_array($entry[0],[143,229,42539],true))
        $local=str_replace(array_slice($entry,7,2),array_slice($expiryPins($entry[0]),1),$local);
}
foreach(json_decode($manifest,true,8,JSON_THROW_ON_ERROR) as [$tv,$cid,$mid,$group,$pub,$version,$text]){
    $new=hash('sha256','Hotel '.$tv);
    $local=str_replace($text,$new,$local);
    $fast=str_replace($text,$new,$fast);
}
storeJournal('telegram-538.json',$local);
storeJournal('telegram-fastfill.php',$fast);
storeJournal('telegram-roster.php',str_replace(hash('sha256',$manifest),hash('sha256',$local),srcJournal('telegram-roster.php')));
require_once $dir.'/telegram-copy.php';
$scope=TelegramPriceRoster::all()+TelegramCopyRoster::all();
$records=$groups=$receipts=$expected=[];
foreach($scope as $tv=>$s){
    $pub=$s['publication']??900000+$tv;
    $version=($s['version']??250)+isset(TG279_CURRENT_TEXT[$tv]);
    $r=['publication_id'=>$pub,'external_message_id'=>(string)$s['mid'],'post_channel_id'=>$s['cid'],
        'channel_id'=>$s['cid']===6?'-1001845835645':'-1002262666616','platform'=>'telegram',
        'version_id'=>$version,'start_payload'=>'test-'.$tv,'state'=>'sent','busy'=>'0','config_version'=>2,
        'source_id'=>1,'source_key'=>'test','source_active'=>1,'channel_active'=>1,'receipt_json'=>'{}',
        'snapshot_json'=>jsonJournal(['text'=>'Hotel '.$tv,'post_url'=>$s['url']])];
    $records[$tv]=[$r];
    $groups[$s['group']][$tv]=tg279Hash([$s['url'],$pub,$version,2,'test',1,$r['snapshot_json'],'{}',hash('sha256',$r['start_payload'])]);
    if(isset($s['hold']))$expected[$tv]='roster_'.$s['hold'];
    elseif(!empty($s['previous_price'])){
        $receipts[$tv]=['state'=>'verified','platform'=>'telegram','hotel'=>$tv,'url'=>$s['url'],'version'=>1,
            'at'=>time()*1000,'next_hash'=>$s['text'],'new_version'=>$version];
        storeJournal('promoted-hotel-price-revisions-v1/'.$pub.'.json',jsonJournal($receipts[$tv])."\n");
    }
}
$preview=srcJournal('telegram-price-preview.php');
foreach($groups as $g=>$pins){
    ksort($pins,SORT_NUMERIC);$bytes='';
    foreach($pins as $tv=>$pin)$bytes.=$tv."\t".$pin."\n";
    $preview=preg_replace("/'".$g."'=>'[a-f0-9]{64}'/","'".$g."'=>'".hash('sha256',$bytes)."'",$preview,-1,$n);
    expectJournal($n===1,'fixture pin');
}
storeJournal('telegram-price-preview.php',$preview);
require $dir.'/telegram-delivery-journal.php';
$terminal=['schema'=>1,'pending'=>null,'nightly_cycle'=>['state'=>'completed','finished_at'=>gmdate('c')],
    'telegram_pending'=>[],'telegram_confirmed'=>[],'holds'=>[],'completed'=>[]];
$path=$dir.'/monitor-price-after-collection-v1.jsonl';
file_put_contents($path,jsonJournal($terminal)."\n");
$fp=fopen($path,'r+b');
$other=fopen($path,'rb');
$call=static fn($f,$s,$r)=>TelegramDeliveryJournal::bootstrap($f,$s,$r);
rejectJournal(fn()=>$call($other,$terminal,$records),'read-only handle');
rejectJournal(fn()=>$call($fp,$terminal,$records),'missing exclusive lock');
expectJournal(flock($fp,LOCK_SH|LOCK_NB),'fixture shared lock');
rejectJournal(fn()=>$call($fp,$terminal,$records),'shared lock');
expectJournal(flock($fp,LOCK_EX|LOCK_NB),'fixture exclusive lock');
$foreign=fopen($path,'r+b');
rejectJournal(fn()=>$call($foreign,$terminal,$records),'different exclusive owner');
fclose($foreign);
rejectJournal(fn()=>$call($fp,$terminal+['changed'=>true],$records),'state mismatch');
fseek($fp,5);
$sha=hash_file('sha256',$path);
$ads=$call($fp,$terminal,$records);
expectJournal(count($ads['baseline'])===756 && $ads['previous']===$receipts && count($receipts)===23
    && $ads['held']===$expected && count($expected)===14,'bootstrap');
expectJournal(hash_file('sha256',$path)===$sha && ftell($fp)===5 && !flock($other,LOCK_SH|LOCK_NB),'read only');
$state=$terminal+['telegram_ads'=>$ads+['confirmed'=>[],'pending'=>[],'waiting'=>[]]];
$run=static function($s,$rows)use($fp,$call,$path,$other){
    $line=jsonJournal($s)."\n";
    fseek($fp,0,SEEK_END);
    fwrite($fp,$line);fflush($fp);
    $pos=ftell($fp);
    try{return $call($fp,$s,$rows);}
    finally{expectJournal(ftell($fp)===$pos && filesize($path)===$pos && !flock($other,LOCK_SH|LOCK_NB),'retained lock');}
};
expectJournal($run($state,$records)===$ads,'stable');
$bad=$state;$bad['telegram_ads']['baseline'][143]=str_repeat('a',64);
rejectJournal(fn()=>$run($bad,$records),'changed baseline');
$bad=$records;$bad[143][0]['version_id']++;
rejectJournal(fn()=>$run($terminal,$bad),'cannot pin foreign work');
expectJournal($run($state,$bad)['held'][143]==='registry_changed','foreign edit');
$bad=$records;$bad[143][0]['busy']=1;
expectJournal($run($state,$bad)['held'][143]==='registry_unavailable','busy');
$bad=$state;$bad['holds'][143]=['max'=>'refused'];$bad['telegram_pending'][229]=['state'=>'unknown'];
$bad['telegram_ads']['pending'][164]=['state'=>'started'];$bad['telegram_ads']['held'][234]='manual_hold';
$holds=$run($bad,$records)['held'];
expectJournal($holds[143]==='native_holds' && $holds[229]==='native_telegram_pending'
    && $holds[164]==='ads_pending' && $holds[234]==='manual_hold','independent holds');
$delayed=$bad;
$delayed['telegram_ads']=array_replace($bad['telegram_ads'],$run($bad,$records));
expectJournal($run($delayed,$records)['held']===$holds,'native blocks must still apply');
unset($delayed['holds'][143],$delayed['telegram_pending'][229]);
$released=$run($delayed,$records);
expectJournal(!isset($released['held'][143]) && !isset($released['held'][229])
    && $released['held'][234]==='manual_hold' && $released['held'][164]==='ads_pending','rechecked after closure');
$key=array_key_first($receipts);
$heldCopy=$state;
$heldCopy['holds'][$key]=['reason'=>'unconfirmed_provider_attempt_unchanged'];
$heldCopy['holds'][143]=$heldCopy['holds'][$key];
$heldCopy['telegram_confirmed'][$key]=['state'=>'verified','url'=>'https://t.me/any_toour/1234'];
$heldCopy['telegram_ads']=$run($heldCopy,$records);
expectJournal($heldCopy['telegram_ads']['held'][$key]==='native_holds','default hold');
$inspect=static function($s)use($fp,$path,$records){
    fseek($fp,0,SEEK_END);fwrite($fp,jsonJournal($s)."\n");fflush($fp);
    return TelegramDeliveryJournal::bootstrap($fp,$s,$records,true);
};
$checked=$inspect($heldCopy);
expectJournal(!isset($checked['held'][$key]) && $checked['held'][143]==='native_holds'
    && $checked['previous'][$key]===$receipts[$key],'independent copy journal');
foreach(['telegram_pending','telegram_verify'] as $f){
    $x=$heldCopy;$x[$f][$key]=['state'=>'unknown'];
    expectJournal($inspect($x)['held'][$key]==='native_'.$f,'unresolved Telegram');
}
$x=$heldCopy;$x['holds'][$key]['reason']='unknown';
expectJournal($inspect($x)['held'][$key]==='native_holds','unknown origin');
$x=$heldCopy;$x['telegram_ads']['previous'][$key]['at']--;
expectJournal($inspect($x)['held'][$key]==='ads_prior_changed','unrecognized copy journal');
$waiting=$terminal;$waiting['telegram_verify'][$key]=['state'=>'unknown'];
$waiting['telegram_ads']=$run($waiting,$records);
expectJournal($waiting['telegram_ads']['held'][$key]==='native_telegram_verify','initial wait');
unset($waiting['telegram_verify']);
expectJournal($run($waiting,$records)===$ads,'delayed legacy evidence requires fresh validation');
$busy=$records;$busy[$key][0]['busy']=1;
$retry=$state;$retry['telegram_ads']=$run($state,$busy);
expectJournal($retry['telegram_ads']['previous'][$key]===$receipts[$key]
    && $run($retry,$records)===$ads,'keep prior across temporary claim');
$retry['telegram_ads']['previous'][$key]['at']--;
expectJournal($run($retry,$records)['held'][$key]==='ads_prior_changed','changed proof after pause');
$bad['telegram_ads']['pending'][234]=['state'=>'started'];
expectJournal($run($bad,$records)['held'][234]==='manual_hold','verification cannot release another hold');
$bad=$state;$bad['telegram_ads']['previous'][143]=null;
expectJournal(isset($run($bad,$records)['held'][143]),'malformed prior');
$next=$state;$after=$records;
foreach([143,229] as $tv){
    $s=$scope[$tv];$r=$after[$tv][0];
    $old=$r['version_id'];$pub=$r['publication_id'];$ver=$old+1;
    $at=time()*1000;
    $block="💰 sample";
    $text='Hotel '.$tv."\n\n".$block;
    $record=hash('sha256','record-'.$tv);
    $when=gmdate('Y-m-d\TH:i:s\Z',time()-300);
    $metadata=['observation_kind'=>'authorized_admin_content_edit','monitor_price_basis'=>'scheduled_monitor_result',
        'monitor_price_record_id'=>$record,'monitor_price_observed_at_relative'=>$when,
        'source_event_id'=>$s['cid']===10?tg279Event($tv,$record,$s['mid']):'promoted-price:'.$pub.':'.$at];
    $r['version_id']=$ver;$r['snapshot_json']=jsonJournal(['text'=>$text,'metadata'=>$metadata,'post_url'=>$s['url']]);
    $after[$tv][0]=$r;
    $next['telegram_ads']['confirmed'][$tv]=['tv'=>$tv,'mid'=>$s['mid'],'plan_hash'=>hash('sha256','test'),
        'source_hash'=>tg279Source($s,$r,'fixture'),'publication_id'=>$pub,'record_id'=>$record,
        'observed_at'=>$when,'terms_sha256'=>hash('sha256',$block)]+($s['cid']===10?
        ['state'=>'confirmed','version_id'=>$ver]:
        ['state'=>'verified','version'=>$old,'new_version'=>$ver,'at'=>$at,'platform'=>'telegram','url'=>$s['url'],
            'next_hash'=>hash('sha256',$text),'binding_sha256'=>hash('sha256','bind')]);
}
$new=$run($next,$after);
expectJournal($new['held']===$expected && $new['baseline']===$ads['baseline']
    && count($new['previous'])===25 && !array_diff_key($next['telegram_ads']['confirmed'],$new['previous']),'two receipts');
foreach([[143,'state','started'],[143,'mid',1],[143,'terms_sha256',null],[229,'publication_id',1],
    [229,'new_version',250],[229,'next_hash',str_repeat('0',64)]] as [$tv,$field,$value]){
    $bad=$next;$bad['telegram_ads']['confirmed'][$tv][$field]=$value;
    $got=$run($bad,$after);
    expectJournal(isset($got['held'][$tv]) && !isset($got['previous'][$tv]),'unverified receipt');
}
$again=$next;$again['telegram_ads']['previous']=$new['previous'];$later=$after;
foreach([143,229] as $tv){
    $r=$again['telegram_ads']['confirmed'][$tv];$s=$scope[$tv];
    $old=$later[$tv][0]['version_id']++;
    $r['observed_at']=gmdate('Y-m-d\TH:i:s\Z',time()-100);
    $r['record_id']=hash('sha256','next-'.$tv);
    $snap=json_decode($later[$tv][0]['snapshot_json'],true,16,JSON_THROW_ON_ERROR);
    $snap['metadata']['monitor_price_record_id']=$r['record_id'];
    $snap['metadata']['monitor_price_observed_at_relative']=$r['observed_at'];
    if($tv===143){
        $r['version_id']=$old+1;
        $snap['metadata']['source_event_id']=tg279Event($tv,$r['record_id'],$s['mid']);
    }else{
        $r['version']=$old;$r['new_version']=$old+1;++$r['at'];
        $snap['metadata']['source_event_id']='promoted-price:'.$r['publication_id'].':'.$r['at'];
    }
    $later[$tv][0]['snapshot_json']=jsonJournal($snap);
    $r['source_hash']=tg279Source($s,$later[$tv][0],'fixture');
    $again['telegram_ads']['confirmed'][$tv]=$r;
}
$ok=$run($again,$later);
expectJournal($ok['held']===$expected && $ok['baseline']===$ads['baseline']
    && $ok['previous'][143]===$again['telegram_ads']['confirmed'][143]
    && $ok['previous'][229]===$again['telegram_ads']['confirmed'][229],'second confirmed update');
$bad=$again;$bad['telegram_ads']['previous'][143]['mid']++;
$bad['telegram_ads']['previous'][229]['new_version']--;
$got=$run($bad,$later);
expectJournal(isset($got['held'][143],$got['held'][229]),'foreign predecessor');
$bad=$next;$bad['telegram_ads']['pending'][143]=['operation'=>'uncertain'];
expectJournal($run($bad,$after)['held'][143]==='ads_pending','pending over confirmation');
$bad=$next;$bad['telegram_ads']['previous']=$new['previous'];unset($bad['telegram_ads']['confirmed'][143]);
expectJournal(isset($run($bad,$after)['held'][143]),'lost receipt');
$tv=array_key_first($receipts);$pub=$scope[$tv]['publication'];
storeJournal('promoted-hotel-price-revisions-v1/'.$pub.'.json',jsonJournal(['state'=>'started']));
expectJournal($run($state,$records)['held'][$tv]==='prior_unknown','later unknown');
fclose($other);fclose($fp);
echo "Telegram delivery journal: $checks checks, 756 isolated fixtures, 23 legacy receipts, 2 confirmed edits\n";

if($expiryTest){
$start=$checks;
// Exercise the scheduled queue against complete synthetic feeds. Nothing can
// reach Telegram or SQL. Preserve all caption, metadata and receipt checks.
foreach(['telegram-delivery.php','telegram-delivery-routes.php','telegram-delivery-store.php',
    'telegram-1589-routes.json','monitor-price-ready-pass.php','monitor-price-contract.php'] as $name)
    storeJournal($name,srcJournal($name));
storeJournal('monitor-price-contract.php',str_replace('function monitor_price_live_mode(','function unused_live_mode(',srcJournal('monitor-price-contract.php')));
$unknownIntent=['tv'=>42539,'url'=>'https://t.me/anytour/1518','publication_id'=>4801,'plan'=>hash('sha256','unknown'),
    'terms_sha256'=>hash('sha256','old terms'),'amount'=>111111,'at'=>(time()-96000)*1000,'receipt'=>hash('sha256','old receipt')];
$unknownKey=tg279Hash($unknownIntent);
storeJournal('telegram-delivery.php',preg_replace("/UNKNOWN_42539_SHA256='[a-f0-9]{64}'/",
    "UNKNOWN_42539_SHA256='".$unknownKey."'",srcJournal('telegram-delivery.php'),-1,$n));
expectJournal($n===1,'scoped intent fixture');
$store=str_replace($target,$dir,srcJournal('telegram-delivery-store.php'),$n);
expectJournal($n===1,'scoped missing evidence');
foreach(['records','page','checkChannel','edit','evidence']as $method){
    $store=str_replace('public static function '.$method.'(','public static function unused_'.$method.'(',$store,$n);
    expectJournal($n===1,'isolated store');
}
$io=<<<'STUB'
    public static function records($db,array $scope):array{
        return array_intersect_key(FixtureAd::$rows,$scope);
    }
    public static function checkChannel($registry,$s,$row):?array{return null;}
    public static function page(array $s):string{
        $html=FixtureAd::$html[$s['tv']];
        if($s['tv']===42539 && ++FixtureAd::$publicReads===2){
            $html=match(FixtureAd::$fault){
                'caption'=>str_replace('Hotel 42539','Other',$html),
                'photo'=>str_replace('1234542539','9876542539',$html),
                'button'=>str_replace('start=p_', 'start=q_', $html),
                default=>$html,
            };
            if(FixtureAd::$fault==='late')storeJournal('price-telegram-'.$GLOBALS['unknownKey'].'.json','null');
        }
        return $html;
    }
    public static function evidence(array $intent,?array $write=null):array{
        $id=tg279Hash($intent);
        if($write!==null){
            expectJournal(!isset(FixtureAd::$evidence[$id]),'repeated evidence');
            FixtureAd::$evidence[$id]=$write;
        }
        $packet=FixtureAd::$evidence[$id]??throw new RuntimeException('missing evidence');
        return [tg279Hash($packet),$packet];
    }
    public static function edit($s,$plan,...$args):array{
        $tv=$s['tv'];
        expectJournal(FixtureAd::$saved['telegram_ads']['pending'][$tv]['plan']===$plan['hash'],'no durable intent');
        if($tv===42539){
            $history=FixtureAd::$saved['telegram_ads']['unknown'][$tv]??null;
            expectJournal($history['original']===$GLOBALS['unknownIntent']
                && $history['successor']===tg279Hash(FixtureAd::$saved['telegram_ads']['pending'][$tv])
                && $history['original']['plan']!==$plan['hash'],'prior intent archived before edit');
        }
        FixtureAd::$calls[]=$tv;
        $msg=json_decode(FixtureAd::$rows[$tv][0]['snapshot_json'],true)['raw_body'];
        $msg=array_replace($msg,array_intersect_key($plan,array_flip(['caption','caption_entities','reply_markup'])));
        $msg['edit_date']=time();
        return ['http'=>200,'data'=>['ok'=>true,'result'=>$msg],'transport_error'=>false];
    }
STUB;
$store=str_replace("final class TelegramDeliveryStore\n{","final class TelegramDeliveryStore\n{\n".$io,$store,$n);
expectJournal($n===1,'mock store');
storeJournal('telegram-delivery-store.php',$store);
require_once $dir.'/telegram-delivery.php';
require_once $dir.'/monitor-price-ready-pass.php';
require_once __DIR__.'/monitor-price-telegram-ads19.php';
storeJournal('monitor-price-hook-contract.php',srcJournal('monitor-price-hook-contract.php'));
require_once $dir.'/monitor-price-hook-contract.php';
$priceDriver=srcJournal('monitor-price-delivery.php');
define('HOOK_ROSTER_GZIP_B64',base64_encode(srcJournal('monitor-price-expanded-roster-20261111.json.gz')));
define('HOOK_ROSTER_COUNT',1000);
function hook_need(bool $pass,string $why):void{monitor_price_require($pass,$why);}
foreach(['price_minima_roster','delivery_original_max_attempt','monitor_hook_max_only_refusal',
    'delivery_rechecked_max_scope','delivery_original_binding','delivery_legacy_scope','delivery_source_epoch',
    'delivery_distinct_observation'] as $name){
    $src=$name==='price_minima_roster'?srcJournal('monitor-price-minima.php'):$priceDriver;
    $lo=strpos($src,'function '.$name.'(');
    eval(substr($src,$lo,strpos($src,"\n}",$lo)-$lo+2));
}
function hook_journal(string $op):?array{
    return FixtureAd::$fault==='child'?['operation'=>$op]:($GLOBALS['adChildren'][$op]??null);
}
require_once __DIR__.'/../../../integrations/ChannelPostIncomingAdapter.php';
foreach(['test-telegram-anytour.php'=>['tg259TestOffer','tg259TestPublic'],'test-telegram-fastfill.php'=>['tg279TestPublic']] as $file=>$helpers){
    $source=srcJournal($file);
    foreach($helpers as $helper){
        $lo=strpos($source,'function '.$helper.'(');$hi=strpos($source,"\n}",$lo);
        expectJournal($lo!==false && $hi!==false,'local fixture');
        eval(substr($source,$lo,$hi-$lo+2));
    }
}
final class FixtureAd{
    public static array $rows=[],$html=[],$calls=[],$evidence=[],$saved=[],$pinned=[],$head=[],$snapshot=[];
    public static bool $deny=false;
    public static int $reads=0,$dbReads=0,$publicReads=0;
    public static string $fault='';
    public static function update(int $tv,array $snap):void{
        $s=TelegramDeliveryRoutes::additional()[$tv];
        self::$rows[$tv][0]['snapshot_json']=jsonJournal($snap);
        $raw=$snap['raw_body'];$photo='12345'.$tv;
        self::$html[$tv]=$s['cid']===6?tg259TestPublic($s,$raw,$photo):tg279TestPublic(['mid'=>$s['mid'],'photo'=>$photo]+$raw);
    }
}
final class TelegramPriceCaption{
    public static function allows(array $body):bool{
        return !FixtureAd::$deny && $body['chat_id']==='-1001845835645' && in_array($body['message_id'],[1136,928,1125,270],true);
    }
}
final class ChannelPostRegistryService {
    public function __construct($db){}
    public function registerPublication($project,$platform,$bot,$cid,$mid,$snap):array{
        foreach(FixtureAd::$rows as $id=>[$r]){
            if((string)$r['channel_id']!==$cid || $r['external_message_id']!==$mid)continue;
            FixtureAd::update($id,$snap);
            return ['state'=>'sent','publication_id'=>$r['publication_id'],'snapshot'=>$snap,'start_payload'=>$r['start_payload'],
                'version_id'=>++FixtureAd::$rows[$id][0]['version_id']];
        }
        throw new LogicException('unknown publication');
    }
}
final class ConversationDb {public static function connection():object{return new stdClass();}}
final class HotelOfferFeed{
    public static function snapshot(...$args):array{return FixtureAd::$snapshot;}
    public static function render(...$args):string{
        $xml='<offers>';
        foreach(FixtureAd::$snapshot['items'] as $id=>$item){
            $url=TelegramDeliveryRoutes::all()[$id];
            $block='';$price='';
            if($item['offers']){
                $o=$item['offers'][0];
                $block="\n\n".tg279Price($id,$o,FixtureAd::$snapshot['generatedAt'],time())['block'];
                $price='<price>'.$o['price'].'</price>';
            }
            $xml.='<offer id="tg_'.$id.'"><url>'.$url.'</url>'.$price.'<description>Hotel '.htmlspecialchars($block,ENT_XML1).'</description></offer>';
        }
        return $xml.'</offers>';
    }
}
function hook_read(...$args):string{return 'local';}
function hook_append($lock,$state):void{FixtureAd::$saved=json_decode(jsonJournal($state),true);}
function hook_runtime():string{return 'local';}
function delivery_telegram_blocked(...$args):bool{return false;}
function monitor_price_live_mode():string{return 'both';}
function v2_data_db():object{return new stdClass();}
// Exercise the real adapter with separate READY and XML export clocks.
$adapter=srcJournal('monitor-price-vitrine-adapter-v2.php');
eval(substr($adapter,strpos($adapter,'function price_vitrine_telegram_item(')));
function fixtureAdEntry(array $item,int $t):array{
    $id=$item['tourvisorHotelId'];
    $snapshot=['format'=>'anytour-hotel-monitor-prices-v1','identityNamespace'=>'tourvisor','source'=>'scheduled_monitor',
        'observationWindowHours'=>36,'supplierRequests'=>0,'writes'=>0,'sourceUrl'=>'https://anytoour.ru/data/hotel-monitor-prices-read-v1.php',
        'timeBasis'=>'database-relative; stored observation timezone is not asserted','item'=>$item,
        'generatedAt'=>gmdate('Y-m-d\TH:i:s\Z',$t),'scope'=>['tourvisorHotelIds'=>[$id],'departureId'=>1,'adults'=>2,
            'childrenCount'=>0,'currency'=>'RUB','nightsFrom'=>5,'nightsTo'=>14,'dateFrom'=>'2000-01-01','dateTo'=>'2100-01-01']];
    return ['snapshot'=>$snapshot,'minimum'=>monitor_price_observation($snapshot,$id,$t)];
}
function price_vitrine_db_snapshot($db,$ids,$now):array{
    ++FixtureAd::$dbReads;
    $entries=FixtureAd::$pinned;
    foreach($ids as $id)if(isset($entries[$id]['snapshot'])){
        $item=$entries[$id]['snapshot']['item'];
        $item['offers'][0]['ageSecondsAtExport']++;
        if(FixtureAd::$fault==='db')$item['offers'][0]['price']++;
        $entries[$id]=fixtureAdEntry($item,tg279Epoch($entries[$id]['snapshot']['generatedAt'])+1);
    }
    return FixtureAd::$head+['entries'=>$entries];
}
function hook_route_feeds(&$feeds,$until,&$proofs):void{
    $snap=FixtureAd::$snapshot;
    if(++FixtureAd::$reads>1 && FixtureAd::$fault==='xml')$snap['revision']=hash('sha256','next');
    foreach(['telegram','all','max']as $kind){
        $file='hotel-posts-'.$kind.'.xml';
        $proofs[$file]=['snapshot'=>$snap,'template'=>hash('sha256','local'),'telegram'=>$snap['revision'],
            'max'=>$snap['maxRevision'],'mode'=>'both'];
        foreach(TelegramDeliveryRoutes::all() as $id=>$url)$feeds['local'][$file]['tg_'.$id]=$feeds['public'][$file]['tg_'.$id]=$url;
    }
}
define('PRICE_TG_ADS_ENABLED',true);
$handle=fopen('php://memory','r+b');
$ids=[143,106,229];
$localState=['schema'=>1,'telegram_ads'=>['scope'=>TelegramDeliveryRoutes::digest(),'pending'=>[],'confirmed'=>[],
    'held'=>[],'previous'=>[],'baseline'=>[],'waiting'=>[]]];
$epoch=time();
function fixtureAdOffer(int $tv,int $t,string $name):array{
    $o=tg259TestOffer($tv,$t,205944);
    $o['price']=205944;$o['roomType']='deluxe';$o['tourId']=$name.'-'.$tv;
    $o['departureDate']=gmdate('Y-m-d',$t+864000);
    $o['recordId']=hash('sha256',json_encode(array_slice($o,0,20,true),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
    return $o;
}
foreach([...$ids,1429,28581,42539] as $id){
    $s=$scope[$id];$r=$records[$id][0];
    $token=$expiryToken($id);
    $button=['text'=>$s['cid']===6?'✈️ Рассчитать на мои даты':'✈️ Узнать стоимость тура','url'=>'https://t.me/anyru_bot?start='.$token];
    $raw=['message_id'=>$s['mid'],'chat'=>['id'=>(int)$r['channel_id'],'type'=>'channel','username'=>$s['cid']===6?'anytour':'any_toour'],
        'photo'=>[['width'=>900,'height'=>700,'file_id'=>'test','file_unique_id'=>'fixture-'.$id]],'date'=>$epoch-240000,
        'caption'=>'Hotel '.$id,'caption_entities'=>[],'reply_markup'=>['inline_keyboard'=>[[$button]]]];
    $legacy=null;
    if($id===28581){
        $raw['caption']=$legacyText;
        $legacy=array_replace($receipts[$id],['at'=>($epoch-86400)*1000]);
    }
    $snap=ChannelPostIncomingAdapter::telegramSnapshot($raw);
    if($legacy!==null)$snap['metadata']+=['observation_kind'=>'authorized_admin_content_edit',
        'source_event_id'=>'promoted-price:'.$s['publication'].':'.$legacy['at'],
        'promoted_price_observed_at'=>'2024-01-01T00:00:00+00:00'];
    $snap['metadata']+=['hotel_catalog_id'=>$id];
    $r=array_replace($r,['source_key'=>'tg_anytour_msk','bot_key'=>'anyru_bot','bot_url'=>'https://t.me/anyru_bot',
        'canonical_bot_username'=>'anyru_bot','button_text'=>$button['text'],'start_payload'=>$token,'channel_source'=>1]);
    FixtureAd::$rows[$id]=[$r];FixtureAd::update($id,$snap);
    $v=FixtureAd::$rows[$id][0];
    $localState['telegram_ads']['baseline'][$id]=tg279Hash([$s['url'],$v['publication_id'],$v['version_id'],2,
        $v['source_key'],1,$v['snapshot_json'],$v['receipt_json'],hash('sha256',$token)]);
    if($id===42539)continue;
    $at=$epoch-(in_array($id,$ids,true)?150000:1200);$v+=['generatedAt'=>gmdate('Y-m-d\TH:i:s\Z',$at),'now'=>$at,'public_html'=>FixtureAd::$html[$id]];
    $o=fixtureAdOffer($id,$at,'old');
    $priced=$s['cid']===10?tg279Plan($s,$v,$o):tgAnyTourPlan($s,$v,$o,$legacy,isset($s['previous_price']));
    if($id===106){
        // A proven former publisher rejection on exactly this post, followed
        // by the independent confirmed observation created below.
        $refusedAt=$at-600;
        $refusedOffer=fixtureAdOffer($id,$refusedAt,'refused');
        $refusedRow=array_replace($v,['generatedAt'=>gmdate('Y-m-d\TH:i:s\Z',$refusedAt),'now'=>$refusedAt]);
        $rejected=tg218Plan($s,$refusedRow,$refusedOffer);
        $declined=['tv'=>$id,'url'=>$s['url'],'publication_id'=>$s['publication'],'plan'=>$rejected['hash'],
            'terms_sha256'=>hash('sha256',tg279Price($id,$refusedOffer,$refusedRow['generatedAt'],$refusedAt)['block']),
            'amount'=>205944,'at'=>$refusedAt*1000,'receipt'=>'b4e9362515c801dad68b1f6fa8e585c9db8ffeb3679c1c47e171a095952b7d5c'];
        $negative=['http'=>400,'transport_error'=>false,'data'=>['error_code'=>400,'ok'=>false,
            'description'=>'Bad Request: MESSAGE_ID_INVALID']];
        $refusalKey=tg279Hash($declined);
        [$declined['evidence']]=TelegramDeliveryStore::evidence($declined,[$rejected,$negative]);
        $localState['telegram_ads']['declined'][$id]=$declined;
    }
    $msg=array_replace($raw,array_intersect_key($priced,array_flip(['caption','caption_entities','reply_markup'])));
    $msg['edit_date']=$at;
    $reply=['http'=>200,'data'=>['ok'=>true,'result'=>$msg],'transport_error'=>false];
    TelegramDeliveryStore::register(new ChannelPostRegistryService(new stdClass()),$s,$v,$priced,$reply,$at*1000);
    $registered=FixtureAd::$rows[$id][0]+['request_at'=>$at*1000,'public_html'=>FixtureAd::$html[$id]];
    $r=$s['cid']===10?tg279Confirm($s,$priced,$reply,$registered)
        :tgAnyTourConfirm($s,$priced,$reply,$registered,isset($s['previous_price']));
    $localState['telegram_ads']['confirmed'][$id]=$r+['amount'=>205944,
        'terms_sha256'=>hash('sha256',tg279Price($id,$o,$v['generatedAt'],$at)['block'])];
}
$cycle=static function(array &$ctx,int $stage,string $status,string $fault='')use($ids,$dir,$handle,$epoch){
    $t=time();$generation=hash('sha256','generation '.$stage);
    FixtureAd::$fault=$fault;FixtureAd::$reads=FixtureAd::$dbReads=FixtureAd::$publicReads=0;
    if($status==='equal')$ids=[1429,28581];
    if($status==='recovery')$ids=[42539];
    if($status==='max-return')$ids=[106];
    $receipt=['kind'=>'ready-generation-v2','generation'=>$generation,'source_epoch'=>$epoch-800+$stage*20,
        'record_marks_sha256'=>hash('sha256','marks'),'admit_until'=>$t+400,'deadline'=>$t+460];
    if($fault==='early')$receipt['source_epoch']=$epoch-1200;
    if($status==='max-return')$receipt['source_epoch']=$t;
    if($status==='generic'){
        // Individual export is newer than the generation as in live TV57028.
        // Original admission/deadline stays earlier than the offer expiry.
        $receipt['source_epoch']=$t-28;
        $receipt['schema']=1;$receipt['scope_sha256']=hash('sha256','exact fixture scope');
        $receipt['started_at']=gmdate('c',$t);
    }
    $receipt['receipt_sha256']=price_ready_pass_digest($receipt);
    FixtureAd::$head=$receipt;
    if($fault==='move')FixtureAd::$head['generation']=hash('sha256','moved');
    $bundle=hash_file('sha256',$dir.'/telegram-delivery.php');
    $ctx=price_ready_pass_begin($ctx,$receipt,$bundle,$t);
    $snap=['generatedAt'=>gmdate('Y-m-d\TH:i:s\Z',$t),'revision'=>hash('sha256','revision '.$stage),
        'maxRevision'=>hash('sha256','max'),'readyGeneration'=>$generation];
    FixtureAd::$pinned=[];$maxOnly=[];
    foreach(TelegramDeliveryRoutes::all() as $id=>$url){
        $item=['tourvisorHotelId'=>$id,'offers'=>[],'state'=>'no_fresh_observation'];
        $entry=['deferred'=>'no_fresh_observation'];
        if(in_array($id,$ids,true)){
            if($status==='fresh'||$status==='equal'||$status==='recovery'||$status==='max-return'||$status==='generic'){
                $o=fixtureAdOffer($id,$t,'new');
                if($status==='recovery'){
                    $o['ageSecondsAtExport']=$fault==='old_offer'?97000:1260;
                    if($fault==='same_amount')$o['price']=111111;
                    $o['recordId']=hash('sha256',json_encode(array_slice($o,0,20,true),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
                }
                if($status==='equal'){
                    $o['ageSecondsAtExport']=$t-$epoch+1260+($fault==='older'?1:0);
                    $o['price']=205945;
                    $o['recordId']=hash('sha256',json_encode(array_slice($o,0,20,true),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
                }
                if($status==='generic'){
                    $before=tg279Epoch($ctx['telegram_ads']['confirmed'][$id]['observed_at']);
                    $o['ageSecondsAtExport']=$t-$before+($id===106?1:0);
                    $o['price']=205947;
                    $o['recordId']=hash('sha256',json_encode(array_slice($o,0,20,true),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
                }
                $item['state']='observed';$item['offers']=[$o];$entry=fixtureAdEntry($item,$t);
                if(in_array($status,['equal','max-return'],true) && isset($ctx['holds'][$id]) && $fault!=='no-proof'){
                    $maxOnly[$id]=['origin'=>monitor_hook_telegram_redirect($id)[0],'receipt'=>$receipt['receipt_sha256'],
                        'at'=>$epoch-2000,'hold_hash'=>tg279Hash($ctx['holds'][$id]),'minimum'=>$entry['minimum']];
                    if($fault==='bad-proof')$maxOnly[$id]['hold_hash']=hash('sha256','other');
                    if($fault==='partial')$maxOnly[$id]['copy_binding']=[];
                    if($status==='max-return')$maxOnly[$id]['at']=monitor_price_time($ctx['holds'][$id]['created_at']);
                }
            }elseif($status==='unread'){$item['state']='unread';$entry=null;}
        }
        $snap['items'][$id]=$item;
        if(!in_array($id,TelegramPriceRoster::CONFLICTS,true))FixtureAd::$pinned[$id]=$entry;
    }
    FixtureAd::$snapshot=$snap;
    $out=['scanned_pairs'=>1043,'ready_plan_sha256'=>$receipt['record_marks_sha256'],'vitrine_generation'=>$generation];
    TelegramDelivery::run($ctx,$handle,$out,static function(&$approval){$approval=['telegram_ads'=>true];return time()+400;},
        'local',$receipt,static function(){},$t+380,[],$maxOnly,FixtureAd::$pinned);
    $ctx=price_ready_pass_finish($ctx,$receipt,false,time());
    return $out['telegram_ads'];
};
$checkAll=static function($ctx,$state)use($ids,$scope){
    $valid=new ReflectionMethod(TelegramDeliveryJournal::class,'confirmed');
    foreach($ids as $id){
        $cur=$ctx['telegram_ads']['confirmed'][$id];$s=$scope[$id];$row=FixtureAd::$rows[$id][0];
        $text=json_decode($row['snapshot_json'],true)['text'];
        expectJournal($valid->invoke(null,$s,$row,$cur),'receipt validation '.$id);
        expectJournal($state==='withdrawn'?$cur['state']==='withdrawn' && $text==='Hotel '.$id && !isset($cur['amount'])
            :$cur['state']===($s['cid']===6?'verified':'confirmed') && $cur['amount']===205944 &&
            str_contains($text,'💰 От 205 944 ₽'),'stored view '.$id);
    }
};
$checkAll($localState,'priced');
$tieState=$localState;
foreach([1429,28581] as $id)unset($localState['telegram_ads']['confirmed'][$id]);
$baselineRows=FixtureAd::$rows;$baselineHtml=FixtureAd::$html;
$maxCase=$localState;
$maxCase['telegram_ads']['confirmed']=[106=>$maxCase['telegram_ads']['confirmed'][106]];
$native=array_column(price_minima_roster(false)[0],null,'tourvisor_hotel_id')[106];
$binding=monitor_hook_apply_telegram_redirect($native)['feed_binding'];
$historic=$epoch-210000;
$past=fixtureAdEntry(['tourvisorHotelId'=>106,'state'=>'observed','offers'=>[fixtureAdOffer(106,$historic,'historic')]],$historic);
$op=monitor_price_operation($past['minimum']);
$maxPost=['platform'=>'max','post_url'=>$binding['posts']['max'],'message_id'=>'test-mid',
    'text'=>'historical caption','publication_id'=>23,'monitor_price'=>$past['minimum']];
$child=['operation'=>$op,'configs'=>[],'manifest_hash'=>hash('sha256','old max manifest'),
    'monitor_snapshot'=>$past['snapshot'],'feed_binding'=>$binding,
    'posts'=>[['state'=>'text_edit_returned','provider_edit_returned'=>true,'provider_write_attempts'=>1,
        'edit_request_start_ms'=>$historic*1000,'max_edit_ack'=>'rejected','plan'=>$maxPost]]];
$maxHold=['operation'=>$op,'reason'=>'unconfirmed_provider_attempt_unchanged','created_at'=>gmdate('c',$historic+1),
    'evidence_sha256'=>monitor_hook_attempt_evidence_hash($child),'readback'=>['manifest_hash'=>$child['manifest_hash'],
        'binding'=>$binding,'posts'=>['max'=>['url'=>$maxPost['post_url'],'mid'=>$maxPost['message_id'],
            'publication_id'=>23,'target'=>hash('sha256',$maxPost['text'])]]]];
$maxCase['holds'][106]=$maxHold;
$adChildren=[$op=>$child];
$runMax=$cycle($maxCase,20,'empty');
expectJournal($runMax['watching']===1 && !FixtureAd::$calls,'first negative on separate ad');
$rechecked=$maxCase;
$rechecked['ready_cycle']['state']='started';
unset($adChildren[$op]['posts'][0]['max_edit_ack']);
$rechecked['holds'][106]['evidence_sha256']=monitor_hook_attempt_evidence_hash($adChildren[$op]);
expectJournal(!TelegramDeliveryRoutes::blankAllowed($scope[106],$rechecked),'missing ACK alone cannot authorize');
$rechecked['holds'][106]+=['recheck_after_cycles'=>2,'recheck_cycles'=>[123=>true,124=>true],
    'rechecked_at'=>gmdate('c',$historic+200)];
expectJournal(TelegramDeliveryRoutes::blankAllowed($scope[106],$rechecked),'two validated MAX readbacks');
$rechecked['holds'][106]['recheck_cycles'][123]=false;
expectJournal(!TelegramDeliveryRoutes::blankAllowed($scope[106],$rechecked),'incomplete MAX recheck');
foreach(['tamper','missing','prior','original','ack','two','partial','pair','late','wrong-hotel'] as $fault){
    $case=$maxCase;$journal=$child;
    if($fault==='tamper')$case['holds'][106]['evidence_sha256']=hash('sha256','wrong');
    if($fault==='prior')unset($case['telegram_ads']['confirmed'][106]);
    if($fault==='original')$case['telegram_ads']['confirmed'][106]['url']=$native['posts']['telegram'];
    if($fault==='pair')$case['telegram_ads']['negative'][106]['max_hold']=hash('sha256','changed');
    if($fault==='partial')$case['holds'][106]['reason']='partial_write_or_readback_unavailable';
    if($fault==='late')$case['holds'][106]['created_at']=gmdate('c',$epoch-120000);
    if($fault==='wrong-hotel')$case['telegram_ads']['confirmed'][106]['publication_id']++;
    if($fault==='two')$journal['posts'][]=$journal['posts'][0];
    if($fault==='ack'){
        $journal['posts'][0]['max_edit_ack']='accepted';
        $case['holds'][106]['evidence_sha256']=monitor_hook_attempt_evidence_hash($journal);
    }
    $adChildren=[$op=>$fault==='missing'?null:$journal];
    $cycle($case,21,'empty');
    expectJournal(!FixtureAd::$calls && !$case['telegram_ads']['pending'],'blocked held copy '.$fault);
}
$adChildren=[$op=>$child];
$runMax=$cycle($maxCase,21,'empty');
expectJournal(FixtureAd::$calls===[106] && $maxCase['telegram_ads']['pending'][106]['max_hold']===tg279Hash($maxHold),
    'only separate copy withdrawn '.jsonJournal($runMax));
$adOut=[];
TelegramDelivery::verify($maxCase,$handle,$adOut,time()+400);
expectJournal($maxCase['telegram_ads']['confirmed'][106]['max_hold']===tg279Hash($maxHold)
    && $maxCase['telegram_ads']['confirmed'][106]['state']==='withdrawn','hold bound to exact blank');
// The following READY source must strictly postdate the verified blank.
sleep(1);
$case=$maxCase;
$cycle($case,22,'max-return','no-proof');
expectJournal(FixtureAd::$calls===[106],'cannot return without affirmative admission');
$cycle($maxCase,22,'max-return');
TelegramDelivery::verify($maxCase,$handle,$adOut,time()+400);
expectJournal(FixtureAd::$calls===[106,106] && $maxCase['telegram_ads']['confirmed'][106]['state']==='verified'
    && $adChildren===[$op=>$child] && $maxCase['holds']===[106=>$maxHold],'restore leaves MAX unchanged');
FixtureAd::$calls=[];FixtureAd::$rows=$baselineRows;FixtureAd::$html=$baselineHtml;
$run1=$cycle($localState,1,'empty');
expectJournal(($run1['watching']??0)===3 && !FixtureAd::$calls,'first negative');
$closed=$localState;
$closed['ready_cycle']['state']='started';
expectJournal(TelegramDeliveryRoutes::blankAllowed($scope[106],$closed),'verified successor on identical ad');
foreach(['record_id'=>$rejected['record_id'],'publication_id'=>1,'new_version'=>1,'mid'=>2,'state'=>'started',
    'binding_sha256'=>hash('sha256','other'),'observed_at'=>$rejected['observed_at'],'at'=>$declined['at']] as $key=>$value){
    $bad=$closed;$bad['telegram_ads']['confirmed'][106][$key]=$value;
    expectJournal(!TelegramDeliveryRoutes::blankAllowed($scope[106],$bad),'rejected prior '.$key);
}
foreach(['evidence'=>hash('sha256','other'),'registered'=>true,'receipt'=>hash('sha256','other'),'url'=>'other'] as $key=>$value){
    $bad=$closed;$bad['telegram_ads']['declined'][106][$key]=$value;
    expectJournal(!TelegramDeliveryRoutes::blankAllowed($scope[106],$bad),'changed refusal '.$key);
}
$bad=$closed;$bad['holds'][106]=['reason'=>'unconfirmed_provider_attempt_unchanged'];
expectJournal(!TelegramDeliveryRoutes::blankAllowed($scope[106],$bad),'declined does not bypass a native hold');
unset(FixtureAd::$evidence[$refusalKey]);
expectJournal(!TelegramDeliveryRoutes::blankAllowed($scope[106],$closed),'missing archived evidence');
FixtureAd::$evidence[$refusalKey]=[$rejected,$negative];
$case=$localState;
$cycle($case,2,'unread');$cycle($case,3,'empty');
expectJournal(!FixtureAd::$calls,'unread resets');
$case=$localState;
$cycle($case,2,'empty','move');
expectJournal(!FixtureAd::$calls && !$case['telegram_ads']['pending'],'generation moved');
$case=$localState;
foreach($ids as $id)$case['telegram_ads']['negative'][$id]['generation']='irrelevant';
$cycle($case,2,'empty');
expectJournal(!FixtureAd::$calls,'invalid predecessor');
$case=$localState;
$case['telegram_ads']['pending'][143]=['tv'=>143];
$case['telegram_ads']['held'][106]='manual';
$case['holds'][229]=['reason'=>'unresolved'];
$cycle($case,2,'empty');
expectJournal(!FixtureAd::$calls,'holds and unknown writes');
$case=$localState;
$case['telegram_ads']['held'][143]='manual';
FixtureAd::$deny=true;
$cycle($case,2,'empty');
expectJournal(!FixtureAd::$calls && !$case['telegram_ads']['pending'],'unreleased APP');
FixtureAd::$deny=false;
$case=$localState;
foreach($ids as $id)FixtureAd::$html[$id]=str_replace('Hotel '.$id,'Other',$baselineHtml[$id]);
$cycle($case,2,'empty');
expectJournal(!FixtureAd::$calls && !$case['telegram_ads']['pending'],'public caption changed');
FixtureAd::$html=$baselineHtml;
$case=$localState;
foreach($ids as $id)FixtureAd::$rows[$id][0]['version_id']++;
$cycle($case,2,'empty');
expectJournal(!FixtureAd::$calls && !$case['telegram_ads']['pending'],'versions changed');
FixtureAd::$rows=$baselineRows;
$news=$cycle($localState,2,'empty');
expectJournal(count(FixtureAd::$calls)===3 && !array_diff($ids,FixtureAd::$calls),'second negative '.jsonJournal($news));
$out=[];
$unknown=$localState;
foreach($ids as $id)unset($unknown['telegram_ads']['pending'][$id]['evidence']);
TelegramDelivery::verify($unknown,$handle,$out,time()+300);
$cycle($unknown,3,'empty');
expectJournal(count(FixtureAd::$calls)===3 && count($unknown['telegram_ads']['pending'])===3,'unknown outcome never replayed');
TelegramDelivery::verify($localState,$handle,$out,time()+300);
expectJournal(!$localState['telegram_ads']['pending'],'withdraw verification '.jsonJournal($out));
$checkAll($localState,'withdrawn');
expectJournal($localState['telegram_ads']['confirmed'][106]['closed_refusal']===tg279Hash($declined)
    && $localState['telegram_ads']['declined'][106]===$declined,'withdrawal keeps old proof');
$cycle($localState,3,'empty');
$cycle($localState,4,'unread');
expectJournal(count(FixtureAd::$calls)===3,'blank repeated');
$blank=FixtureAd::$rows;
foreach($ids as $id)FixtureAd::$rows[$id][0]['receipt_json']='{"other":true}';
$cycle($localState,5,'fresh');
expectJournal(count(FixtureAd::$calls)===3,'unapproved new blank');
FixtureAd::$rows=$blank;
$cycle($localState,6,'fresh','move');
expectJournal(count(FixtureAd::$calls)===3,'restore changed generation');
$case=$localState;
$cycle($case,7,'fresh','db');
expectJournal(count(FixtureAd::$calls)===3 && !$case['telegram_ads']['pending'] && FixtureAd::$dbReads===3,'restore changed offer');
$news=$cycle($localState,7,'fresh');
expectJournal(count(FixtureAd::$calls)===6,'new record at same price '.jsonJournal($news));
TelegramDelivery::verify($localState,$handle,$out,time()+300);
expectJournal(!$localState['telegram_ads']['pending'],'restore verification '.jsonJournal($out));
expectJournal($localState['telegram_ads']['declined'][106]===$declined,'restore keeps exact old proof');
$checkAll($localState,'priced');
$cycle($localState,8,'fresh');
expectJournal(count(FixtureAd::$calls)===6,'fresh repeated');
// Snapshot the restored fixture for the independent generic route test after
// the pre-existing historical recovery suite. Do not alter its timing or state.
$genericFixtureState=$localState;
$genericFixture=[FixtureAd::$rows,FixtureAd::$html,FixtureAd::$calls,FixtureAd::$evidence,FixtureAd::$saved];
// Both reviewed copies have independently confirmed priced predecessors.
// The closed rejection for 28581 is preserved. It cannot authorize an edit.
$tieState['telegram_ads']['declined'][28581]=['archived'=>true];
$tieIds=[1429,28581];
$tieState['telegram_ads']['previous'][1429]=$tieState['telegram_ads']['confirmed'][1429];
$tieState['telegram_ads']['previous'][28581]=$receipts[28581];
foreach($tieIds as $id)$tieState['holds'][$id]=['reason'=>'unconfirmed_provider_attempt_unchanged',
    'operation'=>'commercial-monitor-price-h'.$id.'-'.str_repeat('f',64)];
$originalHolds=$tieState['holds'];
foreach(['early','older','move','db','xml','pending','missing','hold','no-proof','bad-proof','child','partial'] as $fault){
    $case=$tieState;
    foreach($tieIds as $id){
        if($fault==='pending')$case['telegram_ads']['pending'][$id]=['tv'=>$id];
        if($fault==='hold')$case['telegram_ads']['held'][$id]='manual';
        if($fault==='missing'){
            $case['telegram_ads']['previous'][$id]=$case['telegram_ads']['confirmed'][$id];
            unset($case['telegram_ads']['confirmed'][$id]);
        }
    }
    $pending=$case['telegram_ads']['pending'];
    $cycle($case,9,'equal',$fault);
    expectJournal(count(FixtureAd::$calls)===6 && $case['telegram_ads']['pending']===$pending,'same second '.$fault);
}
$result=$cycle($tieState,9,'equal');
expectJournal(count(FixtureAd::$calls)===8 && !array_diff($tieIds,array_slice(FixtureAd::$calls,6))
    && FixtureAd::$reads===3 && FixtureAd::$dbReads===2,'second reads '.jsonJournal($result));
$bad=$tieState;
foreach($tieIds as $id){
    expectJournal(price_ready_pass_sha($tieState['telegram_ads']['pending'][$id]['max_only']??null),'bound MAX proof');
    expectJournal($tieState['telegram_ads']['pending'][$id]['replacement']===tg279Hash($tieState['telegram_ads']['confirmed'][$id]),'prior pinned');
    $bad['telegram_ads']['confirmed'][$id]['amount']=10;
}
TelegramDelivery::verify($bad,$handle,$out,time()+300);
expectJournal(count($bad['telegram_ads']['pending'])===2,'changed prior never verified');
TelegramDelivery::verify($tieState,$handle,$out,time()+300);
expectJournal(!$tieState['telegram_ads']['pending'] && $tieState['telegram_ads']['declined'][28581]===['archived'=>true],'tie verified');
expectJournal($tieState['holds']===$originalHolds && $tieState['telegram_ads']['previous']===[28581=>$receipts[28581]],'legacy and MAX preserved');
// Re-open the complete 756-row journal, including the independent legacy
// predecessor and both native MAX holds, exactly as the next pass will.
$reopen=$tieState+$terminal;
$reopen['telegram_ads']['baseline']=$ads['baseline'];
$reopen['telegram_ads']['previous']+=$receipts;
$reopen['telegram_ads']['confirmed']=array_intersect_key($reopen['telegram_ads']['confirmed'],array_flip($tieIds));
$reopened=array_replace($records,array_intersect_key(FixtureAd::$rows,array_flip($tieIds)));
foreach($tieIds as $id)if(isset($receipts[$id]))
    storeJournal('promoted-hotel-price-revisions-v1/'.$scope[$id]['publication'].'.json',jsonJournal($receipts[$id])."\n");
$fp=fopen($path,'r+b');
expectJournal(flock($fp,LOCK_EX|LOCK_NB),'second pass lock');
fseek($fp,0,SEEK_END);fwrite($fp,jsonJournal($reopen)."\n");fflush($fp);
$validated=TelegramDeliveryJournal::bootstrap($fp,$reopen,$reopened,true);
fclose($fp);
foreach($tieIds as $id){
    $confirmed=$tieState['telegram_ads']['confirmed'][$id];
    expectJournal(!isset($validated['held'][$id]) && $validated['previous'][$id]===$confirmed,'replacement survives bootstrap');
    expectJournal($confirmed['amount']===205945 && $confirmed['observed_at']===$bad['telegram_ads']['confirmed'][$id]['observed_at']
        && $confirmed['record_id']!==$bad['telegram_ads']['confirmed'][$id]['record_id'],'different minimum, same observation time');
}
$cycle($tieState,10,'equal');
expectJournal(count(FixtureAd::$calls)===8 && !$tieState['telegram_ads']['pending'],'tie not replayed');
$recovery=$localState;
$recovery['telegram_ads']['confirmed']=[];
$recovery['telegram_ads']['pending'][42539]=$unknownIntent;
$historyPath=$dir.'/price-telegram-'.$unknownKey.'.json';
$originalRow=FixtureAd::$rows[42539];
foreach(['pin','checked','registered','evidence','prior','held','busy','version','caption','photo','button','old_offer',
    'same_amount','db','xml','move','orphan','dangling','legacy','late'] as $fault){
    $case=$recovery;
    if($fault==='pin')$case['telegram_ads']['pending'][42539]['plan']=hash('sha256','other');
    if(in_array($fault,['evidence','checked','registered'],true))$case['telegram_ads']['pending'][42539][$fault]=1;
    if($fault==='prior')$case['telegram_ads']['previous'][42539]=['state'=>'verified'];
    if($fault==='held')$case['holds'][42539]=['reason'=>'manual'];
    if($fault==='busy')FixtureAd::$rows[42539][0]['busy']='1';
    if($fault==='version')FixtureAd::$rows[42539][0]['version_id']++;
    if($fault==='orphan')file_put_contents($historyPath,'null');
    if($fault==='dangling')symlink($dir.'/not-found',$historyPath);
    if($fault==='legacy')storeJournal('promoted-hotel-price-revisions-v1/4801.json','{}');
    $previous=$case['telegram_ads']['pending'];
    $cycle($case,11,'recovery',$fault);
    expectJournal(count(FixtureAd::$calls)===8 && $case['telegram_ads']['pending']===$previous
        && !isset($case['telegram_ads']['unknown']),'unknown remains fenced '.$fault);
    if(is_file($historyPath)||is_link($historyPath))unlink($historyPath);
    if($fault==='legacy')unlink($rev.'/4801.json');
    FixtureAd::$rows[42539]=$originalRow;
}
$result=$cycle($recovery,11,'recovery');
expectJournal(count(FixtureAd::$calls)===9 && end(FixtureAd::$calls)===42539
    && FixtureAd::$reads===2 && FixtureAd::$dbReads===1 && FixtureAd::$publicReads===2,'new intent '.jsonJournal($result));
$archive=$recovery['telegram_ads']['unknown'][42539];
expectJournal($archive['original']===$unknownIntent && $archive['state']==='historical_unknown_missing_evidence','untouched history');
$lost=$recovery;
unset($lost['telegram_ads']['pending'][42539]['evidence'],$lost['telegram_ads']['pending'][42539]['registered']);
$cycle($lost,12,'recovery');
expectJournal(count(FixtureAd::$calls)===9 && isset($lost['telegram_ads']['pending'][42539])
    && $lost['telegram_ads']['unknown'][42539]===$archive,'no replay after second lost response');
$bad=$recovery;
$bad['telegram_ads']['unknown'][42539]['original']['at']++;
TelegramDelivery::verify($bad,$handle,$out,time()+300);
expectJournal(isset($bad['telegram_ads']['pending'][42539]),'archive drift');
TelegramDelivery::verify($recovery,$handle,$out,time()+300);
expectJournal(!$recovery['telegram_ads']['pending'] && $recovery['telegram_ads']['confirmed'][42539]['state']==='verified'
    && $recovery['telegram_ads']['unknown'][42539]===$archive,'independent new confirmation');
$cycle($recovery,12,'recovery');
expectJournal(count(FixtureAd::$calls)===9 && $recovery['telegram_ads']['unknown'][42539]===$archive,'history survives new generation');
$reopen=$recovery+$terminal;
$reopen['telegram_ads']['baseline']=$ads['baseline'];
$reopen['telegram_ads']['previous']=$receipts;
FixtureAd::$rows=[42539=>FixtureAd::$rows[42539]]+$records;
$fp=fopen($path,'r+b');
expectJournal(flock($fp,LOCK_EX|LOCK_NB),'recovery lock');
fseek($fp,0,SEEK_END);fwrite($fp,jsonJournal($reopen)."\n");fflush($fp);
TelegramDelivery::prepare($fp,$reopen);
fclose($fp);
expectJournal(!isset($reopen['telegram_ads']['held'][42539]) && $reopen['telegram_ads']['unknown'][42539]===$archive
    && $reopen['telegram_ads']['confirmed'][42539]['state']==='verified','archive survives bootstrap');
// Full actual planner + durable intent + independent verification across an
// original CID10, a CID6 copy and CID6 original, including historical CID10
// receipt without verified_at. A changed DB/XML/public binding must not write.
[FixtureAd::$rows,FixtureAd::$html,FixtureAd::$calls,FixtureAd::$evidence,FixtureAd::$saved]=$genericFixture;
$generic=$genericFixtureState;
unset($generic['telegram_ads']['confirmed'][143]['verified_at']);
$priorGeneric=$generic['telegram_ads']['confirmed'];
sleep(2);
foreach(['db','xml','move'] as $fault){
    $bad=$generic;$cycle($bad,30,'generic',$fault);
    expectJournal(count(FixtureAd::$calls)===6&&!$bad['telegram_ads']['pending'],'generic rejected '.$fault);
}
$genericResult=$cycle($generic,30,'generic');
expectJournal(count(FixtureAd::$calls)===9&&!array_diff($ids,array_slice(FixtureAd::$calls,6)),'generic actual write '.jsonJournal($genericResult));
foreach($ids as $id){
    $intent=$generic['telegram_ads']['pending'][$id];
    expectJournal(($intent['decision_order']['prior_verified_at']??0)>0
        &&$intent['replacement']===tg279Hash($priorGeneric[$id]),'generic prior intent '.$id);
}
TelegramDelivery::verify($generic,$handle,$out,time()+300);
expectJournal(!$generic['telegram_ads']['pending'],'generic actual verification '.jsonJournal($out));
$canSupersede=new ReflectionMethod(TelegramDeliveryJournal::class,'superseded');
foreach($ids as $id){
    $next=$generic['telegram_ads']['confirmed'][$id];
    expectJournal($next['amount']===205947&&isset($next['decision_order'])
        &&tg279Epoch($next['observed_at'])<=tg279Epoch($priorGeneric[$id]['observed_at'])
        &&$canSupersede->invoke(null,$scope[$id],$priorGeneric[$id],$next),'generic durable confirmation '.$id);
}
$cycle($generic,31,'generic');
expectJournal(count(FixtureAd::$calls)===9&&!$generic['telegram_ads']['pending'],'generic no replay');
echo "READY_DECISION_ORDER_ACTUAL_ROUTES 3 verified, 3 drift refusals, no replay, no outbound requests\n";
fclose($handle);
echo 'Ad expiry, MAX holds, same-second replacements and one historical unknown: '.($checks-$start)." checks, no outbound requests\n";
}
