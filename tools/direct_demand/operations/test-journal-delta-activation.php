<?php declare(strict_types=1);
require __DIR__.'/monitor-price-hook-contract.php';
require __DIR__.'/monitor-price-journal-preparation.php';
require __DIR__.'/monitor-price-journal-delta-tail.php';
function hook_need(bool $ok,string $why):void{monitor_price_require($ok,$why);}
function hook_measure(array &$out,string $stage,callable $fn):mixed{return $fn();}
$driver=file_get_contents(__DIR__.'/monitor-price-after-collection.php');$start=strpos($driver,'function hook_append(');$end=strpos($driver,'function hook_get(',$start);eval(substr($driver,$start,$end-$start));
$old='ecec61ce2ebdb6dec34e2e77de0f1cd6dd2556ff8b66f56df23b9e103d3e383c';$new=hash_file('sha256',$argv[1]);
jdNeed($new==='e09bf4e58602ef823c3766a24c23396ff7ffbb043032a71152a54d5d51e44c92');
$ready=substr($driver,strpos($driver,'function hook_ready_cli('),strpos($driver,"if(in_array(\$argv[1]",strpos($driver,'function hook_ready_cli('))-strpos($driver,'function hook_ready_cli('));
jdNeed(substr_count($driver,'MonitorJournalWriter::enableCompact($lock);')===1&&str_contains($ready,'MonitorJournalWriter::enableCompact($lock);')&&str_contains($ready,"\$out['channel_delivery']['telegram']['held']??=[];"));
$d=sys_get_temp_dir().'/compact-revert-'.bin2hex(random_bytes(6));jdNeed(mkdir($d,0700));$path=$d.'/journal.jsonl';
function transition($h,string $path,string $from,string $to):array{
 $history=monitor_hook_prepared_history($h,$path,$from,$cursor);jdNeed($history!==null);$gen=monitor_hook_journal_generation($h,$path);jdNeed(is_string($gen));
 [$physical,$logical,$depth]=jdTail($h,$history['pin']['bytes']);jdNeed(json_decode($logical,true,128,JSON_THROW_ON_ERROR)===$history['state']);
 $bytes=hash_file('sha256',$path);$ino=fstat($h)['ino'];jdNeed(monitor_save_cursor($h,$path,$to,$gen,$cursor)==='prepared');
 jdNeed(monitor_hook_prepared_history($h,$path,$to)===$history&&hash_file('sha256',$path)===$bytes&&fstat($h)['ino']===$ino);return [$history,$depth];
}
try{
 $start=strpos($driver,'function hook_ready_compact_enabled(');$stop=strpos($driver,'function hook_ready_cli(',$start);$helper=$d.'/flag-helper.php';file_put_contents($helper,"<?php\n".substr($driver,$start,$stop-$start));require $helper;
 $flag=$d.'/flag';jdNeed(!hook_ready_compact_enabled($flag));file_put_contents($flag,"PRICE_READY_COMPACT_CHECKPOINTS_V1\n");chmod($flag,0644);jdNeed(!hook_ready_compact_enabled($flag));chmod($flag,0600);jdNeed(hook_ready_compact_enabled($flag));
 $alias=$d.'/alias';symlink($flag,$alias);jdNeed(!hook_ready_compact_enabled($alias));unlink($alias);file_put_contents($flag,'changed');jdNeed(!hook_ready_compact_enabled($flag));unlink($flag);jdNeed(!hook_ready_compact_enabled($flag));
 $s=['schema'=>1,'ready_cycle'=>['state'=>'completed'],'telegram_pending'=>[],'telegram_verify'=>[],'telegram_ads'=>['pending'=>[]],'holds'=>[1=>['reason'=>'fence']],'data'=>str_repeat('x',1000000)];
 $raw=jdRaw($s);jdNeed(file_put_contents($path,$raw)===strlen($raw)&&chmod($path,0600));$h=fopen($path,'r+b');jdNeed(is_resource($h)&&flock($h,LOCK_EX));
 jdNeed(monitor_hook_prepare_history($h,$path,$old)==='prepared');[$original,$depth]=transition($h,$path,$old,$new);jdNeed($depth===0);
 $out=[];MonitorJournalWriter::read($h,$path,$new,$out);MonitorJournalWriter::enableCompact($h);
 $s['telegram_pending'][2]=['operation'=>'fixture-unknown','state'=>'started'];hook_append($h,$s);$s['telegram_verify'][3]=['due'=>0];hook_append($h,$s);$s['telegram_ads']['pending'][4]=['evidence'=>'fixture'];hook_append($h,$s);
 // Crash before finish: old prepared cursor is stale; recover via exact mixed parser only.
 jdNeed(monitor_hook_prepared_history($h,$path,$new)===null);fclose($h);$h=fopen($path,'r+b');jdNeed(is_resource($h)&&flock($h,LOCK_EX));
 jdNeed(monitor_hook_prepare_history($h,$path,$new)==='prepared');[$mixed,$depth]=transition($h,$path,$new,$old);jdNeed($depth===2&&$mixed['state']===$s);
 $out=[];MonitorJournalWriter::read($h,$path,$old,$out); // Compact disabled on fallback.
 $s['ready_cycle']['state']='partial';hook_append($h,$s);MonitorJournalWriter::finish($h);[$ph,$lo,$dp]=jdTail($h,fstat($h)['size']);jdNeed($dp===0&&$ph===$lo&&$lo===jdRaw($s));
 jdNeed(monitor_hook_prepared_history($h,$path,$old)===monitor_hook_read_history($h));
 echo json_encode(['activate_preserves_history'=>true,'crash_tail_delta_chain'=>$depth,'rollback_preserves_history_inode_pending'=>true,'future_write_legacy_full'=>true,'prepared_cold_exact'=>true,'supplier_calls'=>0],JSON_THROW_ON_ERROR)."\n";fclose($h);
}finally{foreach(glob($d.'/*')?:[]as $p)unlink($p);rmdir($d);}
