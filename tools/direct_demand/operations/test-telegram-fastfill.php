<?php
declare(strict_types=1);
// No I/O beyond the module itself. Synthetic rows, photos, context and messages.
require_once __DIR__.'/telegram-fastfill.php';
function tg279TestOk(bool $condition, string $reason='fixture'): void
{
    if (!$condition) throw new LogicException($reason);
}
function tg279TestSnapshot(array $m): array
{
    return ['post_url'=>'https://t.me/any_toour/'.$m['message_id'],'format'=>'native','text'=>$m['caption'],
        'attachments'=>[['type'=>'image','provider'=>'telegram','file_unique_id'=>$m['photo'][0]['file_unique_id']]],
        'markup'=>$m['caption_entities'],'keyboard'=>$m['reply_markup']['inline_keyboard'],'raw_body'=>$m,
        'metadata'=>['actual_message_id'=>(string)$m['message_id'],'media_group_id'=>'','capability'=>'supported']];
}
function tg279TestScenario(array $proof,string $text,string $token,bool $bold=true):array{
 [$tv,$cid,$mid,$group,$publication,$version,$sha,$button,$other]=$proof;
 $url='https://t.me/any_toour/'.$mid;
 $spec=compact('tv','cid','mid','group','url','publication','version','button','other')+['text'=>$sha];
 $label='✈️ Узнать стоимость тура';
 $buttons=[[['url'=>'https://t.me/anyru_bot?start='.$token,'text'=>$label]]];
 $heading=explode("\n",$text)[0];
 $markup=$bold?[['type'=>'bold','offset'=>0,'length'=>intdiv(strlen(mb_convert_encoding($heading,'UTF-16LE','UTF-8')),2)]]:[];
 $raw=['caption'=>$text,'chat'=>['id'=>-1002262666616,'type'=>'channel','username'=>'any_toour'],'photo'=>[['width'=>900,'height'=>600,'file_id'=>'test','file_unique_id'=>'fixture-'.$mid]],
 'caption_entities'=>$markup,'message_id'=>$mid,'reply_markup'=>['inline_keyboard'=>$buttons],'date'=>1797000000];
 $snap=tg279TestSnapshot($raw);
 $snap['metadata']+=['hotel_catalog_id'=>$tv,'logical_id'=>"commercial-hotel-$tv-v1"];
 $row=['post_channel_id'=>10,'external_message_id'=>(string)$mid,'publication_id'=>$publication,'version_id'=>$version,
 'state'=>'sent','busy'=>0,'channel_active'=>1,'source_active'=>1,'config_version'=>2,'source_id'=>42,'channel_source'=>42,
 'source_key'=>'tg_anytour_msk','bot_key'=>'anyru_bot','bot_url'=>'https://t.me/anyru_bot','canonical_bot_username'=>'anyru_bot',
 'button_text'=>$label,'platform'=>'telegram','channel_id'=>'-1002262666616','start_payload'=>$token,
 'snapshot_json'=>json_encode($snap),'receipt_json'=>'{}'];
 return [$spec,$row,$snap];
}
function tg279TestOffer(int $id, int $now, float $price): array
{
    $fields = [
        'tourvisorHotelId' => $id, 'tourId' => "t-$id", 'searchId' => 's', 'observationId' => (string)$id,
        'departureId' => 1, 'countryId' => 7, 'departureDate' => '2027-01-03', 'nights' => 5, 'adults' => 2,
        'childrenCount' => 0, 'mealId' => 7, 'roomId' => 1, 'roomType' => 'deluxe <room> & view',
        'operatorId' => 2, 'price' => $price, 'fuelCharge' => 300, 'currency' => 'RUB',
        'observedAtRaw' => '2026-12-22 12:00:00', 'source' => 'scheduled_monitor', 'priceKind' => 'listing_observation'
    ];
    return $fields + [
        'recordId' => hash('sha256', json_encode($fields, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
        'ageSecondsAtExport' => 60, 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', $now + 900),
        'currentPriceVerified' => false, 'fullPackagePriceVerified' => false, 'fuelIncluded' => null, 'availabilityVerified' => false,
    ];
}
function tg279TestPublic($p) {
    $mid=$p['mid']; $caption=$p['caption'];$markup=$p['caption_entities'];
    $start=explode("\n",$caption,2)[0];
    $button=$p['reply_markup']['inline_keyboard'][0][0];
    $url=$button['url'];
    $h=fn($s)=>htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $content=(($markup[0]['type']??'')==='bold'?'<b>'.$h($start).'</b>':$h($start)).$h(substr($caption,strlen($start)));
    $content=preg_replace('~(💰 )(От [0-9 ,]+ ₽)( за двоих)~u','$1<a href="'.$url.'">$2</a>$3',$content);
    return '<div data-post="any_toour/'.$mid.'"><a class="tgme_widget_message_photo_wrap '.$p['photo'].' 123_123" href="https://t.me/any_toour/'.$mid.'"></a><div class="tgme_widget_message_text">'.str_replace("\n",'<br>',$content).'</div><a class="tgme_widget_message_inline_button" href="'.$url.'">'.$button['text'].'</a></div>';
}
function tg279TestAfter(array $r, array $p):array {
    $prev=json_decode($r['snapshot_json'],true,64,JSON_THROW_ON_ERROR);
    $m=array_replace($prev['raw_body'],array_intersect_key($p,array_flip(['caption','caption_entities','reply_markup'])));
    $snap=tg279TestSnapshot($m);
    $snap['metadata']+=['hotel_catalog_id'=>$p['tv'],'logical_id'=>"commercial-hotel-".$p['tv']."-v1",
        'observation_kind'=>'authorized_admin_content_edit','monitor_price_record_id'=>$p['record_id'],
        'monitor_price_observed_at_relative'=>$p['observed_at'],'monitor_price_basis'=>'scheduled_monitor_result',
        'source_event_id'=>$p['source_event_id']];
    $r['snapshot_json']=json_encode($snap,JSON_THROW_ON_ERROR);
    $r['version_id']++;
    $r['public_html']=tg279TestPublic($p);
    return [$r,['http'=>200,'data'=>['ok'=>true,'result'=>$m]]];
}
function tg279TestReject($fn,string $code=''){
    global $bad;
    try{$fn();}catch(RuntimeException $e){
        if($code!=='' && $e->getMessage()!=='tg279_'.$code)throw $e;
        $bad++;
        return;
    }
    throw new LogicException('Expected hold '.$code);
}

$today=strtotime('2026-12-23T12:00:00Z');
$source=['generatedAt'=>gmdate('Y-m-d\TH:i:s\Z',$today)];
$future=['generatedAt'=>gmdate('Y-m-d\TH:i:s\Z',$today+180)];
$tv=99009901;
$mid=99009901;
$token='p_'.str_repeat('X',24);
$base="✈️ Туры в Sample 🌴 & Beach\n\nЗапросите расчёт.";
$proof=[$tv,10,$mid,'fastfill279',99009901,99009902,hash('sha256',$base),hash('sha256','https://t.me/anyru_bot?start='.$token),null];
$offer=tg279TestOffer($tv,$today,123456.70);
$next=tg279TestOffer($tv,$today+180,117600);
$signed=$repeat=$bad=0;
foreach([true,false] as $style) {
    [$s,$r,$snap]=tg279TestScenario($proof,$base,$token,$style);
    $expected=$snap['markup'];
    $fake=['mid'=>$mid,'caption'=>$base,'caption_entities'=>$expected,'reply_markup'=>['inline_keyboard'=>$snap['keyboard']],'photo'=>'123456789123456789'];
    $r+=['generatedAt'=>$source['generatedAt'],'now'=>$today,'public_html'=>tg279TestPublic($fake)];
    $r['public_html']=str_replace('✈️','<i class="emoji"><b>✈️</b></i>',$r['public_html']);
    if ($style) {
        $snap['keyboard']=[];
        unset($snap['raw_body']['reply_markup']);
        $snap['metadata']['observation_kind']='provider_send_response';
        $r['receipt_json']='{"button_verified":true,"content_preserved":true}';
        $r['snapshot_json']=json_encode($snap,JSON_THROW_ON_ERROR);
    }
    $p=tg279Plan($s,$r,$offer);
    $block="💰 От 123 456,7 ₽ за двоих\n✈️ Вылет из Москвы 03.01.2027 · 5 ночей\n👥 2 взрослых\n🛏 deluxe <room> & view\n🍽 Всё включено\nЦена найдена мониторингом 23.12.2026, 14:59 МСК. Стоимость и наличие могут измениться.";
    tg279TestOk($p['caption']===$base."\n\n".$block);
    $link=$p['caption_entities'][count($expected)];
    tg279TestOk($link['offset']===tg279Units($base."\n\n💰 ") && $link['length']===tg279Units('От 123 456,7 ₽'));
    tg279TestOk(tg279Canonical($p['reply_markup']['inline_keyboard'][0])===tg279Canonical($fake['reply_markup']['inline_keyboard'][0]) && $link['url']===$fake['reply_markup']['inline_keyboard'][0][0]['url']);
    tg279TestOk(array_slice($p['caption_entities'],0,-1)===$expected);
    $signed++;
    tg279TestReject(fn()=>tg279Plan($s,array_replace($r,['version_id'=>$r['version_id']+1]),$offer),'version_changed');
    tg279TestReject(fn()=>tg279Plan($s,array_replace($r,['public_html'=>str_replace($token,$token.'Q',$r['public_html'])]),$offer));
    [$after,$response]=tg279TestAfter($r,$p);
    $receipt=tg279Confirm($s,$p,$response,$after);
    tg279TestReject(fn()=>tg279Plan($s,$after,$offer,$receipt),'already_confirmed');
    $after['generatedAt']=$future['generatedAt']; $after['now']=$today+180;
    $new=tg279Plan($s,$after,$next,$receipt);
    $newblock=tg279Price($tv,$next,$future['generatedAt'],$today+180)['block'];
    tg279TestOk($new['caption']===$base."\n\n".$newblock && $new['hash']!==$p['hash']);
    [$nextrow,$nextresp]=tg279TestAfter($after,$new);
    $again=tg279Confirm($s,$new,$nextresp,$nextrow); $repeat++;
    tg279TestReject(fn()=>tg279Plan($s,$after,$next,null));
    tg279TestReject(fn()=>tg279Plan($s,$after,$next,array_replace($receipt,['state'=>'unknown'])),'prior');
    tg279TestReject(fn()=>tg279Plan($s,$after,$next,array_replace($receipt,['source_hash'=>str_repeat('0',64)])),'prior');
    tg279TestReject(fn()=>tg279Plan($s,array_replace($after,['version_id'=>$after['version_id']+1]),$next,$receipt),'prior');
    tg279TestReject(fn()=>tg279Plan($s,array_replace($after,['busy'=>1]),$next,$receipt),'unavailable');
    tg279TestReject(fn()=>tg279Plan($s,array_replace($after,['now'=>$today+180+121]),$next,$receipt),'stale');
    tg279TestReject(fn()=>tg279Plan($s,$after,array_replace($next,['price'=>99]),$receipt),'record');
    tg279TestReject(fn()=>tg279Plan($s,$after,array_replace($next,['tourvisorHotelId'=>$tv+1]),$receipt),'source');
    tg279TestReject(fn()=>tg279Plan($s,array_replace($after,['public_html'=>str_replace('💰','✈',$after['public_html'])]),$next,$receipt),'public_caption');
    tg279TestReject(fn()=>tg279Plan($s,array_replace($after,['public_html'=>str_replace('<a href=','<span href=',$after['public_html'])]),$next,$receipt));
    tg279TestReject(fn()=>tg279Plan($s,array_replace($after,['public_html'=>str_replace('inline_button','lost',$after['public_html'])]),$next,$receipt));
    tg279TestReject(fn()=>tg279Plan($s,array_replace($after,['public_html'=>str_replace($p['photo'],'123456789',$after['public_html'])]),$next,$receipt),'prior');
    tg279TestReject(fn()=>tg279Confirm($s,$p,array_replace($response,['http'=>503]),$after),'not_confirmed');
    tg279TestReject(fn()=>tg279Confirm($s,$p,array_replace_recursive($response,['data'=>['result'=>['caption'=>'other']]]),$after),'provider');
    tg279TestReject(fn()=>tg279Confirm($s,$p,$response,array_replace($after,['public_html'=>$r['public_html']])),'public_caption');
}
echo json_encode(compact('signed','repeat','bad'),JSON_THROW_ON_ERROR),PHP_EOL;
