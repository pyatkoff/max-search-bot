<?php
declare(strict_types=1);
require_once __DIR__.'/monitor-price-vitrine-adapter-v2.php';

/** PRICE calculation has no registry editor, feed writer or journal appender.
 * It hands the SHA of one immutable file to the existing native publisher.
 * A file alone confers no authority to run that publisher. */
function price_minima_roster(bool $approved):array {
    $roster=json_decode(gzdecode(base64_decode(HOOK_ROSTER_GZIP_B64,true)),true,64,JSON_THROW_ON_ERROR)['rows'];
    $feed55Ids=[];
    hook_need(count($roster)===HOOK_ROSTER_COUNT&&count(array_unique(array_column($roster,'tourvisor_hotel_id')))===HOOK_ROSTER_COUNT,'hook_roster_scope_changed');
    if($approved){
        $packed=base64_decode(HOOK_FEED55_SCOPE_B64,true);
        $scope=is_string($packed)?gzdecode($packed,1048576):false;
        hook_need(is_string($scope)&&hash_equals(HOOK_FEED55_SCOPE_SHA256,hash('sha256',$scope)),'hook_feed55_source_changed_stop');
        $extra=json_decode($scope,true,64,JSON_THROW_ON_ERROR)['rows'];
        $feed55Ids=array_fill_keys(array_column($extra,'tourvisor_hotel_id'),true);
        $roster=array_merge($roster,$extra);
        hook_need(count($extra)===43&&count(array_unique(array_column($roster,'tourvisor_hotel_id')))===HOOK_ROSTER_COUNT+43,
            'hook_feed55_roster_changed_stop');
    }
    return [$roster,$feed55Ids];
}

function price_minima_path(string $journal,string $receipt):string {
    hook_need(preg_match('/^[a-f0-9]{64}$/D',$receipt)===1,'hook_native_receipt_changed');
    return $journal.'.minima-v1-'.$receipt.'.json';
}

/** Check the same native attempt index and exact held-journal generation on both sides. */
function price_minima_context(array $receipt,array $binding,array $history,array $rows,string $generation,
    DateTimeImmutable $day,int $now):array {
    $state=$history['state'];
    $pin=$history['pin'];
    $gate=monitor_hook_nightly_gate($state,$now,$receipt['collection_started_at'],$receipt['collector_run_id'],
        $history['attempted_runs'],$receipt);
    // A prior interrupted cycle must still reach the existing reconciliation
    // path. Calculating has no write authority. The publisher runs the full
    // gate again after reconciliation and can only append a new cycle if due.
    $prior=$state['nightly_cycle']??[];
    $recovery=$gate['blocked'] && in_array($gate['reason'],[
        'hook_pending_operation_requires_reconciliation','hook_nightly_original_attempt_unresolved'],true);
    hook_need(($gate['due'] || $recovery) && !isset($history['attempted_runs']['run:'.$receipt['collector_run_id']])
        && ($prior['collector_run_id']??null)!==$receipt['collector_run_id']
        && ($prior['native_receipt_sha256']??null)!==$receipt['receipt_sha256']
        && $pin['bytes']>0 && $history['trailing_blank_lines']===0 && $generation!==''
        && $receipt['receipt_sha256']===$binding['receipt_sha256'],'price_minima_not_due');
    $end=monitor_price_time($receipt['finished_at']);
    hook_need($end<=$now && $now<$end+600,'hook_native_writer_start_elapsed');
    return ['schema'=>1,'receipt_sha256'=>$receipt['receipt_sha256'],'collector_run_id'=>$receipt['collector_run_id'],
        'finished_at'=>$end,'workflow_sha'=>$binding['workflow_sha'],'bundle_sha256'=>$binding['bundle_sha256'],
        'policy_sha256'=>$binding['standing_policy_sha256'],'journal'=>$pin,'generation'=>$generation,
        'day'=>$day->format('Y-m-d'),'roster_sha256'=>hash('sha256',json_encode($rows,JSON_THROW_ON_ERROR))];
}

function price_minima_calculate(array $rows,array $state,array $receipt,DateTimeImmutable $day,int $cutoff,bool $ads=false):array {
    $wanted=$entries=[];
    $route=delivery_route_reader($cutoff,[],$ads ? ($state['telegram_ads']??[]) : []);
    $ordered=monitor_hook_order(monitor_hook_order($rows,$state['completed']),$state['delivery_scanned']??[]);
    foreach($ordered as $row){
        $tv=$row['tourvisor_hotel_id'];
        // A held address is rechecked by the writer. New permission is never inferred here.
        if(delivery_held($state,$tv) && delivery_legacy_scope($state,$row,$receipt,$route)===null){
            $entries[$tv]=['held'=>true];
            continue;
        }
        $wanted[]=$row;
    }
    $read=static function(string $url)use($cutoff):string {
        // Includes a 12 s transport limit and the existing 1 s kill grace.
        if(time()+15>=$cutoff)throw new RuntimeException('hook_http_read_failed');
        return hook_retained_source($url);
    };
    // Try all full batches before spending the same budget on smaller
    // groups. Each failed full batch has 25 IDs except possibly the last,
    // so chunks of five never cross an original batch boundary.
    $retry=[];
    $pending=$wanted;
    foreach([25,5] as $size){
        $split=[];
        foreach(array_chunk($pending,$size) as $batch){
            $ids=array_column($batch,'tourvisor_hotel_id');
            $snapshots=time()+15<$cutoff ? hook_snapshot_batch($ids,$day,$read,true):[];
            // Only a transport failure produces an explicit all-null batch.
            // Never split skipped, rejected or successfully read observations.
            if($snapshots===array_fill_keys($ids,null)){
                if(count($batch)>5)array_push($split,...$batch);
                elseif(count($batch)>1)foreach($batch as $row)$retry[$row['tourvisor_hotel_id']]=$row;
            }
            // Replace failed slots in place, preserving the original roster order.
            foreach(delivery_select_minima($batch,$snapshots) as $tv=>$entry)$entries[$tv]=$entry;
        }
        $pending=$split;
    }
    $offers=$unread=0;
    foreach($entries as $entry){
        if($entry===null)$unread++;
        if(isset($entry['minimum']))$offers++;
    }
    hook_need(count($entries)===count($rows) && $unread<count($wanted),'price_minima_no_source');
    // Finish the normal pass first. Isolate at most ten IDs in the retained
    // archive, once each, within 30 s and with extra headroom for handoff.
    $until=min($cutoff-15,time()+30);
    foreach(array_slice($retry,0,10,true) as $tv=>$row){
        if(time()+15>=$until)break;
        $single=hook_snapshots([$row],$day,$read,true);
        $entry=delivery_select_minima([$row],$single)[$tv];
        if($entry===null)continue;
        $entries[$tv]=$entry;
        $unread--;
        if(isset($entry['minimum']))$offers++;
    }
    return ['entries'=>$entries,'offers'=>$offers,'unread'=>$unread];
}

function price_minima_read(string $path,string $sha,int $owner):string {
    clearstatcache(true,$path);
    hook_need(preg_match('/^[a-f0-9]{64}$/D',$sha)===1 && is_file($path) && !is_link($path)
        && realpath($path)===$path,'price_minima_missing');
    $f=fopen($path,'rb');
    hook_need(is_resource($f),'price_minima_missing');
    try{
        $a=fstat($f);
        hook_need($a['nlink']===1 && $a['uid']===$owner && ($a['mode']&0777)===0600
            && $a['size']>0 && $a['size']<=16000000,'price_minima_invalid');
        $raw=stream_get_contents($f,16000001);
        clearstatcache(true,$path);
        $b=lstat($path);
        foreach(['dev','ino','size','uid','nlink','mode','mtime','ctime'] as $k){
            hook_need($a[$k]===($b[$k]??null),'price_minima_changed');
        }
        hook_need(is_string($raw) && strlen($raw)===$a['size'] && hash_equals($sha,hash('sha256',$raw)),
            'price_minima_changed');
        return $raw;
    }finally{fclose($f);}
}

function price_minima_store(string $path,array $doc,int $owner):string {
    $raw=json_encode($doc,JSON_PRESERVE_ZERO_FRACTION|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    hook_need(strlen($raw)<=16000000 && !file_exists($path) && !is_link($path),'price_minima_exists_or_oversize');
    $f=fopen($path,'xb');
    hook_need(is_resource($f),'price_minima_not_created');
    try{
        hook_need(fwrite($f,$raw)===strlen($raw) && fflush($f) && fsync($f),'price_minima_not_saved');
    }finally{fclose($f);}
    $sha=hash('sha256',$raw);
    hook_need(price_minima_read($path,$sha,$owner)===$raw,'price_minima_changed');
    return $sha;
}

/** Never recompute on cache miss. Never replace a stale offer with another record. */
function price_minima_validate(array $doc,array $context,array $rows,int $now):Closure {
    hook_need(($doc['context']??null)===$context && is_int($doc['started_at']??null)
        && is_int($doc['finished_at']??null) && $doc['started_at']>=$context['finished_at']
        && $doc['started_at']<=$doc['finished_at'] && $doc['finished_at']<=$now
        && $now<$context['finished_at']+600 && is_array($doc['entries']??null)
        && count($doc['entries'])===count($rows),'price_minima_stale_or_changed');
    $entries=$doc['entries'];
    $offers=$unread=0;
    foreach($rows as $row){
        $tv=$row['tourvisor_hotel_id'];
        hook_need(array_key_exists($tv,$entries),'price_minima_roster_changed');
        $entry=$entries[$tv];
        if($entry===null){$unread++;continue;}
        if($entry===['held'=>true] || (isset($entry['deferred']) && count($entry)===1
            && (in_array($entry['deferred'],['no_fresh_observation','delivery_unavailable'],true) || monitor_hook_fixed_child_error($entry['deferred'])!==null)))continue;
        hook_need(isset($entry['snapshot'],$entry['minimum']),'price_minima_invalid');
        $offers++;
        try{
            hook_need(monitor_price_observation($entry['snapshot'],$tv,$now)===$entry['minimum'],'price_minima_changed');
        }catch(RuntimeException $e){
            if($e->getMessage()!=='monitor_price_expired')throw $e;
            $entries[$tv]=['deferred'=>'monitor_price_expired'];
        }
    }
    hook_need($offers===$doc['offers'] && $unread===$doc['unread'],'price_minima_invalid');
    return static function(array $batch)use($entries):array {
        $result=[];
        foreach($batch as $row){
            $tv=$row['tourvisor_hotel_id'];
            hook_need(array_key_exists($tv,$entries),'price_minima_roster_changed');
            $result[$tv]=$entries[$tv];
        }
        return $result;
    };
}

/** Retain the exact already-authorized receipt in the handoff so a new
 * collector tick cannot invalidate a writer waiting to acquire its own lock. */
function price_minima_retained_receipt(array $doc,string $expected):string {
    $raw=$doc['receipt_json']??null;
    hook_need(is_string($raw)&&strlen($raw)>0&&strlen($raw)<=262144
        &&hash_equals($expected,hash('sha256',$raw)),'price_minima_receipt_changed');
    hook_need(is_string($doc['vitrine_generation']??null)&&preg_match('/\A[a-f0-9]{64}\z/D',$doc['vitrine_generation'])===1,
        'price_minima_generation_missing');
    return $raw;
}
function price_minima_read_retained_receipt(string $expected,string $sha):string {
    $path='/var/www/anytoour/data/channel-post-operations/monitor-price-after-collection-v1.jsonl';
    hook_need(realpath($path)===$path&&!is_link($path)&&is_file($path),'hook_journal_identity_changed_stop');
    $owner=fileowner($path);hook_need(is_int($owner),'hook_journal_identity_changed_stop');
    $raw=price_minima_read(price_minima_path($path,$expected),$sha,$owner);
    $doc=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
    return price_minima_retained_receipt($doc,$expected);
}

/** One separate read-only phase, before the writer acquires its own permit. */
function price_minima_prepare(array $argv,int $started):array {
    $begin=hrtime(true);
    hook_need(count($argv)===5 && preg_match('/^[a-f0-9]{64}$/D',$argv[2])===1
        && preg_match('/^[a-f0-9]{40}$/D',$argv[3])===1 && preg_match('/^[a-f0-9]{64}$/D',$argv[4])===1
        && !getenv('ANYTOUR_MONITOR_COLLECTION_STARTED_AT') && !getenv('ANYTOUR_MONITOR_COLLECTOR_RUN_ID')
        && getenv('ANYTOUR_MONITOR_HOOK_INSPECT')!=='1' && defined('HOOK_ROSTER_GZIP_B64'),'hook_argument_invalid');
    umask(0077);
    $receipt=hook_native_receipt($argv[2],$started,true,$raw,true);
    $installed=hook_runtime();
    $binding=['receipt_sha256'=>$argv[2],'workflow_sha'=>$argv[3],'standing_policy_sha256'=>$argv[4],
        'bundle_sha256'=>hash_file('sha256',__FILE__),'receipt_cutoff'=>monitor_price_time($receipt['finished_at'])+600];
    $lease=hook_native_require_window($binding,'hook_native_authority',$permit);
    $approved=($permit['feed55_approved']??false)===true;
    $path='/var/www/anytoour/data/channel-post-operations/monitor-price-after-collection-v1.jsonl';
    hook_need(realpath($path)===$path&&!is_link($path),'hook_journal_identity_changed_stop');
    $lock=fopen($path,'rb');
    // Keep the existing exclusion for original-child reads, even though we cannot append.
    hook_need(is_resource($lock)&&flock($lock,LOCK_EX|LOCK_NB),'hook_already_running');
    try{
        $target=price_minima_path($path,$argv[2]);
        hook_need(!file_exists($target) && !is_link($target),'price_minima_exists_or_oversize');
        $generation=monitor_hook_journal_generation($lock,$path);
        $history=monitor_hook_prepared_history($lock,$path,$binding['bundle_sha256']);
        hook_need($generation!==null && $history!==null,'price_minima_journal_not_ready');
        [$rows]=price_minima_roster($approved);
        $day=new DateTimeImmutable('today',new DateTimeZone('Europe/Moscow'));
        $context=price_minima_context($receipt,$binding,$history,$rows,$generation,$day,time());
        // Reserve transport and handoff time inside the original 600 s limit.
        $ads=($permit['telegram_ads']??false)===true;
        $ids=array_column($rows,'tourvisor_hotel_id');
        $ready=price_vitrine_db_snapshot(v2_data_db(),$ids,time());
        $result=price_vitrine_calculation_result($ready,$ids);
        $expiry=hook_native_require_window($binding,'hook_native_authority',$confirmed);
        hook_need((($confirmed['telegram_ads']??false)===true)===$ads,'telegram_scope_changed_stop');
        hook_need((($confirmed['feed55_approved']??false)===true)===$approved,'hook_feed55_scope_changed_stop');
        hook_need(hook_runtime()===$installed && hash_file('sha256',__FILE__)===$binding['bundle_sha256']
            && hash_equals($argv[2],hash('sha256',$raw))
            && monitor_hook_journal_generation($lock,$path)===$generation,
            'price_minima_changed');
        hook_need(time()+15<min($lease,$expiry) && $day==new DateTimeImmutable('today',$day->getTimezone()),
            'hook_native_writer_start_elapsed');
        $doc=['started_at'=>$started,'finished_at'=>time(),'context'=>$context,'receipt_json'=>$raw]+$result;
        price_minima_retained_receipt($doc,$argv[2]);
        price_minima_validate($doc,$context,$rows,time());
        $sha=price_minima_store($target,$doc,fstat($lock)['uid']);
        return ['receipt_sha256'=>$argv[2],'snapshot_sha256'=>$sha,'bundle_sha256'=>$binding['bundle_sha256'],
            'workflow_sha'=>$argv[3],'policy_sha256'=>$argv[4],'records'=>count($rows),'offers'=>$result['offers'],
            'unread'=>$result['unread'],'calculation_ms'=>(int)round((hrtime(true)-$begin)/1000000)];
    }finally{flock($lock,LOCK_UN);fclose($lock);}
}

/** Called after independent writer authorization, before recovery or any attempt marker. */
function price_minima_open(string $path,$lock,array $history,array $binding,array $receipt,bool $approved,string $sha,?string &$vitrineGeneration=null):Closure {
    [$rows]=price_minima_roster($approved);
    $day=new DateTimeImmutable('today',new DateTimeZone('Europe/Moscow'));
    $generation=monitor_hook_journal_generation($lock,$path);
    hook_need($generation!==null,'price_minima_journal_not_ready');
    $context=price_minima_context($receipt,$binding,$history,$rows,$generation,$day,time());
    $raw=price_minima_read(price_minima_path($path,$receipt['receipt_sha256']),$sha,fstat($lock)['uid']);
    $doc=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
    price_minima_retained_receipt($doc,$receipt['receipt_sha256']);
    $vitrineGeneration=$doc['vitrine_generation'];
    return price_minima_validate($doc,$context,$rows,time());
}
