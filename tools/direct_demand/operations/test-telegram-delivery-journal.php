<?php
declare(strict_types=1);
// No network or APP. Private synthetic journal, complete roster and simulated SQL.
umask(0077);
$dir=sys_get_temp_dir().'/telegram-history-'.bin2hex(random_bytes(6));
mkdir($dir,0700);
mkdir($rev=$dir.'/promoted-hotel-price-revisions-v1',0700);
$checks=0;
function expectJournal(bool $ok,string $why):void{
    if(!$ok)throw new LogicException($why);
    $GLOBALS['checks']++;
}
function rejectJournal(Closure $test,string $why):void{
    try{$test();}catch(Throwable){expectJournal(true,$why);return;}
    throw new LogicException('accepted '.$why);
}
function srcJournal(string $name):string{return file_get_contents(__DIR__.'/'.$name);}
function storeJournal(string $name,string $raw):void{file_put_contents($GLOBALS['dir'].'/'.$name,$raw);}
function jsonJournal(array $args):string{return json_encode($args,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);}
$target='/var/www/anytoour/data/channel-post-operations';
$local=str_replace($target,$dir,srcJournal('telegram-price-history.php'),$count);
expectJournal($count===1,'isolated root');
storeJournal('telegram-price-history.php',$local);
foreach(['telegram-copy.php','telegram-anytour.php','telegram-218.json','telegram-delivery-journal.php','monitor-price-journal-delta-codec.php','monitor-price-journal-delta-tail.php'] as $name)
    storeJournal($name,srcJournal($name));
// Test captions must not depend on private post bodies. Keep all TV, MID and version pins.
$manifest=srcJournal('telegram-538.json');
$fast=srcJournal('telegram-fastfill.php');
$local=$manifest;
foreach(json_decode($manifest,true,8,JSON_THROW_ON_ERROR) as [$tv,$cid,$mid,$group,$pub,$version,$text]){
    $new=hash('sha256','Hotel '.$tv);
    $local=str_replace($text,$new,$local);
    $fast=str_replace($text,$new,$fast);
}
storeJournal('telegram-538.json',$local);
storeJournal('telegram-fastfill.php',$fast);
storeJournal('telegram-roster.php',str_replace(hash('sha256',$manifest),hash('sha256',$local),srcJournal('telegram-roster.php')));
require_once $dir.'/telegram-copy.php';
$scope=TelegramPriceRoster::all()+TelegramCopyRoster::all();
$records=$groups=$receipts=$expected=[];
foreach($scope as $tv=>$s){
    $pub=$s['publication']??900000+$tv;
    $version=($s['version']??250)+isset(TG279_CURRENT_TEXT[$tv]);
    $r=['publication_id'=>$pub,'external_message_id'=>(string)$s['mid'],'post_channel_id'=>$s['cid'],
        'channel_id'=>$s['cid']===6?'-1001845835645':'-1002262666616','platform'=>'telegram',
        'version_id'=>$version,'start_payload'=>'test-'.$tv,'state'=>'sent','busy'=>'0','config_version'=>2,
        'source_id'=>1,'source_key'=>'test','source_active'=>1,'channel_active'=>1,'receipt_json'=>'{}',
        'snapshot_json'=>jsonJournal(['text'=>'Hotel '.$tv,'post_url'=>$s['url']])];
    $records[$tv]=[$r];
    $groups[$s['group']][$tv]=tg279Hash([$s['url'],$pub,$version,2,'test',1,$r['snapshot_json'],'{}',hash('sha256',$r['start_payload'])]);
    if(isset($s['hold']))$expected[$tv]='roster_'.$s['hold'];
    elseif(!empty($s['previous_price'])){
        $receipts[$tv]=['state'=>'verified','platform'=>'telegram','hotel'=>$tv,'url'=>$s['url'],'version'=>1,
            'at'=>time()*1000,'next_hash'=>$s['text'],'new_version'=>$version];
        storeJournal('promoted-hotel-price-revisions-v1/'.$pub.'.json',jsonJournal($receipts[$tv])."\n");
    }
}
$preview=srcJournal('telegram-price-preview.php');
foreach($groups as $g=>$pins){
    ksort($pins,SORT_NUMERIC);$bytes='';
    foreach($pins as $tv=>$pin)$bytes.=$tv."\t".$pin."\n";
    $preview=preg_replace("/'".$g."'=>'[a-f0-9]{64}'/","'".$g."'=>'".hash('sha256',$bytes)."'",$preview,-1,$n);
    expectJournal($n===1,'fixture pin');
}
storeJournal('telegram-price-preview.php',$preview);
require $dir.'/telegram-delivery-journal.php';
$terminal=['schema'=>1,'pending'=>null,'nightly_cycle'=>['state'=>'completed','finished_at'=>gmdate('c')],
    'telegram_pending'=>[],'telegram_confirmed'=>[],'holds'=>[],'completed'=>[]];
$path=$dir.'/monitor-price-after-collection-v1.jsonl';
file_put_contents($path,jsonJournal($terminal)."\n");
$fp=fopen($path,'r+b');
$other=fopen($path,'rb');
$call=static fn($f,$s,$r)=>TelegramDeliveryJournal::bootstrap($f,$s,$r);
rejectJournal(fn()=>$call($other,$terminal,$records),'read-only handle');
rejectJournal(fn()=>$call($fp,$terminal,$records),'missing exclusive lock');
expectJournal(flock($fp,LOCK_SH|LOCK_NB),'fixture shared lock');
rejectJournal(fn()=>$call($fp,$terminal,$records),'shared lock');
expectJournal(flock($fp,LOCK_EX|LOCK_NB),'fixture exclusive lock');
$foreign=fopen($path,'r+b');
rejectJournal(fn()=>$call($foreign,$terminal,$records),'different exclusive owner');
fclose($foreign);
rejectJournal(fn()=>$call($fp,$terminal+['changed'=>true],$records),'state mismatch');
fseek($fp,5);
$sha=hash_file('sha256',$path);
$ads=$call($fp,$terminal,$records);
expectJournal(count($ads['baseline'])===756 && $ads['previous']===$receipts && count($receipts)===23
    && $ads['held']===$expected && count($expected)===14,'bootstrap');
expectJournal(hash_file('sha256',$path)===$sha && ftell($fp)===5 && !flock($other,LOCK_SH|LOCK_NB),'read only');
$state=$terminal+['telegram_ads'=>$ads+['confirmed'=>[],'pending'=>[],'waiting'=>[]]];
$run=static function($s,$rows)use($fp,$call,$path,$other){
    $line=jsonJournal($s)."\n";
    fseek($fp,0,SEEK_END);
    fwrite($fp,$line);fflush($fp);
    $pos=ftell($fp);
    try{return $call($fp,$s,$rows);}
    finally{expectJournal(ftell($fp)===$pos && filesize($path)===$pos && !flock($other,LOCK_SH|LOCK_NB),'retained lock');}
};
expectJournal($run($state,$records)===$ads,'stable');
$bad=$state;$bad['telegram_ads']['baseline'][143]=str_repeat('a',64);
rejectJournal(fn()=>$run($bad,$records),'changed baseline');
$bad=$records;$bad[143][0]['version_id']++;
rejectJournal(fn()=>$run($terminal,$bad),'cannot pin foreign work');
expectJournal($run($state,$bad)['held'][143]==='registry_changed','foreign edit');
$bad=$records;$bad[143][0]['busy']=1;
expectJournal($run($state,$bad)['held'][143]==='registry_unavailable','busy');
$bad=$state;$bad['holds'][143]=['max'=>'refused'];$bad['telegram_pending'][229]=['state'=>'unknown'];
$bad['telegram_ads']['pending'][164]=['state'=>'started'];$bad['telegram_ads']['held'][234]='manual_hold';
$holds=$run($bad,$records)['held'];
expectJournal($holds[143]==='native_holds' && $holds[229]==='native_telegram_pending'
    && $holds[164]==='ads_pending' && $holds[234]==='manual_hold','independent holds');
$delayed=$bad;
$delayed['telegram_ads']=array_replace($bad['telegram_ads'],$run($bad,$records));
expectJournal($run($delayed,$records)['held']===$holds,'native blocks must still apply');
unset($delayed['holds'][143],$delayed['telegram_pending'][229]);
$released=$run($delayed,$records);
expectJournal(!isset($released['held'][143]) && !isset($released['held'][229])
    && $released['held'][234]==='manual_hold' && $released['held'][164]==='ads_pending','rechecked after closure');
$key=array_key_first($receipts);
$heldCopy=$state;
$heldCopy['holds'][$key]=['reason'=>'unconfirmed_provider_attempt_unchanged'];
$heldCopy['holds'][143]=$heldCopy['holds'][$key];
$heldCopy['telegram_confirmed'][$key]=['state'=>'verified','url'=>'https://t.me/any_toour/1234'];
$heldCopy['telegram_ads']=$run($heldCopy,$records);
expectJournal($heldCopy['telegram_ads']['held'][$key]==='native_holds','default hold');
$inspect=static function($s)use($fp,$path,$records){
    fseek($fp,0,SEEK_END);fwrite($fp,jsonJournal($s)."\n");fflush($fp);
    return TelegramDeliveryJournal::bootstrap($fp,$s,$records,true);
};
$checked=$inspect($heldCopy);
expectJournal(!isset($checked['held'][$key]) && $checked['held'][143]==='native_holds'
    && $checked['previous'][$key]===$receipts[$key],'independent copy journal');
foreach(['telegram_pending','telegram_verify'] as $f){
    $x=$heldCopy;$x[$f][$key]=['state'=>'unknown'];
    expectJournal($inspect($x)['held'][$key]==='native_'.$f,'unresolved Telegram');
}
$x=$heldCopy;$x['holds'][$key]['reason']='unknown';
expectJournal($inspect($x)['held'][$key]==='native_holds','unknown origin');
$x=$heldCopy;$x['telegram_ads']['previous'][$key]['at']--;
expectJournal($inspect($x)['held'][$key]==='ads_prior_changed','unrecognized copy journal');
$waiting=$terminal;$waiting['telegram_verify'][$key]=['state'=>'unknown'];
$waiting['telegram_ads']=$run($waiting,$records);
expectJournal($waiting['telegram_ads']['held'][$key]==='native_telegram_verify','initial wait');
unset($waiting['telegram_verify']);
expectJournal($run($waiting,$records)===$ads,'delayed legacy evidence requires fresh validation');
$busy=$records;$busy[$key][0]['busy']=1;
$retry=$state;$retry['telegram_ads']=$run($state,$busy);
expectJournal($retry['telegram_ads']['previous'][$key]===$receipts[$key]
    && $run($retry,$records)===$ads,'keep prior across temporary claim');
$retry['telegram_ads']['previous'][$key]['at']--;
expectJournal($run($retry,$records)['held'][$key]==='ads_prior_changed','changed proof after pause');
$bad['telegram_ads']['pending'][234]=['state'=>'started'];
expectJournal($run($bad,$records)['held'][234]==='manual_hold','verification cannot release another hold');
$bad=$state;$bad['telegram_ads']['previous'][143]=null;
expectJournal(isset($run($bad,$records)['held'][143]),'malformed prior');
$next=$state;$after=$records;
foreach([143,229] as $tv){
    $s=$scope[$tv];$r=$after[$tv][0];
    $old=$r['version_id'];$pub=$r['publication_id'];$ver=$old+1;
    $at=time()*1000;
    $block="💰 sample";
    $text='Hotel '.$tv."\n\n".$block;
    $record=hash('sha256','record-'.$tv);
    $when=gmdate('Y-m-d\TH:i:s\Z',time()-300);
    $metadata=['observation_kind'=>'authorized_admin_content_edit','monitor_price_basis'=>'scheduled_monitor_result',
        'monitor_price_record_id'=>$record,'monitor_price_observed_at_relative'=>$when,
        'source_event_id'=>$s['cid']===10?tg279Event($tv,$record,$s['mid']):'promoted-price:'.$pub.':'.$at];
    $r['version_id']=$ver;$r['snapshot_json']=jsonJournal(['text'=>$text,'metadata'=>$metadata,'post_url'=>$s['url']]);
    $after[$tv][0]=$r;
    $next['telegram_ads']['confirmed'][$tv]=['tv'=>$tv,'mid'=>$s['mid'],'plan_hash'=>hash('sha256','test'),
        'source_hash'=>tg279Source($s,$r,'fixture'),'publication_id'=>$pub,'record_id'=>$record,
        'observed_at'=>$when,'terms_sha256'=>hash('sha256',$block)]+($s['cid']===10?
        ['state'=>'confirmed','version_id'=>$ver]:
        ['state'=>'verified','version'=>$old,'new_version'=>$ver,'at'=>$at,'platform'=>'telegram','url'=>$s['url'],
            'next_hash'=>hash('sha256',$text),'binding_sha256'=>hash('sha256','bind')]);
}
$new=$run($next,$after);
expectJournal($new['held']===$expected && $new['baseline']===$ads['baseline']
    && count($new['previous'])===25 && !array_diff_key($next['telegram_ads']['confirmed'],$new['previous']),'two receipts');
foreach([[143,'state','started'],[143,'mid',1],[143,'terms_sha256',null],[229,'publication_id',1],
    [229,'new_version',250],[229,'next_hash',str_repeat('0',64)]] as [$tv,$field,$value]){
    $bad=$next;$bad['telegram_ads']['confirmed'][$tv][$field]=$value;
    $got=$run($bad,$after);
    expectJournal(isset($got['held'][$tv]) && !isset($got['previous'][$tv]),'unverified receipt');
}
$again=$next;$again['telegram_ads']['previous']=$new['previous'];$later=$after;
foreach([143,229] as $tv){
    $r=$again['telegram_ads']['confirmed'][$tv];$s=$scope[$tv];
    $old=$later[$tv][0]['version_id']++;
    $r['observed_at']=gmdate('Y-m-d\TH:i:s\Z',time()-100);
    $r['record_id']=hash('sha256','next-'.$tv);
    $snap=json_decode($later[$tv][0]['snapshot_json'],true,16,JSON_THROW_ON_ERROR);
    $snap['metadata']['monitor_price_record_id']=$r['record_id'];
    $snap['metadata']['monitor_price_observed_at_relative']=$r['observed_at'];
    if($tv===143){
        $r['version_id']=$old+1;
        $snap['metadata']['source_event_id']=tg279Event($tv,$r['record_id'],$s['mid']);
    }else{
        $r['version']=$old;$r['new_version']=$old+1;++$r['at'];
        $snap['metadata']['source_event_id']='promoted-price:'.$r['publication_id'].':'.$r['at'];
    }
    $later[$tv][0]['snapshot_json']=jsonJournal($snap);
    $r['source_hash']=tg279Source($s,$later[$tv][0],'fixture');
    $again['telegram_ads']['confirmed'][$tv]=$r;
}
$ok=$run($again,$later);
expectJournal($ok['held']===$expected && $ok['baseline']===$ads['baseline']
    && $ok['previous'][143]===$again['telegram_ads']['confirmed'][143]
    && $ok['previous'][229]===$again['telegram_ads']['confirmed'][229],'second confirmed update');
$bad=$again;$bad['telegram_ads']['previous'][143]['mid']++;
$bad['telegram_ads']['previous'][229]['new_version']--;
$got=$run($bad,$later);
expectJournal(isset($got['held'][143],$got['held'][229]),'foreign predecessor');
$bad=$next;$bad['telegram_ads']['pending'][143]=['operation'=>'uncertain'];
expectJournal($run($bad,$after)['held'][143]==='ads_pending','pending over confirmation');
$bad=$next;$bad['telegram_ads']['previous']=$new['previous'];unset($bad['telegram_ads']['confirmed'][143]);
expectJournal(isset($run($bad,$after)['held'][143]),'lost receipt');
$tv=array_key_first($receipts);$pub=$scope[$tv]['publication'];
storeJournal('promoted-hotel-price-revisions-v1/'.$pub.'.json',jsonJournal(['state'=>'started']));
expectJournal($run($state,$records)['held'][$tv]==='prior_unknown','later unknown');
fclose($other);fclose($fp);
echo "Telegram delivery journal: $checks checks, 756 isolated fixtures, 23 legacy receipts, 2 confirmed edits\n";
