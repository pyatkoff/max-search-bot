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
