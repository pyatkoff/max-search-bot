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
// Completed current Telegram operation is not an edit request or a reason to block XML.
$existingUrl=$row['posts']['telegram'];
$existingMid=substr($existingUrl,strrpos($existingUrl,'/')+1);
$existingReceipt=['platform'=>'telegram','post_url'=>$existingUrl,'message_id'=>$existingMid,
    'existing_message_reused'=>true,'body_photo_button_verified'=>true,'publication_id'=>10,'version_id'=>2,'previous_version_id'=>1,
    'monitor_price'=>array_intersect_key($price,array_flip(['record_id','observed_at','price']))];
$existingChild=['operation'=>monitor_price_operation($price),'complete'=>true,'posts'=>[['state'=>'confirmed','receipt'=>$existingReceipt]]];
hook_need(delivery_completed_current_telegram($row,$price,$existingChild),'completed_current_telegram_blocked');
foreach(['post_url'=>'https://t.me/anytour/1','message_id'=>'wrong','existing_message_reused'=>false,'body_photo_button_verified'=>false,'publication_id'=>0,'version_id'=>1,'previous_version_id'=>2,'platform'=>'max'] as $field=>$value){
    $bad=$existingChild;$bad['posts'][0]['receipt'][$field]=$value;
    hook_need(!delivery_completed_current_telegram($row,$price,$bad),'unsafe_current_receipt_admitted');
}
foreach(['record_id'=>str_repeat('f',64),'price'=>$price['price']+1,'observed_at'=>'2020-01-01T00:00:00Z'] as $field=>$value){
    $bad=$existingChild;$bad['posts'][0]['receipt']['monitor_price'][$field]=$value;
    hook_need(!delivery_completed_current_telegram($row,$price,$bad),'different_current_offer_admitted');
}
$bad=$existingChild;$bad['complete']=false;hook_need(!delivery_completed_current_telegram($row,$price,$bad),'unresolved_admitted');
$bad=$existingChild;$bad['terminal']=['state'=>'abandoned_before_write'];hook_need(!delivery_completed_current_telegram($row,$price,$bad),'abandoned_admitted');
$bad=$existingChild;$bad['posts'][]=$bad['posts'][0];hook_need(!delivery_completed_current_telegram($row,$price,$bad),'duplicate_existing_telegram');
$bad=$existingChild;$bad['operation']='different';hook_need(!delivery_completed_current_telegram($row,$price,$bad),'different_old_operation_admitted');
echo "Completed current Telegram receipt no longer blocks independent readback; unknown and mismatched proofs refused\n";

// A historical hold caused solely by MAX cannot prohibit an independent
// ORIGINAL Telegram turn. The immutable old evidence remains untouched.
$oldRecord=str_repeat('b',64);$oldOperation='commercial-monitor-price-h'.$tv.'-'.$oldRecord;
$oldEpoch=monitor_price_time($price['observed_at'])-60;$oldAt=gmdate('c',$oldEpoch);
$oldChild=['operation'=>$oldOperation,'manifest_hash'=>str_repeat('c',64),'complete'=>false,
    'configs'=>[],'feed_binding'=>$row['feed_binding'],'posts'=>[[
        'state'=>'text_edit_returned','provider_write_attempts'=>1,'edit_request_start_ms'=>($oldEpoch-60)*1000,
        'plan'=>['platform'=>'max','post_url'=>$row['posts']['max'],
            'monitor_price'=>['tourvisor_hotel_id'=>$tv,'record_id'=>$oldRecord]]]]];
$oldHold=['reason'=>'partial_write_or_readback_unavailable','operation'=>$oldOperation,'created_at'=>$oldAt,
    'evidence_sha256'=>monitor_hook_attempt_evidence_hash($oldChild)];
hook_need(delivery_independent_original_proof($tv,$oldHold,$oldChild)===$oldEpoch,'max_only_partial_blocks_telegram');
$oldHold['reason']='unconfirmed_provider_attempt_unchanged';
hook_need(delivery_independent_original_proof($tv,$oldHold,$oldChild)===$oldEpoch,'max_only_unknown_blocks_telegram');
// Actual residual class: MAX zero-write window closure plus fully verified Telegram.
$mixed=$oldChild;
$maxPlan=$mixed['posts'][0]['plan'];
$oldOffer=$price;$oldOffer['record_id']=$oldRecord;$oldOffer['observed_at']=gmdate('c',$oldEpoch-120);
$tgPlan=['platform'=>'telegram','post_url'=>$row['posts']['telegram'],'message_id'=>$existingMid,
    'publication_id'=>10,'old_version_id'=>1,'text'=>'price','photo_signature'=>'photo','monitor_price'=>$oldOffer];
$tgReceipt=['platform'=>'telegram','post_url'=>$row['posts']['telegram'],'message_id'=>$existingMid,
    'publication_id'=>10,'previous_version_id'=>1,'version_id'=>2,'text_sha256'=>hash('sha256','price'),
    'photo_signature'=>'photo','body_photo_button_verified'=>true,'existing_message_reused'=>true,'monitor_price'=>$oldOffer];
$mixed['posts']=[
    ['state'=>'max_edit_window_closed','plan'=>$maxPlan,'provider_write_attempts'=>0,'created_ms'=>($oldEpoch-8*86400)*1000,'checked_ms'=>$oldEpoch*1000],
    ['state'=>'confirmed','plan'=>$tgPlan,'provider_write_attempts'=>1,'edit_request_start_ms'=>($oldEpoch-60)*1000,'receipt'=>$tgReceipt]];
$mixedHold=$oldHold;$mixedHold['reason']='partial_write_or_readback_unavailable';
$mixedHold['evidence_sha256']=monitor_hook_attempt_evidence_hash($mixed);
hook_need(delivery_independent_original_proof($tv,$mixedHold,$mixed)===$oldEpoch,'closed_max_confirmed_telegram_blocks_new');
hook_need(delivery_distinct_observation($mixedHold,$oldEpoch,$price),'new_record_blocked');
hook_need(!delivery_distinct_observation($mixedHold,$oldEpoch,$oldOffer),'old_record_replayed');
foreach(['state'=>'provider_response_recorded','receipt'=>null] as $k=>$v){
    $bad=$mixed;$bad['posts'][1][$k]=$v;$h=$mixedHold;$h['evidence_sha256']=monitor_hook_attempt_evidence_hash($bad);
    hook_need(delivery_independent_original_proof($tv,$h,$bad)===null,'unresolved_telegram_admitted');
}
foreach(['post_url'=>'https://t.me/anytour/1','message_id'=>'wrong','publication_id'=>11,'previous_version_id'=>2,
    'version_id'=>1,'text_sha256'=>str_repeat('f',64),'photo_signature'=>'other','body_photo_button_verified'=>false,'existing_message_reused'=>false,
    'monitor_price'=>['record_id'=>str_repeat('a',64)]] as $k=>$v){
    $bad=$mixed;$bad['posts'][1]['receipt'][$k]=$v;$h=$mixedHold;$h['evidence_sha256']=monitor_hook_attempt_evidence_hash($bad);
    hook_need(delivery_independent_original_proof($tv,$h,$bad)===null,'mismatched_mixed_receipt_admitted');
}
$bad=$mixed;$bad['posts'][0]=$oldChild['posts'][0];$h=$mixedHold;$h['evidence_sha256']=monitor_hook_attempt_evidence_hash($bad);
hook_need(delivery_independent_original_proof($tv,$h,$bad)===null,'possibly_written_max_admitted_as_closed');
$bad=$mixed;$bad['posts'][1]['receipt']['version_id']=3;
hook_need(delivery_independent_original_proof($tv,$mixedHold,$bad)===null,'changed_mixed_evidence_admitted');
// The second production gate used to treat a fully confirmed Telegram
// receipt as manually changed only because MAX's composite remained open.
$captionChild=$mixed;$captionChild['posts'][1]['receipt']['text']='price';
$current=['project_key'=>'anytour','platform'=>'telegram','state'=>'sent','publication_id'=>10,'version_id'=>2,
    'external_message_id'=>$existingMid,'snapshot'=>['post_url'=>$row['posts']['telegram'],'text'=>'price',
    'metadata'=>['monitor_price_record_id'=>$oldRecord]]];
hook_need(delivery_partial_telegram_caption_matches($current,$row,$captionChild),'exact_confirmed_caption_blocked');
// Production editor initializes child state without a complete key; only final completion sets true.
$legacyIncomplete=$captionChild;unset($legacyIncomplete['complete']);
hook_need(delivery_partial_telegram_caption_matches($current,$row,$legacyIncomplete),'production_missing_completion_marker_blocked');
foreach([true,null,0,'false'] as $value){$bad=$captionChild;$bad['complete']=$value;hook_need(!delivery_partial_telegram_caption_matches($current,$row,$bad),'invalid_completion_marker_admitted');}
foreach(['version_id'=>3,'publication_id'=>11,'external_message_id'=>'wrong','platform'=>'max','state'=>'draft'] as $k=>$v){
    $bad=$current;$bad[$k]=$v;hook_need(!delivery_partial_telegram_caption_matches($bad,$row,$captionChild),'manual_or_wrong_caption_admitted');
}
foreach(['text'=>'manual','post_url'=>'https://t.me/anytour/1','metadata'=>['monitor_price_record_id'=>str_repeat('f',64)]] as $k=>$v){
    $bad=$current;$bad['snapshot'][$k]=$v;hook_need(!delivery_partial_telegram_caption_matches($bad,$row,$captionChild),'changed_snapshot_admitted');
}
$bad=$captionChild;$bad['posts'][0]=$oldChild['posts'][0];hook_need(!delivery_partial_telegram_caption_matches($current,$row,$bad),'unknown_max_prior_admitted');
$bad=$captionChild;$bad['posts'][1]['state']='provider_response_recorded';hook_need(!delivery_partial_telegram_caption_matches($current,$row,$bad),'unconfirmed_caption_admitted');
$bad=$captionChild;$bad['feed_binding']['tourvisor_hotel_id']=1;hook_need(!delivery_partial_telegram_caption_matches($current,$row,$bad),'mismatched_caption_binding_admitted');
$bad=$captionChild;$bad['posts'][1]['receipt']['text']='changed';hook_need(!delivery_partial_telegram_caption_matches($current,$row,$bad),'incorrect_caption_receipt_admitted');
// Real technical version drift: current visible terms, button, photo and record unchanged.
$complete=$captionChild;$complete['complete']=true;$complete['posts'][1]['receipt']['button_url']='button';
$versioned=$current;$versioned['version_id']=4;
$lineage=delivery_same_caption_lineage_receipt($versioned,$row,$complete,'button','photo');
hook_need(is_array($lineage)&&$lineage['from']===2&&$lineage['to']===4,'exact_lineage_receipt_blocked');
$versions=[['id'=>2,'publication_id'=>10,'state'=>'sent','snapshot'=>$current['snapshot']],['id'=>4,'publication_id'=>10,'state'=>'sent','snapshot'=>$versioned['snapshot']]];
$photo=static fn(array $s)=>$s['photo_signature']??'photo';
hook_need(delivery_same_caption_lineage_versions($lineage,$versions,$photo),'unchanged_versions_blocked');
$changed=$versions;$changed[0]['snapshot']['text']='manual';
hook_need(!delivery_same_caption_lineage_versions($lineage,$changed,$photo),'manual_prior_admitted');
$changed=$versions;array_splice($changed,1,0,[['id'=>3,'publication_id'=>10,'state'=>'sent','snapshot'=>array_replace($current['snapshot'],['text'=>'changed then reverted'])]]);
hook_need(!delivery_same_caption_lineage_versions($lineage,$changed,$photo),'intervening_manual_admitted');
$changed=$versions;$changed[1]['snapshot']['photo_signature']='other';
hook_need(!delivery_same_caption_lineage_versions($lineage,$changed,$photo),'photo_drift_admitted');
$changed=$versions;$changed[1]['claim_token']='active';
hook_need(!delivery_same_caption_lineage_versions($lineage,$changed,$photo),'active_claim_admitted');
hook_need(delivery_same_caption_lineage_receipt($versioned,$row,$complete,'wrong','photo')===null,'button_drift_admitted');
hook_need(delivery_same_caption_lineage_receipt($versioned,$row,$complete,'button','wrong')===null,'wrong_photo_admitted');
$bad=$oldChild;$bad['posts'][0]['plan']['platform']='telegram';$bad['posts'][0]['plan']['post_url']=$row['posts']['telegram'];
$badHold=$oldHold;$badHold['evidence_sha256']=monitor_hook_attempt_evidence_hash($bad);
hook_need(delivery_independent_original_proof($tv,$badHold,$bad)===null,'unknown_telegram_admitted');
$bad=$oldChild;$bad['posts'][0]['receipt']=['platform'=>'telegram','post_url'=>$row['posts']['telegram']];
$badHold=$oldHold;$badHold['evidence_sha256']=monitor_hook_attempt_evidence_hash($bad);
hook_need(delivery_independent_original_proof($tv,$badHold,$bad)===null,'mixed_receipt_admitted');
$bad=$oldChild;$bad['feed_operation']='unknown';
$badHold=$oldHold;$badHold['evidence_sha256']=monitor_hook_attempt_evidence_hash($bad);
hook_need(delivery_independent_original_proof($tv,$badHold,$bad)===null,'unknown_feed_operation_admitted');
$badHold=$oldHold;$badHold['evidence_sha256']=str_repeat('0',64);
hook_need(delivery_independent_original_proof($tv,$badHold,$oldChild)===null,'changed_evidence_admitted');
$terminal=$oldChild;$terminal['posts']=[];$terminal['terminal']=['state'=>'abandoned_before_write','recorded_at'=>$oldAt];
$terminal['_terminal_journal_sha256']=str_repeat('a',64);
$abandoned=['reason'=>'abandoned_before_write','operation'=>$oldOperation,'at'=>$oldAt,'terminal_journal_sha256'=>$terminal['_terminal_journal_sha256']];
hook_need(delivery_independent_original_proof($tv,$abandoned,$terminal)===$oldEpoch,'verified_no_write_blocks_telegram');
$terminal['posts']=$oldChild['posts'];
hook_need(delivery_independent_original_proof($tv,$abandoned,$terminal)===null,'terminal_with_attempt_admitted');
hook_need(delivery_distinct_observation($oldHold,$oldEpoch,$price),'distinct_offer_blocked');
$oldPrice=$price;$oldPrice['observed_at']=$oldAt;
hook_need(!delivery_distinct_observation($oldHold,$oldEpoch,$oldPrice),'old_observation_admitted');
echo "Old MAX-only and terminal no-write holds are independently scoped, immutable; unknown Telegram refused\n";


// MAX2 and the publisher must agree on calendar days in every runtime zone.
$zone=date_default_timezone_get();
try {
    foreach(['UTC','Europe/Moscow','Europe/Kaliningrad','America/New_York'] as $tz){
        date_default_timezone_set($tz);
        hook_need(monitor_price_observation($snapshot,$tv,$now)===$price,'calendar_drift');
        foreach(['2027-02-29','2026-12-00','2026-12-29Z'] as $invalid){
            $bad=$snapshot;
            $bad['item']['offers'][0]['departureDate']=$invalid;
            reject_delivery(fn()=>monitor_price_observation($bad,$tv,$now));
        }
    }
}finally{date_default_timezone_set($zone);}
$edge=$snapshot;
$edge['observationWindowHours']=36;
foreach($edge['item']['offers'] as &$offer){
    $offer['ageSecondsAtExport']=36*3600-1;
    $offer['expiresAt']=gmdate('Y-m-d\TH:i:s\Z',$now+1);
}
unset($offer);
hook_need(monitor_price_observation($edge,$tv,$now)['record_id']===$price['record_id'],'early_expiry');
reject_delivery(fn()=>monitor_price_observation($edge,$tv,$now+1,false));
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
// Independent snapshots in one permitted group must render exactly the same offers
// and source destinations in all three files as consecutive individual publications.
(function()use($rows,$hash,$now){
    $roster=array_column($rows,null,'tourvisor_hotel_id');
    $items=json_decode(file_get_contents(__DIR__.'/monitor-price-six-20261111-handoff.json'),true)['hotels'];
    $files=['hotel-posts-max.xml'=>'','hotel-posts-telegram.xml'=>'','hotel-posts-all.xml'=>''];
    $proofs=[];
    foreach($items as $item){
        $id=(int)$item['tourvisorHotelId'];
        $hotel=$roster[$id];
        $price=monitor_price_observation($item['source'],$id,$now);
        $binding=$hotel['feed_binding'];$texts=[];
        foreach(['max','telegram'] as $side){
            $texts[$side]=monitor_hook_draft($hotel['templates'][$side],$price);
            $block='<offer id="'.$binding['offer_ids'][$side].'"><url>'.htmlspecialchars($binding['destinations'][$side],ENT_XML1)
                .'</url><description>old</description></offer>';
            $files['hotel-posts-'.$side.'.xml'].=$block;
            $files['hotel-posts-all.xml'].=$block;
        }
        $proofs[]=['binding'=>$binding,'receipt_sha256'=>$hash,'operation'=>monitor_price_operation($price),
            'snapshot'=>$item['source'],'descriptions'=>$texts];
    }
    foreach($files as $name=>$body)$files[$name]='<yml_catalog date="old">'.$body.'</yml_catalog>';
    $combined=delivery_xml_input($proofs,$hash,$files,$now);
    $serial=$files;
    foreach($proofs as $proof){
        foreach(delivery_xml_input([$proof],$hash,$serial,$now)['files'] as $file){
            $serial[$file['name']]=base64_decode($file['content_base64'],true);
        }
    }
    hook_need(count($combined['price_updates'])===6 && count($combined['files'])===3,'xml_incomplete');
    foreach($combined['files'] as $file){
        hook_need($file['sha256']===hash('sha256',$serial[$file['name']])
            && $file['expected_previous_sha256']===hash('sha256',$files[$file['name']]),'xml_group_drift');
    }
    $proofs[3]['receipt_sha256']=str_repeat('c',64);
    reject_delivery(fn()=>delivery_xml_input($proofs,$hash,$files,$now));
})();
reject_delivery(fn()=>delivery_xml_input([$proof],'',$xml,$now));
reject_delivery(fn()=>delivery_xml_input([$proof],str_repeat('c',64),$xml,$now));
reject_delivery(fn()=>delivery_xml_input([$proof],$hash,$xml,$now+901));
reject_delivery(fn()=>delivery_xml_input([$proof,$proof],$hash,$xml,$now));
$bad=$proof;$bad['binding']['destinations']['telegram'].='x';
reject_delivery(fn()=>delivery_xml_input([$bad],$hash,$xml,$now));
$bad=$proof;$bad['operation'].='x';
reject_delivery(fn()=>delivery_xml_input([$bad],$hash,$xml,$now));

// A newer timestamp alone should not consume a Telegram edit. Keep the old
// timestamp and confirmation, never pretend a new observation was delivered.
(function()use($price,$texts,$row){
    $observed=monitor_price_time($price['observed_at']);
    $old=delivery_mark($price);
    $p=['version_id'=>1,'snapshot'=>['text'=>$texts['telegram'],'metadata'=>['monitor_price_record_id'=>$old['record_id']]]];
    $next=array_replace($price,['record_id'=>hash('sha256','next'),'observed_at'=>gmdate('c',$observed+60)]);
    $journal=['monitor_snapshot'=>['observationWindowHours'=>36],'posts'=>[['state'=>'confirmed','receipt'=>['platform'=>'telegram','version_id'=>1,
        'price_link_verified'=>true,'price_link_url'=>'button','monitor_price'=>$price]]]];
    $same=static fn($mark,$post,$candidate,$at)=>delivery_same_telegram_offer($row,$post,$mark,$candidate,$at,$journal);
    foreach(['price_link_verified'=>false,'price_link_url'=>'other','version_id'=>2,'monitor_price'=>[]] as $key=>$value){
        $bad=$journal;
        $bad['posts'][0]['receipt'][$key]=$value;
        hook_need(!delivery_same_telegram_offer($row,$p,$old,$next,$observed+100,$bad),'unsafe_skip_'.$key);
    }
    $short=$journal;$short['monitor_snapshot']['observationWindowHours']=24;
    hook_need(!delivery_same_telegram_offer($row,$p,$old,$next,$observed+86399,$short),'old_window');
    hook_need(!delivery_same_telegram_offer($row,$p,$old,$next,$observed+100,$journal,true),'ready_clock_refresh');
    hook_need(delivery_same_telegram_offer($row,$p,$old,array_replace($next,['observed_at'=>$old['observed_at']]),$observed+100,$journal,true),'same_minute');
    hook_need($same($old,$p,$next,$observed+86399),'timestamp_only_edit');
    hook_need(!$same($old,$p,$next,$observed+86400),'timestamp_refresh_starved');
    hook_need(!$same(null,$p,$next,$observed+100),'missing_prior_confirmation');
    $bad=$p;
    $bad['snapshot']['metadata']['monitor_price_record_id']=$next['record_id'];
    hook_need(!$same($old,$bad,$next,$observed+100),'different_registry_record');
    $bad=$p;
    $bad['snapshot']['text'].='!';
    hook_need(!$same($old,$bad,$next,$observed+100),'different_caption');
    foreach(['price'=>$price['price']+1,'nights'=>$price['offer']['nights']===7?8:7,
        'roomType'=>'a different room','departureDate'=>'2027-10-19','mealId'=>$price['offer']['mealId']===2?3:2] as $key=>$value){
        $candidate=$next;
        $candidate['offer'][$key]=$value;
        if($key==='price')$candidate['price']=$value;
        hook_need(!$same($old,$p,$candidate,$observed+100),'change_lost_'.$key);
    }
})();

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
    reject_delivery(fn()=>hook_deliver_channels([],new DateTimeImmutable(),[],$state,null,'',$receipt,fn()=>throw new LogicException(),$out,
        static fn($wanted)=>delivery_select_minima($wanted,hook_snapshots($wanted,new DateTimeImmutable(),static fn($url)=>throw new LogicException('no network'),true))));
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
        new DateTimeImmutable(),$policy,$state,null,'',$receipt,fn()=>throw new LogicException(),$out,
        static fn($wanted)=>delivery_select_minima($wanted,hook_snapshots($wanted,new DateTimeImmutable(),static fn($url)=>throw new LogicException('no network'),true)));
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
        $state,null,'',$receipt,fn()=>throw new LogicException('unexpected grant'),$out,
        static fn($wanted)=>delivery_select_minima($wanted,hook_snapshots($wanted,new DateTimeImmutable(),static fn($url)=>throw new LogicException('no network'),true)));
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

// A retained READY offer can outlive its valid departure day. At the
// Moscow date boundary the feed moves to tomorrow even if TTL remains.
(function()use($snapshot,$tv){
    $tz=new DateTimeZone('Europe/Moscow');
    $departure=$snapshot['item']['offers'][0]['departureDate'];
    $start=(new DateTimeImmutable($departure,$tz))->getTimestamp();
    $snapshot['scope']['dateFrom']=$departure;
    $snapshot['generatedAt']=gmdate('c',$start-30);
    $snapshot['item']['offers']=array_slice($snapshot['item']['offers'],0,1);
    $snapshot['item']['offers'][0]['expiresAt']=gmdate('c',$start+600);
    $candidate=monitor_price_observation($snapshot,$tv,$start);
    hook_need(delivery_queue_observation($snapshot,$tv,$start-16)===$candidate,'departure_guard_early');
    foreach([-15,0,1] as $delta){
        try{
            delivery_queue_observation($snapshot,$tv,$start+$delta);
            throw new LogicException('same_day_departure_admitted');
        }catch(RuntimeException $e){
            hook_need($e->getMessage()==='monitor_departure_invalid','departure_guard_reason');
        }
    }
})();

// The queued export can expire while other posts are being read. No provider
// context or fresh permit is needed to reject it. Prior receipts still win.
function hook_context(...$args):array {
    global $testContext;
    return $testContext??throw new LogicException('unexpected_provider_context');
}
$original=null;
$state=$out=$appends=$lookups=$calls=[];
$noPermit=fn()=>throw new LogicException('unexpected_permit');
$expired=$proof['snapshot'];
// These tests move the export clock to today. Keep synthetic flights in the future too.
$future=(new DateTimeImmutable('today',new DateTimeZone('Europe/Moscow')))->modify('+7 days')->format('Y-m-d');
$expired['scope']['dateFrom']=$expired['scope']['dateTo']=$future;
foreach($expired['item']['offers'] as &$item)$item['departureDate']=$future;
unset($item);
$expired['generatedAt']=gmdate('Y-m-d\TH:i:s\Z',time()-1000);
foreach($expired['item']['offers'] as &$item)$item['expiresAt']=gmdate('Y-m-d\TH:i:s\Z',time()-100);
unset($item);
$expiredPrice=monitor_price_observation($expired,$tv,time(),false);
try{
    delivery_telegram($row,$expired,$expiredPrice,$state,null,'',$receipt,$noPermit,$out,time()+300);
    throw new LogicException('expired_accepted');
}catch(RuntimeException $error){
    hook_need($error->getMessage()==='monitor_price_expired','wrong_expiry_error');
}
hook_need(!$calls && !$appends && !$state && count($lookups)===1,'stale_write');
$original=['complete'=>true];
delivery_telegram($row,$expired,$expiredPrice,$state,null,'',$receipt,$noPermit,$out,time()+300);
hook_need($out['channel_delivery']['telegram']['existing']===[$tv] && !$calls && !$appends,'prior_replayed');
$original=null;
$fresh=$expired;
$fresh['generatedAt']=gmdate('Y-m-d\TH:i:s\Z');
foreach($fresh['item']['offers'] as &$item)$item['expiresAt']=gmdate('Y-m-d\TH:i:s\Z',time()+60);
unset($item);
$freshPrice=monitor_price_observation($fresh,$tv,time());
try{
    delivery_telegram($row,$fresh,$freshPrice,$state,null,'',$receipt,$noPermit,$out,time()+300);
    throw new LogicException('fresh_context_skipped');
}catch(LogicException $error){
    hook_need($error->getMessage()==='unexpected_provider_context','fresh_export_not_checked');
}
hook_need(!$calls && !$appends && !$state,'unexpected_write');

// Expiry must never hide an unresolved edit or cause a second edit.
$original=['complete'=>true,'manifest_hash'=>$hash,'posts'=>[['state'=>'confirmed','receipt'=>[
    'platform'=>'telegram','text_sha256'=>$target,'body_photo_button_verified'=>true,'existing_message_reused'=>true]]]];
$url=$row['posts']['telegram'];
$pending['plan']['url']=$url;
$operation=$pending['operation']='commercial-monitor-price-h'.$tv.'-'.$record;
// Simulate failure after the editor exited. No second provider write is allowed.
$complete=$original;
foreach(['ok','timeout','bad_output','missing','partial','drift','wrong_hash','deadline','authority'] as $fault){
    $state=$initial=['telegram_pending'=>[$tv=>$pending]];
    $out=$calls=$lookups=$appends=[];
    $writes=0;
    $original=$complete;
    if($fault==='missing')$original=null;
    if($fault==='partial')$original['complete']=false;
    if($fault==='wrong_hash')$original['manifest_hash']=str_repeat('c',64);
    $status=$fault==='drift'?'other':'target';
    $accepted=in_array($fault,['ok','timeout','bad_output'],true);
    try{
        delivery_edit_once($tv,null,$state,null,$out,time()+($fault==='deadline'?0:90),
            static function()use(&$writes,$fault){
                ++$writes;
                if($fault==='ok')return;
                throw new RuntimeException(match($fault){
                    'authority'=>'hook_native_permit_changed_stop',
                    'bad_output'=>'hook_child_output_invalid',
                    default=>'hook_child_failed_read_original_journal'
                });
            });
        if(!$accepted)throw new LogicException('unsafe recovery');
        hook_need(count($appends)===1 && !$state['telegram_pending']
            && isset($out['channel_delivery']['telegram']['verified_at'][$tv])
            && ($out['channel_delivery']['telegram']['recovered_after_exit']??[])===($fault==='ok'?[]:[$tv]),'missing confirmation');
    }catch(RuntimeException $e){
        hook_need(!$accepted && $state===$initial && !$appends,'unexpected settlement');
    }
    if($fault==='deadline')hook_need($calls===[],'late public read');
    hook_need($writes===1 && $lookups===($fault==='authority'?[]:[$operation]),'repeated edit');
}
$original=$complete;
foreach(['other','target'] as $status){
    $state=$initial=['telegram_pending'=>[$tv=>$pending]];
    $out=$calls=$lookups=$appends=[];
    try{
        delivery_telegram($row,$expired,$expiredPrice,$state,null,'',$receipt,$noPermit,$out,time()+300);
        hook_need($status==='target' && count($appends)===1 && $appends[0]===$state
            && !isset($state['telegram_pending'][$tv])
            && $state['telegram_confirmed'][$tv]['record_id']===$record,'unexpected_settlement');
    }catch(RuntimeException $error){
        hook_need($status==='other' && $error->getMessage()==='telegram_readback_changed'
            && $state===$initial && !$appends,'pending_lost');
    }
    hook_need($lookups===[$operation] && $calls===[['telegram',$url,$record]],'duplicate_readback');
}

hook_need($out['channel_delivery']['prior_telegram']['confirmed']===[$tv]
    && $out['channel_delivery']['telegram']['held'][$tv]==='telegram_prior_only'
    && !isset($out['channel_delivery']['telegram']['confirmed']),'prior_counted_as_new');
foreach(['operation','receipt_sha256','plan'] as $field){
    $state=$initial;
    unset($state['telegram_pending'][$tv][$field]);
    $saved=$state;
    $calls=$appends=$out=$lookups=[];
    try{
        delivery_telegram($row,$fresh,$freshPrice,$state,null,'',$receipt,$noPermit,$out,time()+300);
        throw new LogicException('bad_prior_accepted');
    }catch(RuntimeException $e){
        hook_need($e->getMessage()==='telegram_prior_binding_changed' && $state===$saved
            && !$appends && !$calls && !$lookups,'bad_prior_effect');
    }
}
$state=$initial;
delivery_telegram($row,$fresh,$freshPrice,$state,null,'',$receipt,$noPermit,$out,time()+300);
hook_need($out['channel_delivery']['prior_telegram']['confirmed']===[$tv]
    && !isset($out['channel_delivery']['telegram']['confirmed']) && count($appends)===1
    && $lookups===[$operation] && $calls===[['telegram',$url,$record]],'fresh_prior_replayed');

// A local re-export may change its export time, never its observation.
$again=$expired;
$exported=time();
$elapsed=$exported-monitor_price_time($expired['generatedAt']);
$again['generatedAt']=gmdate('Y-m-d\TH:i:s\Z',$exported);
foreach($again['item']['offers'] as &$item){
    $item['ageSecondsAtExport']+=$elapsed;
    $item['expiresAt']=gmdate('Y-m-d\TH:i:s\Z',$exported+300);
}
unset($item);
$againPrice=monitor_price_observation($again,$tv,time());
$reloads=[];
$reload=static function(int $id)use(&$reloads,$again){$reloads[]=$id;return $again;};
hook_need(delivery_queue_snapshot($again,$againPrice,$tv,$reload)===[$again,$againPrice] && !$reloads,'fresh_reloaded');
hook_need(delivery_queue_snapshot($expired,$expiredPrice,$tv,$reload)===[$again,$againPrice] && $reloads===[$tv],'lost_original');
foreach(['ageSecondsAtExport','roomType','price','recordId'] as $field){
    $different=$again;
    $value=&$different['item']['offers'][0][$field];
    $value=match($field){
        'ageSecondsAtExport'=>$value+1,'roomType'=>$value.' different','price'=>$value-1,'recordId'=>str_repeat('f',64)
    };
    unset($value);
    reject_delivery(fn()=>delivery_queue_snapshot($expired,$expiredPrice,$tv,fn()=>$different));
}
reject_delivery(fn()=>delivery_queue_snapshot($expired,$expiredPrice,$tv,fn()=>$expired));
reject_delivery(fn()=>delivery_queue_snapshot($expired,$expiredPrice,$tv,fn()=>[]));

// TV1512 had just one second left when the parent committed its intent.
// Respect every offer's deadline, including an earlier secondary deadline.
foreach([0,1] as $idx){
    foreach([1,15,16] as $left){
        $short=$again;
        $short['item']['offers'][$idx]['expiresAt']=gmdate('Y-m-d\TH:i:s\Z',$exported+$left);
        $shortPrice=monitor_price_observation($short,$tv,$exported);
        if($left===16){
            hook_need(delivery_queue_observation($short,$tv,$exported)===$shortPrice,'reserve_too_large');
            reject_delivery(fn()=>delivery_queue_observation($short,$tv,$exported+1));
        }else{
            try{
                delivery_queue_observation($short,$tv,$exported);
                throw new LogicException('insufficient_reserve');
            }catch(RuntimeException $error){
                hook_need(delivery_reason($error)==='monitor_price_expiring','wrong_reserve_error');
            }
        }
    }
}
$skew=$again;
$skew['generatedAt']=gmdate('Y-m-d\TH:i:s\Z',$exported+61);
reject_delivery(fn()=>delivery_queue_observation($skew,$tv,$exported));
$short=$again;
$short['item']['offers'][0]['expiresAt']=gmdate('Y-m-d\TH:i:s\Z',$exported+10);
$shortPrice=monitor_price_observation($short,$tv,$exported);
$reloads=[];
hook_need(delivery_queue_snapshot($short,$shortPrice,$tv,$reload)===[$again,$againPrice]
    && $reloads===[$tv],'reserve_reload');
$changed=$again;
$changed['item']['offers'][0]['roomType'].=' changed';
reject_delivery(fn()=>delivery_queue_snapshot($short,$shortPrice,$tv,fn()=>$changed));
$original=null;
$state=$out=$appends=$calls=$lookups=$reloads=[];
$sameShort=static function(int $id)use(&$reloads,$short){$reloads[]=$id;return $short;};
try{
    delivery_telegram($row,$short,$shortPrice,$state,null,'',$receipt,$noPermit,$out,time()+300,$sameShort);
    throw new LogicException('short_reload_accepted');
}catch(RuntimeException $error){
    hook_need($error->getMessage()==='monitor_price_expiring','unexpected_reload_failure');
}
hook_need($reloads===[$tv] && !$calls && !$appends && !$state && count($lookups)===1,'short_reload_replayed');

// A permit may be tighter than the route. No new intent after provider readback.
function hook_runtime():string{return 'runtime';}
function hook_route_provider_url(string $platform,array $p):string{return $p['url'];}
function hook_route_check(string $platform,string $source,string $expected,?string $actual):void{
    hook_need($expected===$actual,'unexpected_route');
}
function hook_attempt_photo(array $snapshot):array{return ['photo'];}
class ChannelPostButtonTransport {public static function buttonUrl(array $p):string{return 'button';}}
$testContext=['telegram'=>['url'=>$row['posts']['telegram'],'snapshot'=>['text'=>'old'],
    'version_id'=>1,'publication_id'=>1,'external_message_id'=>'123']];
$status='old';
$permits=0;
$narrow=static function()use(&$permits){++$permits;return time()+15;};
try{
    delivery_telegram($row,$again,$againPrice,$state,null,'runtime',$receipt,$narrow,$out,time()+300,$reload);
    throw new LogicException('short_permit_accepted');
}catch(RuntimeException $error){
    hook_need($error->getMessage()==='telegram_permit_expired','unexpected_permit_failure');
}
hook_need($permits===1 && count($calls)===1 && $reloads===[$tv] && !$appends && !$state,'short_permit_replayed');
echo "Telegram expiry reserve and no-intent checks passed\n";

require __DIR__.'/test-monitor-price-stale-public.php';
require __DIR__.'/test-monitor-price-telegram-preflight.php';

// An expired original may be terminalized only with full no-write prefix,
$retireHotel=json_decode(file_get_contents(__DIR__.'/monitor-price-six-20261111-handoff.json'),true)['hotels'][0];
$tv=(int)$retireHotel['tourvisorHotelId'];$row=array_column(json_decode(file_get_contents(__DIR__.'/monitor-price-hook-roster.json'),true)['rows'],null,'tourvisor_hotel_id')[$tv];
$snapshot=$retireHotel['source'];$price=monitor_price_observation($snapshot,$tv,monitor_price_time($snapshot['generatedAt']));
// exact original mark/route and a fresh old readback. Never count delivery.
$expireAt=monitor_price_time($price['offer']['expiresAt'])+120;
$emptyPending=['operation'=>monitor_price_operation($price),'manifest_hash'=>str_repeat('c',64),'receipt_sha256'=>str_repeat('d',64),
    'plan'=>['url'=>$row['posts']['telegram'],'old'=>str_repeat('1',64),'target'=>str_repeat('2',64)],
    'mark'=>delivery_mark($price),'until'=>$expireAt-60];
$emptyChild=['operation'=>$emptyPending['operation'],'manifest_hash'=>$emptyPending['manifest_hash'],'complete'=>false,'configs'=>[],'posts'=>[],
    'monitor_snapshot'=>$snapshot,'feed_binding'=>$row['feed_binding']];
$emptyRaw=json_encode($emptyChild,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
$emptyState=['schema'=>1,'pending'=>null,'completed'=>[],'telegram_pending'=>[$tv=>$emptyPending],'telegram_confirmed'=>[],'telegram_verify'=>[]];
$plan=delivery_expired_empty_pending_plan($emptyState,$tv,$row['posts']['telegram'],$emptyRaw,'old',$expireAt);
hook_need(is_array($plan)&&is_string($plan['line'])&&!isset($plan['next']['telegram_pending'][$tv])
    &&$plan['next']['telegram_confirmed']===[]&&$plan['next']['telegram_abandoned'][$emptyPending['operation']]['original']===$emptyPending,'expired_empty_not_retired');
$crash=delivery_expired_empty_pending_plan($emptyState,$tv,$row['posts']['telegram'],$emptyRaw.$plan['line'],'old',$expireAt+1);
hook_need($crash!==null&&$crash['line']===null&&$crash['next']===$plan['next'],'expired_empty_crash_not_idempotent');
foreach(['target','other','unavailable'] as $status)hook_need(delivery_expired_empty_pending_plan($emptyState,$tv,$row['posts']['telegram'],$emptyRaw,$status,$expireAt)===null,'unsafe_expired_readback');
hook_need(delivery_expired_empty_pending_plan($emptyState,$tv,$row['posts']['telegram'],'','old',$expireAt)===null,'missing_child_retired');
hook_need(delivery_expired_empty_pending_plan($emptyState,$tv,$row['posts']['telegram'],$emptyRaw,'old',$expireAt-120)===null,'live_child_retired');
$attempt=$emptyChild;$attempt['posts']=[['state'=>'intent']];$attemptRaw=json_encode($attempt,JSON_THROW_ON_ERROR)."\n";
hook_need(delivery_expired_empty_pending_plan($emptyState,$tv,$row['posts']['telegram'],$attemptRaw.$emptyRaw,'old',$expireAt)===null,'prior_intent_erased_by_last_empty');
$altered=$emptyState;$altered['telegram_pending'][$tv]['mark']['price']++;
hook_need(delivery_expired_empty_pending_plan($altered,$tv,$row['posts']['telegram'],$emptyRaw,'old',$expireAt)===null,'different_mark_retired');
$altered=$emptyState;$altered['telegram_verify'][$tv]=['due'=>$expireAt];
hook_need(delivery_expired_empty_pending_plan($altered,$tv,$row['posts']['telegram'],$emptyRaw,'old',$expireAt)===null,'active_ticket_retired');
echo "Expired exact empty Telegram intent retires without delivery credit; missing or changed records refused\n";

// A missing historical child is still UNKNOWN. Two positively identified
// expired operations may leave the active pending queue without inventing
// a no-write terminal, only when independent current price and preimage proof exists.
$qNow=strtotime('2026-12-27T04:53:00Z');$qTv=82212;$qUrl='https://t.me/any_toour/887';$qRecord=str_repeat('a',64);$qOp='commercial-monitor-price-h82212-'.$qRecord;
$qPending=['operation'=>$qOp,'manifest_hash'=>str_repeat('c',64),'receipt_sha256'=>str_repeat('d',64),'plan'=>['url'=>$qUrl,'version_id'=>35967,'old'=>str_repeat('1',64),'target'=>str_repeat('2',64)],'mark'=>['record_id'=>$qRecord,'price'=>188045,'observed_at'=>'2026-12-19T14:18:37Z'],'until'=>1797734870];
$qState=['schema'=>1,'pending'=>null,'completed'=>[],'telegram_pending'=>[$qTv=>$qPending],'telegram_confirmed'=>[],'telegram_verify'=>[],'holds'=>[$qTv=>['operation'=>'other-max-operation']]];
$qNew=['tourvisor_hotel_id'=>$qTv,'record_id'=>str_repeat('b',64),'price'=>178348,'observed_at'=>'2026-12-27T04:21:55Z','offer'=>['expiresAt'=>'2026-12-28T04:21:55Z']];
$qEvidence=['child_missing'=>true,'active_or_unknown'=>0,'old_public_and_registry'=>true,'live_xml'=>true,'new_child_missing'=>true];
$qNext=delivery_quarantine_legacy_pending_plan($qState,$qTv,$qUrl,$qNew,$qEvidence,$qNow);
hook_need(is_array($qNext)&&!isset($qNext['telegram_pending'][$qTv])&&$qNext['telegram_quarantine'][$qOp]['original']===$qPending&&$qNext['telegram_quarantine'][$qOp]['status']==='historical_unknown_missing_child'&&$qNext['telegram_confirmed']===[]&&!isset($qNext['telegram_abandoned'])&&$qNext['holds']===$qState['holds'],'unknown_not_preserved');
foreach($qEvidence as $k=>$v){$bad=$qEvidence;$bad[$k]=is_bool($v)?false:1;hook_need(delivery_quarantine_legacy_pending_plan($qState,$qTv,$qUrl,$qNew,$bad,$qNow)===null,'unsafe_quarantine_evidence');}
foreach(['record_id'=>$qRecord,'observed_at'=>'2026-12-18T14:18:37Z','price'=>0,'tourvisor_hotel_id'=>999,'offer'=>['expiresAt'=>'2026-12-26T04:21:55Z']] as $k=>$v){$bad=$qNew;$bad[$k]=$v;hook_need(delivery_quarantine_legacy_pending_plan($qState,$qTv,$qUrl,$bad,$qEvidence,$qNow)===null,'unsafe_quarantine_replacement');}
foreach(['version_id'=>35968,'url'=>'https://t.me/any_toour/888'] as $k=>$v){$bad=$qState;$bad['telegram_pending'][$qTv]['plan'][$k]=$v;hook_need(delivery_quarantine_legacy_pending_plan($bad,$qTv,$qUrl,$qNew,$qEvidence,$qNow)===null,'unsafe_quarantine_preimage');}
$bad=$qState;$bad['telegram_verify'][$qTv]=['due'=>$qNow];hook_need(delivery_quarantine_legacy_pending_plan($bad,$qTv,$qUrl,$qNew,$qEvidence,$qNow)===null,'active_verify_quarantined');
$bad=$qState;$bad['telegram_pending'][$qTv]['until']++;hook_need(delivery_quarantine_legacy_pending_plan($bad,$qTv,$qUrl,$qNew,$qEvidence,$qNow)===null,'unknown_intent_outside_exact_review');
hook_need(delivery_quarantine_legacy_pending_plan($qNext,$qTv,$qUrl,$qNew,$qEvidence,$qNow)===null,'quarantine_not_idempotent');
echo "Two exact historic unknown intents can leave the pending queue without claiming old delivery or clearing other holds\n";
