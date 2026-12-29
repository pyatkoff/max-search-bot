<?php
declare(strict_types=1);
require __DIR__.'/telegram-fastfill.php';
require __DIR__.'/monitor-price-hook-contract.php';
require __DIR__.'/monitor-price-ready-pass.php';
function qh(string $s):string{return hash('sha256',$s);}
function expect(bool $b,string $label):void{if(!$b)throw new RuntimeException($label);}
function suffixAt(int $t):string{return "\nЦена найдена мониторингом ".(new DateTimeImmutable('@'.$t))->setTimezone(new DateTimeZone('Europe/Moscow'))->format('d.m.Y, H:i')." МСК. Стоимость и наличие могут измениться.";}
function fx(int $cid,int $delta):array{
 $now=1798494000;$old=$now-10000;$new=$old+$delta;$pub=42;$ver=72;$tv=99;$mid=100;
 $uri='https://t.me/'.($cid===6?'anytour':'any_toour').'/'.$mid;
 $s=['cid'=>$cid,'tv'=>$tv,'mid'=>$mid,'url'=>$uri,'publication'=>$pub];
 $prior=['state'=>$cid===6?'verified':'confirmed','tv'=>$tv,'mid'=>$mid,'publication_id'=>$pub,
    $cid===6?'new_version':'version_id'=>$ver,'record_id'=>qh('old'),'terms_sha256'=>qh('old terms'.suffixAt($old)),
    'source_hash'=>qh('same verified row'),'observed_at'=>gmdate('Y-m-d\TH:i:s\Z',$old)];
 if($cid===6)$prior+=['at'=>($now-100)*1000,'platform'=>'telegram','url'=>$uri];
 $row=['now'=>$now,'generatedAt'=>gmdate('Y-m-d\TH:i:s\Z',$now),'publication_id'=>(string)$pub,'version_id'=>(string)$ver,
    'snapshot_json'=>json_encode(['raw_body'=>['edit_date'=>$now-100]],JSON_THROW_ON_ERROR),'receipt_json'=>'{}'];
 $price=['record_id'=>qh('new'),'observed_at'=>gmdate('Y-m-d\TH:i:s\Z',$new),'expires_at'=>gmdate('Y-m-d\TH:i:s\Z',$now+100),'block'=>'new terms'.suffixAt($new)];
 $receipt=['schema'=>1,'kind'=>'ready-generation-v2','generation'=>qh('current'),'source_epoch'=>$now-400,'scope_sha256'=>qh('scope'),'record_marks_sha256'=>qh('marks'),'started_at'=>gmdate('c',$now-10),'admit_until'=>$now+440,'deadline'=>$now+500];$receipt['receipt_sha256']=price_ready_pass_digest($receipt);
 $proof=['receipt'=>$receipt,'revision'=>qh('current revision'),'prior'=>tg279Hash($prior),'prior_verified_at'=>$now-100,'record'=>$price['record_id'],'terms'=>qh($price['block']),'date'=>$price['observed_at'],'expiry'=>$price['expires_at'],'url'=>$uri,'publication'=>$pub,'version'=>$ver,'row'=>tg279Hash([$row['snapshot_json'],$row['receipt_json']])];
 $row['ready_decision_order']=$proof;$current=['source_hash'=>$prior['source_hash'],'version_id'=>$ver];
 return [$s,$row,$price,$prior,$current];
}
function reseal(array &$x):void{$r=&$x[1]['ready_decision_order']['receipt'];unset($r['receipt_sha256']);$r['receipt_sha256']=price_ready_pass_digest($r);}
function bindPrior(array &$x):void{$x[1]['ready_decision_order']['prior']=tg279Hash($x[3]);}
function bindPrice(array &$x):void{$p=&$x[1]['ready_decision_order'];$p['record']=$x[2]['record_id'];$p['terms']=qh($x[2]['block']);$p['date']=$x[2]['observed_at'];$p['expiry']=$x[2]['expires_at'];}
function bindRow(array &$x):void{$x[1]['ready_decision_order']['row']=tg279Hash([$x[1]['snapshot_json'],$x[1]['receipt_json']]);}
$accepted=0;$refused=0;
foreach([6,10] as $cid)foreach([0,-1,-50] as $d){expect(tg279ReadyOrder(...fx($cid,$d)),"accepted $cid $d");++$accepted;}
foreach([6,10] as $cid){
 $x=fx($cid,-50);$r=$x[1]['ready_decision_order']['receipt'];$x[2]['expires_at']=gmdate('Y-m-d\TH:i:s\Z',$r['source_epoch']+928);bindPrice($x);
 expect(tg279ReadyOrder(...$x)&&tg279Epoch($x[2]['expires_at'])>$r['deadline'],"export clock later than generation $cid");++$accepted;
}
$neg=[
'no_proof'=>fn(&$x)=>unsetOrder($x),
'native'=>function(&$x){$x[1]['ready_decision_order']['receipt']['kind']='native';reseal($x);},
'tamper_receipt'=>fn(&$x)=>$x[1]['ready_decision_order']['receipt']['generation']=qh('other'),
'old_decision'=>function(&$x){$x[1]['ready_decision_order']['receipt']['started_at']=gmdate('c',$x[1]['now']-100);reseal($x);},
'future_decision'=>function(&$x){$x[1]['ready_decision_order']['receipt']['started_at']=gmdate('c',$x[1]['now']+1);reseal($x);},
'expired_admission'=>function(&$x){$x[1]['ready_decision_order']['receipt']['admit_until']=$x[1]['now'];$x[1]['ready_decision_order']['receipt']['deadline']=$x[1]['now']+60;reseal($x);},
'old_source'=>function(&$x){$x[1]['ready_decision_order']['receipt']['source_epoch']=$x[1]['now']-901;reseal($x);},
'receipt_deadline_extension'=>function(&$x){$x[1]['ready_decision_order']['receipt']['deadline']++;$x[1]['ready_decision_order']['receipt']['admit_until']++;reseal($x);},
'wrong_prior_clock'=>fn(&$x)=>$x[1]['ready_decision_order']['prior_verified_at']++,
'wrong_prior'=>fn(&$x)=>$x[1]['ready_decision_order']['prior']=qh('other'),
'unknown_prior'=>function(&$x){$x[3]['state']='unknown';bindPrior($x);},
'wrong_route'=>fn(&$x)=>$x[1]['ready_decision_order']['url']='https://t.me/anytour/1',
'wrong_publication'=>fn(&$x)=>$x[1]['ready_decision_order']['publication']=43,
'wrong_version'=>fn(&$x)=>$x[1]['ready_decision_order']['version']=73,
'wrong_row'=>fn(&$x)=>$x[1]['snapshot_json']='{}',
'wrong_source_hash'=>fn(&$x)=>$x[4]['source_hash']=qh('changed'),
'wrong_current_version'=>fn(&$x)=>$x[4]['version_id']=73,
'wrong_record'=>fn(&$x)=>$x[1]['ready_decision_order']['record']=qh('different'),
'wrong_terms'=>fn(&$x)=>$x[1]['ready_decision_order']['terms']=qh('different'),
'same_record'=>function(&$x){$x[2]['record_id']=$x[3]['record_id'];bindPrice($x);},
'same_visible_terms'=>function(&$x){$x[2]['block']='old terms'.suffixAt(tg279Epoch($x[2]['observed_at']));bindPrice($x);},
'wrong_observed'=>fn(&$x)=>$x[1]['ready_decision_order']['date']=gmdate('Y-m-d\TH:i:s\Z',1),
'wrong_expiry'=>fn(&$x)=>$x[1]['ready_decision_order']['expiry']=gmdate('Y-m-d\TH:i:s\Z',1),
'expiring'=>function(&$x){$x[2]['expires_at']=gmdate('Y-m-d\TH:i:s\Z',$x[1]['now']+64);bindPrice($x);},
'renewed_expiry'=>function(&$x){$x[2]['expires_at']=gmdate('Y-m-d\TH:i:s\Z',$x[1]['now']+901);bindPrice($x);},
'expired_export'=>function(&$x){$x[1]['generatedAt']=gmdate('Y-m-d\TH:i:s\Z',$x[1]['now']-121);},
'future_export'=>function(&$x){$x[1]['generatedAt']=gmdate('Y-m-d\TH:i:s\Z',$x[1]['now']+61);},
'expired_observation'=>function(&$x){$x[2]['observed_at']=gmdate('Y-m-d\TH:i:s\Z',$x[1]['now']-129600);$x[2]['block']='new terms'.suffixAt(tg279Epoch($x[2]['observed_at']));bindPrice($x);},
'bad_revision'=>fn(&$x)=>$x[1]['ready_decision_order']['revision']='fake',
'newer_ordinary_path'=>function(&$x){$x[2]['observed_at']=gmdate('Y-m-d\TH:i:s\Z',tg279Epoch($x[3]['observed_at'])+1);$x[2]['block']='new terms'.suffixAt(tg279Epoch($x[2]['observed_at']));bindPrice($x);},
'cid10_missing_exact_edit'=>function(&$x){$x[1]['snapshot_json']='{}';bindRow($x);},
'legacy_no_terms'=>function(&$x){unset($x[3]['terms_sha256']);bindPrior($x);}
];
function unsetOrder(array &$x):void{unset($x[1]['ready_decision_order']);}
foreach($neg as $label=>$mutate)foreach([6,10]as $cid){if($label==='cid10_missing_exact_edit'&&$cid===6)continue;$x=fx($cid,-50);$mutate($x);expect(!tg279ReadyOrder(...$x),"$label $cid");++$refused;}
// Original primary receipt must be the exact current READY cycle, never an old/native pass.
$x=fx(6,-50);$r=$x[1]['ready_decision_order']['receipt'];$now=$x[1]['now'];$bundle=qh('bundle');$state=price_ready_pass_begin(['schema'=>1],$r,$bundle,$now-9);
$state['telegram_confirmed'][99]=['at'=>gmdate('c',$now-100),'record_id'=>qh('old'),'price'=>10000,'observed_at'=>$x[3]['observed_at']];
$price=['tourvisor_hotel_id'=>99,'record_id'=>qh('new'),'price'=>11000,'observed_at'=>$x[2]['observed_at']];
expect(price_ready_reselected($state,$r,$price,$bundle,$now),'primary older current');++$accepted;
$price['observed_at']=$x[3]['observed_at'];expect(price_ready_reselected($state,$r,$price,$bundle,$now),'primary equal current');++$accepted;
foreach(['telegram_pending','telegram_verify','telegram_withdrawal'] as $k){$copy=$state;$copy[$k][99]=true;expect(!price_ready_reselected($copy,$r,$price,$bundle,$now),"primary $k");++$refused;}
$copy=$state;$copy['telegram_confirmed'][99]['at']=$r['started_at'];expect(!price_ready_reselected($copy,$r,$price,$bundle,$now),'primary older decision');++$refused;
expect(!price_ready_reselected($state,$r,$price,qh('wrong bundle'),$now),'primary wrong bundle');++$refused;
echo "READY_DECISION_ORDER_INTEGRATED_HELPERS accepted=$accepted refused=$refused writes=0 provider_calls=0\n";
