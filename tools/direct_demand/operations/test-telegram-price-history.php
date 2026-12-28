<?php
declare(strict_types=1);
// Only disconnected fixtures. Replace the exact production root in a private local copy.
umask(0077);
$base=sys_get_temp_dir().'/fixture-'.bin2hex(random_bytes(6));
mkdir($base,0700); $d=$base.'/promoted-hotel-price-revisions-v1'; mkdir($d,0700);
$origin=file_get_contents(__DIR__.'/telegram-price-history.php');
$local=str_replace('/var/www/anytoour/data/channel-post-operations',$base,$origin,$count);
if ($count!==1) throw new LogicException('root');
foreach(['monitor-price-journal-delta-codec.php','monitor-price-journal-delta-tail.php'] as $name){
    if(!copy(__DIR__.'/'.$name,$base.'/'.$name))throw new LogicException('fixture helper');
}
file_put_contents($base.'/reader.php',$local);require $base.'/reader.php';
$checks=0;
function check($ok,$msg):void {global $checks; ++$checks;if(!$ok)throw new RuntimeException($msg);}
function throws($f,$msg):void {try{$f();}catch(Throwable){check(true,$msg);return;}check(false,$msg);}
$state=['schema'=>1,'pending'=>null,'nightly_cycle'=>['state'=>'budget_exhausted','finished_at'=>gmdate('c')],
 'completed'=>[2=>['operation'=>'other']], 'telegram_confirmed'=>[2=>['record_id'=>'elsewhere']],
 'holds'=>[10=>['reason'=>'review']], 'telegram_pending'=>[11=>['operation'=>'missing_child']],
 'telegram_verify'=>[12=>['due'=>0]],'tv630_hold'=>[],'tv1582_hold'=>[]];
$path=$base.'/monitor-price-after-collection-v1.jsonl';
$wire=static fn(array $item)=>json_encode($item,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
$record=['state'=>'verified','platform'=>'telegram','hotel'=>2,'url'=>'https://t.me/anytour/202','version'=>2,
 'at'=>time()*1000,'next_hash'=>str_repeat('f',64),'new_version'=>4];
$spec=static fn(int $i)=>['tv'=>$i,'mid'=>200+$i,'publication'=>1000+$i,'publication_id'=>1000+$i,'version_id'=>4,'version'=>null,
 'url'=>'https://t.me/anytour/'.(200+$i),'cid'=>6,'previous_price'=>$i===2,'text'=>str_repeat('f',64)];
foreach([2=>'verified',3=>'started',4=>'provider_verified'] as $id=>$kind)
 file_put_contents($d.'/'.(1000+$id).'.json',$wire(array_replace($record,['state'=>$kind])));
file_put_contents($d.'/1005.json','{"x":');
symlink($d.'/1002.json',$d.'/1006.json');
file_put_contents($path,str_repeat("[]\n",1450000).$wire($state));
$fp=fopen($path,'rb');fseek($fp,23);
$before=scandir($d);
check(tgHistory($spec(1))['status']==='held','no open');
tgHistoryOpen($fp);
check(TelegramPriceHistory::explain($spec(10),fn()=> 'max_refused')===
    ['status'=>'held','origin'=>'max_refused','destination'=>'clear'],'no inherited permission');
check(TelegramPriceHistory::explain($spec(11),fn()=> 'max_refused')['origin']==='native_telegram_pending','pending');
throws(fn()=>TelegramPriceHistory::explain($spec(10),fn()=> 'clear'),'invalid classification');
throws(fn()=>TelegramPriceHistory::explain($spec(2),fn()=> 'max_refused'),'non-held');
check(ftell($fp)===23,'offset on open');
check(tgHistory($spec(1))===['status'=>'clear','prior'=>null],'clear');
check(tgHistory($spec(2))===['status'=>'verified','prior'=>$record],'verified');
check(tgHistory($spec(3))['reason']==='prior_unknown','unknown');
check(tgHistory($spec(4))['reason']==='prior_public_pending','public pending');
check(tgHistory($spec(6))['status']==='held','link');
foreach([10,11,12,630,1582] as $i)check(tgHistory($spec($i))['status']==='held','native hold '.$i);
check(tgHistory(array_replace($spec(1),['publication'=>null,'version'=>4]))['status']==='clear','late pin');
check(tgHistory(array_replace($spec(1),['previous_price'=>true]))['reason']==='prior_missing','missing');
foreach([['publication'=>null,'publication_id'=>null],['publication'=>2],['version'=>2],['url'=>'https://t.me/anytoour/202'],
 ['text'=>str_repeat('a',64)],['previous_price'=>false],['hold'=>'media'],['version_id'=>5],['cid'=>10]] as $delta)
 check(tgHistory(array_replace($spec(2),$delta))['status']==='held','mismatch');
$other=fopen($path,'rb');check(!flock($other,LOCK_EX|LOCK_NB),'parent lock');
tgHistoryFinish();check(ftell($fp)===23 && $before===scandir($d),'unchanged');
check(!flock($other,LOCK_EX|LOCK_NB),'caller owns lock');
flock($fp,LOCK_UN);check(flock($other,LOCK_EX|LOCK_NB),'other owns lock');
throws(fn()=>tgHistoryOpen($fp),'busy parent');
fclose($other);
$busy=fopen($d.'/1002.json','rb');flock($busy,LOCK_EX);
tgHistoryOpen($fp);check(tgHistory($spec(2))['status']==='held','busy child');tgHistoryFinish();fclose($busy);
tgHistoryOpen($fp);check(tgHistory($spec(5))['status']==='held','broken json');throws(fn()=>tgHistoryFinish(),'broken snapshot');
tgHistoryOpen($fp);tgHistory($spec(2));file_put_contents($d.'/1002.json',$wire(array_replace($record,['version'=>3])));
throws(fn()=>tgHistoryFinish(),'child drift');
tgHistoryOpen($fp);tgHistory($spec(1));file_put_contents($d.'/1001.json',$wire($record));
throws(fn()=>tgHistoryFinish(),'new child appeared');
tgHistoryOpen($fp);file_put_contents($path,"{}\n",FILE_APPEND);throws(fn()=>tgHistoryFinish(),'tail changed');
foreach([['pending'=>[]],['feed_batch'=>[]],['xml_pending'=>[]],['holds'=>null],['telegram_pending'=>null],['nightly_cycle'=>['state'=>'running']]] as $delta){
 file_put_contents($path,$wire(array_replace($state,$delta)));
 throws(fn()=>tgHistoryOpen($fp),'bad state');
}
// A compact tail after a writer crash must preserve the same held intent.
$anchor=$state+['fixture_pad'=>str_repeat('z',2000)];$next=$anchor;
$next['telegram_pending'][13]=['operation'=>'new_pending_child'];
$raw=jdRaw($anchor);$delta=jdEncode($raw,jdRaw($next));
check((json_decode($delta,true)['schema']??null)===2,'fixture actual delta');
file_put_contents($path,$raw.$delta);
tgHistoryOpen($fp);check(tgHistory($spec(13))['reason']==='native_telegram_pending','delta pending');
tgHistoryFinish();check(ftell($fp)===23,'delta tail offset');
$corrupt=str_replace(hash('sha256',$raw),str_repeat('f',64),$delta);
file_put_contents($path,$raw.$corrupt);throws(fn()=>tgHistoryOpen($fp),'delta wrong predecessor');
file_put_contents($path,$wire($state));rename($d,$d.'-moved');
throws(fn()=>tgHistoryOpen($fp),'missing journal');
check(!file_exists($d),'no creation');fclose($fp);
echo "passed $checks local read-only checks\n";
