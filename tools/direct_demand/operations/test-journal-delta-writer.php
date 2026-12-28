<?php
declare(strict_types=1);
require __DIR__.'/monitor-price-hook-contract.php';
require __DIR__.'/monitor-price-journal-preparation.php';
require __DIR__.'/monitor-price-journal-delta-tail.php';
function hook_measure(array &$out,string $stage,callable $fn):mixed{return $fn();}
function hook_need(bool $ok,string $why):void{monitor_price_require($ok,$why);}
$driver=file_get_contents(__DIR__.'/monitor-price-after-collection.php');
$begin=strpos($driver,'function hook_append(');$end=strpos($driver,'function hook_get(',$begin);
jdNeed($begin!==false&&$end!==false);eval(substr($driver,$begin,$end-$begin)); // actual source function, no driver entry.
$d=sys_get_temp_dir().'/price-delta-writer-'.bin2hex(random_bytes(6));jdNeed(mkdir($d,0700));$path=$d.'/journal.jsonl';$bundle=str_repeat('a',64);
function makeState():array {
  $s=['schema'=>1,'pending'=>null,'telegram_pending'=>[],'telegram_verify'=>[],'telegram_confirmed'=>[],'telegram_ads'=>['pending'=>[]],'holds'=>[1=>['reason'=>'fence']]];
  for($i=1;$i<=1100;$i++)$s['telegram_confirmed'][$i]=['record_id'=>hash('sha256','id'.$i),'text'=>str_repeat(hash('sha256','body'.$i),20),'at'=>'2026-12-28T07:00:00+00:00'];return $s;
}
try{
  $state=makeState();$initial=jdRaw($state);jdNeed(file_put_contents($path,$initial)===strlen($initial)&&chmod($path,0600));
  $f=fopen($path,'r+b');jdNeed(is_resource($f)&&flock($f,LOCK_EX));jdNeed(monitor_hook_prepare_history($f,$path,$bundle)==='prepared');$out=[];
  $h=MonitorJournalWriter::read($f,$path,$bundle,$out);jdNeed($h['state']===$state);
  // No activation: exact legacy append.
  $state['telegram_pending'][1]=['operation'=>'fixture-legacy'];hook_append($f,$state);MonitorJournalWriter::finish($f);
  $h=monitor_hook_prepared_history($f,$path,$bundle);jdNeed($h['state']===$state);[$p,$l,$n]=jdTail($f,$h['pin']['bytes']);jdNeed($p===$l&&$l===jdRaw($state)&&$n===0);
  // New mode preserves all 36 exact durable intent/evidence/registration checkpoints.
  $h=MonitorJournalWriter::read($f,$path,$bundle,$out);MonitorJournalWriter::enableCompact($f);$start=$h['pin']['bytes'];$baseLines=$h['pin']['lines'];$valid=0;
  for($i=2;$i<=13;$i++){
    foreach(['intent','response','registered']as $stage){
      $state['telegram_pending'][$i]=['operation'=>'fixture-'.$i,'stage'=>$stage];hook_append($f,$state);
      $pin=monitor_hook_journal_generation($f,$path);jdNeed($pin!==null);
      // Direct tail consumers see the same last logical state even if killed here.
      $size=fstat($f)['size'];[$physical,$logical,$depth]=jdTail($f,$size);jdNeed($logical===jdRaw($state)&&$depth<=15);$valid++;
    }
  }
  // Simulated lost process before Finish; stale cache must not grant a retry.
  jdNeed(monitor_hook_prepared_history($f,$path,$bundle)===null);
  $cold=monitor_hook_read_history($f);jdNeed($cold['state']===$state&&$cold['pin']['lines']===$baseLines+36);
  // At least the exact pending intents and child evidence survived.
  jdNeed(count($cold['state']['telegram_pending'])===13&&$cold['state']['telegram_pending'][13]['stage']==='registered');
  jdNeed(monitor_hook_prepare_history($f,$path,$bundle)==='prepared');
  $h=MonitorJournalWriter::read($f,$path,$bundle,$out);jdNeed($h===$cold);MonitorJournalWriter::enableCompact($f);
  unset($state['telegram_pending'][13]);hook_append($f,$state);$state['telegram_confirmed'][13]['at']='2026-12-28T07:10:00+00:00';hook_append($f,$state);
  MonitorJournalWriter::finish($f);
  $h=monitor_hook_prepared_history($f,$path,$bundle);jdNeed($h===monitor_hook_read_history($f)&&$h['state']===$state);
  [$p,$l,$depth]=jdTail($f,$h['pin']['bytes']);jdNeed($depth===0&&$p===$l&&$l===jdRaw($state));
  echo json_encode(['durable_crash_positions'=>$valid,'full_state_bytes'=>strlen(jdRaw($state)),'mixed_written_bytes'=>$cold['pin']['bytes']-$start,'legacy_estimated_bytes'=>36*strlen(jdRaw($state)),'prepared_cold_exact'=>true,'terminal_full_anchor'=>true,'pending_preserved'=>true,'provider_calls'=>0],JSON_THROW_ON_ERROR)."\n";
  fclose($f);
}finally{foreach(glob($d.'/*')?:[]as $p)unlink($p);rmdir($d);}
