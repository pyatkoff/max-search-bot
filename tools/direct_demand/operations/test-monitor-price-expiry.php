<?php declare(strict_types=1);
// Fixed generated data. The harness imports only the current pure PRICE contracts
// and helper definitions. It does not import the driver or the publisher.
if (PHP_SAPI!=='cli')exit(1);
function hook_need(bool $ok,string $why):void {if(!$ok)throw new RuntimeException($why);}
$checks=0;
function proven(bool $ok,string $what):void {
    global $checks;hook_need($ok,'check_failed_'.$what);++$checks;
}
function rejects(callable $run,string $error):void {
    try{$run();}catch(RuntimeException $e){proven($e->getMessage()===$error,'expected_'.$error.'_got_'.$e->getMessage());return;}
    throw new RuntimeException('missed_'.$error);
}
require_once __DIR__.'/monitor-price-delivery.php';
require_once __DIR__.'/monitor-price-minima.php';
$now=strtotime('2026-12-21T19:59:56+03:00');
$five=[630,1582,1589,66860,68661];
$allIds=[...$five,2549,28159,...range(900001,901582)];
$roster=[];
$max=$tg='';
$prefix='https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_';
$slot="💰 [Минимальная актуальная цена тура — подтвердить перед выпуском]\n[Город вылета · даты · ночи · состав туристов · номер · питание · время проверки]";
$indent="\n        ";
foreach($allIds as $pos=>$tv){
    $tg.='<offer id="tg_'.$tv.'"><url>https://example.invalid/tg/'.$tv.'</url><name>Туры в Test</name></offer>'."\n";
    if($pos>=1330)continue;
    $id='max_'.$tv;
    $context=['post_id'=>'h1_'.substr(hash('sha256','local-fixture-'.(string)$tv),0,32),'offer_id'=>$id];
    $url=$prefix.rtrim(strtr(base64_encode(json_encode($context)),'+/','-_'),'=');
    $binding=['tourvisor_hotel_id'=>$tv,'offer_ids'=>['max'=>$id],'destinations'=>['max'=>$url]];
    $title="✈️ Туры в Test ".$tv."\n📍 Город, страна.\n\nНомер с балконом.";
    $cta='Узнать стоимость тура';
    $template=$title."\n\n".$slot."\n\n".$cta;
    if($pos<1043)$roster[$tv]=['tourvisor_hotel_id'=>$tv,'feed_binding'=>$binding,'templates'=>['max'=>$template]];
    $amount='';$caption=$title."\n\n".$cta;
    if($pos<894){
        $money=$pos===0?88398:123456;
        $observed=$pos<101?$now-40*3600:$now-120;
        if(in_array($tv,[2549,28159],true))$observed=strtotime('2026-12-20T08:07:04+03:00');
        $offer=['price'=>$money,'departureDate'=>$pos===7?'2026-12-21':'2027-01-21',
            'nights'=>5,'roomType'=>'A & B','mealId'=>3];
        $caption=monitor_hook_draft($template,['price'=>$money,'observed_at'=>gmdate('c',$observed),'offer'=>$offer]);
        $amount='<price>'.$money.'</price>'.$indent.'<currencyId>RUB</currencyId>'.$indent;
    }
    $max.='<offer id="'.$id.'">'.$indent.'<url>'.$url.'</url>'.$indent.$amount.'<description>'
        .htmlspecialchars($caption,ENT_XML1|ENT_QUOTES,'UTF-8').'</description>'.$indent
        .'<categoryId>1</categoryId><name>Test '.$tv.'</name><custom_label_0>max</custom_label_0>'
        .'<custom_label_1>Город</custom_label_1></offer>'."\n";
}
$wrap=static fn(string $body):string=>'<yml_catalog date="2026-12-21 19:59"><shop><offers>'.$body.'</offers></shop></yml_catalog>';
$feeds=['max'=>$wrap($max),'telegram'=>$wrap($tg),'all'=>$wrap($tg.$max)];
$receipt=['receipt_sha256'=>hash('sha256','fixture-identity-only'),'collector_run_id'=>'test-only','deadline'=>$now+300];
$state=['nightly_cycle'=>['state'=>'started','collector_run_id'=>'test-only','native_receipt_sha256'=>$receipt['receipt_sha256']],
    'completed'=>[],'pending'=>null,'holds'=>[],'xml_confirmed'=>[],'telegram_pending'=>[]];
$progress=['channel_delivery'=>['xml'=>[],'max'=>['post_writes'=>0]],'bounded_pass_stopped'=>false,'scanned_pairs'=>1043];
$progress['feed55_admitted_pairs']=43;
$entries=array_fill_keys(array_keys($roster),['deferred'=>'no_fresh_observation']);
$before=array_combine(EXPIRY_FEEDS,[$feeds['telegram'],$feeds['max'],$feeds['all']]);
$eligible=delivery_expiry_candidates($roster,$entries,$state,[]);
proven(count($eligible)===1038&&!array_intersect_key($eligible,array_flip($five)),'permanent restrictions');
[$after,$count]=delivery_expiry_render($before,$eligible,$state,$now);
proven($count===94&&$after[EXPIRY_FEEDS[0]]===$before[EXPIRY_FEEDS[0]],'expiry and Telegram');
proven(delivery_expiry_render($after,$eligible,$state,$now)===[$after,0],'stable second pass');
$mutated=$entries;
$mutated[900001]=null;
$mutated[900002]=['held'=>true];
$mutated[900003]=['minimum'=>['price'=>99000]];
$mutated[900004]=['deferred'=>'monitor_price_expired'];
$mutated[900005]=['deferred'=>'no_fresh_observation','extra'=>0];
$review=$state;
$review['holds'][900006]=['reason'=>'unconfirmed_provider_attempt_unchanged'];
$review['telegram_pending'][900007]=['operation'=>'other'];
$review['tv900008_hold']=true;
$subset=delivery_expiry_candidates(array_reverse($roster),$mutated,$review,[900009=>'blocked']);
proven(count($subset)===1029&&!array_intersect_key($subset,array_flip(range(900001,900009))),'uncertain and held');
$mark=['record_id'=>str_repeat('a',64),'price'=>123456,'observed_at'=>gmdate('c',$now-40*3600)];
$review['xml_confirmed']=[900010=>$mark,900011=>['price'=>121111]+$mark,900012=>['observed_at'=>gmdate('c',$now)]+$mark];
[$limited,$n]=delivery_expiry_render($before,$subset,$review,$now);
proven($n===$count-11,'matching journal required');
$oldRows=delivery_expiry_rows($before[EXPIRY_WRITE[0]],'max');
$newRows=delivery_expiry_rows($limited[EXPIRY_WRITE[0]],'max');
proven($newRows['max_900010']!==$oldRows['max_900010']&&$newRows['max_900011']===$oldRows['max_900011']
    &&$newRows['max_900012']===$oldRows['max_900012'],'marks');
$bad=$before;
$bad[EXPIRY_WRITE[1]]=str_replace('Test 900001','Edited 900001',$bad[EXPIRY_WRITE[1]]);
rejects(fn()=>delivery_expiry_render($bad,$eligible,$state,$now),'expiry_mirror');
$bad[EXPIRY_WRITE[1]]=str_replace('id="max_900001"','id="max_900002"',$before[EXPIRY_WRITE[1]]);
rejects(fn()=>delivery_expiry_render($bad,$eligible,$state,$now),'expiry_duplicate_or_wrong_id');
rejects(fn()=>delivery_expiry_candidates($roster,$entries+[1=>null],$state,[]),'expiry_roster');
$price=['price'=>102300,'observed_at'=>gmdate('c',$now-20),
    'offer'=>['price'=>102300,'departureDate'=>'2027-01-21','nights'=>7,'roomType'=>'A & B','mealId'=>3]];
$row=$roster[900010];
$updates=[['binding'=>$row['feed_binding'],'price'=>$price,
    'descriptions'=>['max'=>monitor_hook_draft($row['templates']['max'],$price)]]];
foreach(EXPIRY_WRITE as $file){
    $refill=static fn(string $xml)=>monitor_price_render_offers($xml,$updates,$file,$now,['max']);
    $single=delivery_expiry_render($before,[900010=>$row],$state,$now)[0];
    proven($refill($before[$file])===$refill($single[$file]),'future price replacement');
}
$never=static function(){throw new LogicException('unexpected I/O or calculation');};
foreach([['scanned_pairs'=>1042],['bounded_pass_stopped'=>true],['feed55_admitted_pairs'=>0],
    ['channel_delivery'=>['xml_waiting_ids'=>[900010]]],[]]as $case){
    $out=$case+$progress;
    delivery_expiry_run($roster,[],$state,null,$out,$receipt,'test',$never,time()+($case?300:85));
    proven($out===$case+$progress,'no early cleanup');
}
foreach(['pending','feed_batch','xml_pending']as $key){
    $blocked=[$key=>['other'=>1]]+$state;
    delivery_expiry_run($roster,[],$blocked,null,$progress,$receipt,'test',$never,time()+300);
    proven($blocked===[$key=>['other'=>1]]+$state,'other writer');
}
$empty=array_fill_keys(array_keys($roster),null);
delivery_expiry_run($roster,$empty,$state,null,$progress,$receipt,'test',$never,time()+300);
proven(empty($progress['channel_delivery']['xml']),'all unread');
echo "OK expiry integration checks=$checks\n";
