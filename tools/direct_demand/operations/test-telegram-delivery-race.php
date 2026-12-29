<?php
declare(strict_types=1);
// No configuration, SQL, network or credentials. Both transports fail if called.
require_once __DIR__.'/telegram-delivery-store.php';
function price_editor_tg(...$args):array{throw new LogicException('unexpected request');}
final class ChannelPostApiTransport {
    public static function captionRequest(...$args):array{throw new LogicException('unexpected request');}
}
function checkRace(Closure $test):void{
    try{$test();}catch(RuntimeException $e){return;}
    throw new LogicException('changed registry accepted');
}
$fixtures=0;
foreach(TelegramDeliveryRoutes::additional() as $tv=>$s){
    if(isset($seen[$s['group']])||isset($s['hold']))continue;
    $seen[$s['group']]=true;
    $row=['publication_id'=>$s['publication']??110011,'version_id'=>$s['version']??115,
        'post_channel_id'=>$s['cid'],'external_message_id'=>(string)$s['mid'],'start_payload'=>'test',
        'source_id'=>2,'source_key'=>'test','config_version'=>2,'snapshot_json'=>'{}','receipt_json'=>'{}',
        'state'=>'sent','busy'=>0,'channel_active'=>1,'source_active'=>1,'button_text'=>'Test'];
    $prepared=$row+['now'=>time(),'public_html'=>'fixture','generatedAt'=>gmdate('c')];
    $plan=['caption'=>'Test','caption_entities'=>[],'reply_markup'=>[],'publication_id'=>$row['publication_id'],
        'version_id'=>$row['version_id'],'tv'=>$tv,'mid'=>$s['mid'],'photo'=>'pic',
        'source_hash'=>tg279Source($s,$row,'pic')];
    $plan['hash']=tg279Hash($plan);
    TelegramDeliveryStore::assertCurrent($s,$prepared,$plan,$row);
    foreach(['busy'=>1,'state'=>'pending','source_active'=>0,'channel_active'=>0,'button_text'=>'Other',
        'post_channel_id'=>55,'external_message_id'=>'0','config_version'=>3,'start_payload'=>'changed',
        'publication_id'=>0,'version_id'=>1,'snapshot_json'=>'null'] as $name=>$v){
        checkRace(fn()=>TelegramDeliveryStore::assertCurrent($s,$prepared,$plan,[$name=>$v]+$row));
        ++$fixtures;
    }
    checkRace(fn()=>TelegramDeliveryStore::edit($s,['caption'=>'changed']+$plan));
    ++$fixtures;
}
if(count($seen)!==6)throw new LogicException('missing groups');
echo "$fixtures row and plan changes blocked before any provider call\n";

// Synthetic accepted caption. The bot that receives a channel update gets the
// native event before the editor can register its own response.
require_once __DIR__.'/test-telegram-anytour.php';
[$answer,$current]=tg259TestAfter($spec,$row,$plan);
$prior=['before_number'=>2,'after_number'=>3,'snapshot_json'=>$row['snapshot_json'],'receipt_json'=>$row['receipt_json']];
$event=hash('sha256','authenticated channel post');
$native=tg259TestSnapshot($answer['data']['result']);
$native['raw_body']['photo'][0]['file_id']='other_bot_handle';
$native['metadata']+=['source_event_id'=>$event,'source_sequence'=>'1001','source_sequence_scope'=>'telegram_update_id',
    'source_revision_ms'=>(string)($answer['data']['result']['edit_date']*1000)];
$current['version_id']+=20;
$current['snapshot_json']=json_encode($native,JSON_THROW_ON_ERROR);
$current['receipt_json']=json_encode(['verified'=>true,'event_id'=>$event,'reconciled'=>false],JSON_THROW_ON_ERROR);
$at=$current['request_at'];
$seenId=TelegramDeliveryStore::observedVersion($spec,$current,$prior,$plan,$answer,$at);
tg259TestAssert($seenId===$current['version_id']);
foreach(['busy'=>1,'state'=>'pending','start_payload'=>'other','source_id'=>900,'button_text'=>'changed',
    'receipt_json'=>'{}','version_id'=>$row['version_id']] as $name=>$value){
    checkRace(fn()=>TelegramDeliveryStore::observedVersion($spec,[$name=>$value]+$current,$prior,$plan,$answer,$at));
}
foreach(['before_number'=>1,'snapshot_json'=>'{}','receipt_json'=>'null'] as $name=>$value){
    checkRace(fn()=>TelegramDeliveryStore::observedVersion($spec,$current,[$name=>$value]+$prior,$plan,$answer,$at));
}
foreach(['markup','photo','caption','edit','receipt'] as $field){
    $bad=$native;
    if($field==='markup')$bad['raw_body']['reply_markup']['inline_keyboard'][0][0]['url'].='x';
    if($field==='photo')$bad['attachments'][0]['file_unique_id'].='_other';
    if($field==='caption')$bad['text'].='x';
    if($field==='edit')$bad['raw_body']['edit_date']++;
    if($field==='receipt')$bad['metadata']['source_event_id']=str_repeat('f',64);
    $changed=['snapshot_json'=>json_encode($bad,JSON_THROW_ON_ERROR)]+$current;
    checkRace(fn()=>TelegramDeliveryStore::observedVersion($spec,$changed,$prior,$plan,$answer,$at));
}
checkRace(fn()=>tg259Confirm($spec,$plan,$answer,$current));
$current['observed_event']=$event;
$registered=tg259Confirm($spec,$plan,$answer,$current);
tg259TestAssert($registered['new_version']===$seenId && $registered['observed_event']===$event);
$next=tg259Current($spec,$current,$registered);
tg259TestAssert($next['source_hash']===tg279Source($spec,$current,$plan['photo']));
checkRace(fn()=>tg259Current($spec,['receipt_json'=>'{}']+$current,$registered));
checkRace(fn()=>tg259Confirm($spec,$plan,$answer,['public_html'=>$row['public_html']]+$current));
echo "Existing, exact native channel version accepted without another edit
";
require __DIR__.'/test-telegram-fastfill-reselection.php';
