<?php
declare(strict_types=1);
// No database writes or requests. Use the plain-caption fixture's native webhook
// and public page as independent evidence of the outcome of an HTTP-0 attempt.
require_once __DIR__.'/telegram-delivery.php';
require_once __DIR__.'/test-telegram-anytour.php';
function transportReject(Closure $case):void{
    try{$case();}catch(RuntimeException $e){return;}
    throw new LogicException('ambiguous outcome accepted');
}
[$provider,$current]=tg259TestAfter($spec,$row,$plan);
$prior=['before_number'=>2,'after_number'=>3,'snapshot_json'=>$row['snapshot_json'],'receipt_json'=>$row['receipt_json']];
$event=hash('sha256','trusted native update');
$native=tg259TestSnapshot($provider['data']['result']);
$native['metadata']+=['source_event_id'=>$event,'source_sequence'=>'1001','source_sequence_scope'=>'telegram_update_id',
    'source_revision_ms'=>(string)($provider['data']['result']['edit_date']*1000)];
$current['version_id']+=20;
$current['snapshot_json']=json_encode($native,JSON_THROW_ON_ERROR);
$current['receipt_json']=json_encode(['verified'=>true,'event_id'=>$event,'reconciled'=>false],JSON_THROW_ON_ERROR);
$current['observed_event']=$event;
$at=$current['request_at'];
$failed=['transport_error'=>true,'http'=>0,'data'=>null];
$intent=['plan'=>$plan['hash'],'at'=>$at,'terms_sha256'=>hash('sha256','💰 '.explode("\n\n💰 ",$plan['caption'])[1]),'amount'=>210000.5];
$confirm=new ReflectionMethod(TelegramDelivery::class,'confirmedByUpdate');
$read=function(array $record,array $before,array $reply,array $planned,array $pending)use($spec,$confirm):array{
    $id=TelegramDeliveryStore::observedVersion($spec,$record,$before,$planned,$reply,$pending['at'],true);
    tg259TestAssert($id===$record['version_id']);
    return $confirm->invoke(null,$spec,$planned,$record,$pending);
};
tg259TestAssert(TelegramDeliveryStore::lostReply($failed));
tg259TestAssert(TelegramDeliveryStore::lostReply(['data'=>[]]+$failed));
$recovered=$read($current,$prior,$failed,$plan,$intent);
tg259TestAssert($recovered===tg259Confirm($spec,$plan,$provider,$current));
tg259TestAssert(tg259Current($spec,$current,$recovered)['caption']===$plan['caption']);
// HTTP 0 cannot ever stand in for a provider response or an edit permit.
transportReject(fn()=>TelegramDeliveryStore::checkedMessage($spec,$plan,$failed));
transportReject(fn()=>TelegramDeliveryStore::observedVersion($spec,$current,$prior,$plan,$failed,$at));
foreach([['http'=>0],['transport_error'=>true],$provider,['http'=>429]+$failed,['http'=>400]+$failed,
    ['http'=>'0']+$failed,['transport_error'=>false]+$failed,['data'=>['error_code'=>400]]+$failed,
    ['result'=>[]]+$failed] as $answer){
    tg259TestAssert(!TelegramDeliveryStore::lostReply($answer));
    transportReject(fn()=>$read($current,$prior,$answer,$plan,$intent));
}
foreach(['public_html'=>$row['public_html'],'busy'=>1,'state'=>'pending','start_payload'=>'other',
    'receipt_json'=>'{}','version_id'=>$row['version_id'],'source_id'=>900,'observed_event'=>'other'] as $k=>$v)
    transportReject(fn()=>$read([$k=>$v]+$current,$prior,$failed,$plan,$intent));
foreach(['before_number'=>1,'snapshot_json'=>'{}','receipt_json'=>'null'] as $k=>$v)
    transportReject(fn()=>$read($current,[$k=>$v]+$prior,$failed,$plan,$intent));
foreach(['caption','button','photo','channel','message','time'] as $field){
    $bad=$native;
    $raw=&$bad['raw_body'];
    if($field==='caption')$raw['caption'].='x';
    if($field==='button')$raw['reply_markup']['inline_keyboard'][0][0]['url'].='x';
    if($field==='photo')$raw['photo'][0]['file_unique_id'].='_other';
    if($field==='channel')$raw['chat']['id']++;
    if($field==='message')$raw['message_id']++;
    if($field==='time'){
        $raw['edit_date']+=61;
        $bad['metadata']['source_revision_ms']=(string)($raw['edit_date']*1000);
    }
    unset($raw);
    $changed=['snapshot_json'=>json_encode($bad,JSON_THROW_ON_ERROR)]+$current;
    transportReject(fn()=>$read($changed,$prior,$failed,$plan,$intent));
}
foreach(['plan'=>'other','amount'=>1,'terms_sha256'=>str_repeat('f',64)] as $k=>$v)
    transportReject(fn()=>$read($current,$prior,$failed,$plan,[$k=>$v]+$intent));
echo "Lost edit reply resolved only by consecutive native event and exact public caption\n";

// A published caption may change while the version in the registry stays put.
[$ok,$registered]=tg259TestAfter($spec,$row,$plan);
$prior=tg259Confirm($spec,$plan,$ok,$registered);
$now=$row['now']+180;
$registered['now']=$now;$registered['generatedAt']=gmdate('Y-m-d\TH:i:s\Z',$now);
$second=tg259Plan($spec,$registered,tg259TestOffer($spec['tv'],$now,114235.35),$prior);
[, $page]=tg259TestAfter($spec,$registered,$second);
$live=['public_html'=>$page['public_html']]+$registered;
$attempt=['tv'=>$spec['tv'],'url'=>$spec['url'],'publication_id'=>$second['publication_id'],'plan'=>$second['hash'],
    'terms_sha256'=>hash('sha256','💰 '.explode("\n\n💰 ",$second['caption'])[1]),'at'=>$now*1000,'amount'=>114235.35];
$prove=new ReflectionMethod(TelegramDelivery::class,'publicOutcome');
$observe=fn($r,$i,$t)=>$prove->invoke(null,$spec,$r,$prior,$i,$second,str_repeat('c',64),$t);
$mark=$observe($live,$attempt,$now+301);
tg259TestAssert($mark['new_version']===$registered['version_id'] && $mark['public_readback']['registry']===$prior);
$valid=new ReflectionMethod(TelegramDeliveryJournal::class,'confirmed');
tg259TestAssert($valid->invoke(null,$spec+["text"=>hash("sha256",explode("\n\n💰 ",$plan["caption"])[0])],$live,$mark));
foreach(['version_id'=>1,'busy'=>1,'claimed_at'=>1,'receipt_json'=>'changed','public_html'=>$registered['public_html'],
    'start_payload'=>'p_'.str_repeat('x',24)]as $field=>$bad)
    transportReject(fn()=>$observe([$field=>$bad]+$live,$attempt,$now+301));
transportReject(fn()=>$observe($live,$attempt,$now+299));
transportReject(fn()=>$observe($live,['amount'=>1]+$attempt,$now+301));
transportReject(fn()=>tg259Current($spec,$live,['record_id'=>'changed']+$mark));
$live['now']+=600;$live['generatedAt']=gmdate('Y-m-d\TH:i:s\Z',$live['now']);
$third=tg259Plan($spec,$live,tg259TestOffer($spec['tv'],$live['now'],135123.5),$mark);
tg259TestAssert($third['version_id']===$registered['version_id'] && str_contains($third['caption'],'135 123,5'));
echo "Public readback preserves the native version and permits a later checked price\n";
