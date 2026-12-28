<?php
declare(strict_types=1);
require __DIR__.'/monitor-price-contract.php';
require __DIR__.'/monitor-price-vitrine-adapter-v2.php';
function yes(bool $ok):void{if(!$ok)throw new RuntimeException('assertion failed');}
$now=time();$id=106;$digest=str_repeat('a',64);
$offer=['tourvisorHotelId'=>$id,'departureId'=>1,'adults'=>2,'childrenCount'=>0,'currency'=>'RUB',
'nights'=>7,'tourId'=>'t','roomType'=>'Standard','mealId'=>7,'departureDate'=>gmdate('Y-m-d',$now+86400*5),
'price'=>117000,'recordId'=>$digest,'observationId'=>'90','source'=>'scheduled_monitor','priceKind'=>'listing_observation',
'ageSecondsAtExport'=>10,'expiresAt'=>gmdate('Y-m-d\TH:i:s\Z',$now+600),'currentPriceVerified'=>false,'fullPackagePriceVerified'=>false,'availabilityVerified'=>false,'fuelIncluded'=>null];
$snapshot=['format'=>'anytour-hotel-monitor-prices-v1','identityNamespace'=>'tourvisor','source'=>'scheduled_monitor','observationWindowHours'=>36,
'supplierRequests'=>0,'writes'=>0,'timeBasis'=>'database-relative; stored observation timezone is not asserted',
'sourceUrl'=>'https://anytoour.ru/data/hotel-monitor-prices-read-v1.php?tourvisorHotelIds%5B0%5D=106',
'scope'=>['tourvisorHotelIds'=>[$id],'departureId'=>1,'adults'=>2,'childrenCount'=>0,'currency'=>'RUB','nightsFrom'=>5,'nightsTo'=>14,
'dateFrom'=>gmdate('Y-m-d',$now+86400),'dateTo'=>gmdate('Y-m-d',$now+86400*30)],
'generatedAt'=>gmdate('Y-m-d\TH:i:s\Z',$now),'item'=>['tourvisorHotelId'=>$id,'state'=>'observed','offers'=>[$offer]]];
$rows=[106=>['offer','90',$digest,'117000.00',json_encode($snapshot,JSON_THROW_ON_ERROR)],
109=>['unread',null,null,null,null],114=>['no_fresh_observation',null,null,null,null]];
$a=price_vitrine_delivery_entries([106,109,114],$rows,$now);
yes($a[106]['minimum']['record_id']===$digest&&$a[106]['minimum']['price']===117000);
yes($a[109]===null);
yes($a[114]===['deferred'=>'no_fresh_observation']);
$a=price_vitrine_delivery_entries([106,109,114],$rows,$now+601);
yes($a[106]===null&&$a[109]===null);
$bad=$rows;$bad[106][2]=str_repeat('b',64);
yes(price_vitrine_delivery_entries([106,109,114],$bad,$now)[106]===null);
$bad=$rows;$bad[106][3]='1.00';
yes(price_vitrine_delivery_entries([106,109,114],$bad,$now)[106]===null);
$bad=$rows;$bad[106][1]='91';
yes(price_vitrine_delivery_entries([106,109,114],$bad,$now)[106]===null);
echo "7 publisher adapter checks passed; old verification policy retained; no raw reads or edits\n";
$ids=[106,109,114];$gen=str_repeat('a',64);$new=str_repeat('b',64);$head=['state'=>'ready','source_epoch'=>$now,'expected_hotels'=>3,'generation_sha256'=>$gen,'roster_sha256'=>hash('sha256',json_encode($ids,JSON_THROW_ON_ERROR))];
$calls=0;
$pinned=price_vitrine_pin_ready([114,106,109],$now,fn()=>$head,function($g,$roster)use(&$head,$new,$gen,$ids,$rows,&$calls){$calls++;$head['generation_sha256']=$new;yes($g===$gen&&$roster===$ids);return $rows;});
yes($pinned['generation']===$gen&&$calls===1);
foreach([array_replace($head,['source_epoch'=>$now-901]),array_replace($head,['expected_hotels'=>4]),array_replace($head,['state'=>'building'])] as $bad){
    try{price_vitrine_pin_ready($ids,$now,fn()=>$bad,function(){throw new LogicException('invalid head cannot read rows');});throw new LogicException('invalid head not rejected');}catch(RuntimeException $e){}
}
echo "5 immutable head checks passed: atomic pin, bad/stale generation rejected\n";
$handoff=price_vitrine_calculation_result($pinned,$ids);
yes($handoff['offers']===1&&$handoff['unread']===1&&$handoff['vitrine_generation']===$gen);
yes($handoff['entries'][109]===null&&$handoff['entries'][114]===['deferred'=>'no_fresh_observation']);
try{price_vitrine_calculation_result(['entries'=>array_fill_keys($ids,null),'generation'=>$gen],$ids);throw new LogicException('all unread accepted');}catch(RuntimeException $e){yes($e->getMessage()==='vitrine_no_usable_source');}
echo "3 independent handoff checks passed (no delivery-state input)\n";

// The production reader ABI is pinned independently of the mutable builder.
$r=new ReflectionFunction('price_vitrine_db_snapshot');
$src=implode('',array_slice(file($r->getFileName()),$r->getStartLine()-1,$r->getEndLine()-$r->getStartLine()+1));
yes(str_contains($src,'hotel-price-minima-reader-v2.php')&&str_contains($src,'2decd30b4ea2721f03418a85b91fa501f6d4f60a5c45522c558ad54cfb7af430')&&str_contains($src,'hpm2_reader_read_ready('));
yes(!str_contains($src,'hotel-price-minima-store-v2.php')&&!str_contains($src,'hpm2_read_ready('));
echo "stable read ABI pinned; builder file independent\n";

// Adapter forwards exactly the pinned generation, high-water and as-of time
// to the shared projector. The projector itself is separately tested against
// the Poisk source contract; no raw/provider read is introduced here.
$sharedHead=array_replace($head,['generation_sha256'=>$gen,'source_high_water'=>100]);
$projectCalls=0;$projectRows=$rows;$other=$snapshot;$other['item']['offers'][0]['recordId']=str_repeat('c',64);$other['item']['offers'][0]['observationId']='91';$other['item']['offers'][0]['price']=118000;
$replacement=$rows;$replacement[106]=['offer','91',str_repeat('c',64),'118000.00',json_encode($other,JSON_THROW_ON_ERROR)];
if(!function_exists('hpf_rows')){function hpf_rows(array $raw,array $pin,int $asOf):array{global $projectRows,$sharedHead,$now,$projectCalls,$replacement;yes($raw===$projectRows&&$pin===$sharedHead&&$asOf===$now);$projectCalls++;return $replacement;}}
$selected=price_vitrine_pin_ready($ids,$now,fn()=>$sharedHead,fn($g,$r)=>$projectRows);
yes($projectCalls===1&&$selected['generation']===$gen&&$selected['entries'][106]['minimum']['record_id']===str_repeat('c',64));
yes($selected['entries'][109]===null&&$selected['entries'][114]===['deferred'=>'no_fresh_observation']);
yes(str_contains($src,'v.source_high_water')&&str_contains($src,'2153fb8df94fee7b3538192a926f377de98ce9fe4999d30e93fbcca924e546a4'));
echo "shared expiry projection integration passed; no raw calculation in publisher\n";
