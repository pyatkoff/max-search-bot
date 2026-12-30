<?php
declare(strict_types=1);
// No database, credentials, subprocess or provider. Run the real primary editor,
// registration, native parser, queue entry and deferred verifier with inert I/O.
if(PHP_SAPI!=='cli')exit(1);
require __DIR__.'/monitor-price-hook-contract.php';
require __DIR__.'/monitor-price-ready-pass.php';
$adapter=file_get_contents(__DIR__.'/monitor-price-vitrine-adapter-v2.php');eval('declare(strict_types=1);'.substr($adapter,strpos($adapter,'function price_vitrine_telegram_item(')));
require __DIR__.'/monitor-price-telegram-ads19.php';
require __DIR__.'/monitor-price-delivery.php';
require __DIR__.'/telegram-delivery-routes.php';
require __DIR__.'/../../../integrations/ChannelPostIncomingAdapter.php';
const PRICE_SEPARATE_VERIFY=true,HOOK_EDITOR_B64='Zml4dHVyZQ==';
function check(bool $ok,string $why):void{if(!$ok)throw new LogicException($why);}
function hook_need(bool $ok,string $why):void{monitor_price_require($ok,$why);}
function need(bool $ok,string $why):void{monitor_price_require($ok,$why);}
function part(string $raw,string $begin,string $end):string{
    $i=strpos($raw,$begin);$j=strpos($raw,$end,$i+strlen($begin));
    check($i!==false&&$j!==false,'section');return substr($raw,$i,$j-$i);
}
$editor=file_get_contents(__DIR__.'/update-commercial-price-20261104-remaining1.php');
$store=file_get_contents(__DIR__.'/telegram-delivery-store.php');
$driver=file_get_contents(__DIR__.'/monitor-price-after-collection.php');
$button=file_get_contents(__DIR__.'/../../../services/ChannelPostButtonTransport.php');
$pieces=part($editor,'function monitorEditorTelegram(','function readMax(')
    .part($editor,'function photoSignature(','const TV1582_MAX_RECORD')
    .part($editor,'function priceObservationMetadata(','// END MONITOR_PRICE_LINK_V1')
    .part($editor,'function monitorEditorRetainedRestore(',"try {\n    if(PHP_SAPI")
    .part($driver,'function hook_attempt_photo(','function hook_attempt_compare(')
    .'final class ChannelPostButtonTransport {'.part($button,'public static function buttonUrl(','private function identity(').'}'
    .'final class TelegramDeliveryStore extends LocalStore {'
    .part($store,'private const CHANNELS','private const ROOT')
    .part($store,'public static function assertCurrent(','/** Read only the old')
    .substr($store,strpos($store,'public static function checkedMessage('));
check(!preg_match('/curl_|proc_open|file_put_contents|fopen|api.telegram.org|networkRequest\(/',$pieces),'I/O in fixture');
eval('declare(strict_types=1);'.$pieces);
function iso(int $at):string{return gmdate('Y-m-d\TH:i:s\Z',$at);}
function sha(string $s):string{return hash('sha256',$s);}
function snapshot(int $tv,int $generated,int $price):array{
    $o=['tourvisorHotelId'=>$tv,'departureId'=>1,'adults'=>2,'childrenCount'=>0,'currency'=>'RUB','nights'=>6,
        'tourId'=>'fixture','roomType'=>'sea view','mealId'=>3,'departureDate'=>gmdate('Y-m-d',$generated+40*86400),
        'price'=>$price,'source'=>'scheduled_monitor','priceKind'=>'listing_observation','ageSecondsAtExport'=>0,
        'expiresAt'=>iso($generated+850),'currentPriceVerified'=>false,'fullPackagePriceVerified'=>false,
        'availabilityVerified'=>false,'fuelIncluded'=>null,'searchId'=>'search','observationId'=>$generated,'countryId'=>1,
        'roomId'=>1,'operatorId'=>2,'fuelCharge'=>0,'observedAtRaw'=>iso($generated)];
    $keys=['tourvisorHotelId','tourId','searchId','observationId','departureId','countryId','departureDate','nights','adults',
        'childrenCount','mealId','roomId','roomType','operatorId','price','fuelCharge','currency','observedAtRaw','source','priceKind'];
    $d=[];foreach($keys as $k)$d[$k]=$o[$k];
    $o['recordId']=sha(json_encode($d,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
    return ['format'=>'anytour-hotel-monitor-prices-v1','observationWindowHours'=>36,'identityNamespace'=>'tourvisor',
        'source'=>'scheduled_monitor','supplierRequests'=>0,'writes'=>0,'timeBasis'=>'database-relative; stored observation timezone is not asserted',
        'sourceUrl'=>'https://anytoour.ru/data/hotel-monitor-prices-read-v1.php','scope'=>['tourvisorHotelIds'=>[$tv],
            'departureId'=>1,'adults'=>2,'childrenCount'=>0,'currency'=>'RUB','nightsFrom'=>5,'nightsTo'=>14,
            'dateFrom'=>gmdate('Y-m-d',$generated+86400),'dateTo'=>gmdate('Y-m-d',$generated+120*86400)],
        'item'=>['tourvisorHotelId'=>$tv,'state'=>'observed','offers'=>[$o]],'generatedAt'=>iso($generated)];
}
final class ChannelPostRuntime {
    public static function identity($platform):array{
        check($platform==='telegram','unrelated platform');
        return ['project_key'=>'anytour','bot_key'=>$GLOBALS['fault']==='identity'?'wrong':'anyru_bot','bot_url'=>'https://t.me/anyru_bot'];
    }
}
final class ConversationDb {public static function connection():int{return 1;}}
final class ChannelPostRegistryService{
    public function __construct($db){}
    public function publication($id):array{check($id===$GLOBALS['pub']['publication_id'],'wrong publication');return $GLOBALS['pub'];}
    public function resolveToken($project,$platform,$bot,$token):array{
        check([$project,$platform,$bot,$token]===['anytour','telegram','anyru_bot',$GLOBALS['pub']['start_payload']],'token');
        return $GLOBALS['pub'];
    }
    public function registerPublication($project,$platform,$bot,$channel,$mid,$snap):array{
        global $pub;
        check([$project,$platform,$bot,$channel,$mid]===['anytour','telegram','anyru_bot','-1002262666616',$pub['external_message_id']],'route');
        if($GLOBALS['fault']==='registration')throw new RuntimeException('fixture_registration');
        $pub['snapshot']=$snap;$pub['version_id']++;return $pub;
    }
}
class LocalStore{
    public static function records($db,array $scope):array{
        global $pub,$fault;
        $tv=array_key_first($scope);
        $row=array_diff_key($pub,['snapshot'=>true,'channel'=>true])+['snapshot_json'=>json_encode($pub['snapshot'],JSON_THROW_ON_ERROR),
            'channel_source'=>1,'source_id'=>1,'source_active'=>1,'channel_active'=>1,'config_version'=>2,'busy'=>(int)($fault==='busy'),
            'canonical_bot_username'=>'anyru_bot','post_channel_id'=>10,'bot_url'=>'https://t.me/anyru_bot','receipt_json'=>'{}',
            'button_text'=>'✈️ Узнать стоимость тура'];
        return [$tv=>[$row]];
    }
    public static function checkChannel($registry,$s,$row):?array{
        if($GLOBALS['fault']==='rights')throw new RuntimeException('denied');return null;
    }
    public static function page(array $s):string{
        global $pub,$fault;
        $text=htmlspecialchars($pub['snapshot']['text'],ENT_QUOTES,'UTF-8');
        $button=ChannelPostButtonTransport::buttonUrl($pub);
        if($fault==='caption')$text.='!';
        if($fault==='button')$button.='wrong';
        $text=preg_replace('~(От [0-9 ]+ ₽)~u','<a href="'.$button.'">$1</a>',$text);
        return '<div data-post="any_toour/'.$s['mid'].'"><div class="tgme_widget_message_text">'.str_replace("\n",'<br>',$text)
            .'</div><a href="'.$s['url'].'" class="tgme_widget_message_photo_wrap 12345678 123_345"></a>'
            .'<a href="'.$button.'" class="tgme_widget_message_inline_button">✈️ Узнать стоимость тура</a></div>';
    }
    public static function evidence(array $intent,?array $write=null):array{
        global $evidence,$fault;
        $key=tg279Hash($intent);
        if($write!==null){check(!isset($evidence[$key]),'repeated evidence');$evidence[$key]=$write;}
        $value=$evidence[$key];
        if($fault==='evidence')$value[0]['caption'].='!';
        return [tg279Hash($value),$value];
    }
}
function hook_append($lock,array $state):void{
    check(is_resource($lock),'lock');
    $GLOBALS['durable']=json_decode(json_encode($state,JSON_THROW_ON_ERROR),true,64,JSON_THROW_ON_ERROR);
}
function durable($lock,$state):void{}
function hook_journal($op):?array{return $GLOBALS['history'][$op]??null;}
function hook_context($row,$registry,$pre,$only,&$prior):array{
    global $pub,$history;
    check($only===true,'non-telegram context');
    $prior=reset($history);
    hook_need(monitor_hook_telegram_caption_allowed($pub,$row,'telegram',$prior),'manual_change');
    return ['telegram'=>$pub];
}
function hook_original_proofs($row,$only):array{
    global $pub;check($only===true,'paired proof');
    return ['telegram'=>['publication_id'=>$pub['publication_id'],'message_id'=>$pub['external_message_id']]];
}
function hook_runtime():string{return 'fixture';}
function v2_data_db():int{return 1;}
function price_vitrine_db_snapshot($db,$ids,$now):array{
    global $receipt,$entry,$fault;
    return ['generation'=>$fault==='race'?sha('next'):$receipt['generation'],'source_epoch'=>$receipt['source_epoch'],
        'entries'=>[$ids[0]=>$fault==='unread_final'?null:$entry]];
}
final class HotelOfferFeed{
    public static function snapshot($n,$x):array{
        global $fault,$tv;
        $result=TelegramDelivery::read(time()+200)[0];
        if($fault==='xml_last_unread'){
            foreach($result['items'] as &$item)if($item['tourvisorHotelId']===$tv)$item['state']='unread';
            unset($item);
        }
        return $result;
    }
}
final class TelegramDelivery{
    public static function read($until):array{
        global $tv,$entry,$fault,$row;
        $items=[];foreach(TelegramDeliveryRoutes::all() as $id=>$url)$items[$id]=['tourvisorHotelId'=>$id,'state'=>'no_fresh_observation','offers'=>[]];
        $line=['id'=>'tg_'.$tv,'url'=>$row['posts']['telegram'],'revision'=>sha('xml'),'price'=>null,'block'=>''];
        if(isset($entry['minimum'])){
            $items[$tv]=$entry['snapshot']['item'];$o=$items[$tv]['offers'][0];
            $line['price']=$o['price'];$line['block']=tg279Price($tv,$o,$entry['snapshot']['generatedAt'],time())['block'];
        }
        if($fault==='xml_unread')$items[$tv]['state']='unread';
        $snapshot=['revision'=>sha('xml'),'items'=>array_values($items),'generatedAt'=>$entry['snapshot']['generatedAt']??iso(time())];
        $other=$line;if($fault==='xml')$other['price']=99;
        return [$snapshot,[$tv=>$line],[$tv=>$other]];
    }
}
function requestStub(string $method,array $body,bool $withdraw):array{
    global $pub,$durable,$tv,$fault,$calls;
    check($method==='editMessageCaption' && $body['chat_id']==='-1002262666616'
        && (string)$body['message_id']===$pub['external_message_id'],'out of scope');
    check($withdraw?isset($durable['telegram_withdrawal'][$tv]['intent']):isset($durable['telegram_pending'][$tv]['withdrawal_pin']),'missing durable intent');
    $calls[]=$body;
    if($fault==='timeout')throw new RuntimeException('fixture_timeout');
    if($fault==='limit')return ['http'=>429,'data'=>['error_code'=>429,'parameters'=>['retry_after'=>301]]];
    $msg=$pub['snapshot']['raw_body'];$msg['caption']=$body['caption'];$msg['edit_date']=time()-2;
    $msg['caption_entities']=json_decode($body['caption_entities'],true);
    $msg['reply_markup']=json_decode($body['reply_markup'],true);
    if($fault==='photo')$msg['photo'][0]['file_unique_id']='other';
    return ['http'=>200,'data'=>['ok'=>true,'result'=>$msg]];
}
function price_editor_tg($method,$body):array{return requestStub($method,$body,true);}
function tg($method,$body):array{return requestStub($method,$body,false);}
function hook_measure(&$out,$stage,$fn):mixed{return $fn();}
function hook_attempt_post_readback($registry,$platform,$plan,$record,$version=null,$until=null):string{
    global $pub;
    check($platform==='telegram','provider');
    $sha=sha($pub['snapshot']['text']);
    if($version===null && $sha===$plan['old'] && $plan['version_id']===$pub['version_id'])return 'old';
    if($version===$pub['version_id'] && $sha===$plan['target'] && $pub['snapshot']['metadata']['monitor_price_record_id']===$record)return 'target';
    return 'other';
}
// Execute the child editor's real acceptance and baseline checks after the
// in-memory publisher has withdrawn and verified the version. Each simulated
// process gets isolated approval constants, as in test-monitor-price-observed-prior.
function retainedGuard(array $constants,array $r,array $p,array $monitorPrice):void {
    global $editor,$retainedCases;
    $tv=$r['tourvisor_hotel_id'];$platform='telegram';$monitorMode=$telegramDelivery=true;
    $r=array_replace($r,$r['channel_texts']['telegram']);
    $guard=part($editor,'$acceptVersion=static function(','            $p=$registry->publication($id);need(');
    $kind=isset($r['legacy_proof'])?'legacy':'caption';
    $baseline=part($editor,"if(!defined('APPROVED_TG_RETAINED_RESTORE') && (\$p['snapshot']['metadata']['monitor_price_record_id']",
        "            }\n".($kind==='legacy'?'            if($captionProofs!==null)':"            \$key=\$platform.':'.\$r['key'];"));
    if($kind==='caption')$baseline=substr($baseline,strrpos($baseline,"if(!defined('APPROVED_TG_RETAINED_RESTORE')"));
    check(str_contains($baseline,'monitor_price_'.$kind.'_initial_caption_matches(')
        && !preg_match('/curl_|proc_open|fopen|networkRequest|registry->|file_put_contents/',$guard.$baseline),'editor guard');
    $pins=['APPROVED_MANIFEST_SHA256','APPROVED_PRICE_TELEGRAM_MANIFEST','APPROVED_TG_RETAINED_RESTORE','APPROVED_TG_OBSERVED_PRIOR'];
    $changed=$p;$changed['snapshot']['text'].='!';
    $other=$p;$other['snapshot']['metadata']['source_event_id']='withdraw-v1:999:100:'.sha('other');
    $same=$p;$same['snapshot']['metadata']['source_event_id']='withdraw-v1:'.$tv.':'.($p['version_id']-1).':'.$monitorPrice['record_id'];
    $drift=$p;$drift['version_id']++;
    $live=$p;$live['snapshot']['metadata']['monitor_price_record_id']=sha('active');
    $reassigned=$p;$reassigned['publication_id']++;
    foreach(['missing','wrong','mixed','receipt','manifest','matched','manual','event','same','version','active','reassigned'] as $test){
        $aliases=array_map(fn($k)=>$k.'_'.$tv.'_'.$test,$pins);
        $receiptExisted=$test==='receipt';
        $current=match($test){'manual'=>$changed,'event'=>$other,'same'=>$same,'version'=>$drift,'active'=>$live,'reassigned'=>$reassigned,default=>$p};
        $approval=$constants[$pins[2]];
        if($current!==$p&&$test!=='version')
            $approval=tg279Hash([$constants[$pins[0]],$tv,$current['publication_id'],$current['version_id'],$current['snapshot']]);
        define($aliases[0],$constants[$pins[0]]);
        define($aliases[1],$test==='manifest'?sha('bad'):$constants[$pins[1]]);
        if($test!=='missing')define($aliases[2],$test==='wrong'?sha('bad'):$approval);
        if($test==='mixed')define($aliases[3],$constants[$pins[0]]);
        eval(str_replace($pins,$aliases,$guard));
        $ok=$acceptVersion($current,$platform,$r['new_text']);
        if($ok){
            try{eval(str_replace($pins,$aliases,$baseline));}
            catch(RuntimeException $failure){$ok=false;}
        }
        check($ok===($test==='matched'),'retained editor '.$tv.' '.$test);
        if($test==='matched'){
            check(!$acceptVersion($p,'max',$r['new_text'])&&!$acceptVersion($p,'telegram',$r['new_text'].'!'),'scope');
            $retainedCases[]=$tv;
        }
    }
}
function hook_child($code,$constants):array{
    global $history,$pub,$row,$tv;
    $raw=base64_decode($constants['MANIFEST_BASE64'],true);
    $input=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
    $texts=$input['rows'][0]['channel_texts'];
    check(array_keys($texts)===['telegram'] && $texts['telegram']['old_text']===$pub['snapshot']['text']
        && $texts['telegram']['expected_version_id']===$pub['version_id']
        && $texts['telegram']['expected_post_url']===$pub['snapshot']['post_url']
        && sha($raw)===$constants['APPROVED_PRICE_TELEGRAM_MANIFEST'],'restore scope');
    $min=monitor_price_observation($input['monitor_snapshot'],$tv,time());
    if(isset($row['legacy_proof'])||isset($row['caption_proof']))retainedGuard($constants,$input['rows'][0],$pub,$min);
    else check(!isset($constants['APPROVED_TG_RETAINED_RESTORE']),'unexpected retained grant');
    $plan=editorPlan($row,$min,$pub);
    check($texts['telegram']['new_text']===$plan['text'],'non-canonical');
    $key='telegram:'.$row['key'];
    $state=['operation'=>$input['operation'],'manifest_hash'=>sha($raw),'monitor_snapshot'=>$input['monitor_snapshot'],
        'feed_binding'=>$row['feed_binding'],'configs'=>[],'posts'=>[$key=>['state'=>'edit_started','plan'=>$plan]]];
    $out=['content_edit_attempts'=>0,'post_write_attempts'=>0];
    $saved=monitorEditorTelegram(null,$state,$key,$plan,$pub,['channel'=>'-1002262666616','bot'=>'anyru_bot'],
        $pub['channel'],$input,$min,true,new ChannelPostRegistryService(1),null,$out);
    $state['posts'][$key]['state']='confirmed';
    $state['posts'][$key]['receipt']=safeResult($saved,$plan)+['price_link_verified'=>true,'price_link_url'=>$plan['price_link']['url']];
    $state['complete']=true;$history[$state['operation']]=$state;
    return [];
}
function editorPlan(array $row,array $min,array $p):array{
    $text=monitor_hook_draft($row['templates']['telegram'],$min);
    return ['platform'=>'telegram','message_id'=>$p['external_message_id'],'publication_id'=>$p['publication_id'],
        'logical_id'=>$row['logical_id'],'old_version_id'=>$p['version_id'],'post_url'=>$row['posts']['telegram'],
        'photo_signature'=>'telegram:media','text'=>$text,'monitor_price'=>$min,'update_text'=>true,
        'price_link'=>monitorEditorPriceLink($text,'telegram',ChannelPostButtonTransport::buttonUrl($p))];
}
function initialize(string $issue):void{
    global $tv,$pub,$row,$state,$fault,$entry,$calls,$evidence,$history,$totalPace;
    $fault=$issue;$calls=$evidence=[];$totalPace=0;
    $entry=['deferred'=>'no_fresh_observation'];
    $pub=['platform'=>'telegram','project_key'=>'anytour','state'=>'sent','channel_id'=>'-1002262666616',
        'bot_key'=>'anyru_bot','start_payload'=>'p_'.str_repeat('t',24),'channel'=>['bot_url'=>'https://t.me/anyru_bot'],
        'source_key'=>'tg_anytour_msk','external_message_id'=>basename($row['posts']['telegram']),
        'version_id'=>100,'publication_id'=>$tv+5000];
    if(isset($row['legacy_proof'])||isset($row['caption_proof'])){
        $ctx=($row['legacy_proof']??$row['caption_proof'])['contexts']['telegram'];
        $pub['publication_id']=$ctx['publication_id'];$pub['version_id']=$ctx['baseline_version_id']??$ctx['version_id'];
    }
    $old=snapshot($tv,time()-($fault==='young'?100:145000),350000);
    $prior=monitor_price_observation($old,$tv,monitor_price_time($old['generatedAt']));
    $plan=editorPlan($row,$prior,$pub);$pub['version_id']++;
    $msg=['chat'=>['id'=>-1002262666616,'type'=>'channel','username'=>'any_toour'],'message_id'=>(int)$pub['external_message_id'],
        'date'=>time()-300000,'edit_date'=>time()-129650,'caption'=>$plan['text'],'caption_entities'=>$plan['price_link']['telegram_entities'],
        'photo'=>[['file_unique_id'=>'media','file_id'=>'fixture','width'=>600,'height'=>400]],
        'reply_markup'=>['inline_keyboard'=>[[['url'=>ChannelPostButtonTransport::buttonUrl($pub),'text'=>'✈️ Узнать стоимость тура']]]]];
    $snap=ChannelPostIncomingAdapter::telegramSnapshot($msg);
    $snap['metadata']=priceObservationMetadata($snap['metadata'],[],$prior);
    $pub['snapshot']=$snap;
    $r=safeResult($pub,$plan)+['price_link_verified'=>true,'price_link_url'=>$plan['price_link']['url']];
    $op=monitor_price_operation($prior);
    $history=[$op=>['operation'=>$op,'manifest_hash'=>sha('old'),'monitor_snapshot'=>$old,'feed_binding'=>$row['feed_binding'],
        'complete'=>$fault!=='incomplete','configs'=>[],'posts'=>['telegram:'.$row['key']=>['state'=>'confirmed','plan'=>$plan,'receipt'=>$r,
            'provider_write_attempts'=>1,'provider_response'=>['http'=>200,'data'=>['ok'=>$fault!=='old_response','result'=>$msg]]]]]];
    $state=['schema'=>1,'pending'=>null,'telegram_ads'=>['scope'=>TelegramDeliveryRoutes::digest()],
        'telegram_confirmed'=>[$tv=>delivery_mark($prior)],'unrelated_max'=>sha('no changes')];
    if($fault==='hold')$state['holds'][$tv]=['reason'=>'blocked'];
    if($fault==='prior_pending')$state['telegram_pending'][$tv]=['reason'=>'unknown'];
    if($fault==='verify')$state['telegram_verify'][$tv]=['pin'=>sha('pending')];
    if($fault==='old_mark')$state['telegram_confirmed'][$tv]['price']++;
    if($fault==='manual')$pub['snapshot']['text'].='!';
    if($fault==='changed_photo')$pub['snapshot']['attachments'][0]['file_unique_id']='other';
    if($fault==='old_version')$pub['version_id']++;
}
function addMaxHold(string $issue=''):string{
    global $state,$history,$row,$tv;
    $at=time()-240000;$record=sha('max-only-'.$tv);$op='commercial-monitor-price-h'.$tv.'-'.$record;
    $child=['operation'=>$op,'manifest_hash'=>sha('old-max'),'configs'=>[],'feed_binding'=>$row['feed_binding'],
        'posts'=>[['provider_write_attempts'=>1,'edit_request_start_ms'=>($at-2)*1000,'state'=>'text_edit_returned',
            'plan'=>['platform'=>'max','post_url'=>$row['posts']['max'],'monitor_price'=>['tourvisor_hotel_id'=>$tv,'record_id'=>$record]]]]];
    if($issue==='mixed' || $issue==='telegram'){
        $other=$child['posts'][0];$other['state']='edit_started';$other['plan']['platform']='telegram';
        $other['plan']['post_url']=$row['posts']['telegram'];
        if($issue==='telegram')$child['posts']=[];
        $child['posts'][]=$other;
    }
    if($issue==='rebound')$child['feed_binding']['posts']['telegram'].='9';
    if($issue==='receipt')$child['posts'][0]['receipt']=['platform'=>'telegram'];
    if($issue==='delivery')$child['channel_delivery']=['platform'=>'telegram'];
    if($issue==='feed')$child['feed_operation']='pending';
    if($issue==='complete')$child['complete']=true;
    if($issue==='completed')$state['completed'][$tv]=['operation'=>$op];
    $h=['operation'=>$op,'reason'=>'unconfirmed_provider_attempt_unchanged','created_at'=>gmdate('c',$at),
        'evidence_sha256'=>monitor_hook_attempt_evidence_hash($child)];
    if($issue==='recent')$h['created_at']=gmdate('c');
    if($issue==='reason')$h['reason']='partial_write_or_readback_unavailable';
    if($issue==='changed')$child['manifest_hash']=sha('changed');
    if($issue!=='missing')$history[$op]=$child;
    $state['holds'][$tv]=$h;
    return $op;
}
// Only the private digest is represented by a fixture. The real parser and
// complete hold, mark, earlier edit, restoration editor and verifier still run.
function hook_read(string $path):string{
    if(isset($GLOBALS['testRaw'][$path]))return $GLOBALS['testRaw'][$path];
    check($path==='/var/www/anytoour/data/channel-post-operations/'.MONITOR_TV1582_OPERATION.'/receipt.jsonl','unexpected path');
    return $GLOBALS['raw1582']??'';
}
function monitor_tv1582_retained_child_hash(string $raw):string{
    return $raw===($GLOBALS['fixture1582']??null)?'faf19be49c5659c9c4aaa53f17ab47956b3e2c8033f39f29bc35153d51c3a059':sha($raw);
}
function addHistorical():string{
    global $state,$tv,$history,$row;
    $at=time()-240000;
    $state['telegram_confirmed'][$tv]['at']=gmdate('c',time()-144900);
    if($tv===630){
        $state['tv630_hold']=monitor_hook_tv630_proof();
        // Real approved caption is private. Never skip its hash check.
        return $state['tv630_hold']['operation'];
    }
    $op=$tv===1582?MONITOR_TV1582_OPERATION:'commercial-monitor-price-h68661-'.sha('68661');
    $record=substr($op,-64);
    $plan=['platform'=>'max','post_url'=>$row['posts']['max'],'publication_id'=>380,
        'message_id'=>'mid.ffffb6caf0606fed01a1a3748c2128f9','monitor_price'=>['tourvisor_hotel_id'=>$tv,'record_id'=>$record]];
    $child=['operation'=>$op,'manifest_hash'=>'7ad09022bbf0f7a68e652036770f8a3d622b4c6e7aa1a2c548296bc9a63f9770',
        'configs'=>[],'feed_binding'=>$row['feed_binding'],'monitor_snapshot'=>['item'=>['offers'=>[['recordId'=>$record]]]],
        'posts'=>['max:'.$row['key']=>['state'=>'text_edit_returned','plan'=>$plan,'provider_write_attempts'=>1,
            'provider_edit_returned'=>true,'edit_request_start_ms'=>($at-2)*1000,
            'button_result'=>['state'=>'requires_attention','reason'=>'provider_read_failed','reconcile_only'=>false,
                'receipt'=>['request_count'=>2,'write_attempts'=>0]]]]];
    if($tv===1582){
        $GLOBALS['fixture1582']=$GLOBALS['raw1582']=str_repeat("{}\n",3).json_encode($child,JSON_THROW_ON_ERROR)."\n";
        $state['tv1582_hold']=['pending'=>['tourvisor_hotel_id'=>1582,'operation'=>$op,'phase'=>'post_started',
            'child_failure'=>['exit_code'=>2,'error'=>'max_read_failed']],
            'proof'=>['replacement_record'=>sha('new'),'child_sha256'=>monitor_tv1582_retained_child_hash($GLOBALS['raw1582']),
                'max_version'=>19357,'telegram_version'=>18662],'verified_at'=>gmdate('c',$at)];
    }else{
        check($tv===68661,'historical fixture scope');
        $state['holds'][$tv]=['operation'=>$op,'created_at'=>gmdate('c',$at),
            'reason'=>'partial_write_or_readback_unavailable','evidence_sha256'=>monitor_hook_attempt_evidence_hash($child)];
    }
    $history[$op]=$child;
    return $op;
}
function cycle(int $pass):void{
    global $state,$lock,$tv,$entry,$roster,$out,$receipt,$pace,$permit,$fault;
    $now=time();$epoch=$now-600+min($pass,5)*100;
    $entries=array_fill_keys(array_keys(array_diff_key(TelegramDeliveryRoutes::all(),array_flip(TelegramPriceRoster::CONFLICTS))),null);
    $entries[$tv]=$entry;
    $generation=sha($fault==='same_generation'?'one':(string)$pass);
    $receipt=['schema'=>1,'kind'=>'ready-generation-v2','generation'=>$generation,'source_epoch'=>$epoch,
        'scope_sha256'=>price_ready_pass_scope(array_keys($entries)),'record_marks_sha256'=>tg279Hash($entries),
        'started_at'=>gmdate('c',$now),'admit_until'=>$epoch+840,'deadline'=>$epoch+900];
    $receipt['receipt_sha256']=price_ready_pass_digest($receipt);
    $out=['ready_plan_sha256'=>$receipt['record_marks_sha256'],'vitrine_generation'=>$receipt['generation']];
    $state=price_ready_pass_begin($state,$receipt,hash_file('sha256',__DIR__.'/monitor-price-delivery.php'),$now);
    TelegramWithdrawal::run($roster,$entries,$state,$lock,$out,$receipt,$permit,'fixture',$pace,$receipt['admit_until']);
}
function endCycle():void{
    global $state,$receipt;
    $state=price_ready_pass_finish($state,$receipt,false,time());
}
function restoreCase():void{
    global $state,$tv,$row,$receipt,$lock,$out,$entry,$permit,$pace;
    $deferred=[];
    delivery_telegram($row,$entry['snapshot'],$entry['minimum'],$state,$lock,'fixture',$receipt,$permit,$out,
        $receipt['admit_until'],null,$deferred,$pace);
}
$permit=static function(?array &$approval=null):int{
    $approval=['telegram_ads'=>$GLOBALS['fault']!=='revoked','feed55_approved'=>true];
    return time()+800;
};
$pace=static function(bool $charged,?int $at=null):void{if($charged)++$GLOBALS['totalPace'];};
$roster=array_merge(json_decode(gzdecode(file_get_contents(__DIR__.'/monitor-price-expanded-roster-20261111.json.gz')),true)['rows'],
    json_decode(file_get_contents(__DIR__.'/monitor-price-feed55-approved-20261208.json'),true)['rows']);
$lock=fopen('php://memory','w+b');
$positive=0;$negative=0;
$byId=array_column($roster,null,'tourvisor_hotel_id');
$ads=TelegramDeliveryRoutes::additional();
$direct=array_diff_key($byId,monitor_price_owner_excluded(),$ads);
$scope=new ReflectionMethod(TelegramWithdrawal::class,'scope');
$route=new ReflectionMethod(TelegramWithdrawal::class,'route');
$empty=new ReflectionMethod(TelegramWithdrawal::class,'emptyText');
check(count($direct)===687,'independent primary scope');
if(!defined('PRICE_TG_ORIGINALS')){
    check($scope->invoke(null,$roster)===$direct,'copy appeared before renderer transition');
    // Simulated reviewed transition covering unavailable, XML and moved copies.
    $originals=[
        132 => [1793, 78], 2493 => [1797, 661], 4181 => [1798, 555],
        43676 => [1800, 642], 70048 => [1795, 523], 73974 => [1801, 207],
        236 => [1074, 1110], 240 => [501, 22], 358 => [328, 65],
        393 => [1083, 85], 497 => [1057, 597], 1260 => [288, 548],
        1273 => [1098, 355], 1589 => [1089, 1106], 2458 => [1272, 686],
        2522 => [1120, 1049], 2794 => [768, 1056], 3405 => [1760, 158],
        17595 => [862, 455], 26844 => [799, 1048], 43689 => [884, 878],
        61760 => [1714, 373], 64918 => [1020, 1046], 70030 => [982, 517],
        73082 => [588, 1025], 118475 => [1780, 194],
    ];
    // The four repaired copies must remain on their own active routes.
    if(in_array('--retained16',$argv,true))foreach([240,497,3405,118475] as $id)unset($originals[$id]);
    define('PRICE_TG_ORIGINALS',$originals);
}
$active=$direct+array_intersect_key($byId,PRICE_TG_ORIGINALS);
check(count($active)===687+count(PRICE_TG_ORIGINALS)
    && $scope->invoke(null,array_reverse($roster))===array_intersect_key(array_reverse($byId,true),$active),
    'restored scope changed on FIFO rotation');
$public=array_diff_key(TelegramDeliveryRoutes::publicMap(),monitor_price_owner_excluded(),array_flip(TelegramPriceRoster::CONFLICTS));
$extra=[];
foreach($ads as $id=>$item)if(isset($public[$id])&&TelegramDeliveryRoutes::blankAllowed($item,
        ['telegram_ads'=>['scope'=>TelegramDeliveryRoutes::digest(),'baseline'=>[$id=>sha('pin')]]]))$extra[$id]=$item;
$retained=in_array('--retained16',$argv,true);
if($retained)foreach([240,497,3405,118475] as $id){
    check(isset($extra[$id]) && $public[$id]===$extra[$id]['url'] && !isset($active[$id]),'repaired copy moved');
}
check(count($public)===1292 && count($active)===($retained?709:713) && count($extra)===($retained?583:579)
    && !array_intersect_key($extra,$active) && array_keys(array_diff_key($public,$active,$extra))===[],
    'complete disjoint active coverage');
$normalized=0;
foreach($byId as $id=>$item){
    $requested=$item['posts']['telegram'];
    if(!isset($active[$id])){
        $denied=false;
        try{$route->invoke(null,$item);}catch(RuntimeException $e){$denied=$e->getMessage()==='tg279_withdraw_route';}
        check($denied,'non-primary route admitted '.$id);
        continue;
    }
    $spec=$route->invoke(null,$item);
    check($spec===['tv'=>$id,'mid'=>(int)basename($requested),'cid'=>10,'url'=>$requested],'wrong primary '.$id);
    check(!TelegramWithdrawal::restoredOriginal($id,$requested.'0'),'different original');
    $old=snapshot($id,time()-150000,350000);
    $prior=monitor_price_observation($old,$id,monitor_price_time($old['generatedAt']));
    $text=monitor_hook_draft($item['templates']['telegram'],$prior);
    $blank=$empty->invoke(null,$item);
    check(str_replace("\n\n".TelegramPricePreview::terms($text,true),'',$text,$n)===$blank && $n===1,'template '.$id);
    if(preg_match('/all\s*inclusive|вс[её]\s+включено/iu',$item['templates']['telegram']))++$normalized;
}
check($normalized>=96,'meal normalization untested');
foreach(['templates','feed_binding','posts','key']as $key){
    $swapped=$byId[110];$swapped[$key]=$byId[124][$key];$denied=false;
    try{$route->invoke(null,$swapped);}catch(RuntimeException $e){$denied=$e->getMessage()==='tg279_withdraw_route';}
    check($denied,'row change permitted '.$key);++$negative;
}
$retainedCases=[];
// Owner exclusions are retained in the archive but cannot trigger a withdrawal or restoration.
foreach([342,2948,37165,2984,7898,12170,42509,118713,22940,24744,28668] as $tv){
    $row=$byId[$tv];initialize('');addMaxHold();
    $savedHold=$state['holds'];
    for($i=1;$i<=5;++$i){cycle($i);endCycle();}
    check(!$calls&&empty($state['telegram_withdrawal'])&&$state['holds']===$savedHold,'excluded archive edited '.$tv);
    ++$negative;
}
$trial=[22836,110,124,165,1579,469,498,1971,1981,386,67910,68323,66198];
$trial=array_merge($trial,array_keys(PRICE_TG_ORIGINALS),[1582,68661]);
if(in_array('--all',$argv,true))$trial=array_keys($active);
foreach($trial as $tv){
    $row=$byId[$tv];
    initialize('');
    if(in_array($tv,[630,2591,66860],true))continue; // Actual private proofs cannot be reproduced here.
    $historical=in_array($tv,[1582,68661],true);
    if($historical)addHistorical();
    $special=$state['tv1582_hold']??null;
    if(isset(PRICE_TG_ORIGINALS[$tv])){
        $copy=$ads[$tv];
        $state['telegram_ads']['held'][$tv]=isset($copy['hold'])?'roster_'.$copy['hold']:'prior_missing';
        if($tv===3405)$state['telegram_ads']['pending'][$tv]=['url'=>$copy['url'],'tv'=>$tv,
            'publication_id'=>$copy['publication'],'plan'=>sha('old copy intent')];
        if($tv===1260)$state['telegram_ads']['previous'][$tv]=['url'=>$copy['url'],'hotel'=>$tv,
            'platform'=>'telegram','state'=>'verified','next_hash'=>$copy['text']];
        if($tv===70030)$state['telegram_ads']['confirmed'][$tv]=['url'=>$copy['url'],'tv'=>$tv,
            'publication_id'=>$copy['publication'],'mid'=>$copy['mid'],'state'=>'verified'];
        if($tv===132)$history[array_key_first($history)]['feed_binding']=monitor_hook_apply_telegram_redirect($row)['feed_binding'];
    }
    $savedAds=$state['telegram_ads'];
    $guarded=$tv===22836;
    if($tv===22836)$state['telegram_confirmed'][$tv]['at']=gmdate('c',time()-129650);
    if($guarded)$held=addMaxHold();
    if(!$historical&&!$guarded&&$positive<8)unset($state['telegram_confirmed'][$tv]);
    $savedHold=$state['holds']??[];
    cycle(1);endCycle();check(!$calls,'first negative');
    $entry=null;cycle(2);endCycle();
    $entry=['deferred'=>'no_fresh_observation'];cycle(3);endCycle();
    check(!$calls,'unread did not interrupt streak');
    cycle(4);endCycle();
    check(count($calls)===1 && array_key_exists('registered',$state['telegram_withdrawal'][$tv]??[]),
        'registration failed for '.$tv.' '.json_encode($out));
    $without=$pub['snapshot']['text'];
    check(!preg_match('/Цена найдена мониторингом|💰|₽/u',$without) && !isset($pub['snapshot']['metadata']['monitor_price_record_id']),'price residue');
    if($positive%2===0)unset($state['telegram_withdrawal'][$tv]['registered']);
    if($guarded){
        $save=[$state,$history];$history[$held]['manifest_hash']=sha('changed');cycle(5);endCycle();
        check(!isset($state['telegram_withdrawal'][$tv]['confirmed']) && count($calls)===1,'changed evidence confirmed');
        [$state,$history]=$save;++$negative;
    }
    cycle(5);endCycle();
    check(isset($state['telegram_withdrawal'][$tv]['confirmed']) && count($calls)===1,'verification failed '.json_encode($out));
    // Include a record observed in the edit second, and one arriving while the request was in flight.
    $editAt=$pub['snapshot']['raw_body']['edit_date'];
    $when=match($positive%3){0=>$editAt,1=>$editAt-1,default=>time()};
    $new=snapshot($tv,$when,$positive%2===0?350000:410000);
    $entry=['snapshot'=>$new,'minimum'=>monitor_price_observation($new,$tv,time())];
    cycle(6);
    foreach(['xml_last_unread','evidence','busy','caption','button','race','unread_final','xml','xml_unread','pin','reassigned','history'] as $fault){
        $save=[$state,$pub,$history];
        if($fault==='pin')$state['telegram_withdrawal'][$tv]['confirmed']=sha('different');
        if($fault==='reassigned')$pub['version_id']++;
        if($fault==='history')$history[array_key_first($history)]['complete']=false;
        $denied=false;try{restoreCase();}catch(RuntimeException|TypeError){$denied=true;}
        check($denied && count($calls)===1 && !isset($state['telegram_pending'][$tv]),'unsafe restore '.$fault);
        [$state,$pub,$history]=$save;++$negative;
    }
    $fault='';
    if($guarded){
        foreach(['removed','replaced','mixed','changed'] as $issue){
            $save=[$state,$history];
            if($issue==='removed')unset($state['holds'][$tv]);
            elseif($issue==='replaced')$state['holds'][$tv]['created_at']=gmdate('c',time()-230000);
            else addMaxHold($issue);
            $denied=false;try{restoreCase();}catch(RuntimeException){$denied=true;}
            check($denied && count($calls)===1 && empty($state['telegram_pending']),'unsafe restoration '.$issue);
            [$state,$history]=$save;++$negative;
        }
    }
    foreach(['generation'=>sha('4'),'source_epoch'=>$state['ready_cycle_previous']['receipt']['source_epoch']-200] as $property=>$value){
        $save=[$state,$receipt];
        $receipt[$property]=$value;
        unset($receipt['receipt_sha256']);$receipt['receipt_sha256']=price_ready_pass_digest($receipt);
        $state['ready_cycle']['receipt']=$receipt;$state['ready_cycle']['id']=price_ready_pass_slot($receipt);
        $denied=false;try{restoreCase();}catch(RuntimeException $e){$denied=$e->getMessage()==='tg279_withdraw_old_observation';}
        check($denied && count($calls)===1,'admitted previous generation '.$property);++$negative;
        [$state,$receipt]=$save;
    }
    if($historical){
        $gate=null;$eligible=static function($s)use(&$gate,$row,$receipt){
            return delivery_historical_telegram_scope($s,$row,$receipt,static fn($r)=>$r,$gate)!==null;
        };
        check($eligible($state),'new historical turn');
        $bad=$state;unset($bad['telegram_withdrawal'][$tv]['confirmed']);
        check(!$eligible($bad),'unverified withdrawal');
        $bad=$state;$bad['telegram_withdrawal'][$tv]['intent']['max_hold']=sha('changed');
        check(!$eligible($bad),'replaced hold');
        $bad=$state;unset($bad['telegram_confirmed'][$tv]);
        check(!$eligible($bad),'missing confirmation');
    }
    restoreCase();
    check(count($calls)===2 && $totalPace===2 && isset($state['telegram_pending'][$tv]['withdrawal_pin'],$state['telegram_verify'][$tv]),'restore verification');
    check($calls[0]['message_id']===(int)$calls[1]['message_id'] && json_decode($calls[0]['reply_markup'],true)==json_decode($calls[1]['reply_markup'],true),'identity');
    check(str_replace("\n\n".TelegramPricePreview::terms($pub['snapshot']['text'],true),'',$pub['snapshot']['text'])===$without,'non-price edit');
    if($historical){
        $read=static fn($s)=>delivery_historical_pending($s,$tv,$row['posts']['telegram']);
        check($read($state),'restored readback blocked '.$tv);
        $bad=$state;unset($bad['telegram_pending'][$tv]['withdrawal_pin'],$bad['telegram_verify'][$tv]);
        check(!$read($bad),'missing restore pin');
        $bad=$state;$bad['telegram_withdrawal'][$tv]['intent']['max_hold']=sha('lost');
        $bad['telegram_pending'][$tv]['withdrawal_pin']=tg279Hash($bad['telegram_withdrawal'][$tv]);unset($bad['telegram_verify'][$tv]);
        check(!$read($bad),'lost hold accepted');
        $bad=$state;unset($bad['telegram_withdrawal'][$tv]);
        check(!$read($bad),'lost withdrawal accepted');
        check(($state['tv1582_hold']??null)===$special,'special hold changed');
    }
    $deferred=[];$status=null;$pages=[];
    delivery_confirm_telegram($tv,new ChannelPostRegistryService(1),$state,$lock,$out,true,$deferred,$state['telegram_verify'][$tv]['pin'],
        $status,false,time()+100,$pages);
    check(!isset($state['telegram_withdrawal'][$tv]) && !isset($state['telegram_pending'][$tv])
        && $state['telegram_confirmed'][$tv]['record_id']===$entry['minimum']['record_id']
        && $state['unrelated_max']===sha('no changes'),'restore stuck');
    restoreCase();
    check(count($calls)===2 && ($state['holds']??[])===$savedHold && ($durable['holds']??[])===$savedHold,
        'second restoration or changed hold');
    check($state['telegram_ads']===$savedAds && $durable['telegram_ads']===$savedAds,'copy history changed');
    ++$positive;
}
foreach(['held','pending','confirmed','previous','declined'] as $name){
    $tv=132;$row=$byId[$tv];initialize('');
    $state['telegram_ads'][$name][$tv]=['tv'=>$tv,'url'=>$row['posts']['telegram'],'publication_id'=>$pub['publication_id']];
    $saved=$state['telegram_ads'];cycle(1);endCycle();cycle(2);endCycle();
    check(!$calls && empty($state['telegram_withdrawal']) && $saved===$state['telegram_ads'],'ambiguous copy '.$name);
    ++$negative;
}
$tv=110;$row=$byId[$tv];
foreach(['young','hold','prior_pending','verify','same_generation','old_mark','manual','old_version','changed_photo',
    'rights','identity','old_response','unread_final','xml_last_unread','race','busy','incomplete','caption','button','xml','xml_unread','revoked'] as $issue){
    initialize($issue);cycle(1);endCycle();
    try{cycle(2);}catch(RuntimeException $e){if($issue!=='revoked'||$e->getMessage()!=='tg279_withdraw_permit')throw $e;}
    check(!$calls && empty($state['telegram_withdrawal']),'unsafe call '.$issue);
    ++$negative;
}
foreach(['timeout','photo','registration','limit'] as $issue){
    initialize($issue);cycle(1);endCycle();cycle(2);endCycle();
    check(count($calls)===1 && isset($state['telegram_withdrawal'][$tv]['intent']) && !isset($state['telegram_withdrawal'][$tv]['confirmed']),'lost intent '.$issue);
    if($issue==='limit')check($state['telegram_retry_until']>time()+300,'provider delay lost');
    unset($state['telegram_retry_until']);$fault='';cycle(3);endCycle();
    check(count($calls)===1 && !isset($state['telegram_withdrawal'][$tv]['confirmed']),'replay '.$issue);
    ++$negative;
}
foreach(['scope','reason','recent','completed','complete','mixed','telegram','rebound','receipt','delivery',
    'feed','changed','missing','replaced','removed','appeared','preflight'] as $issue){
    $tv=22836;
    $row=array_column($roster,null,'tourvisor_hotel_id')[$tv];
    initialize('');
    if($issue!=='scope')$state['telegram_confirmed'][$tv]['at']=gmdate('c',time()-129650);
    if($issue!=='appeared')$held=addMaxHold($issue);
    cycle(1);endCycle();
    if($issue==='replaced')$state['holds'][$tv]['created_at']=gmdate('c',time()-230000);
    if($issue==='removed')unset($state['holds'][$tv]);
    if($issue==='appeared')addMaxHold();
    if($issue==='preflight'){
        $savedPermit=$permit;
        $permit=static function(?array &$approval=null)use($held,$savedPermit):int{
            $GLOBALS['history'][$held]['manifest_hash']=sha('changed');return $savedPermit($approval);
        };
    }
    $savedHold=$state['holds'];cycle(2);endCycle();
    if($issue==='preflight')$permit=$savedPermit;
    check(!$calls && empty($state['telegram_withdrawal']) && $savedHold===$state['holds'],'unsafe hold '.$issue);
    ++$negative;
}
foreach([630,1582,68661,2591,66860] as $tv){
    $row=$byId[$tv];
    foreach(['missing_hold','missing_confirmation','incomplete','wrong_mark','mixed','stale','drift','changed_pin','pending'] as $faultName){
        initialize('');
        if(in_array($tv,[630,1582,68661],true)&&$faultName!=='missing_hold')addHistorical();
        if(in_array($tv,[2591,66860],true)&&$faultName!=='missing_hold'){
            $op='commercial-monitor-price-h'.$tv.'-'.($tv===2591?
                'a791a7471d91f67b290d8698c363d96c8d574d29831fb4775009bed6d2eeba56':sha('fake'));
            $state['holds'][$tv]=['operation'=>$op,'created_at'=>gmdate('c',time()-240000),
                'reason'=>'partial_write_or_readback_unavailable','evidence_sha256'=>sha('fake')];
            $testRaw['/var/www/anytoour/data/channel-post-operations/'.$op.'/receipt.jsonl']=json_encode(['operation'=>$op])."\n";
        }
        $new=array_key_first($history);
        if($faultName==='missing_confirmation')unset($state['telegram_confirmed'][$tv]);
        if($faultName==='incomplete')$history[$new]['complete']=false;
        if($faultName==='wrong_mark')$state['telegram_confirmed'][$tv]['price']++;
        if($faultName==='mixed')$history[$new]['posts']['max:'.$row['key']]=[];
        if($faultName==='stale')$state['telegram_confirmed'][$tv]['at']=gmdate('c',time()-300000);
        if($faultName==='pending')$state['telegram_pending'][$tv]=['operation'=>'unknown'];
        cycle(1);endCycle();
        if($faultName==='drift'){
            if($tv===1582)$raw1582.="{}\n";
            if($tv===68661)$state['holds'][$tv]['evidence_sha256']=sha('gone');
        }
        if($faultName==='changed_pin')$history[$new]['manifest_hash']=sha('moved');
        cycle(2);endCycle();
        check(!$calls&&empty($state['telegram_withdrawal']),'unsafe historic withdrawal '.$tv.' '.$faultName);
        ++$negative;
    }
}
sort($retainedCases);
check(array_values(array_unique($retainedCases))===[469,498,1971,1981,67910,68323],'retained editor coverage');
echo "RETAINED_EDITOR=".count($retainedCases)."\n";
echo "PUBLIC_ROUTES=".count($public)." ADDITIONAL=".count($extra)." HISTORICAL_CONDITIONAL=5\n";
echo "PRIMARY_SCOPE=".count($active)." NORMALIZED=$normalized WITHDRAW_RESTORE=$positive REJECT=$negative OUTBOUND=0\n";
