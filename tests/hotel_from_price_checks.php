<?php
declare(strict_types=1);

function hotelFromPriceChecks(): void
{
    $pdo=preparationMcpFixture();$connection=str_repeat('a',32);$live=true;
    $now=strtotime('2026-12-31T21:05:00Z');$calls=[];$amount=99876.5;$change=null;
    $prices=static function(string $url,array $envelope,array $limits) use (&$calls,&$amount,&$change,$now): array {
        $calls[]=[$url,$envelope,$limits];
        $ids=array_map('intval',explode(',',explode('?ids=',$url)[1]));
        $items=[];
        foreach($ids as $id){
            $offer=['recordId'=>hash('sha256','sample'.$id.$amount),'tourvisorHotelId'=>$id,'countryId'=>4,
                'departureId'=>1,'departureDate'=>'2027-02-20','nights'=>6,'adults'=>2,'childrenCount'=>0,
                'mealId'=>7,'roomType'=>'PRIVATE','tourId'=>'PRIVATE','source'=>'scheduled_monitor',
                'priceKind'=>'listing_observation','price'=>$amount,'currency'=>'RUB','ageSecondsAtExport'=>30,
                'expiresAt'=>gmdate('Y-m-d\TH:i:s\Z',$now+900),'currentPriceVerified'=>false,
                'availabilityVerified'=>false,'fullPackagePriceVerified'=>false,'fuelIncluded'=>null];
            $items[]=['tourvisorHotelId'=>$id,'state'=>'observed','offers'=>[$offer]];
        }
        $data=['ok'=>true,'format'=>'anytour-hotel-monitor-prices-v1','catalogueVersion'=>'hotel-1330-v1',
            'revision'=>hash('sha256','revision'.$amount),'generatedAt'=>gmdate('Y-m-d\TH:i:s\Z',$now),
            'identityNamespace'=>'tourvisor','source'=>'scheduled_monitor','observationWindowHours'=>36,
            'timeBasis'=>'database-relative; stored observation timezone is not asserted',
            'supplierRequests'=>0,'writes'=>0,'automaticDispatch'=>false,'missingSemantics'=>'unknown_not_no_tours',
            'scope'=>['tourvisorHotelIds'=>$ids,'departureId'=>1,'dateFrom'=>'2027-01-02','dateTo'=>'2027-12-31',
                'nightsFrom'=>5,'nightsTo'=>14,'adults'=>2,'childrenCount'=>0,'currency'=>'RUB'],'items'=>$items];
        if($change!==null)$change($data);
        return ['status'=>200,'type'=>'application/json; charset=utf-8','body'=>json_encode($data,JSON_THROW_ON_ERROR)];
    };
    $directory=static fn($kind,$name)=>['ID'=>$kind==='departure'?101:201,'NAME'=>$name];
    $source=static fn($params)=>hotelCandidateSource($params,$now);
    $search=static function($url,$body)use(&$source):array{
        return ['status'=>200,'type'=>'application/json','body'=>json_encode($source($body['params']),JSON_THROW_ON_ERROR)];
    };
    $reader=new ManagerSearch3CandidateReader($search,$directory,static fn()=>$now,null,$prices);
    $service=new ManagerPreparationMcpService($pdo,null,null,null,static function()use(&$live){return $live;},null,$reader);
    $tools=array_column($service->handle(preparationMcpRpc('tools/list'),1,$connection)['result']['tools'],null,'name');
    $name='read_hotel_from_prices';
    preparationMcpCheck('AI selection exposes a read-only hotel price separate from a filtered stay',
        ($tools[$name]['annotations']['readOnlyHint']??false)===true
        &&$tools[$name]['securitySchemes']===$tools['read_tour_candidates']['securitySchemes']);
    $rpc=static fn(array $ids)=>preparationMcpRpc('tools/call',['name'=>$name,'arguments'=>['tourvisor_hotel_ids'=>$ids]]);
    $before=$pdo->query('SELECT total_changes()')->fetchColumn();
    $direct=$service->handle($rpc([1712,1589]),1,$connection)['result']['structuredContent']??[];
    preparationMcpCheck('shared GET uses only sorted TVIDs and preserves kopecks, Moscow scope and non-binding context',
        count($calls)===1&&$calls[0][0]==='https://anytoour.ru/data/hotel-offers-v1.php?ids=1589,1712'
        &&$calls[0][1]===[]&&$direct['items'][0]['price_from']==='99876.50'&&$direct['scope']['children']===0
        &&$direct['scope']['departure']==='Москва'&&$direct['scope']['date_from']==='2027-01-02'
        &&!$direct['current_price_verified']&&!$direct['booking_enabled']&&!str_contains(json_encode($direct),'PRIVATE')
        &&$before===$pdo->query('SELECT total_changes()')->fetchColumn());
    $amount=131700;
    $again=$reader->readHotelPrices(['tourvisor_hotel_ids'=>[1589]]);
    preparationMcpCheck('next AI read immediately sees a price increase without an old minimum or a channel',
        $again['revision']!==$direct['revision']&&$again['items'][0]['price_from']==='131700'&&count($calls)===2);
    $ids=json_decode(file_get_contents(dirname(__DIR__).'/resources/hotel-from-price-ids-v1.json'),true);
    $all=[];
    foreach(array_chunk($ids,12) as $batch) {
        $pricesResult=$reader->readHotelPrices(['tourvisor_hotel_ids'=>$batch]);
        $all=array_merge($all,array_column($pricesResult['items'],'tourvisor_hotel_id'));
    }
    preparationMcpCheck('all 1330 distinct explicit TVIDs work without posts or hotel references',
        count($ids)===1330&&count(array_unique($ids))===1330&&$all===$ids);
    $count=count($calls);
    foreach([[],[0],[1589,1589],['1589'],[1001],array_slice($ids,0,13)] as $bad) {
        $r=$service->handle($rpc($bad),1,$connection);
        preparationMcpCheck('invalid or unknown TVID rejected without I/O '.json_encode($bad),
            ($r['error']['code']??null)===-32602&&count($calls)===$count);
    }
    $change=static function(&$d){$d['items'][0]['offers']=[];$d['items'][0]['state']='no_fresh_observation';};
    $empty=$reader->readHotelPrices(['tourvisor_hotel_ids'=>[1589]]);
    preparationMcpCheck('freshness loss never revives a stale price or substitutes a zero',
        $empty['ok']&&$empty['items']===[['tourvisor_hotel_id'=>1589,'state'=>'no_fresh_observation']]);
    foreach ([
        'timeout'=>static function(&$d){throw new RuntimeException('PRIVATE');},
        'revision'=>static function(&$d){$d['revision']='invalid';},
        'old export'=>static function(&$d){$d['generatedAt']='2026-12-30T00:00:00Z';},
        'different hotel'=>static function(&$d){++$d['items'][0]['tourvisorHotelId'];},
        'partial'=>static function(&$d){array_pop($d['items']);},
        'unrelated fare'=>static function(&$d){++$d['items'][0]['offers'][0]['tourvisorHotelId'];},
        'stale'=>static function(&$d){$d['items'][0]['offers'][0]['ageSecondsAtExport']=129600;},
        'expired'=>static function(&$d){$d['items'][0]['offers'][0]['expiresAt']=$d['generatedAt'];},
        'under one kopeck'=>static function(&$d){$d['items'][0]['offers'][0]['price']=1.001;},
        'departure'=>static function(&$d){$d['scope']['departureId']=2;},
        'impossible date'=>static function(&$d){$d['items'][0]['offers'][0]['departureDate']='2027-02-29';},
        'different party'=>static function(&$d){$d['items'][0]['offers'][0]['childrenCount']=1;},
        'reordered'=>static function(&$d){$o=$d['items'][0]['offers'][0];$o['recordId']=str_repeat('a',64);
            $o['price']=99;$d['items'][0]['offers'][]=$o;},
    ] as $case=>$change){
        $bad=$reader->readHotelPrices(['tourvisor_hotel_ids'=>[1589]]);
        preparationMcpCheck('invalid hotel evidence withheld '.$case,
            !$bad['ok']&&$bad['items']===[]&&!str_contains(json_encode($bad),'PRIVATE'));
    }
    $extra=static function($result,$supplements) {
        foreach(array_merge([$result],$supplements) as $item) if(isset($item['hotel_from_prices'])) return $item['hotel_from_prices'];
        return [];
    };
    $change=null;$calls=[];$supplements=[];$args=hotelCandidateArgs();
    $stay=$reader->read($args,$supplements);$shared=$extra($stay,$supplements);
    $links=array_column($shared['items']??[],null,'tourvisor_hotel_id');
    preparationMcpCheck('approved HOTEL bindings join two exact stays to one hotel reference and preserve the child-party fares',
        count($calls)===1&&str_ends_with($calls[0][0],'?ids=970,1555')&&$calls[0][2]['timeout_ms']<=1250
        &&$calls[0][2]['max_bytes']<4194304&&$shared['request_scope_digest']===$stay['request']['scope_digest']
        &&count($links)===2&&count($links[970]['matches'])+count($links[1555]['matches'])===3
        &&hotelCandidateWithoutReferences($stay)['candidates']===hotelCandidateExpected($stay['request']['scope_digest'],$now));
    $change=static function(&$d){$d['items'][0]['offers'][0]['countryId']=1;};
    $bad=$reader->read($args,$supplements);
    preparationMcpCheck('country conflict or missing optional source preserves exact stays and references',
        $bad['candidates']===$stay['candidates']&&$extra($bad,$supplements)===[]);
    $native=static function($params)use($now){
        $wire=preparationCandidateSource($params,$now);
        foreach ($wire['data']['hotels'] as $i=>&$hotel) {
            $hotel['hotel']['country']['name']='Турция';
            $id=$i===0?1589:1712;
            foreach ($hotel['offers'] as &$offer) {
                $offer['legacyHotelId']=$id;
                $offer['listing']['identity']['provider_hotel_ref_digest']=hash('sha256','tourvisor:hotel:'.$id);
            }
            unset($offer);
        }
        unset($hotel);return $wire;
    };
    $source=$native;$change=null;$calls=[];
    $directStay=$reader->read($args,$supplements);
    $shared=$extra($directStay,$supplements);
    preparationMcpCheck('confirmed native Tourvisor links attach without a HOTEL dossier, without AnyTour IDs in the URL',
        count($calls)===1&&str_ends_with($calls[0][0],'?ids=1589,1712')
        &&array_column($shared['items'][0]['matches'],'candidate_index')===[0,2]
        &&$shared['items'][0]['matches'][1]['offer_digest']===$directStay['candidates'][2]['offer_digest']
        &&$shared['items'][0]['price_from']==='131700'&&$directStay['candidates'][2]['price']['amount']==='120000');
    $calls=[];
    $source=static function($params)use($native){
        $wire=$native($params);
        $wire['data']['hotels'][0]['offers'][1]['listing']['identity']['provider_hotel_ref_digest']=str_repeat('0',64);
        $offer=&$wire['data']['hotels'][1]['offers'][0];$offer['provider']=$offer['listing']['provider']='anex';
        return $wire;
    };
    $held=$reader->read($args,$supplements);
    preparationMcpCheck('conflicting digest and foreign provider cannot authorize the same-number TVID',
        $calls===[]&&$extra($held,$supplements)===[]&&count($held['candidates'])===3);
    $source=static function($params)use($native) {
        $wire=$native($params);$offer=&$wire['data']['hotels'][1]['offers'][0];
        $offer['legacyHotelId']=1589;$offer['listing']['identity']['provider_hotel_ref_digest']=hash('sha256','tourvisor:hotel:1589');
        return $wire;
    };
    $held=$reader->read($args,$supplements);
    preparationMcpCheck('a single TVID on two different properties prevents automatic pricing',
        $calls===[]&&$extra($held,$supplements)===[]&&count($held['candidates'])===3);
    $source=static function($params)use($now){
        $wire=hotelCandidateBudgetSource(hotelCandidateSource($params,$now));
        for ($i=0;$i<3;++$i) $wire['data']['hotels'][$i]['offers'][0]['listing']['operator']['raw']=str_repeat('"',400);
        for ($i=0;$i<2;++$i) $wire['data']['hotels'][$i]['hotel']['region']['name']=str_repeat('/',400);
        $wire['data']['hotels'][2]['hotel']['region']['name'].=str_repeat('z',320);
        return $wire;
    };
    $tight=$service->handle(preparationMcpRpc('tools/call',['name'=>'read_tour_candidates','arguments'=>$args+['limit'=>12]]),1,$connection);
    $blocks=$tight['result']['content'];$last=json_decode(end($blocks)['text'],true);
    preparationMcpCheck('optional price block never evicts primary candidates or complete references',
        count($blocks)===4&&count($tight['result']['structuredContent']['candidates'])===6
        &&isset($last['hotel_from_prices'])&&strlen($blocks[0]['text'])<=32768&&strlen(json_encode($tight))<524288);
    $change=static function(&$d)use(&$live){$live=false;};
    $denied=$service->handle($rpc([1589]),1,$connection);
    preparationMcpCheck('revoked OAuth connection after GET cannot receive price data',
        ($denied['error']['code']??null)===-32001&&!str_contains(json_encode($denied),'131700'));
}
