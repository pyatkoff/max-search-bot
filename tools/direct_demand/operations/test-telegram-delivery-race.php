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
