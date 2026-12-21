<?php
declare(strict_types=1);
// Only a disposable feed tree, a real locked journal and synthetic bytes. No HTTP, DB or sender.
require_once __DIR__.'/monitor-price-hook-contract.php';
// Exercise the real prior-cycle path with a private timer fixture instead of the server path.
$source=file_get_contents(__DIR__.'/monitor-price-expiry.php');
require_once __DIR__.'/monitor-price-expiry-transaction.php';
require_once __DIR__.'/monitor-price-expiry-plan.php';
$source=str_replace("'/var/www/anytoour/data/hotel-price-monitor'","getcwd().'/timer'",$source,$replaced);
if($replaced!==1)throw new RuntimeException('fixture path');
eval(substr($source,strpos($source,'function delivery_expiry_rows(')));
function hook_runtime():string{return 'fixture';}
function hook_read(string $path,int $limit):string{return file_get_contents($path,false,null,0,$limit);}


const TX_MAX='hotel-posts-max.xml', TX_ALL='hotel-posts-all.xml', TX_TG='hotel-posts-telegram.xml';
function tx_check(bool $ok,string $why):void {
    global $case;
    if(!$ok)throw new LogicException($case.' '.$why);
}
function hook_need(bool $ok,string $why):void {if(!$ok)throw new RuntimeException($why);}
function tx_stop(string $point):void {
    global $fault;
    if($fault===$point){$fault=null;throw new RuntimeException('fixture_'.$point);}
}
function tx_journal($lock,array $state):void {
    $line=json_encode($state,JSON_THROW_ON_ERROR)."\n";
    tx_check(fseek($lock,0,SEEK_END)===0&&fwrite($lock,$line)===strlen($line)&&fflush($lock)
        &&(!function_exists('fsync')||fsync($lock)),'durable append');
}
function hook_append($lock,array $state):void {
    global $journal,$base,$checks,$before,$after,$case;
    tx_check($lock===$journal,'journal handle');
    $rest=$state;
    unset($rest['xml_expiry'],$rest['xml_pending']);
    if(str_starts_with($case,'second_')&&isset($state['xml_expiry'])){
        tx_check($rest['nightly_cycle']['state']==='budget_exhausted'&&isset($rest['nightly_cycle']['finished_at']),
            'prior unfinished');
        $rest['nightly_cycle']['state']='started';
        unset($rest['nightly_cycle']['finished_at']);
    }
    tx_check($rest===$base,'unrelated state changed');
    $intent=isset($state['xml_pending']);
    if($intent){
        tx_check(($state['xml_pending']['kind']??null)==='max_expiry'&&tx_read()===$before,'intent must precede replacement');
    }else{
        $expected=($state['xml_expiry']['outcome']??null)==='confirmed'?$after:$before;
        tx_check(tx_read()===$expected,'wrong final feed');
        foreach($expected as $name=>$raw)tx_check(($checks[$name]??null)===hash('sha256',$raw),'missing public readback '.$name);
        tx_stop('final_append');
    }
    tx_journal($lock,$state);
    if($intent){$checks=[];tx_stop('intent');}
}
function hook_verify_public_feed(string $url,string $hash,?int $deadline):void {
    global $checks,$after,$baseUrl;
    $name=basename($url);
    tx_check(isset($after[$name])&&$url===$baseUrl.$name&&$deadline!==null,'unexpected readback');
    $files=tx_read();
    tx_check(hash('sha256',$files[$name])===$hash,'readback hash');
    if($files===$after)tx_stop('post_install');
    if($name===TX_ALL)tx_stop('unavailable');
    $checks[$name]=$hash;
}
function tx_read():array {
    global $before;
    $files=[];
    foreach($before as $name=>$_)$files[$name]=file_get_contents('feed/'.$name);
    return $files;
}
function tx_inodes():array {
    clearstatcache();
    $ids=[];
    foreach(array_keys(tx_read()) as $name)$ids[$name]=fileinode('feed/'.$name);
    return $ids;
}
function tx_reopen():array {
    global $path,$journal,$checks,$out;
    if(is_resource($journal))fclose($journal);
    $journal=fopen($path,'r+b');
    tx_check(flock($journal,LOCK_EX|LOCK_NB),'exclusive journal lock');
    $raw=stream_get_contents($journal);
    tx_check($raw!==''&&str_ends_with($raw,"\n"),'journal framing');
    $lines=explode("\n",rtrim($raw,"\n"));
    $checks=$out=[];
    return json_decode(end($lines),true,64,JSON_THROW_ON_ERROR);
}
function tx_failure(Closure $attempt,?string $point=null,?string $reason=null):void {
    global $fault;
    $fault=$point;
    try{$attempt();}catch(RuntimeException $e){
        tx_check($fault===null&&$e->getMessage()===($reason??'fixture_'.$point),'unexpected failure '.$e->getMessage());
        return;
    }
    throw new LogicException('unexpected transaction success');
}
function tx_cleanup(string $dir):void {
    foreach(new FilesystemIterator($dir) as $entry){
        if(!$entry->isLink()&&$entry->isDir())tx_cleanup($entry->getPathname());
        else tx_check(unlink($entry->getPathname()),'unlink test fixture');
    }
    tx_check(rmdir($dir),'remove fixture directory');
}

$baseUrl='https://app.anytoour.ru/feed/';
$before=[TX_TG=>'telegram-original',TX_MAX=>'max-original',TX_ALL=>'combined-original'];
$after=[TX_TG=>$before[TX_TG],TX_MAX=>'max-clean',TX_ALL=>'combined-clean'];
$base=['pending'=>null,'completed'=>[],'xml_confirmed'=>[7=>['record_id'=>'keep']],'telegram_pending'=>[8=>['mark'=>'keep']]];
$receipt=hash('sha256','test-expiry-receipt');
$origin=getcwd();
$cases=['slow_preflight','short_authority','second_before','second_mixed','second_after','success','intent','first_rename','post_install','final_append','reverse_split','permit_denied',
    'readback_before','readback_after','readback_restored','foreign_max','foreign_all','foreign_telegram',
    'lost_backup','bad_backup','no_intent','other_intent','tampered_intent','symlink_backup',
    'busy_editor','busy_batch','altered_telegram','unpaired','stale_input','permit_expired','wrong_lock','linked_feed'];
foreach($cases as $case){
    $tmp=realpath(sys_get_temp_dir());
    tx_check(is_string($tmp)&&is_dir($tmp),'test directory');
    $root=$tmp.'/price-expiry-'.bin2hex(random_bytes(16));
    tx_check(mkdir($root,0700)&&realpath($root)===$root,'private test root');
    $journal=$fault=null;
    try{
        tx_check(chdir($root)&&mkdir('feed',0700)&&mkdir('private',0700),'isolated fixture');
        foreach($before as $name=>$raw)tx_check(file_put_contents('feed/'.$name,$raw)===strlen($raw)
            &&chmod('feed/'.$name,0644),'write fixture');
        $initial=tx_inodes();
        $path=$root.'/private/receipt.jsonl';
        $journal=fopen($path,'x+b');
        tx_check(flock($journal,LOCK_EX|LOCK_NB),'first lock');
        if(str_starts_with($case,'second_')){
            $now=time();
            $firstAt=gmdate('c',$now-3700);
            $secondAt=gmdate('c',$now-100);
            $firstId=monitor_hook_native_cycle_id($firstAt);
            $secondId=monitor_hook_native_cycle_id($secondAt);
            $first=['collection_started_at'=>$firstAt,'collector_run_id'=>$firstId,'receipt_sha256'=>$receipt,'deadline'=>$now-1800];
            $new=['collection_started_at'=>$secondAt,'collector_run_id'=>$secondId,'receipt_sha256'=>hash('sha256','next'),'deadline'=>$now+1500];
            $base['nightly_cycle']=monitor_hook_nightly_gate([],$now-3600,$firstAt,$firstId,[],$first)['cycle'];
            $runs=['run:'.$firstId=>true];
            tx_check(mkdir('timer',0700)&&touch('timer/timer.lock')&&file_put_contents('timer/last-collection.json','next')===4,'timer');
        }else unset($base['nightly_cycle']);
        $state=$base;
        if($case==='other_intent')$state['xml_pending']=['operation'=>'unrelated','marks'=>[]];
        if($case==='busy_editor')$state['pending']=['operation'=>'editor'];
        if($case==='busy_batch')$state['feed_batch']=['pairs'=>[1]];
        tx_journal($journal,$state);
        // Simulate arriving at the last public read with only 29 seconds
        // of the XML half-window remaining. The shared writer is still valid.
        $until=time()+($case==='slow_preflight'?29:300);
        $checks=$out=[];
        $target=$after;
        if($case==='altered_telegram')$target[TX_TG]='foreign';
        if($case==='unpaired')$target[TX_ALL]=$before[TX_ALL];
        $permit=static function()use($until,$before,$after,$case):int{
            if($case==='permit_expired')return time()-1;
            if($case==='short_authority')return time()+20;
            if($case==='slow_preflight')throw new LogicException('no permit request after local cutoff');
            $files=tx_read();
            if($files[TX_MAX]===$after[TX_MAX]&&$files[TX_ALL]===$before[TX_ALL])tx_stop('first_rename');
            tx_stop('deny');
            return $until;
        };
        $commit=static function()use(&$state,&$journal,&$out,$permit,$before,$target,$receipt,$until):void{
            delivery_expiry_commit($before,$target,$state,$journal,$out,$receipt,1,$permit,$until);
        };
        $recover=static function()use(&$state,&$journal,&$out,$permit,$until):void{
            delivery_expiry_recover($state,$journal,$out,$permit,$until);
        };
        if(in_array($case,['no_intent','other_intent'],true)){
            $start=$state;
            $recover();
            if($case==='other_intent')tx_failure($commit,null,'expiry_context');
            tx_check($start===$state&&tx_read()===$before&&tx_inodes()===$initial&&!$checks&&count(file($path))===1,'unrelated recovery');
            continue;
        }
        $blocked=match($case){
            'busy_editor','busy_batch'=>'expiry_context',
            'altered_telegram','unpaired'=>'expiry_targets',
            'permit_expired','short_authority'=>'xml_permit_expired',
            'slow_preflight'=>'expiry_cutoff',
            'wrong_lock'=>'expiry_lock_changed',
            'linked_feed'=>'expiry_file_identity',
            'stale_input'=>'expiry_preimage',
            default=>null,
        };
        if($blocked!==null){
            if($case==='wrong_lock')tx_check(rename($path,$path.'.old')&&copy($path.'.old',$path),'different journal');
            if($case==='linked_feed')tx_check(link('feed/'.TX_MAX,'other.xml'),'second feed link');
            if($case==='stale_input')tx_check(file_put_contents('feed/'.TX_ALL,'foreign')===7,'stale source');
            $old=$state;$bytes=tx_read();
            tx_failure($commit,null,$blocked);
            tx_check($bytes===tx_read()&&tx_inodes()===$initial&&$state===$old&&count(file($path))===1,'wrote despite blocker');
            if($case==='slow_preflight'){
                tx_check(count($checks)===3&&glob('private/max-xml-expiry-*')===[],'cutoff left a partial stage');
            }
            continue;
        }
        $outcome='confirmed';
        if($case==='success')$commit();
        else{
            $stop=match($case){
                'second_before','intent','reverse_split','readback_before'=>'intent',
                'second_after','post_install','readback_after'=>'post_install',
                'final_append'=>'final_append',
                default=>'first_rename',
            };
            tx_failure($commit,$stop);
            $state=tx_reopen(); // Deliberately discard all in-memory state before every recovery.
            tx_check(($state['xml_pending']['kind']??null)==='max_expiry'&&count(file($path))===2,'missing intent');
            $expected=match($stop){
                'intent'=>$before,'first_rename'=>array_replace($before,[TX_MAX=>$after[TX_MAX]]),default=>$after,
            };
            tx_check(tx_read()===$expected,'interrupted pair');
            $outcome=match($stop){'intent'=>'unchanged','first_rename'=>'restored',default=>'confirmed'};
            if($case==='tampered_intent'){
                $saved=$state;
                $state['xml_pending']['targets']++;
                tx_failure($recover,null,'expiry_bad_intent');
                $state=tx_reopen();
                tx_check($saved===$state&&tx_read()===$expected&&count(file($path))===2,'altered intent accepted');
            }
            // Only MAX can be replaced first. A reverse split is not our transaction.
            if(str_starts_with($case,'foreign_')||$case==='reverse_split'||str_ends_with($case,'_backup')){
                $reason='expiry_unknown_outcome';
                if($case==='reverse_split'){
                    tx_check(file_put_contents('feed/'.TX_ALL,$after[TX_ALL])===strlen($after[TX_ALL]),'reverse split');
                }elseif(str_ends_with($case,'_backup')){
                    $backup='private/'.$state['xml_pending']['operation'].'/before-'.TX_MAX;
                    if($case==='symlink_backup'){
                        tx_check(rename($backup,'saved')&&symlink($root.'/saved',$backup),'link backup');
                        $reason='expiry_file_identity';
                    }elseif($case==='lost_backup'){
                        tx_check(unlink($backup),'remove test backup');
                        $reason='expiry_file_identity';
                    }else{
                        tx_check(file_put_contents($backup,'corrupt')===7,'corrupt backup');
                        $reason='expiry_backup_changed';
                    }
                }else{
                    $file='feed/hotel-posts-'.substr($case,8).'.xml';
                    tx_check(file_put_contents($file,'foreign')===7,'foreign fixture');
                }
                $disk=tx_read();$ids=tx_inodes();$saved=$state;
                for($attempt=0;$attempt<2;$attempt++){
                    tx_failure($recover,null,$reason);
                    $state=tx_reopen();
                    tx_check($state===$saved&&tx_read()===$disk&&tx_inodes()===$ids&&count(file($path))===2,'overwrote conflict');
                }
                continue;
            }
            if(in_array($case,['permit_denied','readback_before','readback_after'],true)){
                $saved=$state;$ids=tx_inodes();
                tx_failure($recover,$case==='permit_denied'?'deny':'unavailable');
                $state=tx_reopen();
                tx_check($state===$saved&&tx_inodes()===$ids&&tx_read()===$expected&&count(file($path))===2,'premature close');
            }
            if($case==='readback_restored'){
                $saved=$state;
                tx_failure($recover,'unavailable');
                $state=tx_reopen();
                tx_check($state===$saved&&tx_read()===$before&&count(file($path))===2,'restore needs readback');
                $outcome='unchanged';
            }
            $ids=tx_inodes();
            if(str_starts_with($case,'second_')){
                $gate=monitor_hook_nightly_gate($state,$now,$secondAt,$secondId,$runs,$new);
                tx_check($gate['blocked']&&$gate['reason']==='hook_nightly_original_attempt_unresolved','initial gate');
                tx_failure(fn()=>delivery_expiry_prior($state,$new,[],$now),null,'expiry_prior_cycle');
                tx_failure(fn()=>delivery_expiry_prior($state,$first,$runs,$now),null,'expiry_prior_cycle');
                tx_failure(fn()=>delivery_expiry_prior($state,$new,$runs,$now-3500),null,'expiry_prior_cycle');
                tx_failure(fn()=>delivery_expiry_prior($state,$new,$runs+['run:'.$secondId=>true],$now),null,'expiry_recovery_not_due');
                $resume=static function()use(&$state,&$journal,&$out,$new,$runs,$permit):void{
                    delivery_expiry_resume($state,$journal,$out,$new,$runs,'fixture',$permit);
                };
                $saved=$state;
                file_put_contents('timer/last-collection.json','changed');
                tx_failure($resume,null,'hook_native_receipt_changed');
                file_put_contents('timer/last-collection.json','next');
                $timer=fopen('timer/timer.lock','rb');
                tx_check(flock($timer,LOCK_EX|LOCK_NB),'timer busy fixture');
                tx_failure($resume,null,'expiry_timer_busy');
                fclose($timer);
                tx_check($state===$saved&&tx_read()===$expected&&count(file($path))===2,'early release');
                $resume();
                $prior=monitor_hook_attempted_collector_runs(file($path,FILE_IGNORE_NEW_LINES));
                $next=monitor_hook_nightly_gate($state,time(),$secondAt,$secondId,$prior,$new);
                tx_check($next['due']&&$prior===$runs&&$out['reconciled_xml_expiry']===$outcome,'fresh receipt');
                tx_failure($resume,null,'expiry_prior_cycle');
            }else $recover();
            $end=tx_inodes();
            foreach($ids as $name=>$ino)if($outcome!=='restored'||$name!==TX_MAX)
                tx_check($end[$name]===$ino,'rewrote known-good feed');
        }
        $final=$outcome==='confirmed'?$after:$before;
        tx_check(!isset($state['xml_pending'])&&($state['xml_expiry']['outcome']??null)===$outcome
            &&tx_read()===$final&&count(file($path))===3,'terminal result');
        $record=$state['xml_expiry'];
        tx_check($record===$out['channel_delivery']['xml']['expiry']&&$record['receipt_sha256']===$receipt
            &&$record['files']===array_map(static fn(string $s)=>hash('sha256',$s),$final)
            &&$record['targets']===1&&!file_exists('private/'.$record['operation']),'terminal evidence');
        $ids=tx_inodes();
        tx_check($ids[TX_TG]===$initial[TX_TG],'rewrote Telegram');
        foreach($ids as $name=>$id)tx_check((fileperms('feed/'.$name)&0777)===0644,'feed mode changed');
        $saved=$state;$state=tx_reopen();
        $recover();
        tx_check($saved===$state&&!$checks&&tx_inodes()===$ids&&tx_read()===$final&&count(file($path))===3,'replayed closed intent');
    }finally{
        if(is_resource($journal))fclose($journal);
        tx_check(chdir($origin)&&realpath($root)===$root,'test root changed');
        tx_cleanup($root);
    }
}
echo 'MAX expiration transaction OK cases=',count($cases),PHP_EOL;
