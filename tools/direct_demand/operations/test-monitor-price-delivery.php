<?php
declare(strict_types=1);
require __DIR__.'/monitor-price-hook-contract.php';
require __DIR__.'/monitor-price-delivery.php';
function hook_need(bool $condition,string $message):void{monitor_price_require($condition,$message);}
function reject_delivery(Closure $work):void{
    try{$work();}catch(RuntimeException){return;}
    throw new RuntimeException('unexpected_acceptance');
}
$rows=json_decode(file_get_contents(__DIR__.'/monitor-price-hook-roster.json'),true)['rows'];
$hotel=json_decode(file_get_contents(__DIR__.'/monitor-price-six-20261111-handoff.json'),true)['hotels'][0];
$tv=(int)$hotel['tourvisorHotelId'];
$row=array_column($rows,null,'tourvisor_hotel_id')[$tv];
$snapshot=$hotel['source'];$now=strtotime($snapshot['generatedAt']);
$price=monitor_price_observation($snapshot,$tv,$now);
$hash=str_repeat('b',64);
$binding=$row['feed_binding'];$blocks=[];
foreach(['max','telegram'] as $channel){
    $texts[$channel]=monitor_hook_draft($row['templates'][$channel],$price);
    $blocks[$channel]='<offer id="'.$binding['offer_ids'][$channel].'"><url>'.htmlspecialchars($binding['destinations'][$channel],ENT_XML1).'</url><description>old</description></offer>';
}
$xml=[];
foreach(['telegram','max','all'] as $key){
    $xml['hotel-posts-'.$key.'.xml']='<yml_catalog date="old">'.($blocks[$key]??implode('',$blocks)).'</yml_catalog>';
}
$proof=['binding'=>$binding,'receipt_sha256'=>$hash,'operation'=>monitor_price_operation($price),
    'snapshot'=>$snapshot,'descriptions'=>$texts];
$input=delivery_xml_input([$proof],$hash,$xml,$now);
hook_need(count($input['files'])===3,'xml_count');
foreach($input['files'] as $file){
    $body=base64_decode($file['content_base64'],true);
    hook_need(substr_count($body,'<price>'.monitor_price_amount($price['price']).'</price>')===$file['rows']
        && !str_contains($body,'<description>old') && hash('sha256',$body)===$file['sha256'],'xml_price_changed');
}
reject_delivery(fn()=>delivery_xml_input([$proof],'',$xml,$now));
reject_delivery(fn()=>delivery_xml_input([$proof],str_repeat('c',64),$xml,$now));
reject_delivery(fn()=>delivery_xml_input([$proof],$hash,$xml,$now+901));
reject_delivery(fn()=>delivery_xml_input([$proof,$proof],$hash,$xml,$now));
$bad=$proof;$bad['binding']['destinations']['telegram'].='x';
reject_delivery(fn()=>delivery_xml_input([$bad],$hash,$xml,$now));
$bad=$proof;$bad['operation'].='x';
reject_delivery(fn()=>delivery_xml_input([$bad],$hash,$xml,$now));
$mark=delivery_mark($price);
hook_need(!delivery_newer($mark,$price),'replay');
$events=[];$out=[];
foreach(['xml','telegram'] as $fail){
    foreach(['xml','telegram'] as $key)delivery_guard(function()use(&$events,$key,$fail){
        if($fail===$key)throw new RuntimeException('provider_unavailable');
        $events[]=$key;
    },$out,$key,$tv);
}
hook_need($events===['telegram','xml'],'sibling_stopped');
reject_delivery(fn()=>delivery_guard(fn()=>throw new RuntimeException('hook_journal_write_failed'),$out,'telegram',1));
$state=['nightly_cycle'=>['state'=>'started','collector_run_id'=>'A','native_receipt_sha256'=>$hash]];
foreach([[],['collector_run_id'=>'B','receipt_sha256'=>$hash]] as $receipt){
    reject_delivery(fn()=>hook_deliver_channels([],new DateTimeImmutable(),[],$state,null,'',$receipt,fn()=>throw new LogicException(),$out));
}
echo "Independent XML, channel isolation and receipt checks passed\n";

// Exercise the real scan loop without storage, provider calls or a write permit.
function hook_measure(array &$out,string $name,Closure $fn):mixed{return $fn();}
function hook_snapshots(array $rows,DateTimeImmutable $today,Closure $read,bool $defer):array{
    global $reads;
    $ids=array_column($rows,'tourvisor_hotel_id');
    $reads[]=$ids;
    return array_fill_keys($ids,['item'=>['state'=>'no_fresh_observation']]);
}
$receipt=['collector_run_id'=>'A','receipt_sha256'=>$hash,'deadline'=>time()+900];
$state+=['holds'=>[129=>['reason'=>'pending'],66860=>[],68661=>[]],'tv630_hold'=>[],'tv1582_hold'=>[]];
$before=$state;
$run=static function(array $ids,int $limit)use(&$state,$receipt):array{
    global $reads;
    $reads=[];
    $out=['scanned_pairs'=>0,'held_pairs'=>0,'held_ids'=>[]];
    $policy=['pair_limit'=>$limit,'admit_until'=>time()+300];
    hook_deliver_channels(array_map(fn($id)=>['tourvisor_hotel_id'=>$id],$ids),
        new DateTimeImmutable(),$policy,$state,null,'',$receipt,fn()=>throw new LogicException(),$out);
    return $out;
};
$out=$run([129,132,630,1582,66860,68661,99999],6);
hook_need($reads===[[132]] && $out['snapshot_reads']===1,'held_hotel_read');
hook_need($out['held_ids']===[129,630,1582,66860,68661] && $out['scanned_pairs']===6
    && $out['bounded_pass_stopped'] && count($state['delivery_scanned'])===6,'scan_changed');
hook_need($out['deferred']===[['tourvisor_hotel_id'=>132,'reason'=>'no_fresh_observation']]
    && $out['channel_delivery']['max']['post_writes']===0,'wrong_result');
$out=$run([129,66860,68661],3);
hook_need($reads===[] && $out['snapshot_reads']===0 && $out['held_pairs']===3,'empty_read');
unset($state['delivery_scanned']);
hook_need($state===$before,'hold_changed');

// A new observation is unnecessary to read an existing Telegram receipt.
class ConversationDb { public static function connection(){return null;} }
class ChannelPostRegistryService { public function __construct($connection){} }
function hook_journal(string $operation):?array{
    global $original,$lookups;
    $lookups[]=$operation;
    return $original;
}
function hook_attempt_post_readback($registry,$channel,$plan,$record):string{
    global $status,$calls;
    $calls[]=[$channel,$plan['url'],$record];
    return $status;
}
function hook_append($lock,array $state):void{global $appends;$appends[]=$state;}
$url='https://t.me/any_toour/528';
$record=str_repeat('a',64);
$operation='commercial-monitor-price-h1031-'.$record;
$target=str_repeat('d',64);
$pending=['plan'=>['url'=>$url,'target'=>$target],'manifest_hash'=>$hash,'operation'=>$operation,
    'mark'=>['record_id'=>$record],'receipt_sha256'=>str_repeat('e',64)];
$original=['complete'=>true,'manifest_hash'=>$hash,'posts'=>[['state'=>'confirmed','receipt'=>[
    'platform'=>'telegram','text_sha256'=>$target,'body_photo_button_verified'=>true,'existing_message_reused'=>true]]]];
foreach(['other','wrong_url','wrong_hash','same_source','wrong_tv','same_operation','expired','target'] as $case){
    $state=$before;
    $state['holds'][1031]=['reason'=>'pending','operation'=>$case==='same_operation'?$operation:'old'];
    $state['telegram_pending'][1031]=$pending;
    $original['manifest_hash']=$case==='wrong_hash'?str_repeat('c',64):$hash;
    if($case==='same_source')$state['telegram_pending'][1031]['receipt_sha256']=$hash;
    if($case==='wrong_tv')$state['telegram_pending'][1031]['operation']='commercial-monitor-price-h1-'.$record;
    $initial=$state;
    $status=$case==='other'?'other':'target';
    $lookups=$calls=$appends=$reads=[];
    $out=['scanned_pairs'=>0,'held_pairs'=>0,'held_ids'=>[]];
    hook_deliver_channels([['tourvisor_hotel_id'=>1031,'posts'=>['telegram'=>$case==='wrong_url'?'other':$url]]],
        new DateTimeImmutable(),['pair_limit'=>1,'admit_until'=>time()+($case==='expired'?-1:300)],
        $state,null,'',$receipt,fn()=>throw new LogicException('unexpected grant'),$out);
    hook_need($reads===[] && $initial['holds']===$state['holds'] && $out['channel_delivery']['telegram']===[]
        && $out['channel_delivery']['max']['post_writes']===0,'replayed');
    if($case==='target'){
        hook_need($calls===[['telegram',$url,$record]] && $lookups===[$operation] && count($appends)===1
            && $out['channel_delivery']['prior_telegram']['confirmed']===[1031]
            && !isset($state['telegram_pending'][1031]) && $state['telegram_confirmed'][1031]['record_id']===$record,'missing_original');
    }else{
        hook_need($appends===[] && $state['telegram_pending']===$initial['telegram_pending']
            && count($calls)===($case==='other'?1:0),'unexpected_confirmation');
    }
}
