<?php
declare(strict_types=1);
// Offline only. Data and native responses are synthetic. No network client or SQL connection.
require_once __DIR__.'/telegram-fastfill.php';
require_once __DIR__.'/telegram-anytour.php';

function tg259TestAssert(bool $ok): void
{
    if (!$ok) throw new LogicException('tg259_test');
}
function tg259TestSnapshot(array $msg): array
{
    return ['post_url'=>'https://t.me/anytour/'.$msg['message_id'],'format'=>'native','text'=>$msg['caption'],
        'attachments'=>[['type'=>'image','provider'=>'telegram','file_unique_id'=>$msg['photo'][0]['file_unique_id']]],
        'markup'=>$msg['caption_entities']??[],'keyboard'=>$msg['reply_markup']['inline_keyboard'],'raw_body'=>$msg,
        'metadata'=>['actual_message_id'=>(string)$msg['message_id'],'media_group_id'=>'','capability'=>'supported']];
}
function tg259TestOffer(int $id, int $now, float $price): array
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
function tg259TestPublic(array $s, array $raw,string $photo):string
{
    $escape=static fn(string $text):string=>htmlspecialchars($text,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $mid=$s['mid']; $url=$s['url'];
    $caption=str_replace("\n",'<br>',$escape($raw['caption']));
    $b=$raw['reply_markup']['inline_keyboard'][0][0];
    $start=$escape($b['url']); $label=$escape($b['text']);
    return <<<HTML
<div data-post="anytour/$mid">
<a class="tgme_widget_message_owner_name" href="https://t.me/anytour">Owner</a>
<a class="tgme_widget_message_date" href="$url">date</a>
<a class="tgme_widget_message_photo_wrap $photo 52_13" href="$url"></a>
<div class="tgme_widget_message_text js-message_text">$caption</div>
<div class="tgme_widget_message_inline_keyboard"><div class="tgme_widget_message_inline_row"><a class="tgme_widget_message_inline_button url_button" href="$start"><span class="tgme_widget_message_inline_button_text">$label</span></a></div></div>
</div>
HTML;
}
function tg259TestAfter(array $spec,array $row,array $plan):array
{
    $v=json_decode($row['snapshot_json'],true,64,JSON_THROW_ON_ERROR);
    $at=1000*$row['now']+500;
    $msg=array_replace($v['raw_body'],array_intersect_key($plan,array_flip(['caption','caption_entities','reply_markup'])));
    $msg['edit_date']=$row['now'];
    $resp=['transport_error'=>false,'http'=>200,'data'=>['ok'=>true,'result'=>$msg]];
    $after=tg259TestSnapshot($msg);
    $meta=$after['metadata']+$v['metadata'];
    $meta['source_event_id']='promoted-price:'.$row['publication_id'].':'.$at;
    $meta['observation_kind']='authorized_admin_content_edit';
    $meta['promoted_price_observed_at']=gmdate(DATE_ATOM,intdiv(tg279Epoch($plan['observed_at']),60)*60);
    $after['metadata']=$meta;
    $row['snapshot_json']=json_encode($after,JSON_THROW_ON_ERROR);
    $row['request_at']=$at;
    $row['version_id']++;
    $row['public_html']=tg259TestPublic($spec,$msg,$plan['photo']);
    return [$resp,$row];
}
function tg259TestReject(Closure $c):void
{
    global $bad;
    try{$c();} catch (RuntimeException $e){++$bad; return;}
    throw new LogicException('Unblocked invalid input');
}
function tg259TestOne(array $spec,array $row,array $offer,array $plan):void
{
    global $repeats,$bad;
    [$resp,$after]=tg259TestAfter($spec,$row,$plan);
    $journal=tg259Confirm($spec,$plan,$resp,$after);
    $mid=$spec['mid'];$tv=$spec['tv'];
    tg259TestReject(fn()=>tg259Plan($spec,$after,$offer,$journal));
    tg259TestReject(fn()=>tg259Plan($spec,$after,$offer,null));
    $now=$row['now']+180;
    $more=array_replace($after,['now'=>$now,'generatedAt'=>gmdate('Y-m-d\TH:i:s\Z',$now)]);
    $fresh=tg259TestOffer($tv,$now,114235.35);
    $plan2=tg259Plan($spec,$more,$fresh,$journal);
    tg259TestAssert($plan2['binding_sha256']===$plan['binding_sha256'] && $plan2['source_hash']!==$plan['source_hash']);
    tg259TestAssert(str_contains($plan2['caption'],'От 114 235,35 ₽') && substr_count($plan2['caption'],'💰')===1);
    tg259TestAssert($plan2['reply_markup']===$plan['reply_markup'] && $plan2['caption_entities']===[]);
    [$resp2,$after2]=tg259TestAfter($spec,$more,$plan2);
    $journal2=tg259Confirm($spec,$plan2,$resp2,$after2);
    tg259TestAssert($journal2['state']==='verified' && $journal2['new_version']===$row['version_id']+2);
    ++$repeats;
    foreach (['binding_sha256'=>'','state'=>'started','state2'=>'provider_verified','next_hash'=>'alien','new_version'=>1,
        'at'=>1,'source_hash'=>'','publication_id'=>1,'mid'=>1,'tv'=>1,'platform'=>'max','url'=>'https://t.me/example/1'] as $k=>$x) {
        if ($k==='state2') $k='state';
        tg259TestReject(fn()=>tg259Plan($spec,$more,$fresh,[$k=>$x]+$journal));
    }
    foreach (['post_channel_id'=>10,'busy'=>1,'state'=>'claimed','channel_active'=>0,'source_active'=>0,'claim_token'=>'active','config_version'=>3,
        'button_text'=>'Другое','external_message_id'=>1,'public_html'=>str_replace('data-post="','data-post="wrong/',$row['public_html'])] as $k=>$x)
        tg259TestReject(fn()=>tg259Plan($spec,[$k=>$x]+$row,$offer));
    foreach (['price'=>11,'tourvisorHotelId'=>1,'adults'=>1,'currency'=>'EUR','recordId'=>'','fuelIncluded'=>true,'expiresAt'=>$row['generatedAt']] as $k=>$x)
        tg259TestReject(fn()=>tg259Plan($spec,$row,[$k=>$x]+$offer));
    tg259TestReject(fn()=>tg259Plan($spec,['now'=>$row['now']+121]+$row,$offer));
    tg259TestReject(fn()=>tg259Plan(['group'=>'xml9']+$spec,$row,$offer));
    tg259TestReject(fn()=>tg259Confirm($spec,$plan,['transport_error'=>true]+$resp,$after));
    tg259TestReject(fn()=>tg259Confirm($spec,$plan,$resp,['request_at'=>2]+$after));
    tg259TestReject(fn()=>tg259Confirm($spec,$plan,$resp,['public_html'=>$row['public_html']]+$after));
    tg259TestReject(fn()=>tg259Confirm($spec,$plan,$resp,['version_id'=>$row['version_id']]+$after));
    tg259TestReject(fn()=>tg259Confirm($spec,$plan,['http'=>400]+$resp,$after));
    tg259TestReject(fn()=>tg259Confirm($spec,['caption'=>'mismatch']+$plan,$resp,$after));
    $wrong=$resp; $wrong['data']['result']['photo'][0]['file_unique_id']='wrong';
    tg259TestReject(fn()=>tg259Confirm($spec,$plan,$wrong,$after));
    $wrong=$resp; $wrong['data']['result']['reply_markup']['inline_keyboard'][0][0]['url']='https://t.me/unknown_bot';
    tg259TestReject(fn()=>tg259Confirm($spec,$plan,$wrong,$after));
    tg259TestReject(fn()=>tg259Confirm($spec,$plan,$resp,['public_html'=>str_replace('inline_button url_button','inline_button wrong',$after['public_html'])]+$after));
}

$now=strtotime('2026-12-23T12:31:00Z');
$repeats=$bad=0;
foreach([[229,1136,'step3_227',11000001,12000001],[651,1096,'wave1_20',4814,26619],[7889,293,'xml12',4830,26672]] as [$tv,$mid,$group,$pub,$ver]) {
    $spec=['tv'=>$tv,'cid'=>6,'mid'=>$mid,'group'=>$group,'url'=>'https://t.me/anytour/'.$mid];
    if($group==='wave1_20') $spec+=['publication'=>$pub,'version'=>$ver];
    $known=tg259Spec($spec);
    $token='p_'.str_repeat('t',24);
    $button=['url'=>'https://t.me/anyru_bot?start='.$token, 'text'=>'✈️ Рассчитать на мои даты'];
    $msg=['caption'=>"✈️ Туры в Sample 🌴 & Beach\n\nЗапросите расчёт.",'photo'=>[['file_unique_id'=>'synthetic_'.$tv]],
        'message_id'=>$mid,'reply_markup'=>['inline_keyboard'=>[[$button]]],
        'chat'=>['id'=>-1001845835645,'username'=>'anytour','type'=>'channel']];
    $v=tg259TestSnapshot($msg);
    $v['metadata']['tourvisor_id']=$tv;
    $row=['publication_id'=>$known['publication']??$pub,'version_id'=>$known['version']??$ver,
        'post_channel_id'=>6,'platform'=>'telegram','channel_id'=>'-1001845835645','config_version'=>2,
        'channel_source'=>9,'source_id'=>'9','source_key'=>'tg_anytour_msk','source_active'=>1,'channel_active'=>1,
        'bot_key'=>'anyru_bot','bot_url'=>'https://t.me/anyru_bot','canonical_bot_username'=>'anyru_bot','button_text'=>$button['text'],
        'state'=>'sent','external_message_id'=>(string)$mid,'start_payload'=>$token,'busy'=>'0','snapshot_json'=>json_encode($v),
        'receipt_json'=>'{}','now'=>$now,'generatedAt'=>gmdate('Y-m-d\TH:i:s\Z',$now),
        'public_html'=>tg259TestPublic($spec,$msg,'1234509876123456789')];
    $row['public_html']=str_replace('✈️','<i class="emoji"><b>✈️</b></i>',$row['public_html']);
    $o=tg259TestOffer($tv,$now,210000.5);
    $plan=tg259Plan($spec,$row,$o);
    tg259TestAssert($plan['caption_entities']===[] && tg279Canonical($plan['reply_markup']['inline_keyboard'][0])===tg279Canonical([$button]));
    tg259TestAssert(str_contains($plan['caption'],'От 210 000,5 ₽') && substr_count($plan['caption'],'💰')===1);
    tg259TestOne($spec,$row,$o,$plan);
}
tg259TestAssert($repeats===3 && $bad===126);
echo json_encode(compact('repeats','bad'),JSON_THROW_ON_ERROR),PHP_EOL;
