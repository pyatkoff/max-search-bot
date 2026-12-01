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
eval($body('function readMax(', 'const TV1582_MAX_RECORD'));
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
