<?php
declare(strict_types=1);
/** Convert a single immutable READY generation into the existing price
 * delivery input. Does not read raw observations or call supplier/publisher.
 * Explicit unread is null (not an expired/no-price authorization).
 */
function price_vitrine_delivery_entries(array $ids,array $rows,int $now):array {
    if(count($ids)!==count($rows))throw new RuntimeException('vitrine_roster_mismatch');
    $entries=[];
    foreach($ids as $id){
        if(!is_int($id)||$id<1||!isset($rows[$id])||array_key_exists($id,$entries))throw new RuntimeException('vitrine_bad_hotel');
        $row=$rows[$id];
        if(!is_array($row)||count($row)!==5)throw new RuntimeException('vitrine_bad_row');
        if($row[0]==='unread'){
            if(array_slice($row,1)!==[null,null,null,null])throw new RuntimeException('vitrine_unread_has_payload');
            $entries[$id]=null;continue;
        }
        if($row[0]==='no_fresh_observation'){
            if(array_slice($row,1)!==[null,null,null,null])throw new RuntimeException('vitrine_absence_has_payload');
            $entries[$id]=['deferred'=>'no_fresh_observation'];continue;
        }
        if($row[0]!=='offer'||!is_string($row[4]))throw new RuntimeException('vitrine_bad_offer');
        try{
            $snapshot=json_decode($row[4],true,64,JSON_THROW_ON_ERROR);
            if(!is_array($snapshot)||count($snapshot['item']['offers']??[])!==1)throw new RuntimeException('vitrine_not_single_minimum');
            $minimum=monitor_price_observation($snapshot,$id,$now);
            if($minimum['record_id']!==$row[2]
                || number_format((float)$minimum['price'],2,'.','')!==$row[3]
                || ($minimum['offer']['observationId']??null)!==$row[1])
                throw new RuntimeException('vitrine_offer_identity_changed');
            $entries[$id]=['snapshot'=>$snapshot,'minimum'=>$minimum];
        }catch(RuntimeException|JsonException|TypeError $e){
            // Preserve a separate unavailable state. Expiry cannot trigger an update or a removal here.
            $entries[$id]=null;
        }
    }
    return $entries;
}

/** A moving head is resolved only once. The publisher must thereafter use the
 * immutable receipt generation; a missing/old head never triggers raw reads. */
function price_vitrine_pin_ready(array $ids,int $now,callable $readHead,callable $readReady):array {
    if(count($ids)===0 || count($ids)!==count(array_unique($ids)))throw new RuntimeException('vitrine_roster_mismatch');
    $sorted=$ids;sort($sorted,SORT_NUMERIC);
    foreach($sorted as $id)if(!is_int($id)||$id<1)throw new RuntimeException('vitrine_bad_hotel');
    $head=$readHead();
    if(!is_array($head)||($head['state']??null)!=='ready'
        ||!is_string($head['generation_sha256']??null)||preg_match('/\A[a-f0-9]{64}\z/D',$head['generation_sha256'])!==1
        ||!is_numeric($head['source_epoch']??null)||!is_numeric($head['expected_hotels']??null)
        ||(int)$head['expected_hotels']!==count($sorted)
        ||!hash_equals(hash('sha256',json_encode($sorted,JSON_THROW_ON_ERROR)),(string)($head['roster_sha256']??'')))
        throw new RuntimeException('vitrine_head_unavailable');
    $epoch=(int)$head['source_epoch'];
    if($epoch>$now||$epoch<$now-900)throw new RuntimeException('vitrine_head_expired');
    $generation=$head['generation_sha256'];
    $rows=$readReady($generation,$sorted);
    if(!is_array($rows))throw new RuntimeException('vitrine_rows_unavailable');
    if(function_exists('hpf_rows'))$rows=hpf_rows($rows,$head,$now);
    return ['generation'=>$generation,'source_epoch'=>$epoch,'entries'=>price_vitrine_delivery_entries($sorted,$rows,$now)];
}

/** Private, read-only view over the exact approved materializer package. No
 * publisher can make the collector calculate a missing generation. */
function price_vitrine_db_snapshot(PDO $db,array $ids,int $now):array {
    $store='/var/www/anytoour/data/hotel-price-minima-v2/hotel-price-minima-reader-v2.php';
    if(realpath($store)!==$store||is_link($store)||!is_file($store)
        ||hash_file('sha256',$store)!=='2decd30b4ea2721f03418a85b91fa501f6d4f60a5c45522c558ad54cfb7af430')
        throw new RuntimeException('vitrine_store_unavailable');
    require_once $store;
    $projector=dirname($store).'/hotel-price-expiry-projector.php';
    if(realpath($projector)===$projector&&!is_link($projector)&&is_file($projector)&&hash_file('sha256',$projector)==='2153fb8df94fee7b3538192a926f377de98ce9fe4999d30e93fbcca924e546a4')require_once $projector;
    $rosterFile=dirname($store).'/hotel-price-minima-roster-v2.json';
    if(realpath($rosterFile)!==$rosterFile||is_link($rosterFile)||!is_file($rosterFile)
        ||hash_file('sha256',$rosterFile)!=='62e200142dec6418bcbe665d6255c44e90019d2d7bdf13ab441742bbed143b4a')
        throw new RuntimeException('vitrine_roster_unavailable');
    $doc=json_decode(file_get_contents($rosterFile),true,8,JSON_THROW_ON_ERROR);
    $all=$doc['all']??[];
    if(count($all)!==1589||count(array_unique($all))!==1589||array_diff($ids,$all))throw new RuntimeException('vitrine_roster_mismatch');
    $pinned=price_vitrine_pin_ready($all,$now,
        static function()use($db):array|false{
            return $db->query('SELECT v.generation_sha256,v.source_epoch,v.source_high_water,v.expected_hotels,v.roster_sha256,v.state FROM hotel_price_minima_head_v2 h JOIN hotel_price_minima_versions_v2 v ON h.generation_sha256=v.generation_sha256 WHERE h.singleton=1')->fetch(PDO::FETCH_ASSOC);
        },static fn(string $generation,array $roster):array=>hpm2_reader_read_ready($db,$generation,$roster));
    // The complete observer roster is independent of publisher route rights.
    // Return only the explicitly admitted publisher subset to this caller.
    $pinned['entries']=array_intersect_key($pinned['entries'],array_fill_keys($ids,true));
    if(count($pinned['entries'])!==count($ids))throw new RuntimeException('vitrine_roster_mismatch');
    return $pinned;
}

/** Existing writer's immutable handoff shape. Intentionally no delivery state,
 * holds, previous records, or old receipt. Those belong to channel admission. */
function price_vitrine_calculation_result(array $pinned,array $ids):array {
    $entries=$pinned['entries']??null;
    if(!is_array($entries)||count($entries)!==count($ids)||count($ids)!==count(array_unique($ids)))
        throw new RuntimeException('vitrine_roster_mismatch');
    $offers=$unread=0;
    foreach($ids as $id){
        if(!is_int($id)||$id<1||!array_key_exists($id,$entries))throw new RuntimeException('vitrine_roster_mismatch');
        $entry=$entries[$id];
        if($entry===null){$unread++;continue;}
        if($entry===['deferred'=>'no_fresh_observation'])continue;
        if(!is_array($entry)||!isset($entry['minimum'],$entry['snapshot']))throw new RuntimeException('vitrine_bad_row');
        $offers++;
    }
    if($unread===count($ids))throw new RuntimeException('vitrine_no_usable_source');
    return ['entries'=>$entries,'offers'=>$offers,'unread'=>$unread,'vitrine_generation'=>$pinned['generation']];
}

/** Carry the ready record into the approved ad route. The two rendered feeds
 * already agreed in reconcile(). Their newer export clock is admissible only
 * for exactly the same observation. Neither expiry can extend the other. */
function price_vitrine_telegram_item(int $tv,?array $entry,array $public,string $generated,int $now):array {
    if(!isset($entry['snapshot'],$entry['minimum'])||($public['tourvisorHotelId']??null)!==$tv
        ||($public['state']??null)!=='observed'||array_keys($public['offers']??[])!==[0])
        throw new RuntimeException('telegram_ready_unavailable');
    $snapshot=$entry['snapshot'];
    $price=monitor_price_observation($snapshot,$tv,$now);
    if($price!==$entry['minimum']||count($snapshot['item']['offers'])!==1)
        throw new RuntimeException('telegram_ready_changed');
    $offer=$price['offer'];
    $xml=$public['offers'][0];
    $export=monitor_price_time($generated);
    $age=$export-monitor_price_time($price['observed_at']);
    if($age<0||$age!==($xml['ageSecondsAtExport']??null)||$export<$now-120||$export>$now+60)
        throw new RuntimeException('telegram_ready_clock');
    $end=monitor_price_time($offer['expiresAt']);
    $xmlEnd=monitor_price_time($xml['expiresAt']??null);
    if(min($end,$xmlEnd)<=max($export,$now+65))throw new RuntimeException('telegram_ready_expiring');
    $offer['ageSecondsAtExport']=$age;
    $offer['expiresAt']=$xml['expiresAt'];
    ksort($xml);ksort($offer);
    if($offer!==$xml)throw new RuntimeException('telegram_ready_mismatch');
    $item=$snapshot['item'];
    $item['offers'][0]['ageSecondsAtExport']=$age;
    if($xmlEnd<$end)$item['offers'][0]['expiresAt']=$xml['expiresAt'];
    return $item;
}
