<?php
declare(strict_types=1);

// Exercise the ordinary editor loop against a private temporary journal and an inert native transport.
require __DIR__.'/monitor-price-contract.php';
function check(bool $value):void { if(!$value)throw new RuntimeException('fixture_failed'); }
function rejected(callable $callback,string $reason):void {
    try { $callback(); } catch(RuntimeException $error) { check($error->getMessage()===$reason);return; }
    throw new RuntimeException('expected_rejection_'.$reason);
}
const EXPECTED_INSTALLED_SHA='synthetic-installation';
function tg(string $method,array $body):array {
    global $tgCalls,$tgMessage,$tgFails;
    $tgCalls++;
    check($method==='editMessageCaption' && $body['chat_id']===$tgMessage['chat']['id']
        && $body['message_id']===(string)$tgMessage['message_id'] && $body['caption']===$tgMessage['caption']
        && json_decode($body['caption_entities'],true)===$tgMessage['caption_entities']
        && json_decode($body['reply_markup'],true)===$tgMessage['reply_markup']);
    if($tgFails)return ['http'=>504,'data'=>[]];
    return ['http'=>200,'data'=>['ok'=>true,'result'=>$tgMessage]];
}
final class ChannelPostApiTransport {
    public static array $message=[];public static int $calls=0;
    public static function buttonRequest(string $platform,string $method,string $path,array $params,$body):array {
        check([$platform,$method,$path,$params,$body]===['max','GET','/messages/'.TV1582_MAX_MID,[],null]);
        self::$calls++;return ['http'=>200,'data'=>self::$message];
    }
}
final class ChannelPostButtonTransport { public static function buttonUrl(array $p):string {return $p['button'];} }
final class ChannelPostIncomingAdapter {
    public static function maxSnapshot(array $msg):array { return $msg['snapshot']; }
    public static function telegramSnapshot(array $msg):array {return $msg['snapshot'];}
    public static function contentFingerprint(array $snap,string $caption,string $bot):string {return hash('sha256',$snap['text']);}
    public static function containsOnlyButton(array $s,string $url,string $text):bool {return $s['button']===[$url,$text];}
}
final class ChannelPostEntryService {
    public static function resolve(string $platform,string $token,$registry):array {
        $p=$registry->publication(['max'=>380,'telegram'=>378][$platform]);
        check($token===$p['start_payload']);return $p;
    }
}
$file=file_get_contents(__DIR__.'/update-commercial-price-20261104-remaining1.php');
$body=static function(string $from,string $to)use($file):string{
    $start=strpos($file,$from);$end=strpos($file,$to,$start);check(is_int($start)&&is_int($end));return substr($file,$start,$end-$start);
};
eval($body('function need(', 'function tg('));
eval($body('function monitorEditorTelegram(', 'const TV1582_MAX_RECORD'));
eval($body('function priceObservationMetadata(', '// BEGIN MONITOR_PRICE_LINK_V1'));
eval($body('function monitorEditorPriceLink(', '// END MONITOR_PRICE_LINK_V1.'));
$record='090be3192ced4be979d94452c63d3243001b8f871e49b24dc7704d79ccd6d943';
$mid='mid.ffffb6caf0606fed01a1a3748c2128f9';
$now=time();$originalTime=$now-3600;
$source=json_decode(file_get_contents(__DIR__.'/monitor-price-six-20261111-handoff.json'),true)['hotels'][0]['source'];
$source['observationWindowHours']=36;$source['generatedAt']=gmdate('c',$originalTime);
$source['scope']['tourvisorHotelIds']=[1582];$source['item']['tourvisorHotelId']=1582;
$offer=array_replace($source['item']['offers'][0],['recordId'=>$record,'tourvisorHotelId'=>1582,'price'=>132270,
    'ageSecondsAtExport'=>60,'expiresAt'=>gmdate('c',$originalTime+900)]);
$source['item']['offers']=[$offer];$price=monitor_price_observation($source,1582,$originalTime);
$fresh=$source;$fresh['generatedAt']=gmdate('c',$now);$fresh['item']['offers'][0]['ageSecondsAtExport']+=3600;
$fresh['item']['offers'][0]['expiresAt']=gmdate('c',$now+900);
$text="Voyage Belek\n💰 От 132 270 ₽ за двоих";
$token='p_abcdefghijklmnopqrstuvwx';$button='https://max.ru/id9704048781_1_bot?start='.$token;
$plan=['platform'=>'max','key'=>'voyage-belek','logical_id'=>'commercial-voyage-belek-1582-v1','message_id'=>$mid,'publication_id'=>380,
    'old_version_id'=>18500,'token'=>$token,'post_url'=>'https://max.ru/channel_anytour/AaGjdIwhKPk','photo_signature'=>'max:49103924232',
    'text'=>$text,'update_text'=>true,'monitor_price'=>$price,'price_link'=>monitorEditorPriceLink($text,'max',$button)];
$key='max:voyage-belek';$row=['key'=>'voyage-belek'];
$initial=['operation'=>'commercial-monitor-price-h1582-'.$record,'manifest_hash'=>'7ad09022bbf0f7a68e652036770f8a3d622b4c6e7aa1a2c548296bc9a63f9770',
    'posts'=>[$key=>['state'=>'text_edit_returned','provider_edit_returned'=>true,'plan'=>$plan]]];
$prefix="{}\n{}\n{}\n".json_encode($initial,JSON_THROW_ON_ERROR)."\n";
// This synthetic history must not be admitted by the production pin.
$functions=$body('const TV1582_MAX_RECORD','function priceObservationMetadata(');
check(str_contains($functions,"'faf19be49c5659c9c4aaa53f17ab47956b3e2c8033f39f29bc35153d51c3a059'"));
eval(str_replace('faf19be49c5659c9c4aaa53f17ab47956b3e2c8033f39f29bc35153d51c3a059',hash('sha256',$prefix),$functions));
check(tv1582RecoveryPlan($initial,$prefix,$row)===$plan);
rejected(fn()=>tv1582RecoveryPlan($initial,' '.$prefix,$row),'tv1582_original_child_changed');
check(tv1582RecoveryPrice($source,$fresh,$now)===$price);
$changed=$fresh;$changed['item']['offers'][0]['roomType'].=' changed';
rejected(fn()=>tv1582RecoveryPrice($source,$changed,$now),'tv1582_latest_minimum_changed');
rejected(fn()=>tv1582RecoveryPrice($source,$fresh,$now+900),'monitor_price_expired');
$expired=$source;$expired['item']['offers'][0]['ageSecondsAtExport']=36*3600-3600;
rejected(fn()=>tv1582RecoveryPrice($expired,$fresh,$now),'tv1582_original_price_expired_or_changed');
$captionButton='✈️ Узнать стоимость тура';$snap=['text'=>$text,'post_url'=>$plan['post_url'],'button'=>[$button,$captionButton],
    'attachments'=>[['type'=>'image','provider'=>'max','photo_id'=>'49103924232']],'metadata'=>['monitor_price_record_id'=>$record]];
$registry=new class {
    public array $rows=[];
    public array $writes=[];
    public function publication(int $id):array {return $this->rows[$id];}
    public function registerPublication(string $project,string $platform,string $bot,string $channel,string $mid,array $snap):array {
        $this->writes[]=[$project,$platform,$bot,$channel,$mid];
        check(end($this->writes)===['anytour','telegram','anyru_bot','-1002262666616','147']);
        $this->rows[378]['snapshot']=$snap;
        $this->rows[378]['version_id']++;
        return $this->rows[378];
    }
};
$registry->rows[380]=['state'=>'sent','platform'=>'max','version_id'=>19357,'publication_id'=>380,'start_payload'=>$token,'button'=>$button,
    'source_key'=>'max_anytour_msk1','channel_id'=>'-80492244209683','channel'=>['config_version'=>2,'button_text'=>$captionButton],'snapshot'=>$snap];
$link=$plan['price_link'];$message=['body'=>['mid'=>$mid,'text'=>$text,'markup'=>[['type'=>'link','from'=>$link['offset'],
    'length'=>$link['length'],'url'=>$button]]],'snapshot'=>$snap];
$tgButton='https://t.me/anyru_bot?start='.$token;
$tgPlan=array_replace($plan,['platform'=>'telegram','message_id'=>'147','publication_id'=>378,'old_version_id'=>18662,
    'post_url'=>'https://t.me/any_toour/147','photo_signature'=>'telegram:original','price_link'=>monitorEditorPriceLink($text,'telegram',$tgButton)]);
$tgSnap=['text'=>$text,'post_url'=>$tgPlan['post_url'],'button'=>[$tgButton,$captionButton],
    'attachments'=>[['type'=>'image','provider'=>'telegram','file_unique_id'=>'original']]];
$tgMessage=['chat'=>['id'=>'-1002262666616','username'=>'any_toour'],'message_id'=>147,'caption'=>$text,'snapshot'=>$tgSnap,
    'caption_entities'=>$tgPlan['price_link']['telegram_entities'],'reply_markup'=>['inline_keyboard'=>[[['text'=>$captionButton,'url'=>$tgButton]]]]];
$tgBefore=array_replace($registry->rows[380],['platform'=>'telegram','publication_id'=>378,'version_id'=>18662,'button'=>$tgButton,
    'source_key'=>'tg_anytour_msk','channel_id'=>'-1002262666616','snapshot'=>array_replace($tgSnap,['text'=>'old Telegram price'])]);
$registry->rows[378]=$tgBefore;$tgCalls=0;$tgFails=false;
$loop=$body('foreach($plans as $key=>$plan){', "    \$out['ok']=true;");
$complete=$body("    \$out['ok']=true;\$out['new_posts_created']", '} catch(Throwable $e){$out');
$run=static function(array $state,$lock,bool $withTelegram=false)use($loop,$complete,$key,$plan,$tgPlan,$registry,$source,$fresh,$price,$captionButton):array{
    $monitorMode=$tv1582Recovery=true;$monitorPrice=$price;
    $plans=[$key=>$plan];if($withTelegram)$plans['telegram:voyage-belek']=$tgPlan;
    $payload=['monitor_snapshot'=>$source,'button_text'=>$captionButton,'operation'=>$state['operation']];
    $targets=['max'=>['source'=>'max_anytour_msk1'],'telegram'=>['source'=>'tg_anytour_msk','channel'=>'-1002262666616','bot'=>'anyru_bot']];
    $channels=['max'=>[],'telegram'=>['bot_url'=>'https://t.me/anyru_bot']];
    $out=['price_block_updates'=>0,'post_write_attempts'=>0,'content_edit_attempts'=>0,'button_only_edit_attempts'=>0,'posts'=>[]];
    ob_start();
    try{
        eval($loop);if($withTelegram)eval($complete);
        $events=array_map(static fn(string $raw):array=>json_decode($raw,true,64,JSON_THROW_ON_ERROR),explode("\n",trim(ob_get_contents())));
    }finally{ob_end_clean();}
    return [$state,$out,$events];
};
$lock=tmpfile();fwrite($lock,$prefix);
ChannelPostApiTransport::$message=$message;
ChannelPostApiTransport::$message['body']['markup'][0]['url'].='wrong';
rejected(fn()=>$run($initial,$lock),'max_final_price_link_not_verified_no_retry');
check(fstat($lock)['size']===strlen($prefix));
ChannelPostApiTransport::$message=$message;
[$confirmed,$out,$events]=$run($initial,$lock);
check($out['price_block_updates']===0 && $out['post_write_attempts']===0 && $out['reconciled_max_version_id']===19357
    && array_column($events,'progress')===['existing_post_reconciled']);
rewind($lock);$extension=stream_get_contents($lock);
check(str_starts_with($extension,$prefix)&&substr_count($extension,"\n")===5);
check(tv1582RecoveryPlan($confirmed,$extension,$row)===$plan);
check($confirmed['posts'][$key]['receipt']['previous_version_id']===18500 && $confirmed['posts'][$key]['receipt']['version_id']===19357);
check($run($confirmed,$lock)[0]===$confirmed && fstat($lock)['size']===strlen($extension));
check(ChannelPostApiTransport::$calls===3);
$uncertain=$confirmed;$uncertain['posts']['telegram:voyage-belek']=['state'=>'edit_started'];
rejected(fn()=>tv1582RecoveryPlan($uncertain,$extension.json_encode($uncertain)."\n",$row),'tv1582_original_child_changed');
fclose($lock);

$journal=static function(string $raw){$stream=tmpfile();fwrite($stream,$raw);return $stream;};
$rawJournal=static function($stream):string{rewind($stream);return stream_get_contents($stream);};
$altered=$confirmed;$altered['posts'][$key]['receipt']['version_id']=1;
$wire=$prefix.json_encode($altered,JSON_THROW_ON_ERROR)."\n";$lock=$journal($wire);
check(tv1582RecoveryPlan($altered,$wire,$row)===$plan);
rejected(fn()=>$run($altered,$lock,true),'tv1582_prior_confirmation_changed');
check($tgCalls===0 && $registry->writes===[] && $rawJournal($lock)===$wire);fclose($lock);

// Changed Telegram state before its first request leaves the confirmed MAX extension untouched.
$registry->rows[378]['version_id']++;
$lock=$journal($extension);
rejected(fn()=>$run($confirmed,$lock,true),'target_changed_before_edit');
check($tgCalls===0 && $registry->writes===[] && $rawJournal($lock)===$extension);
fclose($lock);$registry->rows[378]=$tgBefore;

// An uncertain Telegram response is persisted. The editor must reject this history on re-entry.
$tgFails=true;$lock=$journal($extension);
rejected(fn()=>$run($confirmed,$lock,true),'telegram_edit_not_confirmed_no_retry');
$wire=$rawJournal($lock);$lines=explode("\n",trim($wire));
check(count($lines)===7 && str_starts_with($wire,$extension) && $tgCalls===1 && $registry->writes===[]);
$uncertain=json_decode(end($lines),true,64,JSON_THROW_ON_ERROR);
check($uncertain['posts']['telegram:voyage-belek']['state']==='provider_response_recorded');
rejected(fn()=>tv1582RecoveryPlan($uncertain,$wire,$row),'tv1582_original_child_changed');fclose($lock);

// Complete the ordinary pair from original evidence with exactly one provider edit and one Telegram SQL registration.
$tgFails=false;$tgCalls=0;$lock=$journal($prefix);$maxBefore=$registry->rows[380];$readCalls=ChannelPostApiTransport::$calls;
[$completed,$out,$events]=$run($initial,$lock,true);
check($completed['complete']===true && $out['ok']===true && $tgCalls===1 && count($registry->writes)===1);
check($registry->rows[380]===$maxBefore && ChannelPostApiTransport::$calls===$readCalls+1);
check(array_column($events,'progress')===['existing_post_reconciled','existing_post_updated']
    && array_column($events,'platform')===['max','telegram']);
check($out['post_write_attempts']===1 && $out['content_edit_attempts']===1 && $out['commercial_text_updates']===1
    && $out['price_block_updates']===1 && $out['button_only_updates']===0);
check(array_column($out['posts'],'content_updated')===[true,true] && array_column($out['posts'],'version_id')===[19357,18663]);
check($registry->rows[378]['snapshot']['metadata']['monitor_price_record_id']===TV1582_MAX_RECORD);
$wire=$rawJournal($lock);
check(str_starts_with($wire,$prefix) && substr_count($wire,"\n")===9);
rejected(fn()=>tv1582RecoveryPlan($completed,$wire,$row),'tv1582_original_child_changed');fclose($lock);
echo "TV1582_EDITOR_OK\n";

// Independent Telegram delivery under the original lock, never repeat a rejected MAX PUT.
require_once __DIR__.'/monitor-price-hook-contract.php';
require_once __DIR__.'/monitor-price-native-policy.php';
eval($body('function monitorEditorContinueTelegram(', 'function captionSource('));
$nativeRaw=json_encode(['started_at'=>gmdate('c',$now-950),'finished_at'=>gmdate('c',$now-50),'state'=>'collected',
    'result'=>['processed'=>100,'logical_processed'=>140,'failed'=>0,'partial'=>2,'observations_written'=>1000],
    'price_gaps'=>null,'exit'=>0],JSON_THROW_ON_ERROR)."\n";
$native=monitor_hook_standalone_receipt($nativeRaw,hash('sha256',$nativeRaw),$now);
$cycle=monitor_hook_nightly_gate([],$now,$native['collection_started_at'],$native['collector_run_id'],[],$native)['cycle'];
$price=monitor_price_observation($fresh,1582,$now);
$caption=monitor_hook_draft("✈️ Туры в Voyage Belek\n💰 [Минимальная актуальная цена тура — подтвердить перед выпуском]\n".
    "[Город вылета · даты · ночи · состав туристов · номер · питание · время проверки]\n\n".
    "✈️ Подберём подходящий номер и рассчитаем тур с перелётом на ваши даты.",$price);
$plans=['max'=>$plan,'telegram'=>$tgPlan];$targets=[];$texts=[];
foreach ($plans as $platform=>&$prepared) {
    $prepared['text']=$caption;$prepared['monitor_price']=$price;
    $prepared['price_link']=monitorEditorPriceLink($caption,$platform,$prepared['price_link']['url']);
    $old=$platform==='telegram'?'old Telegram price':'old MAX price';
    $targets[$platform]=['publication_id'=>$prepared['publication_id'],'version_id'=>$prepared['old_version_id'],
        'mid'=>$prepared['message_id'],'url'=>$prepared['post_url'],'old'=>hash('sha256',$old),'target'=>hash('sha256',$caption),
        'photo'=>explode(':',$prepared['photo_signature']),'button'=>$prepared['price_link']['url']];
    $texts[$platform]=['old_text'=>$old,'new_text'=>$caption,'old_text_sha256'=>hash('sha256',$old),'new_text_sha256'=>hash('sha256',$caption),
        'expected_post_url'=>$prepared['post_url'],'expected_version_id'=>$prepared['old_version_id']];
}
unset($prepared);
$op=monitor_price_operation($price);
$urls=['max'=>$plan['post_url'],'telegram'=>$tgPlan['post_url']];
$binding=['tourvisor_hotel_id'=>1582,'posts'=>$urls,'destinations'=>$urls,'offer_ids'=>['max'=>'max_1582','telegram'=>'tg_1582']];
$manifest=json_encode(['operation'=>$op,'price_basis'=>'scheduled_monitor_result','monitor_snapshot'=>$fresh,
    'button_text'=>$captionButton,'feed_binding'=>$binding,'rows'=>[['key'=>$plan['key'],'logical_id'=>$plan['logical_id'],
    'tourvisor_hotel_id'=>1582,'channel_texts'=>$texts]]],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
$hash=hash('sha256',$manifest);
$base=['operation'=>$op,'manifest_hash'=>$hash,'configs'=>[],'posts'=>[],'monitor_snapshot'=>$fresh,'feed_binding'=>$binding];
$intent=$base;
$intent['posts'][$key]=['state'=>'edit_started','plan'=>$plans['max'],'edit_request_start_ms'=>$now*1000,'provider_write_attempts'=>1];
$returned=$intent;
$returned['posts'][$key]['state']='text_edit_returned';
$returned['posts'][$key]+=['max_edit_ack'=>'rejected','provider_edit_returned'=>true];
$rejectedMaxWire=implode('',array_map(static fn($v)=>json_encode($v,JSON_THROW_ON_ERROR)."\n",[$base,$intent,$returned]));
$preflight=monitor_price_channel_preflight('telegram',['state'=>'ready','reason'=>'capability_verified','request_count'=>3,
    'write_attempts'=>0,'http_results'=>array_map(static fn($op)=>['operation'=>$op,'http'=>200,'transport_error'=>false],
        ['bot_identity','channel_rights','channel_type'])]);
$state=['nightly_cycle'=>$cycle,'pending'=>['collector_cycle'=>monitor_hook_preflight_cycle_identity($cycle),
    'phase'=>'post_started','operation'=>$op,'tourvisor_hotel_id'=>1582,'at'=>gmdate('c',$now),
    'child_failure'=>monitor_hook_child_failure(2,['error'=>'max_content_edit_readback_mismatch','channel_preflight'=>$preflight]),
    'local_attempt_failure'=>'max_content_edit_readback_mismatch','attempt_readback'=>['binding'=>$binding,'manifest_hash'=>$hash,'posts'=>$targets]]];
$registry->rows[378]=$tgBefore+['external_message_id'=>'147','project_key'=>'anytour','bot_key'=>'anyru_bot'];
$tgMessage['caption']=$tgMessage['snapshot']['text']=$caption;
$tgMessage['caption_entities']=$plans['telegram']['price_link']['telegram_entities'];
$tgCalls=0;$registry->writes=[];$maxCalls=ChannelPostApiTransport::$calls;
$continue=static function($stream,$until,$nativeInput,$tg)use(&$state,$manifest,$registry){
    return monitorEditorContinueTelegram($stream,$state,$manifest,$nativeInput,$tg,
        ['bot'=>'anyru_bot','source'=>'tg_anytour_msk','channel'=>'-1002262666616'],['bot_url'=>'https://t.me/anyru_bot'],
        $registry,null,static fn()=>[['max'=>'old','telegram'=>'old'],
            array_fill_keys(['hotel-posts-telegram.xml','hotel-posts-max.xml','hotel-posts-all.xml'],'old')],static fn()=>$until);
};
$lock=$journal($rejectedMaxWire);
$good=$plans['telegram'];$until=$now+500;
rejected(fn()=>$continue($lock,$now,$nativeRaw,$good),'hook_candidate_window_closed');
rejected(fn()=>$continue($lock,$until,'',$good),'hook_native_receipt_invalid');
rejected(fn()=>$continue($lock,$until,$nativeRaw,array_replace($good,['message_id'=>'148'])),'telegram_original_plan_changed');
check($tgCalls===0 && $rawJournal($lock)===$rejectedMaxWire);
$tgFails=true;
rejected(fn()=>$continue($lock,$until,$nativeRaw,$good),'telegram_edit_not_confirmed_no_retry');
rejected(fn()=>$continue($lock,$until,$nativeRaw,$good),'telegram_original_progress_changed');
check($tgCalls===1 && !$registry->writes && substr_count($rawJournal($lock),"\n")===5);
fclose($lock);
$tgFails=false;$lock=$journal($rejectedMaxWire);$tgCalls=0;
$partial= $continue($lock,$until,$nativeRaw,$good);
check(!isset($partial['complete']) && $partial['posts'][$key]===$returned['posts'][$key]
    && $partial['posts']['telegram:voyage-belek']['state']==='confirmed');
rejected(fn()=>$continue($lock,$until,$nativeRaw,$good),'telegram_original_progress_changed');
check(ChannelPostApiTransport::$calls===$maxCalls && $tgCalls===1 && count($registry->writes)===1
    && str_starts_with($rawJournal($lock),$rejectedMaxWire) && substr_count($rawJournal($lock),"\n")===6);
fclose($lock);
echo "TELEGRAM_ISOLATED_EDITOR_OK\n";

function hook_need(bool $ok,string $why):void {need($ok,$why);}
$driver=file_get_contents(__DIR__.'/monitor-price-after-collection.php');
$from=strpos($driver,'function hook_attempt_offer_hashes(');
$to=strpos($driver,'/** Telegram GET',$from);
eval(substr($driver,$from,$to-$from));
$xml=static fn($offers)=>'<yml_catalog date="old"><offers>'.$offers.'</offers></yml_catalog>';
$tgOffer='<offer id="tg_1582"><url>'.$urls['telegram'].'</url><description>old</description></offer>';
$mxOffer='<offer id="max_1582"><url>'.$urls['max'].'</url><description>old</description></offer>';
$originals=['hotel-posts-telegram.xml'=>$xml($tgOffer),'hotel-posts-max.xml'=>$xml($mxOffer),
    'hotel-posts-all.xml'=>$xml($tgOffer.$mxOffer)];
$artifact=$state['pending']['attempt_readback'];
foreach($originals as $name=>$content)$artifact['before_feeds'][$name]=hook_attempt_verified_feed_hashes($content,$name,$binding);
$reads=['max'=>'old','telegram'=>'target'];
$prepare=static fn($j,$r,$o,$at)=>monitor_hook_telegram_feed($j,$artifact,$r,array_fill_keys(array_keys($originals),'old'),$o,$at);
$input=$prepare($partial,$reads,$originals,time());
[$own,$other,$all]=array_column($input['files'],'content_base64');
check(base64_decode($other)===$originals['hotel-posts-max.xml'] && str_contains(base64_decode($all),$mxOffer)
    && str_contains(base64_decode($own),'<price>132270</price>') && substr_count(base64_decode($all),'<price>132270</price>')===1);
rejected(fn()=>$prepare($partial,['max'=>'old','telegram'=>'unavailable'],$originals,time()),'hook_telegram_readback_changed');
rejected(fn()=>$prepare($partial,$reads,$originals,$until),'monitor_telegram_scope_invalid');
$stale=$originals;$stale['hotel-posts-all.xml']=str_replace('old</description>','changed</description>',$stale['hotel-posts-all.xml']);
rejected(fn()=>$prepare($partial,$reads,$stale,time()),'hook_telegram_previous_offer_changed');
echo "TELEGRAM_ISOLATED_FEED_OK\n";

// The original MAX timestamp, never a recent edit, determines the seven-day limit.
$ms=$now*1000;$week=604800000;
check(monitor_price_max_window($ms-$week+1,$ms)==='open');
check(monitor_price_max_window((string)($ms-$week),$ms)==='max_edit_window_closed');
foreach([null,0,$now,$ms+1,'malformed'] as $bad)check(monitor_price_max_window($bad,$ms)==='max_creation_unknown');
$guard=$body("if(\$platform==='max' && \$monitorMode && !\$adoptMax){","        if(!\$adoptMax){");
$lock=$journal(json_encode($base,JSON_THROW_ON_ERROR)."\n");
$guarded=static function($created)use($base,$lock,$plans,$key,$guard){
    $state=$base;$platform='max';$monitorMode=true;$adoptMax=false;$plan=$plans['max'];
    $maxCreated=[$key=>$created];eval($guard);
};
rejected(fn()=>$guarded(null),'max_creation_unknown');
check(substr_count($rawJournal($lock),"\n")===1);
rejected(fn()=>$guarded($ms-$week),'max_edit_window_closed');
$closed=json_decode(explode("\n",$rawJournal($lock))[1],true,64,JSON_THROW_ON_ERROR);
check(monitor_price_max_closed($closed['posts'][$key]) && monitor_price_max_attempt_summary($closed)===null);
check(!monitor_price_max_closed($closed['posts'][$key]+['edit_request_start_ms'=>$ms]));
$state['pending']['child_failure']['error']=$state['pending']['local_attempt_failure']='max_edit_window_closed';
check(monitor_hook_local_attempt_failure('post_started','hook_child_failed_read_original_journal',$state['pending']['child_failure']));
$registry->rows[378]=$tgBefore+['external_message_id'=>'147','project_key'=>'anytour','bot_key'=>'anyru_bot'];
$registry->writes=[];$tgCalls=0;
rejected(fn()=>$continue($lock,$now,$nativeRaw,$good),'hook_candidate_window_closed');
check($tgCalls===0);
$separate=$continue($lock,$until,$nativeRaw,$good);
check(!isset($separate['complete']) && $separate['posts'][$key]===$closed['posts'][$key]);
rejected(fn()=>$continue($lock,$until,$nativeRaw,$good),'telegram_original_progress_changed');
check(ChannelPostApiTransport::$calls===$maxCalls && $tgCalls===1 && count($registry->writes)===1);
$files=$prepare($separate,$reads,$originals,time())['files'];
check(base64_decode($files[1]['content_base64'])===$originals['hotel-posts-max.xml']);
check(str_contains(base64_decode($files[2]['content_base64']),$mxOffer));
fclose($lock);
echo "MAX_SEVEN_DAYS_TELEGRAM_ONLY_OK\n";
