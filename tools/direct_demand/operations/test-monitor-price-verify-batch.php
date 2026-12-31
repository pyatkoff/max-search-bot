<?php
declare(strict_types=1);
// No publisher, supplier, production database, credentials, clock or network.
namespace PriceVerificationTest;
use RuntimeException;
use LogicException;

if(PHP_SAPI!=='cli')exit(1);
define('PRICE_SEPARATE_VERIFY',true);
function check(bool $ok,string $why):void {if(!$ok)throw new LogicException($why);}
function hook_need(bool $ok,string $why):void {if(!$ok)throw new RuntimeException($why);}
function time():int {global $clock;return $clock;}
function sleep(int $seconds):int {throw new LogicException('blocking sleep');}
function hook_load_telegram_reader():void {}
function monitor_price_time($at):int {return strtotime($at);}
function hook_journal($op):?array {global $logs;return $logs[$op]??null;}
function hook_measure(&$out,$name,$fn):mixed {check($name==='telegram_readback','unexpected action');return $fn();}
function hook_append($lock,$state):void {global $saved,$failAt;check(is_resource($lock),'lock lost');if($failAt===count($saved)+1)throw new RuntimeException('fixture_checkpoint_failed');$saved[]=$state;}
function monitor_hook_fixed_child_error(string $error):string{return $error;}
class ConversationDb {
    static function connection(){return new self;}
    function prepare($sql){check(str_starts_with($sql,'SELECT COUNT(*) FROM post_versions'),'unexpected query');return $this;}
    function execute($args){return $args===[123];}
    function fetchColumn(){global $claims;return array_shift($claims);}
}
class ChannelPostRegistryService {
    function publication(int $id):array {global $posts;return $posts[$id];}
}
class ChannelPostButtonTransport {static function buttonUrl($post):string {return 'button';}}
class PromotedHotelPriceWriter {
    static function publicBytes(string $url):string {
        global $reads,$html,$clock,$delay;
        $reads[]=$url;
        $clock+=$delay;
        return $html;
    }
}
foreach(['monitor-price-after-collection.php'=>['hook_route_check','hook_route_telegram_url','hook_attempt_photo','hook_attempt_telegram_caption','hook_attempt_post_readback'],
         'monitor-price-delivery.php'=>['delivery_reason','delivery_guard','delivery_telegram_refusal','delivery_pending_operation_matches','delivery_confirm_telegram','delivery_expired_empty_pending_plan','delivery_retire_expired_empty_pending','delivery_verify_batch','delivery_refused_429_plan','delivery_refused_old_post','delivery_telegram']] as $file=>$names){
    $source=file_get_contents(__DIR__.'/'.$file);
    $source=str_replace("\$path='/var/www/anytoour/data/channel-post-operations/'.\$op.'/receipt.jsonl';","\$path=\$GLOBALS['testJournal']??'';",$source);
    foreach($names as $name){
        $start=strpos($source,'function '.$name.'(');
        check($start!==false,$name);
        eval('namespace '.__NAMESPACE__.'; use DOMDocument; use DOMXPath; use RuntimeException; use Throwable; use Closure; use TelegramDeliveryRoutes; '.
            substr($source,$start,strpos($source,"\n}",$start)-$start+2));
    }
}
$lock=fopen('php://temp','w+b');
foreach(['batch','early','rounded','crash early','legacy stale','stale early','deadline','slow','missing child','changed child','wrong url','version drift','target drift',
    'wrong price','wrong time','wrong record','hold','stale','crash','bounded','bad button','wrong post','replaced intent','routes','batch_many','checkpoint_failure','partial_checkpoint_failure'] as $case){
    $clock=1800000000+(int)($case==='rounded');
    $registry=new ChannelPostRegistryService();
    $state=['telegram_waiting_ids'=>[987],'nightly_cycle'=>['state'=>'completed']];
    $roster=$logs=$posts=$out=$reads=$saved=[];
    $html='';$delay=0;$failAt=0;
    if($case==='routes'){
        require_once __DIR__.'/telegram-delivery-routes.php';
        $state['telegram_ads']['scope']=\TelegramDeliveryRoutes::digest();
    }
    foreach($case==='routes'?[129,106]:(in_array($case,['batch_many','partial_checkpoint_failure'],true)?range(131,148):($case==='batch'||$case==='bounded'||$case==='checkpoint_failure'?[131,132]:[131])) as $tv){
        $mid=$case==='routes'?($tv===129?131:468):$tv;
        $url='https://t.me/any_toour/'.$mid;
        $record=hash('sha256','id'.$tv);$op='commercial-monitor-price-h'.$tv.'-'.$record;
        $roster[]=['tourvisor_hotel_id'=>$tv,'posts'=>['telegram'=>$url]];
        $plan=['publication_id'=>$tv,'version_id'=>10,'mid'=>(string)$mid,'url'=>$url,'photo'=>['telegram','photo'],
            'button'=>'button','old'=>hash('sha256','old'),'target'=>hash('sha256','target'.$tv)];
        $mark=['price'=>10000+$tv,'observed_at'=>gmdate('c',$clock-500),'record_id'=>$record];
        $manifest=hash('sha256','manifest'.$tv);
        $source=hash('sha256','source'.$tv);
        $state['telegram_pending'][$tv]=['operation'=>$op,'manifest_hash'=>$manifest,'mark'=>$mark+['at'=>gmdate('c',$clock)],
            'receipt_sha256'=>$source,'plan'=>$plan,'until'=>$clock+15];
        $posts[$tv]=['project_key'=>'anytour','platform'=>'telegram','state'=>'sent','external_message_id'=>(string)$mid,'version_id'=>11,
            'snapshot'=>['post_url'=>$url,'text'=>'target'.$tv,'metadata'=>['monitor_price_record_id'=>$record],
                'attachments'=>[['type'=>'image','provider'=>'telegram','file_unique_id'=>'photo']]]];
        $receipt=['platform'=>'telegram','body_photo_button_verified'=>true,'existing_message_reused'=>true,
            'text_sha256'=>$plan['target'],'version_id'=>11,'previous_version_id'=>10,'publication_id'=>$tv,
            'message_id'=>(string)$mid,'post_url'=>$url,'monitor_price'=>$mark];
        $logs[$op]=['manifest_hash'=>$manifest,'complete'=>true,'posts'=>[['state'=>'confirmed','receipt'=>$receipt]]];
        delivery_confirm_telegram($tv,$registry,$state,$lock,$out);
        check(isset($state['telegram_verify'][$tv]) && !$reads && !$saved,'inline read or confirmation');
        $html.='<article data-post="any_toour/'.$mid.'"><div class="tgme_widget_message_text">target'.$tv.
            '</div><a class="tgme_widget_message_photo_wrap"></a><a class="tgme_widget_message_inline_button" href="button">✈️ Узнать стоимость тура</a></article>';
    }
    $state=json_decode(json_encode($state,JSON_THROW_ON_ERROR),true,64,JSON_THROW_ON_ERROR);
    check($state['telegram_verify'][$tv]['due']===($case==='rounded'?1800000330:1800000300)
        && $state['telegram_verify'][$tv]['retry']===$clock+900,'legacy first ticket');
    if($case==='legacy stale')$state['telegram_verify'][$tv]['due']=$clock+900;
    if($case==='crash early')unset($state['telegram_verify']);
    if(in_array($case,['early','rounded','crash early','legacy stale'],true)){
        $clock+=match($case){'early'=>59,'rounded'=>88,'crash early'=>299,'legacy stale'=>899};
        $before=$state;$out=[];
        delivery_verify_batch($roster,$state,$lock,$out,$clock+500);
        check(!$reads && !$saved && $before===$state && !$out['telegram_verification']['checked'],'premature read '.$case);
        $clock++;
    }else $clock+=$case==='stale early'?60:335;
    if($case==='missing child')$logs=[];
    if($case==='changed child')$logs[$op]['other']=true;
    if($case==='wrong url')$roster[0]['posts']['telegram'].='9';
    if($case==='version drift')$posts[$tv]['version_id']++;
    if($case==='target drift')$posts[$tv]['snapshot']['text']='other';
    if($case==='wrong record')$posts[$tv]['snapshot']['metadata']['monitor_price_record_id']='bad';
    if($case==='hold')$state['holds'][$tv]=['operation'=>$op];
    if($case==='replaced intent')$state['telegram_pending'][$tv]['receipt_sha256']=str_repeat('f',64);
    if(in_array($case,['crash','wrong price','wrong time'],true))unset($state['telegram_verify']);
    if($case==='wrong price')$logs[$op]['posts'][0]['receipt']['monitor_price']['price']++;
    if($case==='wrong time')$logs[$op]['posts'][0]['receipt']['monitor_price']['observed_at']='bad';
    if($case==='bad button')$html=str_replace('href="button"','href="other"',$html);
    if($case==='wrong post')$html=str_replace('any_toour/131','any_toour/132',$html);
    if($case==='stale'||$case==='stale early')$html=str_replace('target131','old',$html);
    if($case==='slow')$delay=300;
    $out=[];$before=$state;
    if(in_array($case,['checkpoint_failure','partial_checkpoint_failure'],true)){
        $failAt=$case==='checkpoint_failure'?1:2;
        try{delivery_verify_batch($roster,$state,$lock,$out,$clock+500);throw new LogicException('missing checkpoint failure');}
        catch(RuntimeException $e){check($e->getMessage()==='fixture_checkpoint_failed','wrong checkpoint failure');}
        $durable=$saved?end($saved):$before;$already=$case==='checkpoint_failure'?0:8;
        check(count($out['telegram_verification']['verified']??[])===$already&&count($out['channel_delivery']['prior_telegram']['confirmed']??[])===$already,'uncommitted confirmation reported');
        check(count($durable['telegram_pending'])===count($roster)-$already,'lost pending on checkpoint failure');
        $state=$durable;$failAt=0;$out=[];$reads=[];
        delivery_verify_batch($roster,$state,$lock,$out,$clock+500);
        check(count($out['telegram_verification']['verified'])===count($roster)-$already&&!$state['telegram_pending'],'safe readback resume');
        check(count($reads)===1,'unexpected replay/write');continue;
    }
    delivery_verify_batch($roster,$state,$lock,$out,$clock+($case==='deadline'?45:500),$case==='bounded'?1:250);
    check($before['telegram_waiting_ids']===$state['telegram_waiting_ids'] && $before['nightly_cycle']===$state['nightly_cycle'],'sibling changed');
    $result=$out['telegram_verification'];
    if($case==='routes'){
        check(!defined('PRICE_TG_ADS_ENABLED') && $result['verified'][129]['ad_route']===true
            && $result['verified'][106]['ad_route']===false && count($saved)===1 && count($reads)===1,'ad URL');
        continue;
    }
    if(in_array($case,['batch','crash','bounded','batch_many','early','rounded','crash early','legacy stale'],true)){
        $ids=$case==='batch_many'?range(131,148):($case==='batch'?[131,132]:[131]);
        check(array_keys($result['verified'])===$ids && count($saved)===(int)ceil(count($ids)/8) && count($reads)===1,'unexpected reads '.$case);
        check(array_keys($state['telegram_pending'])===($case==='bounded'?[132]:[]),'pending lost '.$case);
        check($result['public_gets']===1 && $result['verified'][131]['receipt_sha256']===hash('sha256','source131'),'source binding');
        if($case==='batch'){
            $next=[];
            delivery_verify_batch($roster,$state,$lock,$next,$clock+300);
            check($next['telegram_verification']['checked']===0 && count($reads)===1 && count($saved)===1,'confirmation replay');
        }
    }else{
        check(!isset($result['verified']) && $state['telegram_pending']===$before['telegram_pending'],'false confirmation '.$case);
        if($case==='stale'||$case==='stale early'){
            $ticket=$state['telegram_verify'][$tv];
            check($ticket['due']===max(1800000300,$clock+60) && $ticket['retry']===$clock+60
                && $ticket['pin']===$before['telegram_verify'][$tv]['pin'] && count($saved)===1,'lag not deferred');
            $clock+=59;$html=str_replace('>old<','>target131<',$html);$next=[];
            $state=json_decode(json_encode($saved[0],JSON_THROW_ON_ERROR),true,64,JSON_THROW_ON_ERROR);
            delivery_verify_batch($roster,$state,$lock,$next,$clock+60);
            check(count($reads)===1 && count($saved)===1 && !$next['telegram_verification']['checked'],'premature retry');
            $clock++;$next=[];
            delivery_verify_batch($roster,$state,$lock,$next,$clock+60);
            check(count($reads)===2 && count($saved)===2 && !$state['telegram_pending'],'stale retry');
        }else check(!$saved && $before===$state,'extra append '.$case);
    }
}
echo "27 independent Telegram batch verification and checkpoint cases passed\n";

// A recorded 429 is an attempted edit with a definitive refusal, never a success.
require_once __DIR__.'/monitor-price-hook-contract.php';
$hotel=json_decode(file_get_contents(__DIR__.'/monitor-price-six-20261111-handoff.json'),true)['hotels'][0];
$tv=(int)$hotel['tourvisorHotelId'];
$row=array_column(json_decode(file_get_contents(__DIR__.'/monitor-price-hook-roster.json'),true)['rows'],null,'tourvisor_hotel_id')[$tv];
$url=$row['posts']['telegram'];$mid=basename($url);
$snapshot=$hotel['source'];$at=monitor_price_time($snapshot['generatedAt']);
$price=monitor_price_observation($snapshot,$tv,$at);$op=monitor_price_operation($price);
$plan=['publication_id'=>123,'version_id'=>456,'mid'=>$mid,'url'=>$url,'old'=>hash('sha256','old'),
    'target'=>hash('sha256','new'),'photo'=>['telegram','photo'],'button'=>'button'];
$pending=['operation'=>$op,'manifest_hash'=>hash('sha256','manifest'),'receipt_sha256'=>hash('sha256','receipt'),'plan'=>$plan,
    'mark'=>array_intersect_key($price,array_flip(['price','observed_at','record_id']))+['at'=>gmdate('c',$at)],'until'=>$at+30];
$original=['telegram_pending'=>[$tv=>$pending],'telegram_retry_until'=>$at+62,'telegram_confirmed'=>[$tv=>['record_id'=>'prior']],
    'completed'=>[$tv=>['operation'=>'prior']],'holds'=>[$tv=>['operation'=>'other']]];
$base=['operation'=>$op,'manifest_hash'=>$pending['manifest_hash'],'configs'=>[],'posts'=>[],'monitor_snapshot'=>$snapshot,'feed_binding'=>$row['feed_binding']];
$key='telegram:'.$row['key'];
$edit=['platform'=>'telegram','key'=>$row['key'],'logical_id'=>$row['logical_id'],'message_id'=>$mid,'publication_id'=>123,
    'old_version_id'=>456,'token'=>'token','post_url'=>$url,'photo_signature'=>'telegram:photo','text'=>'new','update_text'=>true,
    'monitor_price'=>$price,'price_link'=>['url'=>'button']];
$intent=$base;$intent['posts'][$key]=['state'=>'edit_started','plan'=>$edit,'edit_request_start_ms'=>$at*1000,'provider_write_attempts'=>1];
$last=$intent;$last['posts'][$key]['state']='provider_response_recorded';
$last['posts'][$key]['provider_response']=['http'=>429,'data'=>['error_code'=>429,'ok'=>false,'description'=>'Too Many Requests','parameters'=>['retry_after'=>60]]];
$prefix=jdRaw($base).jdRaw($intent);$raw=$prefix.jdRaw($last);
$clock=$at+400;$mtime=$at+1;
$reject=static function($state,$bytes,$when)use($tv,$url,$mtime):void{
    check(delivery_refused_429_plan($state,$tv,$url,$bytes,$mtime,$when,static function(){throw new LogicException('ambiguous read');})===null,'unsafe release');
};
foreach(['http','ok','code','result','retry','transport','second','receipt','plan','token drift'] as $variant){
    $bad=$last;$post=&$bad['posts'][$key];$reply=&$post['provider_response'];
    match($variant){
        'http'=>$reply['http']=500,'ok'=>$reply['data']['ok']=true,'code'=>$reply['data']['error_code']=400,
        'result'=>$reply['data']['result']=null,'retry'=>$reply['data']['parameters']['retry_after']='1',
        'transport'=>$reply['transport_error']=true,'second'=>$post['provider_write_attempts']=2,
        'receipt'=>$post['receipt']=[],'plan'=>$post['plan']['message_id']='999','token drift'=>$post['plan']['token']='other'
    };
    unset($post,$reply);
    $reject($original,$prefix.jdRaw($bad),$clock);
}
foreach([$prefix,$raw.$raw,substr($raw,0,-1),str_replace('telegram:photo','telegram:other',$raw),
    str_replace('"text":"new"','"text":"wrong"',$raw),str_replace('"old_version_id":456','"old_version_id":457',$raw)] as $bad)$reject($original,$bad,$clock);
foreach(['telegram_verify','telegram_withdrawal'] as $k){$bad=$original;$bad[$k][$tv]=[];$reject($bad,$raw,$clock);}
$bad=$original;$bad['telegram_confirmed'][$tv]['record_id']=$price['record_id'];$reject($bad,$raw,$clock);
$bad=$original;$bad['holds'][$tv]['operation']=$op;$reject($bad,$raw,$clock);
$bad=$original;$bad['completed'][$tv]['operation']=$op;$reject($bad,$raw,$clock);
$bad=$original;$bad['telegram_pending'][$tv]['until']=$clock;$reject($bad,$raw,$clock);
$bad=$original;$bad['telegram_retry_until']=$clock+1;$reject($bad,$raw,$clock);
$bad=$original;unset($bad['telegram_retry_until']);$reject($bad,$raw,$mtime+60);
check(delivery_refused_429_plan($original,$tv,$url,$raw,$mtime,$clock,static fn()=>false)===null,'missing readback');
$file=tmpfile();$testJournal=stream_get_meta_data($file)['uri'];
check(fwrite($file,$raw)===strlen($raw)&&fflush($file)&&touch($testJournal,$mtime),'write fixture');
$posts=[123=>['publication_id'=>123,'version_id'=>456,'start_payload'=>'token','project_key'=>'anytour','state'=>'sent',
    'platform'=>'telegram','external_message_id'=>$mid,'snapshot'=>['post_url'=>$url,'text'=>'old',
    'attachments'=>[['type'=>'image','provider'=>'telegram','file_unique_id'=>'photo']]]]];
$html='<article data-post="any_toour/'.$mid.'"><a class="tgme_widget_message_date" href="'.$url.'"></a><div class="tgme_widget_message_text">old</div><a class="tgme_widget_message_photo_wrap"></a><a class="tgme_widget_message_inline_button" href="button">✈️ Узнать стоимость тура</a></article>';
$delay=0;$failAt=0;$logs=[$op=>$last];
foreach(['claims','version','token','public','valid'] as $case){
    $state=$original;$out=$reads=$saved=[];$claims=[0,$case==='claims'?1:0];
    $posts[123]['version_id']=$case==='version'?457:456;
    $posts[123]['start_payload']=$case==='token'?'other':'token';
    $text=$html;if($case==='public')$html=str_replace('>old<','>other<',$html);
    delivery_verify_batch([$row],$state,$lock,$out,$clock+120);$html=$text;
    check(file_get_contents($testJournal)===$raw&&!isset($out['telegram_verification']['verified']),'changed child or delivery credit');
    if($case!=='valid'){check(!$saved&&$state===$original,'unexpected release '.$case);continue;}
    check(count($reads)===1&&count($saved)===1&&$saved[0]===$state&&$out['telegram_verification']['retired_refused_429']===[$tv],'failed release');
    $proof=$state['telegram_quarantine'][$op];$expected=$original;unset($expected['telegram_pending'][$tv]);$expected['telegram_quarantine'][$op]=$proof;
    check($proof['original']===$pending&&$proof['journal_sha256']===hash('sha256',$raw)&&$state===$expected,'lost evidence');
}
fclose($file);unset($testJournal);
$logs=[]; // The quarantine still prevents replay if the original child becomes unavailable.
try{
    delivery_telegram($row,$snapshot,$price,$state,$lock,'fixture',[],static fn()=>throw new LogicException('unexpected permit'),$out,$clock+120);
    throw new LogicException('replayed refusal');
}catch(RuntimeException $e){check($e->getMessage()==='telegram_prior_unresolved','wrong replay guard');}
echo "Telegram 429 refused intent preserved, no confirmation or replay\n";
