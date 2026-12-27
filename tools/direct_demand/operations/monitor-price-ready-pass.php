<?php
declare(strict_types=1);

/** Separate READY writer authority. A table generation is not a native
 * collector receipt. The collector, raw search and previous native run are
 * deliberately absent from this contract. */
function price_ready_pass_digest(array $value):string {
    return hash('sha256',json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
}
function price_ready_pass_sha(mixed $value):bool {
    return is_string($value)&&preg_match('/\A[a-f0-9]{64}\z/D',$value)===1;
}
function price_ready_pass_scope(array $ids):string {
    monitor_price_require(count($ids)>0&&count($ids)<=1589&&count(array_unique($ids))===count($ids),'ready_pass_scope');
    foreach($ids as $id)monitor_price_require(is_int($id)&&$id>0,'ready_pass_scope');
    sort($ids,SORT_NUMERIC);return price_ready_pass_digest($ids);
}

/** A distinct standing owner grant can be revoked independently of collection.
 * The existing native grant is intentionally NOT accepted by this reader. */
function price_ready_pass_permit(array $handoff,array $main,array $binding,int $now):int {
    monitor_price_require(($handoff['user']['login']??null)==='pyatkoff'
        &&($handoff['user']['id']??null)===226193297
        &&($main['object']['sha']??null)===($binding['workflow_sha']??null)
        &&price_ready_pass_sha($binding['policy_sha256']??null)
        &&price_ready_pass_sha($binding['roster_sha256']??null)
        &&price_ready_pass_sha($binding['routes_sha256']??null),'ready_pass_authority');
    $prefix='PRICE_READY_POLICY ';
    $lines=array_values(array_filter(explode("\n",(string)($handoff['body']??'')),static fn($line)=>str_starts_with($line,$prefix)));
    monitor_price_require(count($lines)===1&&hash_equals($binding['policy_sha256'],hash('sha256',$lines[0])),'ready_pass_authority');
    try{$policy=json_decode(substr($lines[0],strlen($prefix)),true,8,JSON_THROW_ON_ERROR);}
    catch(JsonException){throw new RuntimeException('ready_pass_policy_invalid');}
    monitor_price_require(is_array($policy)&&count($policy)===6&&($policy['state']??null)==='active'
        &&($policy['scope']??null)==='existing-telegram-only-and-read-only-feeds'
        &&($policy['roster_sha256']??null)===$binding['roster_sha256']
        &&($policy['routes_sha256']??null)===$binding['routes_sha256']
        &&($policy['max_post_writes']??null)===0,'ready_pass_policy_invalid');
    $until=$policy['expires_at']??null;
    $expires=is_string($until)&&str_ends_with($until,'Z')
        ?monitor_hook_preflight_utc_time(substr($until,0,-1).'+00:00'):null;
    monitor_price_require($expires!==null&&$now<$expires,'ready_pass_policy_expired');
    return $expires;
}

/** One immutable READY view per admission. Only a separate, bounded timer
 * may open this window; its identity cannot masquerade as native-top500. */
function price_ready_pass_prepare(array $ids,int $now,int $permitExpires,callable $read):array {
    $roster=price_ready_pass_scope($ids);sort($ids,SORT_NUMERIC);
    monitor_price_require($permitExpires>$now+60,'ready_pass_policy_expired');
    $pinned=$read($ids,$now);
    monitor_price_require(is_array($pinned)&&price_ready_pass_sha($pinned['generation']??null)
        &&is_int($pinned['source_epoch']??null)&&$pinned['source_epoch']<=$now
        &&$pinned['source_epoch']>$now-900,'ready_pass_source_expired');
    $entries=$pinned['entries']??null;
    monitor_price_require(is_array($entries)&&count($entries)===count($ids),'ready_pass_scope');
    $marks=[];$offers=0;$unread=0;
    foreach($ids as $id){
        monitor_price_require(array_key_exists($id,$entries),'ready_pass_scope');
        $entry=$entries[$id];
        if($entry===null){$marks[$id]=['unread'];$unread++;continue;}
        if($entry===['deferred'=>'no_fresh_observation']){$marks[$id]=['no_fresh_observation'];continue;}
        monitor_price_require(is_array($entry)&&isset($entry['snapshot'],$entry['minimum']),'ready_pass_row');
        // Validate the actual exact saved offer and its original expiry.
        $min=monitor_price_observation($entry['snapshot'],$id,$now);
        monitor_price_require($min===$entry['minimum']&&price_ready_pass_sha($min['record_id']??null),'ready_pass_row');
        $marks[$id]=['offer',$min['record_id'],$min['price'],$min['observed_at']];
        $offers++;
    }
    monitor_price_require($offers>0&&$unread<count($ids),'ready_pass_no_offers');
    // Keep at least one minute for the separately journalled last operation.
    // The generation's 15-minute source-age bound must not be extended.
    $deadline=min($now+900,$pinned['source_epoch']+900,$permitExpires);
    monitor_price_require($deadline>$now+60,'ready_pass_source_expired');
    $receipt=['schema'=>1,'kind'=>'ready-generation-v2','generation'=>$pinned['generation'],
        'source_epoch'=>$pinned['source_epoch'],'scope_sha256'=>$roster,
        'record_marks_sha256'=>price_ready_pass_digest($marks),'started_at'=>gmdate('c',$now),
        'admit_until'=>$deadline-60,'deadline'=>$deadline];
    $receipt['receipt_sha256']=price_ready_pass_digest($receipt);
    return ['receipt'=>$receipt,'entries'=>$entries,'offers'=>$offers,'unread'=>$unread];
}

function price_ready_pass_slot(array $receipt):string {
    monitor_price_require(($receipt['kind']??null)==='ready-generation-v2'
        &&price_ready_pass_sha($receipt['receipt_sha256']??null),'ready_pass_receipt');
    $sha=$receipt['receipt_sha256'];unset($receipt['receipt_sha256']);
    monitor_price_require(hash_equals($sha,price_ready_pass_digest($receipt)),'ready_pass_receipt');
    return 'ready-v2:'.$sha;
}
