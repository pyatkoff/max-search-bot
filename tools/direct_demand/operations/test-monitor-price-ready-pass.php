<?php
declare(strict_types=1);
require __DIR__.'/monitor-price-hook-contract.php';
require __DIR__.'/monitor-price-ready-pass.php';
function ready_reject(Closure $f):void{
    try{$f();}catch(RuntimeException){return;}
    throw new RuntimeException('unexpected_acceptance');
}
$hotel=json_decode(file_get_contents(__DIR__.'/monitor-price-six-20261111-handoff.json'),true)['hotels'][0];
$tv=(int)$hotel['tourvisorHotelId'];$snapshot=$hotel['source'];$now=strtotime($snapshot['generatedAt']);
$minimum=monitor_price_observation($snapshot,$tv,$now);
$ids=[$tv,18392001,18392002];
$rows=[$tv=>['snapshot'=>$snapshot,'minimum'=>$minimum],18392001=>null,18392002=>['deferred'=>'no_fresh_observation']];
$generation=str_repeat('a',64);
$pinned=['generation'=>$generation,'source_epoch'=>$now-30,'entries'=>$rows];
$calls=0;
$read=static function(array $scope,int $clock)use(&$calls,$ids,$now,$pinned):array{
    $calls++;$sorted=$ids;sort($sorted,SORT_NUMERIC);
    monitor_price_require($scope===$sorted&&$clock===$now,'scope_changed');
    return $pinned;
};
$result=price_ready_pass_prepare($ids,$now,$now+3600,$read);
$r=$result['receipt'];
monitor_price_require($calls===1&&$result['offers']===1&&$result['unread']===1
    &&$result['entries']===$rows&&$r['kind']==='ready-generation-v2'
    &&$r['deadline']===$now+870&&$r['admit_until']===$now+810
    &&!isset($r['collector_run_id'],$r['native_receipt_sha256'],$r['collection_started_at'])
    &&str_starts_with(price_ready_pass_slot($r),'ready-v2:'),'ready_path_not_independent');
$bad=$r;$bad['generation']=str_repeat('b',64);ready_reject(fn()=>price_ready_pass_slot($bad));
foreach(['generation','source_epoch','entries'] as $field){
    $bad=$pinned;
    $bad[$field]=match($field){'generation'=>'native-top500:bad','source_epoch'=>$now-901,'entries'=>array_slice($rows,1,null,true)};
    ready_reject(fn()=>price_ready_pass_prepare($ids,$now,$now+3600,fn()=> $bad));
}
$bad=$pinned;$bad['entries'][$tv]['minimum']['price']++;ready_reject(fn()=>price_ready_pass_prepare($ids,$now,$now+3600,fn()=> $bad));
ready_reject(fn()=>price_ready_pass_prepare([$tv,$tv],$now,$now+3600,$read));
ready_reject(fn()=>price_ready_pass_prepare($ids,$now,$now+60,$read));
$bad=$pinned;$bad['entries'][$tv]=null;ready_reject(fn()=>price_ready_pass_prepare($ids,$now,$now+3600,fn()=> $bad));
// The owner may revoke the independent lane without touching native authority.
$main=['object'=>['sha'=>str_repeat('b',40)]];
$policy=['state'=>'active','scope'=>'existing-telegram-only-and-read-only-feeds',
    'roster_sha256'=>price_ready_pass_scope($ids),'routes_sha256'=>str_repeat('e',64),
    'max_post_writes'=>0,'expires_at'=>gmdate('Y-m-d\TH:i:s\Z',$now+1000)];
$line='PRICE_READY_POLICY '.json_encode($policy,JSON_THROW_ON_ERROR);
$handoff=['user'=>['login'=>'pyatkoff','id'=>226193297],'body'=>$line];
$binding=['workflow_sha'=>$main['object']['sha'],'policy_sha256'=>hash('sha256',$line),
    'roster_sha256'=>$policy['roster_sha256'],'routes_sha256'=>$policy['routes_sha256']];
monitor_price_require(price_ready_pass_permit($handoff,$main,$binding,$now)===$now+1000,'owner_policy');
foreach(['state'=>'revoked','scope'=>'native-top500-price','max_post_writes'=>1,'routes_sha256'=>str_repeat('c',64),'expires_at'=>gmdate('Y-m-d\TH:i:s\Z',$now)] as $key=>$value){
    $change=$policy;$change[$key]=$value;$bad=$handoff;$bad['body']='PRICE_READY_POLICY '.json_encode($change,JSON_THROW_ON_ERROR);
    $bind=$binding;$bind['policy_sha256']=hash('sha256',$bad['body']);
    ready_reject(fn()=>price_ready_pass_permit($bad,$main,$bind,$now));
}
$bad=$handoff;$bad['body']='PRICE_NATIVE_POLICY '.json_encode($policy,JSON_THROW_ON_ERROR);
ready_reject(fn()=>price_ready_pass_permit($bad,$main,$binding,$now));
$bad=$handoff;$bad['body'].="\n".$line;ready_reject(fn()=>price_ready_pass_permit($bad,$main,$binding,$now));
// Native scope proof allows only a verified unchanged publisher release at an actual new ref.
$scopeFiles=['.github/workflows/price-ready-independent.yml'=>str_repeat('4',64),'scripts/deploy/native_ready_writer.py'=>str_repeat('2',64),'scripts/deploy/price_publication.sh'=>str_repeat('5',64),'scripts/deploy/price_publisher_relay.py'=>str_repeat('6',64),'scripts/deploy/price_ready_relay.py'=>str_repeat('3',64)];
$scopeDigest=price_ready_pass_digest($scopeFiles);
$scopedBinding=$binding+['source_scope_sha256'=>$scopeDigest,'installed_bundle'=>str_repeat('1',64),'installed_writer'=>str_repeat('2',64),'installed_relay'=>str_repeat('3',64)];
$actualHead=str_repeat('c',40);
$scopedMain=['object'=>['sha'=>$actualHead],'price_scope'=>['kind'=>'ready-native-scoped-v1','head'=>$actualHead,'scope_sha256'=>$scopeDigest,'bundle'=>str_repeat('1',64),'files'=>$scopeFiles]];
monitor_price_require(price_ready_pass_permit($handoff,$scopedMain,$scopedBinding,$now)===$now+1000,'unrelated_main_change_with_same_scope');
ready_reject(fn()=>price_ready_pass_permit($handoff,$scopedMain,$binding,$now));
foreach(['head','scope_sha256','bundle'] as $field){$bad=$scopedMain;$bad['price_scope'][$field]=str_repeat('f',64);ready_reject(fn()=>price_ready_pass_permit($handoff,$bad,$scopedBinding,$now));}
$bad=$scopedMain;$bad['price_scope']['files']['scripts/deploy/native_ready_writer.py']=str_repeat('f',64);ready_reject(fn()=>price_ready_pass_permit($handoff,$bad,$scopedBinding,$now));
$bad=$scopedMain;unset($bad['price_scope']);ready_reject(fn()=>price_ready_pass_permit($handoff,$bad,$scopedBinding,$now));
$bad=$handoff;$bad['body']=str_replace('"active"','"revoked"',$line);ready_reject(fn()=>price_ready_pass_permit($bad,$scopedMain,$scopedBinding,$now));
ready_reject(fn()=>price_ready_pass_permit($handoff,$scopedMain,$scopedBinding,$now+1000));
// A READY pass retains the native state and per-address unknown receipts.
$state=['schema'=>1,'pending'=>null,'nightly_cycle'=>['state'=>'started','collector_run_id'=>'old'],
    'telegram_pending'=>[$tv=>['operation'=>'exact-old']], 'holds'=>[$tv=>['operation'=>'old-max']]];
$bundle=str_repeat('1',64);$active=price_ready_pass_begin($state,$r,$bundle,$now);
monitor_price_require(price_ready_pass_matches($active,$r,$bundle)&&$active['nightly_cycle']===$state['nightly_cycle']
    &&$active['telegram_pending']===$state['telegram_pending']&&$active['holds']===$state['holds'],'ready_pass_old_state_changed');
$done=price_ready_pass_finish($active,$r,true,$now+60);
monitor_price_require($done['ready_cycle']['state']==='partial'&&!price_ready_pass_matches($done,$r)
    &&$done['telegram_pending']===$state['telegram_pending'],'ready_pass_terminal');
ready_reject(fn()=>price_ready_pass_begin($done,$r,$bundle,$now));
$bad=$state;$bad['pending']=['operation'=>'unresolved-global'];
ready_reject(fn()=>price_ready_pass_begin($bad,$r,$bundle,$now));
echo "Independent READY authority and immutable source window: valid, expired, unread, forged, revoked and native rejected; supplier/post/feed writes=0\n";
