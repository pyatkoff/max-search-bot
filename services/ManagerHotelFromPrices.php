<?php
declare(strict_types=1);

require_once __DIR__.'/ManagerHotelOfferReference.php';

/** The shared hotel minimum is an observation for a different scope, never a stay price. */
final class ManagerHotelFromPrices
{
    public const TOOL='read_hotel_from_prices';
    public const URL='https://anytoour.ru/data/hotel-offers-v1.php?ids=';
    private const ROSTER_SHA256='5b84ee86e689d780af568b99b3ae4caa88af9f5346b37498c68d351b2adabae4';
    private const LIMIT=12;

    public static function tool(): array
    {
        return ['name'=>self::TOOL,
            'description'=>'Read current advertised hotel starting prices for 1–12 explicit Tourvisor hotel IDs from the shared XML/MAX catalogue. Never substitute an AnyTour, post, operator or guessed ID. Moscow, two adults, no children, 5–14 nights. For general hotel price context only. For specific conditions use read_tour_candidates and refresh the exact offer. No booking, supplier lookup or customer contact. Missing prices mean unknown.',
            'inputSchema'=>['type'=>'object','properties'=>[
                'tourvisor_hotel_ids'=>['type'=>'array','items'=>['type'=>'integer','minimum'=>1],
                    'minItems'=>1,'maxItems'=>self::LIMIT,'uniqueItems'=>true]],
                'required'=>['tourvisor_hotel_ids'],'additionalProperties'=>false],
            'annotations'=>['readOnlyHint'=>true,'destructiveHint'=>false,'idempotentHint'=>true,'openWorldHint'=>true]];
    }

    /** Only IDs ship with the application. No prices or publication identifiers. */
    private static function roster(): array
    {
        $raw=@file_get_contents(dirname(__DIR__).'/resources/hotel-from-price-ids-v1.json',false,null,0,16384);
        if (!is_string($raw)||hash('sha256',$raw)!==self::ROSTER_SHA256) throw new RuntimeException();
        return array_fill_keys(json_decode($raw,true,3,JSON_THROW_ON_ERROR),true);
    }

    public static function requested(array $args): array
    {
        $ids=$args['tourvisor_hotel_ids']??null;
        if (count($args)!==1||!is_array($ids)||!array_is_list($ids)||!$ids||count($ids)>self::LIMIT) throw new InvalidArgumentException();
        $available=self::roster();
        foreach ($ids as $id) {
            if (!is_int($id)||!isset($available[$id])) throw new InvalidArgumentException();
            unset($available[$id]);
        }
        sort($ids,SORT_NUMERIC);
        return $ids;
    }

    /** Search3 rechecks MATCH before returning an offer. Check the same native identity
     * as POISK anytour_hotel_stay_offer_candidates_v2, never a bare legacy number. */
    public static function nativeId(array $offer): ?int
    {
        $id=$offer['legacyHotelId']??null;
        $digest=$offer['listing']['identity']['provider_hotel_ref_digest']??null;
        if ($offer['provider']!=='tourvisor'||$digest===null) return null;
        return is_int($id)&&$id>0&&$digest===hash('sha256','tourvisor:hotel:'.$id)?$id:0;
    }

    /** Resolve only the exact, already admitted binding revision of an available
     * reference. A newer active HOTEL catalogue need not match the bundled one.
     * Missing or rotated bindings cannot acquire a TVID by name or number. */
    private static function bundledBindings(): array
    {
        $root=dirname(__DIR__).'/knowledge/hotels/';
        $catalogue=json_decode(file_get_contents($root.'catalogue.json',false,null,0,16384),true,16,JSON_THROW_ON_ERROR);
        $bindings=[];
        foreach ($catalogue['shards'] as $index=>$shard) {
            $file=$index===0?'manifest.json':sprintf('manifest-%04d.json',$index);
            if ($index>=32||$shard['file']!==$file) throw new UnexpectedValueException();
            $bytes=file_get_contents($root.$file,false,null,0,65536);
            if ($shard['git_blob_sha']!==sha1('blob '.strlen($bytes)."\0".$bytes)) throw new UnexpectedValueException();
            foreach (json_decode($bytes,true,24,JSON_THROW_ON_ERROR)['bindings'] as $entry) {
                $core=$entry['accepted_binding'];$chain=$core['accepted_chain'];$identity=$entry['source_identity'];
                if ($identity['adapter']!=='tourvisor-snapshot-v1'||$chain[2]['namespace']!=='local-tv'
                    ||(string)$chain[2]['id']!==$identity['hotel']||$chain[0]['id']!==$chain[2]['id']) continue;
                $bindings[ManagerHotelOfferReference::hash($core)]=[$core['hotel_ref']['id'],$chain[2]['id'],(int)$identity['country']];
            }
        }
        return $bindings;
    }

    /** Merge independent evidence only within one approved AnyTour property.
     * Never project rejected rows, two TVIDs for one property or one TVID for two properties. */
    public static function links(array $candidates,array $native,array $references): array
    {
        $roster=self::roster();$keys=[];$owners=[];$countries=[];$bundled=null;
        foreach ($candidates as $index=>$candidate) {
            $own=$candidate['hotel']['anytour_hotel_id'];
            $ref=$references[$index]??[];
            if (in_array($ref['reason']??null,['source_name_mismatch','source_country_mismatch'],true)) {
                $keys[$own][0]=true;
                continue;
            }
            $ids=$native[$own]??[];
            if (($ref['status']??null)==='available') {
                $bundled??=self::bundledBindings();
                $binding=$bundled[$ref['binding_revision']]??null;
                if ($binding!==null&&$binding[0]===$own) {
                    $ids[$binding[1]]=true;
                    $countries[$binding[1]]=$binding[2];
                }
            }
            foreach ($ids as $id=>$_) {
                $keys[$own][$id]=true;
                $owners[$id][$own]=true;
            }
        }
        $out=[];
        foreach ($candidates as $index=>$candidate) {
            $own=$candidate['hotel']['anytour_hotel_id'];
            if (count($keys[$own]??[])!==1) continue;
            $id=array_key_first($keys[$own]);
            if (!isset($roster[$id])||count($owners[$id])!==1) continue;
            $out[$id]['country']=$countries[$id]??null;
            $out[$id]['matches'][]=['candidate_index'=>$index,'offer_digest'=>$candidate['offer_digest']];
        }
        ksort($out,SORT_NUMERIC);
        return $out;
    }

    private static function timestamp(mixed $value): int
    {
        if (!is_string($value)||strlen($value)!==20) throw new UnexpectedValueException();
        $time=strtotime($value);
        if ($time===false||gmdate('Y-m-d\TH:i:s\Z',$time)!==$value) throw new UnexpectedValueException();
        return $time;
    }

    public static function project(array $data,array $ids,int $now,array $links=[]): array
    {
        $generated=self::timestamp($data['generatedAt']??null);
        $day=(new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone('Europe/Moscow'));
        $scope=['tourvisorHotelIds'=>$ids,'departureId'=>1,'dateFrom'=>$day->modify('+1 day')->format('Y-m-d'),
            'dateTo'=>$day->modify('first day of this month')->modify('+11 months')->format('Y-m-t'),
            'nightsFrom'=>5,'nightsTo'=>14,'adults'=>2,'childrenCount'=>0,'currency'=>'RUB'];
        $expected=['ok'=>true,'format'=>'anytour-hotel-monitor-prices-v1','catalogueVersion'=>'hotel-1330-v1',
            'timeBasis'=>'database-relative; stored observation timezone is not asserted',
            'identityNamespace'=>'tourvisor','source'=>'scheduled_monitor','observationWindowHours'=>36,
            'supplierRequests'=>0,'writes'=>0,'automaticDispatch'=>false,'missingSemantics'=>'unknown_not_no_tours'];
        foreach ($expected as $key=>$value) if (($data[$key]??null)!==$value) throw new UnexpectedValueException();
        foreach ($scope as $key=>$value) if (($data['scope'][$key]??null)!==$value) throw new UnexpectedValueException();
        if (abs($now-$generated)>30||!is_string($data['revision']??null)||!preg_match('/\A[a-f0-9]{64}\z/D',$data['revision'])
            ||!is_array($data['items']??null)||!array_is_list($data['items'])||count($data['items'])!==count($ids)) throw new UnexpectedValueException();
        $items=[];
        foreach ($ids as $i=>$id) {
            $row=$data['items'][$i];$offers=$row['offers']??null;
            if (($row['tourvisorHotelId']??null)!==$id||!is_array($offers)||!array_is_list($offers)||count($offers)>3
                ||($row['state']??null)!==($offers?'observed':'no_fresh_observation')) throw new UnexpectedValueException();
            $item=['tourvisor_hotel_id'=>$id,'state'=>$row['state']];
            if (isset($links[$id])) $item['matches']=$links[$id]['matches'];
            $last=0;$seen=[];$country=null;
            foreach ($offers as $offer) {
                $amount=$offer['price']??null;$date=$offer['departureDate']??null;$age=$offer['ageSecondsAtExport']??null;
                $expiry=self::timestamp($offer['expiresAt']??null);$record=$offer['recordId']??null;
                if (($offer['tourvisorHotelId']??null)!==$id||($offer['departureId']??null)!==1
                    ||!is_int($offer['countryId']??null)||$offer['countryId']<1
                    ||($country!==null&&$country!==$offer['countryId'])
                    ||(isset($links[$id]['country'])&&$links[$id]['country']!==$offer['countryId'])
                    ||($offer['adults']??null)!==2||($offer['childrenCount']??null)!==0||($offer['currency']??null)!=='RUB'
                    ||($offer['source']??null)!=='scheduled_monitor'||($offer['priceKind']??null)!=='listing_observation'
                    ||($offer['currentPriceVerified']??null)!==false||($offer['availabilityVerified']??null)!==false
                    ||($offer['fullPackagePriceVerified']??null)!==false||!is_string($record)||!preg_match('/\A[a-f0-9]{64}\z/D',$record)||isset($seen[$record])
                    ||!is_string($offer['roomType']??null)||trim($offer['roomType'])===''
                    ||!is_string($offer['tourId']??null)||trim($offer['tourId'])===''||!in_array($offer['mealId']??null,[2,3,4,5,7,9],true)
                    ||!is_int($offer['nights']??null)||$offer['nights']<5||$offer['nights']>14
                    ||!is_string($date)||$date<$scope['dateFrom']||$date>$scope['dateTo']
                    ||!preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/D',$date,$ymd)||!checkdate((int)$ymd[2],(int)$ymd[3],(int)$ymd[1])
                    ||(!is_int($amount)&&!is_float($amount))||!is_finite($amount)||$amount<=0||$amount<$last||$amount>=1e12
                    ||abs($amount*100-round($amount*100))>=0.00001
                    ||!is_int($age)||$age<0||$age+max(0,$now-$generated)>=129600||$expiry<=$now
                    ||$expiry<=$generated||$expiry-$generated>min(900,129600-$age)
                    ||$expiry>$day->modify('tomorrow')->getTimestamp()) throw new UnexpectedValueException();
                $country=$offer['countryId'];$last=$amount;$seen[$record]=true;
            }
            if ($offers) {
                $first=$offers[0];
                $item+=['price_from'=>preg_replace('/\.00$/','',number_format($first['price'],2,'.','')),
                    'record_id'=>$first['recordId'],'expires_at'=>$first['expiresAt'],'observation_age_seconds'=>$first['ageSecondsAtExport']];
            }
            $items[]=$item;
        }
        return ['ok'=>true,'source'=>'shared_hotel_from_prices','catalogue_version'=>$data['catalogueVersion'],
            'revision'=>$data['revision'],'generated_at'=>$data['generatedAt'],'items'=>$items,
            'scope'=>['departure'=>'Москва','adults'=>2,'children'=>0,'currency'=>'RUB','basis'=>'whole_party',
                'nights_min'=>5,'nights_max'=>14,'date_from'=>$scope['dateFrom'],'date_to'=>$scope['dateTo']],
            'usage'=>'Справочная цена отеля «от» за двоих из Москвы. Для конкретного запроса используйте цену выбранного тура и проверьте её перед предложением. Отсутствие цены означает, что она неизвестна.',
            'current_price_verified'=>false,'availability_verified'=>false,'selection_authority'=>false,'booking_enabled'=>false];
    }
}
