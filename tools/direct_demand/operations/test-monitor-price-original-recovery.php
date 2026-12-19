<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
require __DIR__.'/test-monitor-price-original-plan.php';
require __DIR__.'/monitor-price-original-recovery.php';
// Offline fixture. The parent and child writes use the exact bundled append functions.
$root=sys_get_temp_dir().'/price-original-'.bin2hex(random_bytes(12));
monitor_price_require(mkdir($root,0700),'fixture_root');
register_shutdown_function(static function()use($root){
    foreach(glob($root.'/*/receipt.jsonl') as $path){unlink($path);rmdir(dirname($path));}
    if(is_file($root.'/monitor-price-after-collection-v1.jsonl'))unlink($root.'/monitor-price-after-collection-v1.jsonl');
    rmdir($root);
});

$state=['holds'=>[66860=>[],68661=>[]],'nightly_cycle'=>['state'=>'budget_exhausted','native_receipt_sha256'=>str_repeat('f',64)]];
$j=['receipt_sha256'=>$state['nightly_cycle']['native_receipt_sha256']];
foreach($cases as $tv=>[$p,$raw,$a,$pub]){
 $state['telegram_pending'][$tv]=$p;
 $pub['at']=gmdate('c');
 $a['outcome']+=['editor'=>['source'=>true],'registry'=>['target'=>true],'preview'=>['eligible'=>false,'delivery_confirmed'=>false]];
 $a['plan']??=['pending_sha256'=>hash('sha256',json_encode($p)),'mode'=>'no_write_terminal_preview','bytes'=>strlen($raw)];
 $j['prior_telegram_children'][$tv]=$a;
 $inputs[$tv]=[$a,$pub];
 mkdir($root.'/'.$p['operation']);
 file_put_contents($root.'/'.$p['operation'].'/receipt.jsonl',$raw);
}
$other=[];
foreach(range(10000,10101) as $id)$other[$id]=['operation'=>'untouched-'.$id];
$state['telegram_pending']+=$other;
$line=json_encode($state)."\n";
$j['parent_bytes']=strlen($line);$j['journal_tail_sha256']=hash('sha256',$line);
file_put_contents($root.'/monitor-price-after-collection-v1.jsonl',$line);
foreach(['stale','different','changed','ok'] as $case){
 $now=$inputs;$used=0;
 if($case==='stale')$now[949][1]['at']=gmdate('c',time()-125);
 if($case==='different')$now[64914][0]['outcome']['preview']['digest']=str_repeat('c',64);
 if($case==='changed')$now[1255][1]['hash']=str_repeat('f',64);
 $prepare=pricePrepareOriginals($j,fn($tv)=>$now[$tv],static function($lock,$state,$children,$until,$plans){
    monitor_price_require(!$plans[949]['delivery_confirmed']&&!$plans[64914]['delivery_confirmed']
        && !isset($plans[1255][1]['telegram_pending'][1255]) && $plans[1255][1]['holds']===$state['holds'],'wrong_disposition');
    return 'validated';
 });
 $consume=static function()use(&$used){return ++$used===1;};
 try{$result=priceLockSettlement($root,$j,fn()=>time()+60,$consume,$prepare);}
 catch(RuntimeException $e){if($case==='ok'||$used!==0)throw $e;continue;}
 monitor_price_require($case==='ok'&&$result==='validated'&&$used===1,'unexpected_admission');
}
echo "4 integration cases passed\n";
$mode=$argv[1];$calls=[];$grant=0;
$confirm=static function($p,$item,$until)use(&$calls,$mode){
 $calls[]=$p['plan']['mid'];
 if($mode==='unknown')throw new RuntimeException('inspect_original_do_not_repeat');
 $q=$p['plan'];
 return ['platform'=>'telegram','body_photo_button_verified'=>true,'existing_message_reused'=>true,
 'price_link_verified'=>$mode!=='wrong','text_sha256'=>$q['target'],'post_url'=>$q['url'],
 'message_id'=>$q['mid'],'publication_id'=>$q['publication_id']];
};
$read=static fn($p)=>$mode==='drift'&&$p['plan']['mid']==='426'?'other':'target';
$identity=[];
foreach([949,1255,64914] as $tv){
 $p=$state['telegram_pending'][$tv];$e=$j['prior_telegram_children'][$tv];
 $identity[$tv]=[$p['operation'],$p['receipt_sha256'],$p['manifest_hash'],$e['child_sha256'],$e['plan']['pending_sha256']];
}
$j['settlement_binding']=['key'=>hash('sha256',json_encode($identity)),'pending_count'=>105,'has_marker'=>false];
[$permit,$finish]=priceSettlementMarker($j,fn()=>time()+60,fn()=>$mode!=='revoked',priceFinishOriginals($confirm,$read,fn()=>true));
$prepare=pricePrepareOriginals($j,fn($tv)=>$inputs[$tv],$finish);
$once=static function()use(&$grant){return ++$grant===1;};
$path=$root.'/monitor-price-after-collection-v1.jsonl';
$writer=fopen($path,'r+b');
$competitor=fopen($path,'r+b');
monitor_price_require(flock($writer,LOCK_EX|LOCK_NB),'fixture_busy');
try{
 $final=priceLockSettlement($root,$j,$permit,$once,$prepare,$writer);
 monitor_price_require($mode==='ok'&&$final['telegram_pending']===$other,'unexpected_completion');
}catch(RuntimeException $ex){
 if($ex->getMessage()!==(['revoked'=>'original_batch_expired','drift'=>'settlement_read_original','wrong'=>'settlement_receipt_changed','unknown'=>'inspect_original_do_not_repeat'][$mode]??''))throw $ex;
}
monitor_price_require(is_resource($writer)&&!flock($competitor,LOCK_EX|LOCK_NB),'writer_lock_lost');
fclose($competitor);
fclose($writer);
if($mode==='revoked'){
 monitor_price_require($grant===1&&$calls===[]&&file_get_contents($root.'/monitor-price-after-collection-v1.jsonl')===$line,'changed parent');
 foreach($cases as [$p,$raw])monitor_price_require(file_get_contents($root.'/'.$p['operation'].'/receipt.jsonl')===$raw,'changed child');
 echo "revoked passed\n";exit;
}
$parent=$root.'/monitor-price-after-collection-v1.jsonl';
$rows=file($parent);
$last=json_decode(end($rows),true);
monitor_price_require($last['holds']===$state['holds']&&isset($last['telegram_abandoned'][$cases[1255][0]['operation']])
 && !isset($last['telegram_confirmed'][1255]) && !isset($last['telegram_pending'][1255])
 && isset($last['telegram_confirmed'][949])===in_array($mode,['ok','drift'])
 && isset($last['telegram_confirmed'][64914])===($mode==='ok'),'bad_parent');
foreach($cases as $tv=>[$p,$raw]){
 $after=file_get_contents($root.'/'.$p['operation'].'/receipt.jsonl');
 monitor_price_require(str_starts_with($after,$raw),'changed_history');
 $parsed=monitor_hook_parse_journal($after,$p['operation']);
 if($tv===1255)monitor_price_require($parsed['terminal']['state']==='abandoned_before_write','bad_terminal');
 else monitor_price_require(in_array($mode,['ok','drift'])?($parsed['complete']??false):$after===$raw,'bad_child');
}
foreach(array_slice($rows,1) as $entry)monitor_price_require(json_decode($entry,true)['price_original_settlement']['key']===$j['settlement_binding']['key'],'marker lost');
monitor_price_require(array_intersect_key($last['telegram_pending'],$other)===$other,'unrelated record changed');
$retry=$j;
$retry['settlement_binding']['has_marker']=true;
try{priceSettlementMarker($retry,$permit,$once,$finish);throw new LogicException('reissued');}
catch(RuntimeException $e){monitor_price_require($e->getMessage()==='inspect_prior_marker','wrong refusal');}
$before=$calls;
try{priceLockSettlement($root,$j,$permit,$once,$prepare);throw new LogicException('replay');}
catch(RuntimeException $e){monitor_price_require($e->getMessage()==='original_identity'&&$before===$calls&&$grant===1&&file($parent)===$rows,'bad_replay');}
echo "$mode passed\n";
