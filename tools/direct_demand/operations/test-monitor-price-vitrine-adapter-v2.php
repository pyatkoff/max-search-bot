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
