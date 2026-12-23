<?php
declare(strict_types=1);
require __DIR__.'/../../../integrations/ChannelPostIncomingAdapter.php';
require __DIR__.'/telegram-delivery-store.php';
class ChannelPostRegistryService {
 public array $p,$snap=[];
 public function __construct(array $p){$this->p=$p;}
 public function registerPublication($project,$channel,$bot,$cid,$mid,$snap){
    $this->snap=$snap;
    return ['snapshot'=>$snap,'start_payload'=>$this->p['start_payload'],'state'=>'sent',
        'publication_id'=>$this->p['publication_id'],'version_id'=>$this->p['version_id']+1];
 }
}
function testStore($s,$r,$p,$reply,$after,$at){
 $msg=&$reply['data']['result'];
 $msg['photo'][0]+=['file_id'=>'test','width'=>600,'height'=>460];
 $msg["edit_date"]??=intdiv($at,1000);
 $msg['date']??=$msg['edit_date']-60;
 $registry=new ChannelPostRegistryService($r);
 $v=TelegramDeliveryStore::register($registry,$s,$r,$p,$reply,$at);
 $after['snapshot_json']=json_encode($registry->snap,JSON_THROW_ON_ERROR);
 if($s['cid']===6){$after['request_at']=$at; $receipt=tg259Confirm($s,$p,$reply,$after);}
 else $receipt=tg279Confirm($s,$p,$reply,$after);
 echo "Channel ",$s['cid']," ",$receipt['state'],"\n";
}
require __DIR__.'/test-telegram-fastfill.php';
[$s,$r,$snap]=tg279TestScenario($proof,$base,$token,true);
$fake=['mid'=>$mid,'caption'=>$base,'caption_entities'=>$snap['markup'],'reply_markup'=>['inline_keyboard'=>$snap['keyboard']],'photo'=>'123456789123456789'];
$r+=['generatedAt'=>$source['generatedAt'],'now'=>$today,'public_html'=>tg279TestPublic($fake)];
$p=tg279Plan($s,$r,$offer);
[$after,$reply]=tg279TestAfter($r,$p);
testStore($s,$r,$p,$reply,$after,$today*1000);
require __DIR__.'/test-telegram-anytour.php';
[$reply,$after]=tg259TestAfter($spec,$row,$plan);
testStore($spec,$row,$plan,$reply,$after,$after['request_at']);
