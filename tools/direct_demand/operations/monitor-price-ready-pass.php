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

/** The native transport reads fresh actual refs and authenticated immutable
 * file blobs. Verify its exact scope identity and installed counterpart pins;
 * a different main ref alone is not a changed publisher release. */
function price_ready_pass_scoped_main(array $main,array $binding):bool {
    $proof=$main['price_scope']??null;$head=$main['object']['sha']??null;
    if(!is_array($proof)||!is_string($head)||preg_match('/\A[a-f0-9]{40}\z/D',$head)!==1
        ||($proof['kind']??null)!=='ready-native-scoped-v1'||($proof['head']??null)!==$head
        ||!price_ready_pass_sha($proof['scope_sha256']??null)||($proof['scope_sha256']??null)!==($binding['source_scope_sha256']??null)
        ||($proof['bundle']??null)!==($binding['installed_bundle']??null)||!is_array($proof['files']??null))return false;
    $files=$proof['files'];ksort($files,SORT_STRING);
    $expected=['.github/workflows/price-ready-independent.yml','scripts/deploy/native_ready_writer.py','scripts/deploy/price_publication.sh','scripts/deploy/price_publisher_relay.py','scripts/deploy/price_ready_relay.py'];
    if(array_keys($files)!==$expected)return false;
    foreach($files as $digest)if(!price_ready_pass_sha($digest))return false;
    if(($files['scripts/deploy/native_ready_writer.py']??null)!==($binding['installed_writer']??null)
        ||($files['scripts/deploy/price_ready_relay.py']??null)!==($binding['installed_relay']??null))return false;
    return hash_equals($binding['source_scope_sha256'],price_ready_pass_digest($files));
}

/** A distinct standing owner grant can be revoked independently of collection.
 * The existing native grant is intentionally NOT accepted by this reader. */
function price_ready_pass_permit(array $handoff,array $main,array $binding,int $now):int {
    monitor_price_require(($handoff['user']['login']??null)==='pyatkoff'
        &&($handoff['user']['id']??null)===226193297
        &&(isset($binding['source_scope_sha256'])?price_ready_pass_scoped_main($main,$binding):($main['object']['sha']??null)===($binding['workflow_sha']??null))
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

/** One shared post-writer lock is held by the caller. READY has an independent
 * cycle record; it never replaces or rewrites a native collector cycle. */
function price_ready_pass_begin(array $state,array $receipt,string $bundle,int $now):array {
    $id=price_ready_pass_slot($receipt);
    monitor_price_require(price_ready_pass_sha($bundle)&&($state['schema']??null)===1
        &&($state['pending']??null)===null&&!isset($state['feed_batch'])&&!isset($state['xml_pending'])
        &&is_int($receipt['admit_until']??null)&&$now<$receipt['admit_until'],'ready_pass_pending_legacy');
    $prior=$state['ready_cycle']??null;
    if($prior!==null){
        monitor_price_require(is_array($prior)&&is_array($prior['receipt']??null)
            &&($prior['id']??null)===price_ready_pass_slot($prior['receipt'])
            &&$prior['id']!==$id
            &&in_array($prior['state']??null,['started','completed','partial','interrupted'],true),'ready_pass_previous');
        if($prior['state']==='started'){
            monitor_price_require($now>=($prior['receipt']['deadline']??PHP_INT_MAX),'ready_pass_original_window');
            $prior['state']='interrupted';$prior['finished_at']=gmdate('c',$now);
        }
        // Append-only journal retains the entire prior pass and route intents.
        $state['ready_cycle_previous']=$prior;
    }
    $state['ready_cycle']=['id'=>$id,'receipt'=>$receipt,'state'=>'started','verify_bundle'=>$bundle];
    return $state;
}
function price_ready_pass_matches(array $state,array $receipt,?string $bundle=null):bool {
    try{$id=price_ready_pass_slot($receipt);}
    catch(RuntimeException|TypeError|JsonException){return false;}
    $cycle=$state['ready_cycle']??null;
    return is_array($cycle)&&($cycle['state']??null)==='started'
        &&($cycle['id']??null)===$id&&($cycle['receipt']??null)===$receipt
        &&($bundle===null||($cycle['verify_bundle']??null)===$bundle);
}
function price_ready_pass_finish(array $state,array $receipt,bool $partial,int $now):array {
    monitor_price_require(price_ready_pass_matches($state,$receipt),'ready_pass_changed');
    $state['ready_cycle']['state']=$partial?'partial':'completed';
    $state['ready_cycle']['finished_at']=gmdate('c',$now);
    return $state;
}

// A distinct, currently selected READY offer may carry the same or earlier
// observation time. Decision order, not observation order, gates admission.
// delivery_telegram checks the exact terminal original, public caption and both
// current feeds/READY again before durable intent. Never renew the old TTL.
function price_ready_reselected(array $state,array $receipt,array $price,string $bundle,int $now):bool {
    try{
        $tv=$price['tourvisor_hotel_id']??null;
        if(!is_int($tv)||$tv<1||($receipt['kind']??null)!=='ready-generation-v2'
            ||!price_ready_pass_matches($state,$receipt,$bundle)
            ||isset($state['telegram_pending'][$tv])||isset($state['telegram_verify'][$tv])
            ||isset($state['telegram_withdrawal'][$tv])||isset($state['xml_pending']))return false;
        $last=$state['telegram_confirmed'][$tv]??null;
        $at=monitor_hook_preflight_utc_time($last['at']??null);
        $start=monitor_hook_preflight_utc_time($receipt['started_at']??null);
        if($at===null||$start===null||$start<=$at||$start>$now
            ||!is_int($receipt['source_epoch']??null)||$receipt['source_epoch']>$start
            ||$receipt['source_epoch']<=$now-900||$now>=$receipt['admit_until']
            ||!price_ready_pass_sha($last['record_id']??null)||!price_ready_pass_sha($price['record_id']??null)
            ||$last['record_id']===$price['record_id']||!is_numeric($last['price']??null)||$last['price']<=0
            ||!isset($price['observed_at'],$last['observed_at']))return false;
        $before=monitor_price_time($last['observed_at']);$after=monitor_price_time($price['observed_at']);
        return $before<=$at&&$after<=$before&&$after>$now-129600;
    }catch(Throwable $e){return false;}
}

// Exact reselection already witnessed in two different READY generations.
// Only this ID and observation qualify. No journal rollback, timestamp refresh
// or fallback to an older generation. The original TTL still applies.
function price_ready_dubai_minimum(int $tv,array $last,array $price,int $now):bool {
    return $tv===68939 && ($last['price']??null)===85541
        && monitor_price_time($last['observed_at'])===1798385017
        && ($price['record_id']??null)==='f07462344c1bbdf757ad0cf9163ff7d5f1da4d3b83512a803a8586e085e83fcd'
        && ($price['price']??null)===85981 && ($price['offer']['departureDate']??null)==='2027-01-17'
        && monitor_price_time($price['observed_at'])===1798359612 && $now+65<1798359612+129600;
}

/** Same strict later READY decision contract, independent of raw observation chronology.
 * Only for previously completed target records, never for native/UNKNOWN recovery. */
function price_ready_reselection_current_decision(array $state,array $receipt,array $price,string $bundle,int $now):bool {
    try{
        $tv=$price['tourvisor_hotel_id']??null;
        if(!is_int($tv)||$tv<1||in_array($tv,[630,1582,2591,66860,68661],true)||($receipt['kind']??null)!=='ready-generation-v2'||!price_ready_pass_matches($state,$receipt,$bundle)
            ||isset($state['telegram_pending'][$tv])||isset($state['telegram_verify'][$tv])||isset($state['telegram_withdrawal'][$tv])||isset($state['xml_pending']))return false;
        $last=$state['telegram_confirmed'][$tv]??null;$at=monitor_hook_preflight_utc_time($last['at']??null);$start=monitor_hook_preflight_utc_time($receipt['started_at']??null);
        if($at===null||$start===null||$start<=$at||$start>$now||!is_int($receipt['source_epoch']??null)||$receipt['source_epoch']>$start||$receipt['source_epoch']<=$now-900||$now>=$receipt['admit_until']
            ||!price_ready_pass_sha($last['record_id']??null)||!price_ready_pass_sha($price['record_id']??null)||$last['record_id']===$price['record_id']||!is_numeric($last['price']??null)||$last['price']<=0||!isset($price['observed_at'],$last['observed_at']))return false;
        $before=monitor_price_time($last['observed_at']);$after=monitor_price_time($price['observed_at']);return $before<=$at&&$after<=$now&&$after>$now-129600;
    }catch(Throwable $e){return false;}
}

/** Build a new transition only after the stock current READY decision-order gate.
 * This function has no editor call site in the isolated prototype. The parent
 * must still revalidate current public caption, both feeds, registry and permit
 * immediately before persisting a typed pending intent. */
function price_ready_reselection_transition(array $state,array $receipt,array $price,array $row,array $publication,array $priorChild,array $targetChild,string $targetText,string $bundle,int $now):?array {
    try {
        $id=$price['tourvisor_hotel_id']??null;
        if(!is_int($id)||$id<1||($row['tourvisor_hotel_id']??null)!==$id||!price_ready_reselection_current_decision($state,$receipt,$price,$bundle,$now)
            ||isset($state['pending'])||isset($state['feed_batch'])||isset($state['telegram_ads']['pending'][$id])||isset($state['telegram_ads']['held'][$id]))return null;
        $mark=$state['telegram_confirmed'][$id]??null;$url=$row['posts']['telegram']??null;$p=$publication['snapshot']??null;
        if(!is_array($mark)||!is_array($p)||!is_string($url)||($publication['project_key']??null)!=='anytour'||($publication['platform']??null)!=='telegram'||($publication['state']??null)!=='sent'
            ||($p['post_url']??null)!==$url||($p['metadata']['monitor_price_record_id']??null)!==($mark['record_id']??null)||!is_string($p['text']??null)||$p['text']===$targetText)return null;
        $pub=$publication['publication_id']??null;$version=$publication['version_id']??null;
        if(!is_int($pub)||$pub<1||!is_int($version)||$version<1||!preg_match('~\Ahttps://t\.me/(?:anytour|any_toour)/([1-9][0-9]*)\z~D',$url,$mid)||(string)($publication['external_message_id']??'')!==$mid[1])return null;
        $prior=monitor_price_reselection_terminal($priorChild,$id,$mark['record_id'],$url,$pub);
        $target=monitor_price_reselection_terminal($targetChild,$id,$price['record_id'],$url,$pub);
        if($prior===null||$target===null||$target['version']>=$prior['version']||$prior['version']!==$version||$prior['caption_sha256']!==hash('sha256',$p['text']))return null;
        if($prior['operation']!=='commercial-monitor-price-h'.$id.'-'.$mark['record_id']&&($p['metadata']['source_event_id']??null)!==$prior['operation'].':telegram:'.$mid[1])return null;
        $start=monitor_hook_preflight_utc_time($receipt['started_at']??null);$confirmed=monitor_hook_preflight_utc_time($mark['at']??null);
        if($start===null||$confirmed===null)return null;
        $proof=['kind'=>'telegram-ready-reselection-v1','hotel'=>$id,'publication'=>$pub,'version'=>$version,'url'=>$url,'prior_record'=>$mark['record_id'],'prior_operation'=>$prior['operation'],'prior_receipt'=>$prior['receipt_sha256'],'target_receipt'=>$target['receipt_sha256'],'old_caption'=>$prior['caption_sha256'],'new_caption'=>hash('sha256',$targetText),'ready_generation'=>$receipt['generation'],'ready_receipt'=>$receipt['receipt_sha256'],'decision_started'=>$start,'prior_confirmed'=>$confirmed,'admit_until'=>$receipt['admit_until'],'expires_at'=>$price['offer']['expiresAt']];
        $op=monitor_price_reselection_admitted($price,$proof,$now);
        return $op===null?null:['operation'=>$op,'proof'=>$proof];
    }catch(Throwable $e){return null;}
}
