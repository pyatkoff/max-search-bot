<?php
declare(strict_types=1);
require __DIR__.'/monitor-price-hook-contract.php';
require __DIR__.'/monitor-price-journal-delta-tail.php';
function fail(callable $f):void{$failed=false;try{$f();}catch(Throwable){$failed=true;}jdNeed($failed);}
function streamRows(array $rows){$f=tmpfile();foreach($rows as $raw){jdNeed(fwrite($f,$raw)===strlen($raw));}return $f;}
$s=['schema'=>1,'pending'=>null,'telegram_pending'=>[],'telegram_verify'=>[],'telegram_confirmed'=>[],'telegram_ads'=>['pending'=>[]],'holds'=>[1=>['reason'=>'fence']]];
for($i=1;$i<=900;$i++)$s['telegram_confirmed'][$i]=['record_id'=>hash('sha256',"record".$i),'body'=>str_repeat(hash('sha256',"body".$i),30),'at'=>'2026-12-28T07:00:00+00:00'];
$prev=jdRaw($s);$oldRows=[$prev];$physRows=[$prev];
for($i=1;$i<=30;$i++){
  if($i%3===1)$s['telegram_pending'][$i]=['operation'=>'op'.$i,'record_id'=>hash('sha256',(string)$i),'evidence'=>null];
  elseif($i%3===2)$s['telegram_pending'][$i-1]['evidence']=hash('sha256','child'.$i);
  else{$s['telegram_confirmed'][$i-2]['at']='2026-12-28T07:10:00+00:00';unset($s['telegram_pending'][$i-2]);}
  $next=jdRaw($s);$enc=$i%16===0?$next:jdEncode($prev,$next);$physRows[]=$enc;$oldRows[]=$next;$prev=$next;
  // Crash after durable intent or evidence: mixed cold reader and tail agree exactly.
  $f=streamRows($physRows);$expect=streamRows($oldRows);
  $a=monitor_hook_read_history($f);$b=monitor_hook_read_history($expect);
  jdNeed($a['state']===$b['state']&&$a['attempted_runs']===$b['attempted_runs']&&$a['trailing_blank_lines']===$b['trailing_blank_lines']);
  jdNeed($a['pin']['sha256']===hash('sha256',implode('',$physRows))&&$a['pin']['bytes']===strlen(implode('',$physRows))&&$a['pin']['lines']===count($physRows));
  $before=ftell($f);[$physical,$restored,$depth]=jdTail($f,$a['pin']['bytes']);jdNeed($physical===$enc&&$restored===$next&&$depth<=15&&$before===ftell($f));fclose($f);fclose($expect);
}
$wrong=$physRows;array_pop($wrong);$wrong[]=substr(end($physRows),0,-1);
$f=streamRows($wrong);fail(fn()=>monitor_hook_read_history($f));fail(fn()=>jdTail($f,fstat($f)['size']));fclose($f);
$wrong=$physRows;$last=array_pop($wrong);$en=json_decode($last,true,128,JSON_THROW_ON_ERROR);jdNeed($en['schema']===2);$en['prev']=str_repeat('f',64);$wrong[]=jdRaw($en);
$f=streamRows($wrong);fail(fn()=>monitor_hook_read_history($f));fail(fn()=>jdTail($f,fstat($f)['size']));fclose($f);
$f=streamRows(array_slice($physRows,1));fail(fn()=>monitor_hook_read_history($f));fclose($f);
echo "mixed reader 30 crash positions: logical state identical, physical journal hash exact, bounded tail restored; wrong predecessor, torn tail and missing anchor rejected\n";
