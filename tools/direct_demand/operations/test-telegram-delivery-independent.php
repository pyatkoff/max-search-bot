<?php
declare(strict_types=1);
// Reuse the locked synthetic parent and complete copy baseline. No live I/O.
require __DIR__.'/test-telegram-delivery-journal.php';
foreach(['monitor-price-contract.php','monitor-price-hook-contract.php','monitor-price-expiry.php',
    'monitor-price-expiry-plan.php','monitor-price-expiry-transaction.php','monitor-price-ready-pass.php',
    'monitor-price-telegram-ads19.php','monitor-price-delivery.php','telegram-delivery-routes.php','telegram-1589-routes.json'] as $name)
    storeJournal($name,srcJournal($name));
foreach(['monitor-price-hook-contract.php','monitor-price-ready-pass.php','monitor-price-telegram-ads19.php',
    'monitor-price-delivery.php','telegram-delivery-routes.php'] as $name)require_once $dir.'/'.$name;
function hook_journal(string $op):?array{return $GLOBALS['children'][$op]??null;}
$roster=array_column(json_decode(gzdecode(srcJournal('monitor-price-expanded-roster-20261111.json.gz')),true,64,JSON_THROW_ON_ERROR)['rows'],null,'tourvisor_hotel_id');
$subjects=[240,497,1421,1649,1716,2436,28326];
$start=$checks;$now=time();$at=$now-86400;
$fp=fopen($path,'r+b');expectJournal(flock($fp,LOCK_EX|LOCK_NB),'fixture lock');
$save=static function(array $v)use($fp):void{
    fseek($fp,0,SEEK_END);$line=jsonJournal($v)."\n";
    expectJournal(fwrite($fp,$line)===strlen($line)&&fflush($fp),'checkpoint');
};
$cases=array_keys(array_filter(TelegramDeliveryRoutes::all(),static fn($id)=>TelegramDeliveryRoutes::partialTarget($id),ARRAY_FILTER_USE_KEY));
sort($cases);expectJournal($cases===$subjects,'exact scope');
foreach($subjects as $tv){
    $s=$scope[$tv];$pub=$s['publication'];$row=$records[$tv][0];$native=$roster[$tv];$url=$native['posts']['telegram'];
    $binding=$native['feed_binding'];$active=monitor_hook_apply_telegram_redirect($native)['feed_binding'];
    $mixed=in_array($tv,[1649,1716,2436],true);
    $make=static function(int $ts)use($tv,$url){
        $m=['tourvisor_hotel_id'=>$tv,'record_id'=>hash('sha256',$tv.'-'.$ts),
            'observed_at'=>gmdate('Y-m-d\TH:i:s\Z',$ts),'price'=>15000.25];
        $p=['platform'=>'telegram','post_url'=>$url,'message_id'=>basename($url),'publication_id'=>700000+$tv,
            'text'=>'fixture','photo_signature'=>'photo','monitor_price'=>$m];
        $r=$p+['previous_version_id'=>4,'version_id'=>5,'text_sha256'=>hash('sha256','fixture'),
            'price_link_verified'=>true,'price_link_url'=>'button','button_url'=>'button',
            'body_photo_button_verified'=>true,'existing_message_reused'=>true];
        return ['state'=>'confirmed','plan'=>$p+['old_version_id'=>4],'provider_write_attempts'=>1,
            'edit_request_start_ms'=>($ts+10)*1000,'receipt'=>$r];
    };
    $old=$make($at-30);$cur=$make($now-60);$m=$cur['plan']['monitor_price'];
    $op=monitor_price_operation($old['plan']['monitor_price']);$newOp=monitor_price_operation($m);
    $max=['platform'=>'max','post_url'=>$native['posts']['max'],'monitor_price'=>$old['plan']['monitor_price']];
    $posts=$mixed?[
        ['state'=>'max_edit_window_closed','plan'=>$max,'provider_write_attempts'=>0,'created_ms'=>($at-604801)*1000,'checked_ms'=>$at*1000],
        $old]:[['state'=>'text_edit_returned','plan'=>$max,'provider_write_attempts'=>1,'edit_request_start_ms'=>($at-10)*1000]];
    $held=['operation'=>$op,'configs'=>[],'manifest_hash'=>hash('sha256','fixture'),'complete'=>false,'feed_binding'=>$active,'posts'=>$posts];
    $complete=['operation'=>$newOp,'complete'=>true,'feed_binding'=>$binding,'posts'=>[$cur]];
    $children=[$op=>$held,$newOp=>$complete];
    $hold=['operation'=>$op,'reason'=>'partial_write_or_readback_unavailable','created_at'=>gmdate('c',$at),
        'evidence_sha256'=>monitor_hook_attempt_evidence_hash($held)];
    $v=$terminal;$v['nightly_cycle']=['state'=>'started'];$v['holds'][$tv]=$hold;$v['telegram_confirmed'][$tv]=$m;
    $v['telegram_ads']=$ads+['scope'=>TelegramDeliveryRoutes::digest(),'pending'=>[],'confirmed'=>[]];
    $v['telegram_ads']['held'][$tv]='native_holds';unset($v['telegram_ads']['previous'][$tv]);
    $receipt=['schema'=>1,'kind'=>'ready-generation-v2','generation'=>hash('sha256','generation'),'source_epoch'=>$now-10,
        'scope_sha256'=>price_ready_pass_scope([$tv]),'record_marks_sha256'=>price_ready_pass_digest([$tv=>$m]),
        'started_at'=>gmdate('c',$now),'admit_until'=>$now+800,'deadline'=>$now+860];
    $receipt['receipt_sha256']=price_ready_pass_digest($receipt);
    $v=price_ready_pass_begin($v,$receipt,hash_file('sha256',$dir.'/telegram-price-history.php'),$now);
    $proof=['at'=>$at,'origin'=>$url,'hold_hash'=>tg279Hash($hold),'receipt'=>$receipt['receipt_sha256'],'minimum'=>$m,
        'copy_binding'=>$binding,'original_sha'=>TelegramDeliveryRoutes::originalProof($s,$v,$url,$m,$complete)];
    $matches=static fn(array $state,array $pin)=>TelegramDeliveryRoutes::maxOnlyMatches($s,$state,$pin,$m);
    if(!defined('PRICE_TG_ADS_ENABLED')){
        expectJournal(!$matches($v,$proof),'disabled');define('PRICE_TG_ADS_ENABLED',true);
    }
    $get=static fn($st,$pin,$r)=>TelegramPriceHistory::partialCopyPrior($fp,$st,$s,$pin,$m,$r);
    $wrong=$v;$wrong['ready_cycle']['verify_bundle']=hash('sha256','old');
    $save($wrong);rejectJournal(fn()=>$get($wrong,$proof,$row),'wrong bundle');
    $save($v);$sha=hash_file('sha256',$path);
    rejectJournal(fn()=>TelegramPriceHistory::openWriter($fp,$v),'native cycle still blocked');
    expectJournal($matches($v,$proof),'exact '.$tv);
    $revFile='promoted-hotel-price-revisions-v1/'.$pub.'.json';
    if($tv===240)storeJournal($revFile,jsonJournal($receipts[$tv])."\n");
    expectJournal($get($v,$proof,$row)===($receipts[$tv]??null),'own revision');
    expectJournal(hash_file('sha256',$path)===$sha&&$v['holds'][$tv]===$hold&&$v['telegram_ads']['held'][$tv]==='native_holds','no mutation');
    rejectJournal(fn()=>$get($v+['append'=>true],$proof,$row),'changed locked journal');
    rejectJournal(fn()=>$get($v,$proof,['version_id'=>7700]+$row),'foreign version');
    rejectJournal(fn()=>$get($v,$proof,['publication_id'=>$pub+1]+$row),'foreign pub');
    $bad=$v;$bad['telegram_ads']['pending'][$tv]=['state'=>'started'];
    rejectJournal(fn()=>$get($bad,$proof,$row),'unresolved own attempt');
    foreach(['telegram_pending','telegram_verify','telegram_withdrawal'] as $name){
        $bad=$v;$bad[$name][$tv]=[];expectJournal(!$matches($bad,$proof),'pending '.$name);
    }
    foreach(['pending','declined','held'] as $name){
        $bad=$v;$bad['telegram_ads'][$name][$tv]='other';expectJournal(!$matches($bad,$proof),'ad '.$name);
    }
    foreach(['pending','feed_batch','xml_pending','tv'.$tv.'_hold'] as $name){
        $bad=$v;$bad[$name]=[];expectJournal(!$matches($bad,$proof),'native '.$name);
    }
    $bad=$v;$bad['ready_cycle']['state']='completed';expectJournal(!$matches($bad,$proof),'expired receipt');
    $bad=$v;$bad['completed'][$tv]=$hold;expectJournal(!$matches($bad,$proof),'already completed');
    $bad=$v;unset($bad['telegram_confirmed'][$tv]);expectJournal(!$matches($bad,$proof),'missing mark');
    $bad=$v;$bad['telegram_confirmed'][$tv]['price']++;expectJournal(!$matches($bad,$proof),'price drift');
    foreach(['origin','original_sha','copy_binding','receipt','hold_hash','at'] as $name){
        $bad=$proof;unset($bad[$name]);expectJournal(!$matches($v,$bad),'missing '.$name);
    }
    unset($children[$op]);expectJournal(!$matches($v,$proof),'missing held child');
    $children[$op]=$held;$children[$op]['manifest_hash']=hash('sha256','drift');expectJournal(!$matches($v,$proof),'hold drift');
    $children[$op]=$held;
    if($mixed)$children[$op]['posts'][1]['receipt']['publication_id']=$pub;
    else $children[$op]['posts'][0]['receipt']=[];
    $bad=$v;$bad['holds'][$tv]['evidence_sha256']=monitor_hook_attempt_evidence_hash($children[$op]);
    expectJournal(!$matches($bad,['hold_hash'=>tg279Hash($bad['holds'][$tv])]+$proof),'unresolved child');
    $children[$op]=$held;
    unset($children[$newOp]);expectJournal(!$matches($v,$proof),'missing original child');
    foreach(['price_link_verified'=>false,'post_url'=>$s['url'],'publication_id'=>$pub,'photo_signature'=>'changed',
        'body_photo_button_verified'=>false,'message_id'=>'wrong','price_link_url'=>'wrong'] as $name=>$value){
        $children[$newOp]=$complete;$children[$newOp]['posts'][0]['receipt'][$name]=$value;
        expectJournal(!$matches($v,['original_sha'=>tg279Hash($children[$newOp])]+$proof),'wrong original '.$name);
    }
    $children[$newOp]=$complete;
    storeJournal($revFile,jsonJournal(['state'=>'started'])."\n");
    rejectJournal(fn()=>$get($v,$proof,$row),'own unknown');
    expectJournal(hash_file('sha256',$path)===$sha,'parent unchanged');
}
fclose($fp);
echo 'Independent READY copies: '.($checks-$start)." checks, seven exact ads, no writes to posts\n";
