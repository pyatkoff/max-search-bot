<?php
declare(strict_types=1);
// No application, transport, editor, live time, persistence or network.
namespace PricePublicLagTest;
use RuntimeException;
use LogicException;

if(PHP_SAPI!=='cli')exit(1);
function hook_need(bool $ok,string $why):void {if(!$ok)throw new RuntimeException($why);}
function check(bool $ok,string $why):void {if(!$ok)throw new LogicException($why);}
function time():int {global $clock;return $clock;}
function sleep(int $seconds):int {throw new LogicException('blocking sleep');}
function hook_load_telegram_reader():void {}
function hook_journal($op):array {global $child,$lookups;check($op==='original','operation');++$lookups;return $child;}
function hook_measure(&$out,$name,$fn):mixed {check(in_array($name,['post_edit','telegram_readback'],true),'unexpected action');return $fn();}
function hook_append($lock,$state):void {global $saved;$saved[]=$state;}
function monitor_hook_fixed_child_error(string $error):string{return $error;}
class ConversationDb {static function connection(){return null;}}
class ChannelPostRegistryService {
    function publication(int $id):array {global $p;check($id===7,'wrong publication');return $p;}
}
class ChannelPostButtonTransport {static function buttonUrl($post):string {return 'button';}}
class PromotedHotelPriceWriter {
    static function publicBytes(string $url):string {
        global $pages,$reads,$clock;
        check($url==='https://t.me/s/any_toour/131' && $pages!==[],'unexpected GET');
        $reads++;
        $text=array_shift($pages);
        $button=$text==='wrong button'?'different':'button';
        if($text==='late'){$clock+=100;$text='target';}
        return '<article data-post="any_toour/131"><div class="tgme_widget_message_text">'.$text.
            '</div><a class="tgme_widget_message_photo_wrap"></a><a class="tgme_widget_message_inline_button" href="'.
            $button.'">✈️ Узнать стоимость тура</a></article>';
    }
}
foreach(['monitor-price-after-collection.php'=>['hook_attempt_photo','hook_attempt_telegram_caption','hook_attempt_post_readback'],
         'monitor-price-delivery.php'=>['delivery_reason','delivery_guard','delivery_telegram_blocked','delivery_telegram_refusal','delivery_confirm_telegram','delivery_edit_once','delivery_public_lag']] as $file=>$names){
    $source=file_get_contents(__DIR__.'/'.$file);
    foreach($names as $name){
        $start=strpos($source,'function '.$name.'(');
        if($start===false && $name==='delivery_public_lag')continue;
        check($start!==false,$name);
        eval('namespace '.__NAMESPACE__.'; use DOMDocument; use DOMXPath; use RuntimeException; use Throwable; use Closure; '.
            substr($source,$start,strpos($source,"\n}",$start)-$start+2));
    }
}
$registry=new ChannelPostRegistryService();
$url='https://t.me/any_toour/131';
$plan=['publication_id'=>7,'version_id'=>10,'mid'=>'131','url'=>$url,'photo'=>['telegram','photo'],
       'button'=>'button','old'=>hash('sha256','old'),'target'=>hash('sha256','target')];
$record=str_repeat('a',64);
$native=['receipt_sha256'=>str_repeat('b',64)];
$cases=[
    // input, scheduled, parent confirmation
    'lag corrected'=>[['old','target'],true,true],
    'lost reply'=>[['old','target'],true,true],
    'lag remains'=>[['old','old'],true,false],
    'conflict after lag'=>[['old','other'],true,false],
    'changed button'=>[['old','wrong button'],true,false],
    'late completion'=>[['old','late'],true,false],
    'different public text'=>[['other'],false,false],
    'already fresh'=>[['target'],false,true],
    'different registry'=>[['old'],false,false],
    'wrong record'=>[['old'],false,false],
    'unmatched version'=>[['old'],false,false],
    'same version'=>[['old'],false,false],
    'missing version'=>[['old'],false,false],
    'prior child'=>[['old'],false,false],
    'deadline'=>[['old'],true,false],
    'narrow permit'=>[['old'],true,false],
    'receipt replaced'=>[['old'],true,false],
    'intent replaced'=>[['old'],true,false],
    'child replaced'=>[['old'],true,false],
    'version drift'=>[['old','target'],true,false],
    'cycle ended'=>[['old'],true,false],
    'partial child'=>[[],false,false],
    'manifest changed'=>[[],false,false],
];
foreach($cases as $case=>[$pages,$scheduled,$confirmed]){
    $p=['project_key'=>'anytour','platform'=>'telegram','state'=>'sent','external_message_id'=>'131','version_id'=>11,
        'snapshot'=>['post_url'=>$url,'text'=>'target','metadata'=>['monitor_price_record_id'=>$record],
            'attachments'=>[['type'=>'image','provider'=>'telegram','file_unique_id'=>'photo']]]];
    $receipt=['platform'=>'telegram','body_photo_button_verified'=>true,'existing_message_reused'=>true,
              'text_sha256'=>$plan['target'],'version_id'=>11,'previous_version_id'=>10,'publication_id'=>7,
              'message_id'=>'131','post_url'=>$url,'monitor_price'=>['record_id'=>$record]];
    if($case==='different registry')$p['snapshot']['text']='foreign';
    if($case==='wrong record')$p['snapshot']['metadata']['monitor_price_record_id']='different';
    if($case==='unmatched version')$receipt['version_id']=12;
    if($case==='same version')$p['version_id']=$receipt['version_id']=10;
    if($case==='missing version')unset($receipt['version_id']);
    $child=['manifest_hash'=>$case==='manifest changed'?'other':'manifest','complete'=>$case!=='partial child',
        'posts'=>[['state'=>'confirmed','receipt'=>$receipt]]];
    $state=['nightly_cycle'=>['state'=>'started','native_receipt_sha256'=>$native['receipt_sha256']],
        'telegram_pending'=>[2=>['operation'=>'original','manifest_hash'=>'manifest','plan'=>$plan,
        'mark'=>['record_id'=>$record],'receipt_sha256'=>$native['receipt_sha256'],'until'=>$case==='narrow permit'?1105:1160]]];
    $reads=$writes=$lookups=0;$clock=1000;$saved=$deferred=$out=[];
    $edit=static function()use(&$writes,$case){++$writes;if($case==='lost reply')throw new RuntimeException('hook_child_failed_read_original_journal');};
    delivery_guard(function()use(&$deferred,&$state,&$out,$registry,$case,$edit){
        if($case==='prior child')delivery_confirm_telegram(2,$registry,$state,null,$out,true);
        else delivery_edit_once(2,$registry,$state,null,$out,1160,$edit,$deferred);
    },$out,'telegram',2);
    check(isset($deferred[2])===$scheduled,'deferred '.$case);
    if($scheduled){
        check(!$saved && count($state['telegram_pending'])===1 && $out['channel_delivery']['telegram']['first_read'][2]==='stale_public',
            'false acknowledgment '.$case);
        $clock=1059;
        delivery_public_lag($deferred,$state,null,$out,$native,1160);
        check($reads===1 && count($deferred)===1,'early read');
    }
    $clock=1060;
    $source=$native;
    if($case==='receipt replaced')$source['receipt_sha256']=str_repeat('c',64);
    if($case==='cycle ended')$state['nightly_cycle']['state']='finished';
    if($case==='intent replaced')$state['telegram_pending'][2]['mark']['record_id']='changed';
    if($case==='child replaced')$child['posts'][0]['receipt']['version_id']=12;
    if($case==='version drift')$p['version_id']=12;
    $before=$state;
    for($i=0;$i<2;$i++)delivery_public_lag($deferred,$state,null,$out,$source,$case==='deadline'?1105:1160);
    check(!$pages && $reads<=2 && $lookups<=2 && $writes===($case==='prior child'?0:1),'replayed '.$case);
    if($confirmed){
        check(!$state['telegram_pending'] && $saved===[$state] && $out['channel_delivery']['telegram']['confirmed']===[2]
            && !isset($out['channel_delivery']['telegram']['held'][2]),'confirmation '.$case);
    }else check($state===$before && !$saved && isset($out['channel_delivery']['telegram']['held'][2]),'intent changed '.$case);
}
echo count($cases)." deferred Telegram readback checks passed\n";

// Two writes share a due batch. Public lag alone can schedule a second read.
$clock=1000;$saved=$deferred=$out=[];$writes=$reads=$lookups=0;
$state=['nightly_cycle'=>['state'=>'started','native_receipt_sha256'=>$native['receipt_sha256']]];
$child['manifest_hash']='manifest';
$pages=['old','target','target'];
foreach([2,3] as $tv){
    $state['telegram_pending'][$tv]=['operation'=>'original','manifest_hash'=>'manifest','plan'=>$plan,
        'mark'=>['record_id'=>$record],'receipt_sha256'=>$native['receipt_sha256'],'until'=>2100];
    delivery_edit_once($tv,$registry,$state,null,$out,2100,static function()use(&$writes){$writes++;},$deferred);
    $clock++;
}
$clock=1319;
delivery_public_lag($deferred,$state,null,$out,$native,2100);
check(!$reads && !$saved && count($deferred)===2,'inline or early read');
$clock=1320;
delivery_public_lag($deferred,$state,null,$out,$native,2100);
check($reads===2 && array_keys($state['telegram_pending'])===[2] && $deferred[2][0]===1900,'batch lost or stale');
$clock=1899;
delivery_public_lag($deferred,$state,null,$out,$native,2100);
check($reads===2,'early retry');
$clock=1900;
delivery_public_lag($deferred,$state,null,$out,$native,2100);
check($reads===3 && $writes===2 && !$deferred && !$state['telegram_pending'] && count($saved)===2,'retry or replay');
echo "Delayed batch and stale-only retry passed\n";
$state['telegram_pending'][2]=['operation'=>'original','manifest_hash'=>'manifest'];
$child=['complete'=>false,'manifest_hash'=>'manifest','posts'=>[['provider_response'=>['http'=>429,'data'=>['parameters'=>['retry_after'=>31]]]]]];
delivery_guard(function()use(&$state,&$out,$registry){
    delivery_confirm_telegram(2,$registry,$state,null,$out);
},$out,'telegram',2);
check($out['channel_delivery']['telegram']['rate_limited'] && $out['channel_delivery']['telegram']['retry_after']===31
    && isset($state['telegram_pending'][2]) && $reads===3,'429 replay');

$restart=[];
check(end($saved)['telegram_retry_until']===1932
    && delivery_telegram_blocked(end($saved),$restart,1931)
    && $restart['channel_delivery']['telegram']['retry_after']===1
    && !delivery_telegram_blocked(end($saved),$restart,1932),'restart lost retry_after');
check(delivery_telegram_blocked(['telegram_retry_until'=>null],$restart,2300),'malformed cooldown passed');
$state=['telegram_pending'=>[2=>['operation'=>'original','manifest_hash'=>'manifest']]];
$child['posts'][0]['provider_response']=['http'=>200,'data'=>['error_code'=>429]];
$saved=[];$out=[];$writes=0;
delivery_guard(function()use(&$state,&$out,$registry,&$writes,$clock){
    delivery_edit_once(2,$registry,$state,null,$out,$clock+10,static function()use(&$writes){
        ++$writes;throw new RuntimeException('hook_child_failed_read_original_journal');
    });
},$out,'telegram',2);
check($writes===1 && $reads===3 && count($saved)===1 && $saved[0]['telegram_retry_until']===$clock+61
    && isset($state['telegram_pending'][2]) && $out['channel_delivery']['telegram']['rate_limited'],'late 429 lost or replayed');
$child['manifest_hash']='other';
delivery_telegram_refusal($child,$state['telegram_pending'][2],$state,null,$out);
check(count($saved)===1,'unrelated child changed journal');
echo "Telegram 429 cooldown passed (restart, malformed state, late refusal and manifest)\n";
