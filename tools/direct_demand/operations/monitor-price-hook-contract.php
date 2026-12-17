<?php
declare(strict_types=1);
require_once __DIR__.'/monitor-price-contract.php';

/** Physical journal receipt from the independent server readback, run 46723587368. */
const MONITOR_TV1582_GLOBAL_BYTES = 3261439161;
const MONITOR_TV1582_GLOBAL_LINES = 18575;
const MONITOR_TV1582_GLOBAL_SHA = 'a18793ad4f28d1107441182f44c5b6648b97a0ba0f104a850d86c8fd430d4ecc';
const MONITOR_TV1582_GLOBAL_TAIL = '73085c72ad4ffba3588f9622086f976a5e25a616b11b4fa11d9a4ac608867585';
const MONITOR_TV1582_OPERATION = 'commercial-monitor-price-h1582-090be3192ced4be979d94452c63d3243001b8f871e49b24dc7704d79ccd6d943';
const MONITOR_TV1582_RUN = '46557339098';

function monitor_tv1582_original_cycle(array $cycle):bool {
    return ($cycle['collector_run_id']??null)===MONITOR_TV1582_RUN && ($cycle['night_date']??null)==='2026-12-01'
        && ($cycle['state']??null)==='started' && ($cycle['budget_seconds']??null)===1800
        && ($cycle['finish_reserve_seconds']??null)===300
        && monitor_hook_preflight_cycle_identity_valid(monitor_hook_preflight_cycle_identity($cycle));
}

function monitor_tv1582_start_history(array $state):array {
    $pending=$state['pending']??null;
    monitor_price_require(($state['schema']??null)===1 && is_array($state['nightly_cycle']??null)
        && monitor_tv1582_original_cycle($state['nightly_cycle']) && is_array($pending)
        && ($pending['operation']??null)===MONITOR_TV1582_OPERATION && ($pending['tourvisor_hotel_id']??null)===1582
        && ($pending['phase']??null)==='post_started' && ($pending['child_failure']['exit_code']??null)===2
        && ($pending['child_failure']['error']??null)==='max_read_failed','hook_tv1582_original_pending_changed');
    return ['stage'=>'post_started','previous'=>$state,'files'=>[],'feed_operation'=>null,
        'feed_failure_seen'=>false,'offset'=>MONITOR_TV1582_GLOBAL_BYTES];
}

function monitor_tv1582_feed_operation_valid($operation):bool {
    if(!is_string($operation) || !preg_match('/\Acommercial-channel-hotel-feeds-([0-9]{8})-update[0-9]+\z/D',$operation,$m))return false;
    $date=DateTimeImmutable::createFromFormat('!Ymd',$m[1],new DateTimeZone('UTC'));
    return $date!==false && $date->format('Ymd')===$m[1] && $operation===monitor_hook_feed_operation(MONITOR_TV1582_OPERATION,$m[1]);
}

function monitor_tv1582_file_hashes(array $files):array {
    $names=['hotel-posts-telegram.xml','hotel-posts-max.xml','hotel-posts-all.xml'];
    monitor_price_require(array_keys($files)===[0,1,2],'hook_tv1582_feed_files_changed');
    $hashes=[];
    foreach($names as $i=>$name){
        $file=$files[$i];
        monitor_price_require(is_array($file) && array_keys($file)===['name','sha256','bytes','rows','expected_previous_sha256']
            && $file['name']===$name && is_int($file['bytes']) && $file['bytes']>0 && $file['bytes']<=4000000
            && is_int($file['rows']) && $file['rows']>0 && is_string($file['sha256'])
            && preg_match('/\A[a-f0-9]{64}\z/D',$file['sha256'])===1 && is_string($file['expected_previous_sha256'])
            && preg_match('/\A[a-f0-9]{64}\z/D',$file['expected_previous_sha256'])===1,'hook_tv1582_feed_files_changed');
        $hashes[$name]=$file['sha256'];
    }
    return $hashes;
}

function monitor_tv1582_cycle_proof(array $cycle,string $feedOperation,array $hashes):array {
    return ['operation'=>MONITOR_TV1582_OPERATION,'readback_run'=>'46723587368','readback_job'=>'142916260297',
        'global_prefix_sha256'=>MONITOR_TV1582_GLOBAL_SHA,
        'child_prefix_sha256'=>'faf19be49c5659c9c4aaa53f17ab47956b3e2c8033f39f29bc35153d51c3a059',
        'manifest_sha256'=>'7ad09022bbf0f7a68e652036770f8a3d622b4c6e7aa1a2c548296bc9a63f9770',
        'original_cycle_sha256'=>hash('sha256',json_encode($cycle,JSON_THROW_ON_ERROR)),
        'feed_operation'=>$feedOperation,'feed_sha256'=>$hashes];
}

/** Shape validation for the gate. The history reader separately authenticates the complete transition. */
function monitor_tv1582_cycle_valid(array $cycle):bool {
    if(($cycle['state']??null)!=='interrupted_reconciled' || ($cycle['collector_run_id']??null)!==MONITOR_TV1582_RUN)return false;
    $proof=$cycle['recovery']??null;
    $at=monitor_hook_preflight_utc_time($cycle['reconciled_at']??null);
    unset($cycle['recovery'],$cycle['reconciled_at']);
    $cycle['state']='started';
    if(!monitor_tv1582_original_cycle($cycle) || $at===null || $at<monitor_price_time($cycle['started_at'])
        || !is_array($proof) || !monitor_tv1582_feed_operation_valid($proof['feed_operation']??null))return false;
    $hashes=$proof['feed_sha256']??null;
    if(!is_array($hashes) || array_keys($hashes)!==['hotel-posts-telegram.xml','hotel-posts-max.xml','hotel-posts-all.xml'])return false;
    foreach($hashes as $sha)if(!is_string($sha)||preg_match('/\A[a-f0-9]{64}\z/D',$sha)!==1)return false;
    return $proof===monitor_tv1582_cycle_proof($cycle,$proof['feed_operation'],$hashes);
}

/** Close the collector attempt while retaining the partially applied hotel operation. */
function monitor_tv1582_hold_superseded(array $track,array $proof,int $now):array {
    $state=$track['previous'];
    $cycle=$state['nightly_cycle'];
    monitor_price_require($track['stage']==='post_started' && !isset($state['tv1582_hold'])
        && monitor_tv1582_original_cycle($cycle)
        && $now>=monitor_price_time($cycle['started_at'])
        && array_keys($proof)===['replacement_record','child_sha256','max_version','telegram_version']
        && preg_match('/\A[a-f0-9]{64}\z/D',$proof['replacement_record']??'')===1
        && $proof['replacement_record']!==substr(MONITOR_TV1582_OPERATION,-64)
        && $proof['child_sha256']==='faf19be49c5659c9c4aaa53f17ab47956b3e2c8033f39f29bc35153d51c3a059' && $proof['max_version']===19357 && $proof['telegram_version']===18662,
        'hook_tv1582_superseded_proof_invalid');
    $state['tv1582_hold']=['pending'=>$state['pending'],'proof'=>$proof,'verified_at'=>gmdate('c',$now)];
    $state['pending']=null;
    $cycle['state']='interrupted_superseded';
    $cycle['tv1582_hold']=$state['tv1582_hold'];
    $state['nightly_cycle']=$cycle;
    return $state;
}

/** The stock writer appends complete state snapshots. Every unrelated field must remain identical. */
function monitor_tv1582_advance_history(array $track,array $next):array {
    $previous=$track['previous'];
    $pending=$next['pending']??null;
    $expected=$previous;
    if($track['stage']==='post_started' && ($next['nightly_cycle']['state']??null)==='interrupted_superseded'){
        $proof=$next['tv1582_hold']['proof']??[];
        $at=monitor_hook_preflight_utc_time($next['tv1582_hold']['verified_at']??null);
        monitor_price_require(is_array($proof)&&$at!==null,'hook_tv1582_superseded_proof_invalid');
        $expected=monitor_tv1582_hold_superseded($track,$proof,$at);
        $track['stage']='closed';
    }elseif($track['stage']==='post_started'){
        monitor_price_require(is_array($pending) && ($pending['phase']??null)==='feed_started'
            && monitor_tv1582_feed_operation_valid($pending['feed_operation']??null)
            && is_array($pending['files']??null),'hook_tv1582_feed_start_changed');
        monitor_tv1582_file_hashes($pending['files']);
        $expected['pending']['phase']='feed_started';
        $expected['pending']['feed_operation']=$pending['feed_operation'];
        $expected['pending']['files']=$pending['files'];
        $track['feed_operation']=$pending['feed_operation'];
        $track['files']=$pending['files'];
        $track['stage']='feed_started';
    }elseif($track['stage']==='feed_started' && $pending!==null){
        $failure=$pending['child_failure']??null;
        monitor_price_require(!$track['feed_failure_seen'] && is_array($failure)
            && array_keys($failure)===['exit_code','error'] && is_int($failure['exit_code']) && $failure['exit_code']!==0
            && ($failure['error']===null || monitor_hook_fixed_child_error($failure['error'])===$failure['error']),
            'hook_tv1582_feed_failure_changed');
        $expected['pending']['child_failure']=$failure;
        $track['feed_failure_seen']=true;
    }elseif($track['stage']==='feed_started'){
        $done=$next['completed'][1582]??null;
        monitor_price_require(is_array($done) && array_keys($done)===['operation','at','feed_operation']
            && $done['operation']===MONITOR_TV1582_OPERATION && monitor_hook_preflight_utc_time($done['at'])!==null
            && monitor_price_time($done['at'])>=monitor_price_time($previous['nightly_cycle']['started_at'])
            && $done['feed_operation']===$track['feed_operation'],'hook_tv1582_completion_changed');
        $expected['pending']=null;
        $expected['completed'][1582]=$done;
        $track['stage']='feed_completed';
    }elseif($track['stage']==='feed_completed'){
        $closed=$next['nightly_cycle']??null;
        monitor_price_require(is_array($closed) && monitor_tv1582_cycle_valid($closed),'hook_tv1582_cycle_changed');
        $expected['nightly_cycle']=monitor_tv1582_closed_cycle($track,monitor_price_time($closed['reconciled_at']));
        $track['stage']='closed';
    }else{
        throw new RuntimeException('hook_tv1582_history_transition_changed');
    }
    monitor_price_require($next===$expected,'hook_tv1582_unrelated_state_changed');
    $track['previous']=$next;
    return $track;
}

function monitor_tv1582_closed_cycle(array $track,int $now):array {
    $state=$track['previous'];
    $cycle=$state['nightly_cycle'];
    monitor_price_require($track['stage']==='feed_completed' && $now>=monitor_price_time($state['completed'][1582]['at']),
        'hook_tv1582_completion_unverified');
    $proof=monitor_tv1582_cycle_proof($cycle,$track['feed_operation'],monitor_tv1582_file_hashes($track['files']));
    $cycle['state']='interrupted_reconciled';
    $cycle['recovery']=$proof;
    $cycle['reconciled_at']=gmdate('c',$now);
    return $cycle;
}

function monitor_tv1582_history_stage(array $history):?string {
    $track=$history['tv1582']??null;
    if(!is_array($track) || $track['stage']==='closed')return null;
    monitor_price_require(($history['trailing_blank_lines']??0)===0 && $track['previous']===($history['state']??null),
        'hook_tv1582_history_state_changed');
    return $track['stage'];
}

/** Preserve the original full read receipt. Read only strict appends produced under the same lock. */
function monitor_tv1582_history_after($lock,array $history):array {
    monitor_price_require(monitor_tv1582_history_stage($history)!==null,'hook_tv1582_history_unverified');
    $track=$history['tv1582'];
    monitor_price_require(fseek($lock,$track['offset'])===0,'hook_tv1582_journal_read_failed');
    $count=0;
    while(($line=fgets($lock,4000002))!==false){
        monitor_price_require(++$count<=4 && $line!=="\n" && str_ends_with($line,"\n"),'hook_tv1582_journal_suffix_invalid');
        $next=json_decode($line,true,64,JSON_THROW_ON_ERROR);
        monitor_price_require(is_array($next),'hook_tv1582_journal_suffix_invalid');
        $track=monitor_tv1582_advance_history($track,$next);
        $track['offset']+=strlen($line);
    }
    monitor_price_require(feof($lock) && ftell($lock)===$track['offset'],'hook_tv1582_journal_read_failed');
    $history['state']=$track['previous'];
    $history['tv1582']=$track;
    return $history;
}

function monitor_tv1582_history_files(array $history):array {
    monitor_price_require(in_array(monitor_tv1582_history_stage($history),['feed_started','feed_completed'],true),
        'hook_tv1582_feed_files_unavailable');
    return $history['tv1582']['files'];
}

function monitor_tv1582_close_cycle(array $history,int $now,array $verifiedFiles):array {
    monitor_price_require(monitor_tv1582_history_stage($history)==='feed_completed','hook_tv1582_completion_unverified');
    $hashes=monitor_tv1582_file_hashes(monitor_tv1582_history_files($history));
    ksort($hashes);ksort($verifiedFiles);
    monitor_price_require($hashes===$verifiedFiles,'hook_tv1582_feed_readback_changed');
    $state=$history['state'];
    $state['nightly_cycle']=monitor_tv1582_closed_cycle($history['tv1582'],$now);
    return $state;
}

/** Pure preparation for the existing editor; no search, transport or storage. */
function monitor_hook_draft(string $template,array $price):string {
    $slot='💰 [Минимальная актуальная цена тура — подтвердить перед выпуском]';
    $terms='[Город вылета · даты · ночи · состав туристов · номер · питание · время проверки]';
    monitor_price_require(substr_count($template,$slot)===1&&substr_count($template,$terms)===1,'hook_template_changed');
    $o=$price['offer'];$n=$o['nights'];
    $night=$n>=11&&$n<=14?'ночей':($n%10===1?'ночь':(in_array($n%10,[2,3,4],true)?'ночи':'ночей'));
    $money=number_format((float)$o['price'],floor((float)$o['price'])===(float)$o['price']?0:2,',',' ');
    if(str_contains($money,','))$money=rtrim(rtrim($money,'0'),',');
    $block='💰 От '.$money." ₽ за двоих\n✈️ Вылет из Москвы ".implode('.',array_reverse(explode('-',$o['departureDate']))).' · '.$n.' '.$night."\n👥 2 взрослых\n🛏 ".$o['roomType']."\n🍽 ".monitor_price_meals()[$o['mealId']];
    $stamp=(new DateTimeImmutable($price['observed_at']))->setTimezone(new DateTimeZone('Europe/Moscow'))->format('d.m.Y, H:i');
    $lines=explode("\n",$template);
    foreach($lines as $i=>$line)if($i>=2&&preg_match('/all\s*inclusive|вс[её]\s+включено/iu',$line))unset($lines[$i]);
    $text=str_replace([$slot,$terms],[$block,'Цена найдена мониторингом '.$stamp.' МСК. Стоимость и наличие могут измениться.'],implode("\n",$lines));
    $text=preg_replace('/\n{3,}/',"\n\n",$text);monitor_price_validate_text($text,$price);return $text;
}

/** An explicit two-channel editorial baseline is exact, never a blanket manual-edit waiver. */
function monitor_hook_caption_correction_allowed(array $publication,array $row,string $platform):bool {
    $baselines=$row['caption_correction_baseline']??null;
    if(!is_array($baselines)||count($baselines)!==2||!isset($baselines['max'],$baselines['telegram'])
        ||!in_array($platform,['max','telegram'],true))return false;
    foreach($baselines as $baseline){
        if(!is_array($baseline)||count($baseline)!==4
            ||!is_int($baseline['publication_id']??null)||$baseline['publication_id']<=0
            ||!is_int($baseline['version_id']??null)||$baseline['version_id']<=0
            ||!is_string($baseline['text_sha256']??null)||preg_match('/\A[a-f0-9]{64}\z/D',$baseline['text_sha256'])!==1
            ||!is_string($baseline['operation']??null)||preg_match('/\Acommercial-[a-z0-9-]+-v[1-9][0-9]*\z/D',$baseline['operation'])!==1)return false;
    }
    if($baselines['max']['operation']!==$baselines['telegram']['operation']
        ||$baselines['max']['publication_id']===$baselines['telegram']['publication_id'])return false;
    $baseline=$baselines[$platform];$s=$publication['snapshot']??[];
    return $baseline['publication_id']===(int)($publication['publication_id']??0)
        &&$baseline['version_id']===(int)($publication['version_id']??0)
        &&is_string($s['text']??null)&&hash_equals($baseline['text_sha256'],hash('sha256',$s['text']))
        &&($s['metadata']['caption_correction_operation']??null)===$baseline['operation'];
}

/** A later automated edit still needs its completed original monitor journal. */
function monitor_hook_caption_allowed(array $publication,array $row,string $platform,?array $prior):bool {
    $s=$publication['snapshot']??[];$hash=hash('sha256',$s['text']??'');
    $record=$s['metadata']['monitor_price_record_id']??null;
    if($record===null&&array_key_exists('caption_proof',$row))return monitor_price_caption_initial_caption_matches($publication,$row,$platform);
    if($record===null&&array_key_exists('legacy_proof',$row))return monitor_price_legacy_initial_caption_matches($publication,$row,$platform);
    if($record===null)return !array_key_exists('caption_correction_baseline',$row)
        &&hash_equals($row['expected_text_sha256'][$platform],$hash);
    if(!is_string($record)||!preg_match('/\A[a-f0-9]{64}\z/D',$record)||!$prior||($prior['complete']??false)!==true
        ||($prior['operation']??'')!=='commercial-monitor-price-h'.$row['tourvisor_hotel_id'].'-'.$record
        ||($prior['feed_binding']??null)!==$row['feed_binding'])return false;
    foreach($prior['posts']??[] as $post){$r=$post['receipt']??[];
        if(($post['state']??'')==='confirmed'&&($r['platform']??'')===$platform){
            if(($r['publication_id']??null)!==(int)($publication['publication_id']??0)
                ||($r['message_id']??null)!==($publication['external_message_id']??null)||($r['post_url']??null)!==($s['post_url']??null)
                ||($r['existing_message_reused']??false)!==true||($r['body_photo_button_verified']??false)!==true)return false;
            if(($r['version_id']??null)===(int)($publication['version_id']??0)
                &&($r['text_sha256']??null)===$hash&&($r['text']??null)===($s['text']??null))return true;
            // Preserve the old price proof; never admit an absent, UNKNOWN or corrupt journal.
            return ($r['state']??null)==='sent'&&is_int($r['version_id']??null)&&$r['version_id']>0
                &&is_string($r['text']??null)&&is_string($r['text_sha256']??null)
                &&hash_equals(hash('sha256',$r['text']),$r['text_sha256'])
                &&($r['monitor_price']['record_id']??null)===$record
                &&monitor_hook_caption_correction_allowed($publication,$row,$platform);
        }
    }return false;
}

function monitor_hook_feed_operation(string $postOperation,string $date):string {
    // Stable across retries; within the existing feed writer's operation grammar.
    return 'commercial-channel-hotel-feeds-'.$date.'-update'.(string)hexdec(substr(hash('sha256',$postOperation),0,14));
}

function monitor_hook_source(array $payload,int $tv,string $url):array {
    monitor_price_require(($payload['ok']??false)===true,'hook_monitor_read_failed');
    $items=$payload['items']??[];$matches=array_values(array_filter($items,static fn($x)=>($x['tourvisorHotelId']??null)===$tv));
    monitor_price_require(count($matches)===1,'hook_monitor_identity_missing');
    unset($payload['ok'],$payload['items']);$payload['item']=$matches[0];$payload['sourceUrl']=$url;return $payload;
}

/** Oldest successful edit last; unprocessed hotels cannot starve behind the pilot. */
function monitor_hook_order(array $rows,array $completed):array {
    usort($rows,static function(array $a,array $b)use($completed):int{
        $aAt=strtotime($completed[$a['tourvisor_hotel_id']]['at']??'1970-01-01T00:00:00Z');
        $bAt=strtotime($completed[$b['tourvisor_hotel_id']]['at']??'1970-01-01T00:00:00Z');
        return ($aAt<=>$bAt)?:($a['tourvisor_hotel_id']<=>$b['tourvisor_hotel_id']);
    });return $rows;
}

function monitor_hook_known_failure(array $row,array $price):?string {
    foreach($row['known_failures']??[] as $failure){
        if($failure['tour_id']===$price['tour_id']&&strtotime($failure['at'])>=strtotime($price['observed_at']))return $failure['reason'];
    }return null;
}


/** A child error is a fixed code only; never retain its stdout, stderr or provider body. */
function monitor_hook_fixed_child_error($value):?string {
    return is_string($value)&&preg_match('/\A[a-z][a-z0-9_]{1,100}\z/D',$value)===1?$value:null;
}
/** Keep the bounded read-only preflight, without expanding any local failure admission. */
function monitor_hook_child_failure(int $exit,array $result):array {
    $failure=['exit_code'=>$exit,'error'=>monitor_hook_fixed_child_error($result['error']??null)];
    if(is_array($result['channel_preflight']??null)){
        $preflight=$result['channel_preflight'];
        $failure['channel_preflight']=monitor_price_channel_preflight(is_string($preflight['platform']??null)?$preflight['platform']:'',$preflight);
    }
    return $failure;
}
/** Global channel failures stop this pass; a typed error alone is never a no-write proof. */
function monitor_hook_channel_preflight_failure(array $failure):bool {
    $p=$failure['channel_preflight']??null;
    if(array_keys($failure)!==['exit_code','error','channel_preflight']||($failure['exit_code']??null)!==2||!is_array($p)
        ||!in_array($failure['error']??null,['provider_channel_preflight_unavailable','provider_channel_permission_denied','provider_channel_identity_mismatch'],true)
        ||!in_array($p['platform']??null,['max','telegram'],true)||!in_array($p['state']??null,['unknown','requires_attention'],true)
        ||$p!==monitor_price_channel_preflight($p['platform'],$p)||($p['error']??null)!==$failure['error']
        ||!is_int($p['request_count']??null)||$p['request_count']<0||$p['request_count']>5||($p['write_attempts']??null)!==0
        ||($p['receipt_valid']??null)!==true||($p['http_results_truncated']??null)!==false||!is_array($p['http_results']??null)||!array_is_list($p['http_results'])
        ||count($p['http_results'])!==$p['request_count'])return false;
    foreach($p['http_results'] as $http){
        if(!is_array($http)||array_keys($http)!==['operation','http','transport_error']
            ||!in_array($http['operation'],['bot_identity','channel_rights','channel_type'],true)
            ||!is_int($http['http'])||$http['http']<0||$http['http']>599||!is_bool($http['transport_error']))return false;
    }
    return true;
}
/** Hotel-local preflight failures only. Runtime/schema/channel/auth gates stay closed. */
function monitor_hook_local_preflight_failure(array $failure):bool {
    return ($failure['exit_code']??null)===2&&in_array($failure['error']??null,[
        'monitor_price_expired','canonical_original_receipt_missing','canonical_original_receipt_mismatch',
        'existing_publication_identity_changed','monitor_publication_version_changed','existing_caption_changed',
        'max_creation_unknown','existing_max_readback_changed','max_read_failed','message_id_invalid','expected_one_photo',
        'photo_stable_id_missing','target_changed_before_edit',
    ],true);
}
/** Verify every original line, not an emptied last state. No storage or transport. */
function monitor_hook_no_write_prefix(string $raw,string $operation):array {
    monitor_price_require($raw!==''&&str_ends_with($raw,"\n"),'hook_no_write_prefix_incomplete_stop');
    monitor_price_require(preg_match('/\Acommercial-monitor-price-h([1-9][0-9]*)-[a-f0-9]{64}\z/D',$operation,$match)===1,'hook_operation_invalid');
    $lines=explode("\n",substr($raw,0,-1));$last=null;$manifest=null;
    foreach($lines as $line){
        try{$entry=json_decode($line,true,64,JSON_THROW_ON_ERROR);}catch(Throwable $e){throw new RuntimeException('hook_no_write_prefix_invalid_stop');}
        monitor_price_require(is_array($entry)&&($entry['operation']??null)===$operation
            &&is_string($entry['manifest_hash']??null)&&preg_match('/\A[a-f0-9]{64}\z/D',$entry['manifest_hash'])===1
            &&($entry['posts']??null)===[]&&($entry['configs']??null)===[]
            &&(!array_key_exists('complete',$entry)||$entry['complete']===false)
            &&!array_key_exists('terminal',$entry)&&!array_key_exists('_terminal_journal_sha256',$entry),'hook_no_write_prefix_has_intent_stop');
        $manifest=$manifest??$entry['manifest_hash'];
        monitor_price_require($entry['manifest_hash']===$manifest&&is_array($entry['monitor_snapshot']??null)
            &&is_array($entry['feed_binding']??null)&&($entry['feed_binding']['tourvisor_hotel_id']??null)===(int)$match[1],'hook_no_write_prefix_scope_changed');
        if($last!==null)monitor_price_require($entry===$last,'hook_no_write_prefix_state_changed');
        $last=$entry;
    }
    // Validate the saved observation at its original export, never as a fresh quotation.
    $price=monitor_price_observation($last['monitor_snapshot'],(int)$match[1],monitor_price_time($last['monitor_snapshot']['generatedAt']??null),false);
    monitor_price_require(monitor_price_operation($price)===$operation,'hook_no_write_prefix_record_changed');
    return ['state'=>$last,'sha256'=>hash('sha256',$raw),'bytes'=>strlen($raw),'lines'=>count($lines)];
}
/** Return only the append-only terminal line; the caller owns locking and persistence. */
function monitor_hook_terminal_line(string $prefix,string $operation,string $recordedAt,string $reason,array $evidence):string {
    $proof=monitor_hook_no_write_prefix($prefix,$operation);$state=$proof['state'];$at=monitor_price_time($recordedAt);
    if($reason==='expired_observation_after_no_write_failure'){
        monitor_price_require(array_keys($evidence)===['readback_evidence_sha256']&&is_string($evidence['readback_evidence_sha256'])
            &&preg_match('/\A[a-f0-9]{64}\z/D',$evidence['readback_evidence_sha256'])===1,'hook_no_write_readback_evidence_invalid');
        monitor_price_require($at>monitor_price_time($state['monitor_snapshot']['item']['offers'][0]['expiresAt']??null),'hook_no_write_observation_not_expired');
    }elseif($reason==='child_preflight_failed_before_write'){
        monitor_price_require(array_keys($evidence)===['preflight_error','child_exit_code']
            &&monitor_hook_local_preflight_failure(['error'=>$evidence['preflight_error'],'exit_code'=>$evidence['child_exit_code']]),'hook_no_write_child_failure_not_admitted');
    }elseif($reason==='channel_preflight_blocked_before_write'){
        monitor_price_require(array_keys($evidence)===['preflight_error','child_exit_code','channel_preflight']
            &&monitor_hook_channel_preflight_failure(['exit_code'=>$evidence['child_exit_code'],'error'=>$evidence['preflight_error'],
                'channel_preflight'=>$evidence['channel_preflight']]),'hook_no_write_channel_failure_not_admitted_stop');
    }else throw new RuntimeException('hook_no_write_terminal_reason_invalid');
    $state['terminal']=['state'=>'abandoned_before_write','reason'=>$reason,'prior_sha256'=>$proof['sha256'],
        'prior_bytes'=>$proof['bytes'],'prior_lines'=>$proof['lines'],'recorded_at'=>$recordedAt]+$evidence;
    return json_encode($state,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
}
/** Existing complete/unknown journals retain their state; only a proved terminal is new. */
function monitor_hook_parse_journal(string $raw,string $operation):array {
    monitor_price_require($raw!==''&&str_ends_with($raw,"\n"),'hook_incomplete_journal_stop');
    $end=substr($raw,0,-1);$split=strrpos($end,"\n");$line=$split===false?$end:substr($end,$split+1);
    try{$last=json_decode($line,true,64,JSON_THROW_ON_ERROR);}catch(Throwable $e){throw new RuntimeException('hook_journal_invalid_stop');}
    monitor_price_require(is_array($last)&&($last['operation']??null)===$operation
        &&!array_key_exists('_terminal_journal_sha256',$last),'hook_journal_operation_changed');
    if(!array_key_exists('terminal',$last))return $last;
    $terminal=$last['terminal'];
    monitor_price_require(is_array($terminal)&&($terminal['state']??null)==='abandoned_before_write'&&$split!==false,'hook_terminal_state_unknown_stop');
    $prefix=substr($raw,0,$split+1);$proof=monitor_hook_no_write_prefix($prefix,$operation);
    monitor_price_require(($terminal['prior_sha256']??null)===$proof['sha256']
        &&($terminal['prior_bytes']??null)===$proof['bytes']&&($terminal['prior_lines']??null)===$proof['lines'],'hook_terminal_prefix_changed');
    $evidence=array_diff_key($terminal,array_flip(['state','reason','prior_sha256','prior_bytes','prior_lines','recorded_at']));
    $expected=monitor_hook_terminal_line($prefix,$operation,(string)($terminal['recorded_at']??''),(string)($terminal['reason']??''),$evidence);
    monitor_price_require($line."\n"===$expected,'hook_terminal_state_changed');
    $last['_terminal_journal_sha256']=hash('sha256',$raw);
    return $last;
}
/** Resolve only the old pending metadata; successful counts and receipts remain intact. */
function monitor_hook_apply_abandonment(array $state,array $journal):?array {
    if(!isset($journal['terminal']))return null;
    monitor_price_require(($journal['terminal']['reason']??null)!=='channel_preflight_blocked_before_write','hook_channel_preflight_requires_global_reconciliation_stop');
    $pending=$state['pending']??null;$operation=$journal['operation']??'';
    monitor_price_require(($journal['terminal']['state']??null)==='abandoned_before_write'
        &&is_string($journal['_terminal_journal_sha256']??null)&&preg_match('/\A[a-f0-9]{64}\z/D',$journal['_terminal_journal_sha256'])===1
        &&is_array($pending)&&($pending['phase']??null)==='post_started'&&($pending['operation']??null)===$operation
        &&($state['schema']??null)===1&&is_array($state['completed']??null),'hook_terminal_pending_phase_invalid');
    $tv=$pending['tourvisor_hotel_id']??null;
    monitor_price_require(is_int($tv)&&$tv>0&&preg_match('/\Acommercial-monitor-price-h'.$tv.'-[a-f0-9]{64}\z/D',$operation)===1
        &&($journal['feed_binding']['tourvisor_hotel_id']??null)===$tv,'hook_terminal_pending_identity_changed');
    monitor_price_require(($state['completed'][$tv]['operation']??null)!==$operation,'hook_terminal_already_completed_stop');
    $hold=['operation'=>$operation,'reason'=>'abandoned_before_write','terminal_journal_sha256'=>$journal['_terminal_journal_sha256'],'at'=>$journal['terminal']['recorded_at']];
    monitor_price_require(!isset($state['holds'])||is_array($state['holds']),'hook_hold_state_invalid');
    $state['holds']=$state['holds']??[];
    monitor_price_require(!isset($state['holds'][$tv])||$state['holds'][$tv]===$hold,'hook_hold_conflict_stop');
    $state['holds'][$tv]=$hold;$state['pending']=null;return $state;
}
/** A held hotel is independent of any newer recordId; removal needs explicit reconciliation. */
function monitor_hook_hold_reason(int $tv,array $hold,?array $journal):string {
    if (in_array($hold['reason']??null,['unconfirmed_provider_attempt_unchanged','partial_write_or_readback_unavailable'],true)) {
        monitor_price_require(is_array($journal) && ($hold['operation']??null)===($journal['operation']??null)
            && preg_match('/\Acommercial-monitor-price-h'.$tv.'-[a-f0-9]{64}\z/D',(string)$hold['operation'])===1
            && ($hold['evidence_sha256']??null)===monitor_hook_attempt_evidence_hash($journal)
            && monitor_hook_preflight_utc_time($hold['created_at']??null)!==null,'hook_hold_evidence_changed_stop');
        return $hold['reason'];
    }
    monitor_price_require($tv>0&&is_array($journal)&&($hold['reason']??null)==='abandoned_before_write'
        &&($journal['terminal']['state']??null)==='abandoned_before_write'&&($hold['operation']??null)===($journal['operation']??null)
        &&preg_match('/\Acommercial-monitor-price-h'.$tv.'-[a-f0-9]{64}\z/D',(string)$hold['operation'])===1
        &&is_string($journal['_terminal_journal_sha256']??null)&&($hold['terminal_journal_sha256']??null)===$journal['_terminal_journal_sha256']
        &&($hold['at']??null)===($journal['terminal']['recorded_at']??null),'hook_hold_evidence_changed_stop');
    return 'abandoned_before_write';
}

/** Only explicit address-level failures may cross the continuation boundary. */
function monitor_hook_local_attempt_failure(string $phase, string $error, ?array $child): bool {
    if ($phase==='post_started') {
        return $error==='hook_child_failed_read_original_journal' && ($child['exit_code']??null)===2
            && in_array($child['error']??null,[
                'max_edit_window_closed','max_content_edit_readback_mismatch','max_read_failed','max_final_photo_body_button_mismatch',
                'max_price_link_not_verified_no_retry','max_final_price_link_not_verified_no_retry',
                'telegram_edit_readback_mismatch','telegram_edit_not_confirmed_no_retry','telegram_body_photo_button_mismatch',
                'telegram_price_link_not_verified_no_retry',
            ],true);
    }
    return $phase==='feed_started' && (
        in_array($error,['hook_feed_outcome_unresolved_stop','hook_public_feed_readback_pending'],true)
        || ($error==='hook_child_failed_read_original_journal' && ($child['exit_code']??null)===2
            && in_array($child['error']??null,['static_atomic_rename_failed','static_final_hash_changed'],true))
    );
}

/** Only the original editor's durable per-platform intents count as attempts. */
function monitor_hook_attempt_evidence_hash(array $journal): string {
    $tv=$journal['feed_binding']['tourvisor_hotel_id']??null;
    $operation=$journal['operation']??'';
    monitor_price_require(is_int($tv) && $tv>0
        && preg_match('/\Acommercial-monitor-price-h'.$tv.'-[a-f0-9]{64}\z/D',$operation)===1
        && preg_match('/\A[a-f0-9]{64}\z/D',$journal['manifest_hash']??'')===1
        && ($journal['configs']??null)===[] && !isset($journal['terminal'])
        && is_array($journal['posts']??null) && count($journal['posts'])>=1 && count($journal['posts'])<=2,
        'hook_attempt_evidence_invalid_stop');
    $attempts=[];
    foreach ($journal['posts'] as $entry) {
        $plan=$entry['plan']??[];
        $platform=$plan['platform']??null;
        monitor_price_require(in_array($platform,['max','telegram'],true) && !isset($attempts[$platform])
            && (monitor_price_max_closed($entry) || (($entry['provider_write_attempts']??null)===1
                && is_int($entry['edit_request_start_ms']??null) && $entry['edit_request_start_ms']>0))
            && ($plan['post_url']??null)===($journal['feed_binding']['posts'][$platform]??null)
            && ($plan['monitor_price']['tourvisor_hotel_id']??null)===$tv
            && ($plan['monitor_price']['record_id']??null)===substr($operation,-64),'hook_attempt_evidence_invalid_stop');
        $attempts[$platform]=true;
    }
    return hash('sha256',json_encode($journal,JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}

/** The five readback states are scoped to this hotel's publications and offer blocks. */
function monitor_hook_attempt_outcome(array $posts, array $feeds, bool $complete): string {
    monitor_price_require(array_keys($posts)===['max','telegram']
        && array_keys($feeds)===['hotel-posts-telegram.xml','hotel-posts-max.xml','hotel-posts-all.xml'],
        'hook_attempt_readback_scope_changed_stop');
    $states=array_merge(array_values($posts),array_values($feeds));
    monitor_price_require(array_diff($states,['old','target','both','other','unavailable'])===[],'hook_attempt_readback_state_invalid_stop');
    if ($complete && array_diff($states,['target','both'])===[]) return 'complete';
    return array_diff($states,['old','both'])===[]
        ? 'unconfirmed_provider_attempt_unchanged' : 'partial_write_or_readback_unavailable';
}

/** Read-only plan within the original operation. No new grant, replay or hold release. */
function monitor_hook_telegram_candidate(array $state,array $child,string $raw,array $posts,array $feeds,int $now,
    string $nativeRaw,int $admitUntil,?int $writerDeadline=null):array {
    monitor_hook_attempt_evidence_hash($child);
    // Reuse the standing writer's original clock. Never start a new pass from this plan.
    $cycle=$state['nightly_cycle']??[];
    $identity=monitor_hook_preflight_cycle_identity($cycle);
    $failure=$state['pending']['child_failure']??[];
    $preflight=$failure['channel_preflight']??[];
    monitor_price_require(($cycle['state']??null)==='started' && monitor_hook_preflight_cycle_identity_valid($identity)
        && ($state['pending']['collector_cycle']??null)===$identity && !isset($cycle['finished_at'])
        && ($cycle['budget_seconds']??null)===1800 && ($cycle['finish_reserve_seconds']??null)===300
        && ($failure['exit_code']??null)===2 && in_array($failure['error']??null,['max_content_edit_readback_mismatch','max_edit_window_closed'],true)
        && is_array($preflight) && $preflight===monitor_price_channel_preflight('telegram',$preflight)
        && $preflight['error']===null && $preflight['request_count']>0
        && ($state['pending']['local_attempt_failure']??null)===$failure['error'],'hook_candidate_cycle_changed');
    // The journal can take minutes. The locked cycle starts after the admitted writer.
    $lockedAt=monitor_price_time($identity['started_at']);
    $writerStart=$writerDeadline===null?$lockedAt:$writerDeadline-$cycle['budget_seconds'];
    monitor_price_require($writerStart<=$lockedAt,'hook_candidate_window_closed');
    $receipt=monitor_hook_standalone_receipt($nativeRaw,$cycle['native_receipt_sha256']??'',$writerStart);
    $intent=monitor_hook_preflight_utc_time($state['pending']['at']??null);
    monitor_price_require($receipt['collector_run_id']===$identity['collector_run_id']
        && $receipt['collection_started_at']===$identity['collection_started_at']
        && $intent!==null && $lockedAt<=$intent && $intent<=$now
        && $now<min($admitUntil,$receipt['deadline']-$cycle['finish_reserve_seconds']),
        'hook_candidate_window_closed');
    $pending=$state['pending']??[];
    $artifact=$pending['attempt_readback']??[];
    $tv=$child['feed_binding']['tourvisor_hotel_id'];
    $op=$child['operation'];
    $manifest=hash('sha256',$raw);
    monitor_price_require(($pending['phase']??null)==='post_started' && ($pending['operation']??null)===$op
        && ($pending['tourvisor_hotel_id']??null)===$tv && !isset($pending['feed_operation'])
        && $manifest===$child['manifest_hash'] && ($artifact['manifest_hash']??null)===$manifest
        && ($artifact['binding']??null)===$child['feed_binding'] && !isset($state['holds'][$tv])
        && ($state['completed'][$tv]['operation']??null)!==$op,'hook_candidate_scope_changed');
    $input=json_decode($raw,true);
    monitor_price_require(($input['operation']??null)===$op && ($input['feed_binding']??null)===$child['feed_binding']
        && ($input['monitor_snapshot']??null)===($child['monitor_snapshot']??null)
        && is_array($child['monitor_snapshot']??null) && ($input['price_basis']??null)==='scheduled_monitor_result'
        && is_array($input['rows']??null) && count($input['rows'])===1 && ($input['rows'][0]['tourvisor_hotel_id']??null)===$tv,
        'hook_candidate_input_changed');
    $price=monitor_price_observation($child['monitor_snapshot'],$tv,$now);
    $targets=$artifact['posts']??[];
    $binding=$child['feed_binding']+['operation'=>$op,'manifest_hash'=>$manifest];
    $channels=monitor_price_channel_status($child,$binding,$targets,$now);
    $max=array_values($child['posts'])[0];
    monitor_price_require($channels===['max'=>'held','telegram'=>'not_attempted']
        && ($failure['error']==='max_edit_window_closed'
            ? (monitor_price_max_closed($max) && $max['checked_ms']>=$intent*1000 && $max['checked_ms']<($now+1)*1000)
            : (!monitor_price_max_closed($max) && $max['edit_request_start_ms']>=$intent*1000 && $max['edit_request_start_ms']<($now+1)*1000
        && $max['state']==='text_edit_returned' && ($max['provider_edit_returned']??null)===true
        && ($max['max_edit_ack']??null)==='rejected' && !isset($max['max_edit_failure'])))
        && monitor_hook_attempt_outcome($posts,$feeds,false)==='unconfirmed_provider_attempt_unchanged'
        && array_unique(array_merge(array_values($posts),array_values($feeds)))===['old'],
        'hook_candidate_outcome_uncertain');
    $target=$targets['telegram']??[];
    $text=$input['rows'][0]['channel_texts']['telegram']??[];
    monitor_price_require(is_int($target['publication_id']??null) && $target['publication_id']>0
        && is_string($target['mid']??null) && $target['mid']!==''
        && is_int($target['version_id']??null) && $target['version_id']>0 && $target['version_id']===($text['expected_version_id']??null)
        && is_string($target['url']??null) && $target['url']===($binding['posts']['telegram']??null)
        && $target['url']===($text['expected_post_url']??null),'hook_candidate_address_changed');
    foreach (['old'=>'old_text','target'=>'new_text'] as $key=>$field) {
        monitor_price_require(is_string($text[$field]??null) && hash('sha256',$text[$field])===($target[$key]??null)
            && $target[$key]===($text[$field.'_sha256']??null),'hook_candidate_caption_changed');
    }
    monitor_price_require($target['old']!==$target['target'],'hook_candidate_unchanged');
    monitor_price_validate_text($text['new_text'],$price);
    return ['platform'=>'telegram','operation'=>$op,'manifest_hash'=>$manifest,'address'=>$target];
}

/** Prepare the existing three-file transaction only after independent exact post reads. */
function monitor_hook_telegram_feed(array $journal,array $artifact,array $posts,array $feeds,array $originals,int $at):array {
    $names=['hotel-posts-telegram.xml','hotel-posts-max.xml','hotel-posts-all.xml'];
    monitor_price_require($posts===['max'=>'old','telegram'=>'target'] && $feeds===array_fill_keys($names,'old')
        && ($journal['feed_binding']??null)===$artifact['binding']
        && $journal['manifest_hash']===$artifact['manifest_hash']
        && $journal['channel_delivery']['targets']===$artifact['posts'],'hook_telegram_readback_changed');
    $binding=$artifact['binding']+['operation'=>$journal['operation'],'manifest_hash'=>$journal['manifest_hash']];
    $update=monitor_price_telegram_update($journal,$binding,$at);
    $files=[];
    foreach ($names as $name) {
        $before=$originals[$name]??null;
        monitor_price_require(is_string($before) && hook_attempt_verified_feed_hashes($before,$name,$binding)
            ===($artifact['before_feeds'][$name]??null),'hook_telegram_previous_offer_changed');
        $after=monitor_price_render_telegram($before,$update,$name,$at);
        $files[]=['name'=>$name,'sha256'=>hash('sha256',$after),'bytes'=>strlen($after),'rows'=>substr_count($after,'<offer id="'),
            'expected_previous_sha256'=>hash('sha256',$before),'content_base64'=>base64_encode($after)];
    }
    return ['schema_version'=>3,'operation'=>monitor_hook_feed_operation($journal['operation'].':telegram',gmdate('Ymd',$at)),
        'files'=>$files,'generated_at'=>gmdate('c',$at),'price_updates'=>[$binding]];
}

function monitor_hook_apply_attempt_readback(array $state, array $child, array $posts, array $feeds, int $now): array {
    $pending=$state['pending']??[];
    $tv=$pending['tourvisor_hotel_id']??null;
    $operation=$pending['operation']??null;
    $artifact=$pending['attempt_readback']??[];
    $evidence=monitor_hook_attempt_evidence_hash($child);
    monitor_price_require(is_int($tv) && $tv===($child['feed_binding']['tourvisor_hotel_id']??null)
        && $operation===($child['operation']??null) && ($artifact['manifest_hash']??null)===($child['manifest_hash']??null)
        && ($artifact['binding']??null)===($child['feed_binding']??null)
        && !isset($state['holds'][$tv]) && ($state['completed'][$tv]['operation']??null)!==$operation,
        'hook_attempt_binding_changed_stop');
    $complete=($child['complete']??false)===true && ($pending['phase']??null)==='feed_started'
        && is_string($pending['feed_operation']??null);
    $reason=monitor_hook_attempt_outcome($posts,$feeds,$complete);
    $at=gmdate('c',$now);
    if ($reason==='complete') {
        $state['completed'][$tv]=['operation'=>$operation,'feed_operation'=>$pending['feed_operation'],'at'=>$at];
    } else {
        $hold=['reason'=>$reason,'operation'=>$operation,'created_at'=>$at,'evidence_sha256'=>$evidence];
        if ($reason==='unconfirmed_provider_attempt_unchanged') {
            $hold['recheck_after_cycles']=2;
            $hold['recheck_cycles']=[];
            $hold['readback']=$artifact;
        }
        $state['holds'][$tv]=$hold;
    }
    $state['pending']=null;
    return $state;
}

function monitor_hook_attempt_recovery_cycle_valid(array $cycle): bool {
    $r=$cycle['attempt_recovery']??[];
    $tv=$r['tourvisor_hotel_id']??null;
    return ($cycle['state']??null)==='interrupted_address_reconciled'
        && is_int($tv) && $tv>0
        && monitor_hook_preflight_cycle_identity_valid(monitor_hook_preflight_cycle_identity($cycle))
        && preg_match('/\Acommercial-monitor-price-h'.$tv.'-[a-f0-9]{64}\z/D',$r['operation']??'')===1
        && preg_match('/\A[a-f0-9]{64}\z/D',$r['evidence_sha256']??'')===1
        && in_array($r['result']??null,['complete','unconfirmed_provider_attempt_unchanged','partial_write_or_readback_unavailable'],true)
        && ($r['post_writes']??null)===0 && ($r['feed_writes']??null)===0
        && monitor_hook_preflight_utc_time($r['at']??null)!==null;
}

function monitor_hook_close_interrupted_attempt(array $state, array $pending, array $child, string $result, int $now): array {
    $cycle=$state['nightly_cycle']??[];
    monitor_price_require(($cycle['state']??null)==='started'
        && ($pending['collector_cycle']??null)===monitor_hook_preflight_cycle_identity($cycle),'hook_attempt_recovery_cycle_changed_stop');
    $cycle['state']='interrupted_address_reconciled';
    $cycle['attempt_recovery']=['tourvisor_hotel_id'=>$pending['tourvisor_hotel_id'],'operation'=>$pending['operation'],
        'result'=>$result,'evidence_sha256'=>monitor_hook_attempt_evidence_hash($child),'at'=>gmdate('c',$now),
        'post_writes'=>0,'feed_writes'=>0];
    monitor_price_require(monitor_hook_attempt_recovery_cycle_valid($cycle),'hook_attempt_recovery_cycle_changed_stop');
    $state['nightly_cycle']=$cycle;
    return $state;
}

/** Visit on distinct admitted cycles. A readback never removes an address hold. */
function monitor_hook_attempt_recheck_due(array &$hold, string $cycle): bool {
    if (($hold['reason']??null)!=='unconfirmed_provider_attempt_unchanged'
        || isset($hold['rechecked_at']) || isset($hold['recheck_cycles'][$cycle])) return false;
    monitor_price_require(($hold['recheck_after_cycles']??null)===2 && is_array($hold['recheck_cycles']??null)
        && count($hold['recheck_cycles'])<2,'hook_hold_evidence_changed_stop');
    $hold['recheck_cycles'][$cycle]=true;
    return count($hold['recheck_cycles'])===2;
}

/** Exact original collector identity, or null for a standalone bounded pass. */
function monitor_hook_preflight_cycle_identity(array $cycle):array {
    return array_intersect_key($cycle,array_flip(['night_date','collector_run_id','collection_started_at','started_at']));
}
function monitor_hook_preflight_utc_time($value):?int {
    if(!is_string($value)||preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}\+00:00\z/D',$value)!==1)return null;
    try{$time=monitor_price_time($value);return gmdate('c',$time)===$value?$time:null;}catch(Throwable $e){return null;}
}
/** The existing native timer identifies one pass by its immutable UTC start. */
function monitor_hook_native_cycle_id(string $startedAt):string {
    return 'native-top500:'.hash('sha256',$startedAt);
}
function monitor_hook_cycle_id_valid($id,$startedAt):bool {
    return is_string($id)&&(preg_match('/\A[1-9][0-9]{0,19}\z/D',$id)===1
        ||(monitor_hook_preflight_utc_time($startedAt)!==null&&$id===monitor_hook_native_cycle_id($startedAt)));
}
/** Admit only the original terminal receipt from the existing server timer. */
function monitor_hook_native_receipt(string $raw,string $expectedSha,int $now):array {
    monitor_price_require(preg_match('/\A[a-f0-9]{64}\z/D',$expectedSha)===1
        && strlen($raw)<=262144&&str_ends_with($raw,"\n")&&hash_equals($expectedSha,hash('sha256',$raw)),
        'hook_native_receipt_changed');
    try{$r=json_decode($raw,true,32,JSON_THROW_ON_ERROR);}catch(JsonException){throw new RuntimeException('hook_native_receipt_invalid');}
    monitor_price_require(is_array($r)&&array_keys($r)===['started_at','finished_at','state','result','price_gaps','exit']
        &&is_array($r['result']),'hook_native_receipt_invalid');
    $start=monitor_hook_preflight_utc_time($r['started_at']);$finish=monitor_hook_preflight_utc_time($r['finished_at']);
    monitor_price_require($start!==null&&$finish!==null&&$start<=$finish&&$finish<=$now,'hook_native_time_invalid');
    monitor_price_require($now+300<$start+1800,'hook_native_deadline_elapsed');
    $counts=$r['result'];
    foreach(['processed','logical_processed','failed','partial','observations_written'] as $key){
        monitor_price_require(is_int($counts[$key]??null)&&$counts[$key]>=0,'hook_native_receipt_invalid');
    }
    monitor_price_require($counts['processed']>=1&&$counts['processed']<=100&&$counts['logical_processed']>0
        &&$counts['observations_written']>0&&$counts['failed']<=$counts['processed']&&$counts['partial']<=$counts['processed']
        &&(($r['state']==='collected'&&$r['exit']===0&&$counts['failed']===0)
            ||($r['state']==='partial'&&$r['exit']===2&&$counts['failed']>0)),
        'hook_native_not_collected');
    return ['collection_started_at'=>$r['started_at'],'collector_run_id'=>monitor_hook_native_cycle_id($r['started_at']),
        'finished_at'=>$r['finished_at'],'receipt_sha256'=>$expectedSha,'deadline'=>$start+1800];
}
/** Read the latest explicit lease for this receipt, workflow and installed publisher. */
function monitor_hook_native_permit(array $handoff,array $content,array $feed,array $main,array $binding,int $now):int {
    monitor_price_require(($handoff['user']['login']??null)==='pyatkoff'
        &&($handoff['updated_at']??null)===$binding['handoff_updated_at']
        &&($main['object']['sha']??null)===$binding['workflow_sha'],'hook_native_permit_changed_stop');
    $prefix='PRICE_NATIVE_WINDOW ';
    $line=null;
    foreach(explode("\n",(string)($handoff['body']??'')) as $candidate){
        if(str_starts_with($candidate,$prefix))$line=substr($candidate,strlen($prefix));
    }
    try {
        $permit=json_decode($line??'',true,8,JSON_THROW_ON_ERROR);
        $feedState=json_decode((string)($feed['body']??''),true,8,JSON_THROW_ON_ERROR);
    }catch(JsonException){throw new RuntimeException('hook_native_permit_invalid_stop');}
    monitor_price_require(is_array($permit)&&is_array($feedState),'hook_native_permit_invalid_stop');
    monitor_price_require(($feedState['state']??null)==='FEED55_PERMIT_NONE'
        &&is_string($content['updated_at']??null)
        &&$content['updated_at']===($permit['content_issue_updated_at']??null)
        &&($permit['purpose']??null)==='native-top500-price'
        &&($permit['receipt_sha256']??null)===$binding['receipt_sha256']
        &&($permit['workflow_sha']??null)===$binding['workflow_sha']
        &&($permit['bundle_sha256']??null)===$binding['bundle_sha256']
        &&($permit['app_sha']??null)===$binding['app_sha'],'hook_native_permit_changed_stop');
    $expires=$permit['expires_at']??null;
    $expiry=is_string($expires)&&str_ends_with($expires,'Z')
        ? monitor_hook_preflight_utc_time(substr($expires,0,-1).'+00:00') : null;
    monitor_price_require($expiry!==null&&$expiry<=$now+600,'hook_native_permit_invalid_stop');
    monitor_price_require($now<$expiry,'hook_native_permit_expired_stop');
    return $expiry;
}
function monitor_hook_preflight_cycle_identity_valid(array $identity):bool {
    if(array_keys($identity)!==['night_date','collector_run_id','collection_started_at','started_at']
        ||!monitor_hook_cycle_id_valid($identity['collector_run_id'],$identity['collection_started_at']))return false;
    $collection=monitor_hook_preflight_utc_time($identity['collection_started_at']);$started=monitor_hook_preflight_utc_time($identity['started_at']);
    return $collection!==null&&$started!==null&&$collection<=$started+60&&$started-$collection<=3600
        &&$identity['night_date']===(new DateTimeImmutable('@'.$collection))->setTimezone(new DateTimeZone('Europe/Moscow'))->format('Y-m-d');
}
/** Progress is captured in the failure append before any child-terminal append. */
function monitor_hook_preflight_progress(array $out,int $rosterCount,int $startedAt,int $now):array {
    $progress=['roster_pairs'=>$rosterCount];
    foreach(['updated_pairs','unchanged_pairs','eligible_pairs','held_pairs','scanned_pairs'] as $key)$progress[$key]=$out[$key]??null;
    $progress['remaining_unscanned_pairs']=$rosterCount-($out['scanned_pairs']??0);
    $progress['duration_seconds']=$now-$startedAt;$progress['recorded_at']=gmdate('c',$now);
    monitor_price_require(monitor_hook_preflight_progress_valid($progress),'hook_channel_preflight_progress_invalid_stop');return $progress;
}
function monitor_hook_preflight_progress_valid(array $progress):bool {
    if(array_keys($progress)!==['roster_pairs','updated_pairs','unchanged_pairs','eligible_pairs','held_pairs','scanned_pairs',
        'remaining_unscanned_pairs','duration_seconds','recorded_at'])return false;
    foreach(['roster_pairs','updated_pairs','unchanged_pairs','eligible_pairs','held_pairs','scanned_pairs','remaining_unscanned_pairs'] as $key)
        if(!is_int($progress[$key])||$progress[$key]<0||$progress[$key]>1043)return false;
    return $progress['roster_pairs']>0&&$progress['scanned_pairs']>0&&$progress['eligible_pairs']>0
        &&$progress['scanned_pairs']<=$progress['roster_pairs']&&$progress['eligible_pairs']<=$progress['scanned_pairs']
        &&$progress['updated_pairs']<=$progress['eligible_pairs']
        &&$progress['updated_pairs']+$progress['unchanged_pairs']+$progress['held_pairs']<=$progress['scanned_pairs']
        &&$progress['remaining_unscanned_pairs']===$progress['roster_pairs']-$progress['scanned_pairs']
        &&is_int($progress['duration_seconds'])&&$progress['duration_seconds']>=0&&$progress['duration_seconds']<=86400
        &&monitor_hook_preflight_utc_time($progress['recorded_at'])!==null;
}
/** Bounded durable evidence. The transition below also requires the canonically parsed child. */
function monitor_hook_preflight_block_valid(array $block):bool {
    if(array_keys($block)!==['operation','tourvisor_hotel_id','pending_at','child_failure','collector_cycle','progress','terminal','terminal_journal_sha256','closed_at']
        ||!is_int($block['tourvisor_hotel_id'])||$block['tourvisor_hotel_id']<=0||!is_string($block['operation'])
        ||preg_match('/\Acommercial-monitor-price-h'.$block['tourvisor_hotel_id'].'-[a-f0-9]{64}\z/D',$block['operation'])!==1
        ||!is_array($block['child_failure'])||!monitor_hook_channel_preflight_failure($block['child_failure'])
        ||!is_array($block['progress'])||!monitor_hook_preflight_progress_valid($block['progress'])
        ||!is_string($block['terminal_journal_sha256'])||preg_match('/\A[a-f0-9]{64}\z/D',$block['terminal_journal_sha256'])!==1
        ||($block['collector_cycle']!==null&&(!is_array($block['collector_cycle'])||!monitor_hook_preflight_cycle_identity_valid($block['collector_cycle']))))return false;
    $terminal=$block['terminal'];$failure=$block['child_failure'];
    if(!is_array($terminal)||array_keys($terminal)!==['state','reason','prior_sha256','prior_bytes','prior_lines','recorded_at','preflight_error','child_exit_code','channel_preflight']
        ||$terminal['state']!=='abandoned_before_write'||$terminal['reason']!=='channel_preflight_blocked_before_write'
        ||!is_string($terminal['prior_sha256'])||preg_match('/\A[a-f0-9]{64}\z/D',$terminal['prior_sha256'])!==1
        ||!is_int($terminal['prior_bytes'])||$terminal['prior_bytes']<1||$terminal['prior_bytes']>10000000
        ||!is_int($terminal['prior_lines'])||$terminal['prior_lines']<1||$terminal['prior_lines']>$terminal['prior_bytes']
        ||$terminal['preflight_error']!==$failure['error']||$terminal['child_exit_code']!==$failure['exit_code']
        ||$terminal['channel_preflight']!==$failure['channel_preflight'])return false;
    $pendingAt=monitor_hook_preflight_utc_time($block['pending_at']);$recordedAt=monitor_hook_preflight_utc_time($terminal['recorded_at']);
    $closedAt=monitor_hook_preflight_utc_time($block['closed_at']);$progressAt=monitor_hook_preflight_utc_time($block['progress']['recorded_at']);
    return $pendingAt!==null&&$recordedAt!==null&&$closedAt!==null&&$pendingAt<=$progressAt&&$progressAt<=$recordedAt&&$recordedAt<=$closedAt
        &&($block['collector_cycle']===null||monitor_hook_preflight_utc_time($block['collector_cycle']['started_at'])<=$pendingAt);
}
function monitor_hook_preflight_cycle_valid(array $cycle):bool {
    $block=$cycle['preflight_block']??null;
    if(($cycle['state']??null)!=='preflight_blocked'||!is_array($block)||!monitor_hook_preflight_block_valid($block)
        ||$block['collector_cycle']===null||monitor_hook_preflight_cycle_identity($cycle)!==$block['collector_cycle']
        ||($cycle['budget_seconds']??null)!==1800||($cycle['finish_reserve_seconds']??null)!==300||array_key_exists('finished_at',$cycle)
        ||($cycle['blocked_at']??null)!==$block['terminal']['recorded_at']||($cycle['preflight_error']??null)!==$block['child_failure']['error'])return false;
    foreach(['updated_pairs','unchanged_pairs','eligible_pairs','held_pairs','scanned_pairs','remaining_unscanned_pairs','duration_seconds'] as $key)
        if(($cycle[$key]??null)!==$block['progress'][$key])return false;
    return true;
}
/** No hotel hold or completion. Close only the exact cycle that owned this pending child. */
function monitor_hook_close_channel_preflight(array $state,array $journal,int $now):?array {
    if(($journal['terminal']['reason']??null)!=='channel_preflight_blocked_before_write')return null;
    $pending=$state['pending']??null;$operation=$journal['operation']??null;
    monitor_price_require(($state['schema']??null)===1&&is_array($state['completed']??null)&&is_array($pending)
        &&($pending['phase']??null)==='post_started'&&($pending['operation']??null)===$operation
        &&array_key_exists('collector_cycle',$pending)&&is_array($pending['child_failure']??null)
        &&monitor_hook_channel_preflight_failure($pending['child_failure'])&&is_array($pending['preflight_progress']??null)
        &&($journal['posts']??null)===[]&&($journal['configs']??null)===[]&&($journal['complete']??false)===false
        &&($journal['feed_binding']['tourvisor_hotel_id']??null)===($pending['tourvisor_hotel_id']??null),'hook_channel_preflight_pending_invalid_stop');
    $tv=$pending['tourvisor_hotel_id'];
    monitor_price_require(($state['completed'][$tv]['operation']??null)!==$operation,'hook_channel_preflight_already_completed_stop');
    $block=['operation'=>$operation,'tourvisor_hotel_id'=>$tv,'pending_at'=>$pending['at']??null,'child_failure'=>$pending['child_failure'],
        'collector_cycle'=>$pending['collector_cycle'],'progress'=>$pending['preflight_progress'],'terminal'=>$journal['terminal'],
        'terminal_journal_sha256'=>$journal['_terminal_journal_sha256']??null,'closed_at'=>gmdate('c',$now)];
    monitor_price_require(monitor_hook_preflight_block_valid($block),'hook_channel_preflight_evidence_invalid_stop');
    if($block['collector_cycle']!==null){
        $cycle=$state['nightly_cycle']??null;
        monitor_price_require(is_array($cycle)&&($cycle['state']??null)==='started'
            &&monitor_hook_preflight_cycle_identity($cycle)===$block['collector_cycle'],'hook_channel_preflight_cycle_changed_stop');
        $cycle['state']='preflight_blocked';$cycle['preflight_block']=$block;$cycle['blocked_at']=$block['terminal']['recorded_at'];
        $cycle['preflight_error']=$block['child_failure']['error'];
        foreach(['updated_pairs','unchanged_pairs','eligible_pairs','held_pairs','scanned_pairs','remaining_unscanned_pairs','duration_seconds'] as $key)$cycle[$key]=$block['progress'][$key];
        monitor_price_require(monitor_hook_preflight_cycle_valid($cycle),'hook_channel_preflight_cycle_invalid_stop');$state['nightly_cycle']=$cycle;
    }
    $state['last_preflight_block']=$block;$state['pending']=null;return $state;
}

/** Original failed collector and independently accepted recovery; no new post/feed operation. */
function monitor_hook_cycle_recovery_proof():array {
    return ['collector_run_id'=>'43336135923','recovery_run_id'=>'43352649982',
        'recovery_result_sha256'=>'2af5d5895ad75df1d3d538dabba726f937a245155065146ddc0bc43e01be112f',
        'operation'=>'commercial-monitor-price-h112914-d7617e5a491183b8f8e73d26a8b419b6147d6a8323b84799d0b6057819f93e70',
        'feed_operation'=>'commercial-channel-hotel-feeds-20261113-update39435617341790398',
        'global'=>['sha256'=>'cf1bf2656c1370baa8cec1b1daa2167c223a7a501d12e9fe599acf25f97fdec3','bytes'=>26249468,'lines'=>816],
        'child'=>['sha256'=>'ff01bfb9a14667c8a89822d8c2e6edc7baa946a499bfd8b9d0c8e5c32341bef0','bytes'=>143160,'lines'=>10]];
}
function monitor_hook_cycle_journal_pin(string $raw):array {
    monitor_price_require($raw!==''&&str_ends_with($raw,"\n"),'hook_cycle_recovery_journal_incomplete');
    return ['sha256'=>hash('sha256',$raw),'bytes'=>strlen($raw),'lines'=>substr_count($raw,"\n")];
}
function monitor_hook_reconciled_cycle_valid(array $cycle):bool {
    return ($cycle['state']??null)==='interrupted_reconciled'
        &&($cycle['collector_run_id']??null)==='43336135923'&&($cycle['night_date']??null)==='2026-11-13'
        &&($cycle['recovery']??null)===monitor_hook_cycle_recovery_proof()
        &&is_string($cycle['reconciled_at']??null)
        &&preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}\+00:00\z/D',$cycle['reconciled_at'])===1
        &&$cycle['reconciled_at']>='2026-11-13T02:31:07+00:00';
}
/** A forward-only metadata line for one proved recovery; an interrupted sweep is never completed. */
function monitor_hook_close_reconciled_cycle(array $state,array $globalPin,array $childPin,array $child,int $now):?array {
    $cycle=$state['nightly_cycle']??null;$proof=monitor_hook_cycle_recovery_proof();
    if(!is_array($cycle)||($cycle['collector_run_id']??null)!==$proof['collector_run_id']||($cycle['state']??null)!=='started')return null;
    monitor_price_require($globalPin===$proof['global']&&$childPin===$proof['child'],'hook_cycle_recovery_prefix_changed');
    monitor_price_require(array_key_exists('pending',$state)&&$state['pending']===null
        &&($state['schema']??null)===1&&($cycle['night_date']??null)==='2026-11-13'
        &&($child['operation']??null)===$proof['operation']&&($child['complete']??false)===true
        &&($state['completed'][112914]['operation']??null)===$proof['operation']
        &&($state['completed'][112914]['feed_operation']??null)===$proof['feed_operation'],'hook_cycle_recovery_not_terminal');
    monitor_price_require($now>=monitor_price_time('2026-11-13T02:31:07+00:00'),'hook_cycle_recovery_clock_invalid');
    $state['nightly_cycle']['state']='interrupted_reconciled';
    $state['nightly_cycle']['recovery']=$proof;$state['nightly_cycle']['reconciled_at']=gmdate('c',$now);
    return $state;
}

/** Separate exact receipt for the accepted TV512 no-write retirement; never a legacy-error waiver. */
function monitor_hook_expired_cycle_recovery_proof():array {
    return ['collector_run_id'=>'43520564593','recovery_run_id'=>'43536956032',
        'recovery_source_sha'=>'acf2114e994f20b6a2f0694e252b8856da5ed8c2',
        'recovery_result_sha256'=>'81faf4ff1d490fba41986089e28205847deef61542c06633191f81788cebbd43',
        'operation'=>'commercial-monitor-price-h512-3d068cf2c5aeecbe17f5d682ba8c5b19b01b69a49ff5f34159b33e86e0485dfc',
        'global'=>['sha256'=>'6808a4f735b01ca1e241052dcd9a119883dc53a624c2de491093068895071105','bytes'=>66389613,'lines'=>1315],
        'child'=>['sha256'=>'47243d4322d82ca9758537fa1ccff3f5d5050f30f7263db7cecdce26afbc28a5','bytes'=>15077,'lines'=>2],
        'completed_count'=>371,'completed_tuple_sha256'=>'66d62626f15847ea576171fa7c397a250ba145d9bfb1724ef0252940703bd021',
        'cycle_tuple_sha256'=>'6a931e905b8a83ba58c5f2eac574feae5628e315d5bbc88d799064ea9caeb72d',
        'terminal'=>['state'=>'abandoned_before_write','reason'=>'expired_observation_after_no_write_failure',
            'prior_sha256'=>'66af374c6e5a1e50331b80d106c9a514f77382692bfdd1fd931de89cb327e167','prior_bytes'=>7362,'prior_lines'=>1,
            'recorded_at'=>'2026-11-14T00:52:27+00:00','readback_evidence_sha256'=>'a1df3c521b21ace94148f01f58d35c621cd8e3d2d105e5f052ebd2b495e335fe']];
}
function monitor_hook_expired_reconciled_cycle_valid(array $cycle):bool {
    $proof=monitor_hook_expired_cycle_recovery_proof();$at=monitor_hook_preflight_utc_time($cycle['reconciled_at']??null);
    if(($cycle['state']??null)!=='interrupted_reconciled'||($cycle['recovery']??null)!==$proof||$at===null
        ||$at<monitor_price_time($proof['terminal']['recorded_at']))return false;
    unset($cycle['recovery'],$cycle['reconciled_at']);$cycle['state']='started';
    return hash('sha256',json_encode($cycle,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR))===$proof['cycle_tuple_sha256'];
}
/** Actual pinned post-retirement journals admit one metadata append, including in standalone maintenance. */
function monitor_hook_close_expired_reconciled_cycle(array $state,array $globalPin,array $childPin,array $child,int $now):?array {
    $cycle=$state['nightly_cycle']??null;$proof=monitor_hook_expired_cycle_recovery_proof();
    if(!is_array($cycle)||($cycle['collector_run_id']??null)!==$proof['collector_run_id']||($cycle['state']??null)!=='started')return null;
    monitor_price_require($globalPin===$proof['global']&&$childPin===$proof['child'],'hook_expired_cycle_recovery_prefix_changed');
    monitor_price_require(($state['schema']??null)===1&&array_key_exists('pending',$state)&&$state['pending']===null
        &&is_array($state['completed']??null)&&count($state['completed'])===$proof['completed_count']
        &&(!isset($state['holds'])||is_array($state['holds']))&&!array_key_exists(512,$state['holds']??[])
        &&($child['operation']??null)===$proof['operation']&&($child['complete']??false)===false
        &&($child['posts']??null)===[]&&($child['configs']??null)===[]&&($child['feed_binding']['tourvisor_hotel_id']??null)===512
        &&($child['terminal']??null)===$proof['terminal']&&($child['_terminal_journal_sha256']??null)===$proof['child']['sha256']
        &&hash('sha256',json_encode($cycle,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR))===$proof['cycle_tuple_sha256'],
        'hook_expired_cycle_recovery_not_terminal');
    monitor_price_require($now>=monitor_price_time($proof['terminal']['recorded_at']),'hook_expired_cycle_recovery_clock_invalid');
    $state['nightly_cycle']['state']='interrupted_reconciled';$state['nightly_cycle']['recovery']=$proof;
    $state['nightly_cycle']['reconciled_at']=gmdate('c',$now);return $state;
}

/** Exact PRICE27316 recovery. Pure: the locked caller must supply real journal pins and
 * frozen hook_finish_feed local/public readback evidence. No IO or provider writes. */
function monitor_hook_price27316_identity():array {
    return ['collector_run_id'=>'44012967294','night_date'=>'2026-11-17',
        'operation'=>'commercial-monitor-price-h27316-7627b206ea11237db2e1fb365e98be5c1ff11a439b3939637fee633dee1b83d4',
        'manifest_hash'=>'94ca6dd9be5c0fb66f0bf3ee6a09ca4e7d8319bb1cd1e3ae2f8a7f7390f89a78',
        'global'=>['sha256'=>'6a381375a03566c2853f31a4f57d4177df17e0ac950bf91ad7b43edc9734474d','bytes'=>443818242,'lines'=>4352],
        'child'=>['sha256'=>'010c6ecfbdae1156a772160bbadb5fec4cbd84555e14acf10baa791c36da2988','bytes'=>40405,'lines'=>4]];
}
function monitor_hook_price27316_hash($value):string {
    return hash('sha256',json_encode($value,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
}
function monitor_hook_price27316_sha($value):bool {
    return is_string($value)&&preg_match('/\A[a-f0-9]{64}\z/D',$value)===1;
}
function monitor_hook_price27316_receipt_valid(array $r,string $platform):bool {
    $max=$platform==='max';
    return ($r['state']??null)==='sent'&&($r['platform']??null)===$platform
        &&($r['logical_id']??null)==='commercial-regnum-carya-belek-27316-v1'
        &&($r['publication_id']??null)===($max?400:395)
        &&is_int($r['version_id']??null)&&($max?$r['version_id']===7024:$r['version_id']>4200)
        &&($r['message_id']??null)===($max?'mid.ffffb6caf0606fed01a1a3b88da95daa':'156')
        &&($r['post_url']??null)===($max?'https://max.ru/channel_anytour/AaGjuI2pXao':'https://t.me/any_toour/156')
        &&($r['existing_message_reused']??null)===true&&($r['body_photo_button_verified']??null)===true
        &&($r['price_link_verified']??null)===true&&($r['button_text']??null)==='✈️ Узнать стоимость тура'
        &&is_string($r['button_url']??null)&&str_starts_with($r['button_url'],'https://')
        &&($r['price_link_url']??null)===$r['button_url']
        &&($r['monitor_price']['record_id']??null)==='7627b206ea11237db2e1fb365e98be5c1ff11a439b3939637fee633dee1b83d4'
        &&is_string($r['text']??null)&&$r['text']!==''&&($r['text_sha256']??null)===hash('sha256',$r['text']);
}
function monitor_hook_price27316_cycle_valid(array $cycle):bool {
    $p=$cycle['recovery']??null;$id=monitor_hook_price27316_identity();
    if(!is_array($p)||($cycle['state']??null)!=='interrupted_reconciled'
        ||($cycle['collector_run_id']??null)!==$id['collector_run_id']||($cycle['night_date']??null)!==$id['night_date']
        ||($p['kind']??null)!=='price27316_original_pair_postfeed_v1'||($p['identity']??null)!==$id
        ||($p['other_completed_count']??null)!==588||($p['all_660_completed']??null)!==false
        ||($p['max_puts']??null)!==0||($p['telegram_first_edits']??null)!==1||($p['new_posts']??null)!==0
        ||!monitor_hook_price27316_sha($p['other_completed_sha256']??null)
        ||!monitor_hook_price27316_sha($p['child_terminal_sha256']??null))return false;
    $at=monitor_hook_preflight_utc_time($cycle['reconciled_at']??null);
    if($at===null||$at<monitor_price_time('2026-11-17T00:00:00+00:00'))return false;
    $original=$cycle;unset($original['recovery'],$original['reconciled_at']);$original['state']='started';
    if(($p['original_cycle_sha256']??null)!==monitor_hook_price27316_hash($original))return false;
    foreach(['max','telegram'] as $platform)if(!is_array($p['receipts'][$platform]??null)
        ||!monitor_hook_price27316_receipt_valid($p['receipts'][$platform],$platform))return false;
    $f=$p['feed']??null;
    if(!is_array($f)||($f['local_and_public_hashes_verified']??null)!==true
        ||($f['verification_owner']??null)!=='frozen_hook_finish_feed'
        ||!monitor_hook_price27316_sha($f['appended_global_states_sha256']??null)
        ||!is_string($f['operation']??null)
        ||preg_match('/\Acommercial-channel-hotel-feeds-([0-9]{8})-update[0-9]+\z/D',$f['operation'],$m)!==1
        ||$f['operation']!==monitor_hook_feed_operation($id['operation'],$m[1])
        ||!is_array($f['files']??null)||count($f['files'])!==3)return false;
    $names=[];foreach($f['files'] as $file){
        $name=$file['name']??null;
        if(!in_array($name,['hotel-posts-max.xml','hotel-posts-telegram.xml','hotel-posts-all.xml'],true)
            ||isset($names[$name])||($file['rows']??null)!==($name==='hotel-posts-all.xml'?1320:660)
            ||!monitor_hook_price27316_sha($file['sha256']??null)
            ||!monitor_hook_price27316_sha($file['expected_previous_sha256']??null)
            ||!is_int($file['bytes']??null)||$file['bytes']<=0)return false;
        $names[$name]=true;
    }
    return true;
}
/** Only modifies cycle metadata; caller appends under original global/child locks. */
function monitor_hook_close_price27316_cycle(array $state,array $originalState,array $globalPin,array $childPin,array $child,array $feedEvidence,int $now):array {
    $id=monitor_hook_price27316_identity();$cycle=$originalState['nightly_cycle']??null;
    monitor_price_require($globalPin===$id['global']&&$childPin===$id['child'],'hook_price27316_prefix_changed');
    monitor_price_require(is_array($cycle)&&($cycle['state']??null)==='started'
        &&($cycle['collector_run_id']??null)===$id['collector_run_id']&&($cycle['night_date']??null)===$id['night_date']
        &&($cycle['budget_seconds']??null)===1800&&($cycle['finish_reserve_seconds']??null)===300
        &&($state['nightly_cycle']??null)===$cycle&&($state['schema']??null)===1
        &&($originalState['pending']['operation']??null)===$id['operation']
        &&($originalState['pending']['tourvisor_hotel_id']??null)===27316
        &&array_key_exists('pending',$state)&&$state['pending']===null,'hook_price27316_not_terminal');
    $before=$originalState['completed']??[];$after=$state['completed']??[];
    monitor_price_require(count($before)===589&&count($after)===589
        &&($after[27316]['operation']??null)===$id['operation']
        &&($after[27316]['feed_operation']??null)===($feedEvidence['operation']??null),'hook_price27316_completion_changed');
    unset($before[27316],$after[27316]);
    $compare=$originalState;$compare['pending']=null;$compare['completed']=$state['completed'];
    monitor_price_require(count($before)===588&&$before===$after&&($originalState['holds']??[])===[]
        &&$compare===$state,'hook_price27316_unrelated_state_changed');
    monitor_price_require(($child['operation']??null)===$id['operation']&&($child['manifest_hash']??null)===$id['manifest_hash']
        &&($child['complete']??null)===true&&($child['feed_binding']['tourvisor_hotel_id']??null)===27316
        &&count($child['posts']??[])===2
        &&($child['reconciliation']['max_puts']??null)===0
        &&($child['reconciliation']['new_posts']??null)===0
        &&($child['reconciliation']['telegram_first_edit_attempts']??null)===1
        &&($child['reconciliation']['max_confirm_calls']??null)===1,'hook_price27316_child_invalid');
    $receipts=[];foreach(['max','telegram'] as $platform){
        $post=$child['posts'][$platform.':regnum-carya-belek']??[];$r=$post['receipt']??[];
        monitor_price_require(($post['state']??null)==='confirmed'&&monitor_hook_price27316_receipt_valid($r,$platform),
            'hook_price27316_receipt_invalid');$receipts[$platform]=$r;
    }
    $cycle['state']='interrupted_reconciled';$cycle['reconciled_at']=gmdate('c',$now);
    $cycle['recovery']=['kind'=>'price27316_original_pair_postfeed_v1','identity'=>$id,
        'original_cycle_sha256'=>monitor_hook_price27316_hash($originalState['nightly_cycle']),
        'other_completed_count'=>588,'other_completed_sha256'=>monitor_hook_price27316_hash($before),
        'child_terminal_sha256'=>monitor_hook_price27316_hash($child),'receipts'=>$receipts,'feed'=>$feedEvidence,
        'max_puts'=>0,'telegram_first_edits'=>1,'new_posts'=>0,'all_660_completed'=>false];
    monitor_price_require(monitor_hook_price27316_cycle_valid($cycle),'hook_price27316_proof_invalid');
    $state['nightly_cycle']=$cycle;return $state;
}

/** Exact PRICE81173 recovery. Pure: the locked caller must supply real journal pins and
 * frozen hook_finish_feed local/public readback evidence. No IO or provider writes. */
function monitor_hook_price81173_identity():array {
    return ['collector_run_id'=>'44204094292','night_date'=>'2026-11-18',
        'operation'=>'commercial-monitor-price-h81173-a95d49d1391292a05d61705bbe200f525ba4d5ae9f7780f1c5615c92e88036a2',
        'manifest_hash'=>'e4af665c0e34b48272b6509b0d41c272ac746dcfec3ab571784efa251d15f72f',
        'global'=>['sha256'=>'05d8643474f0459de7077d7d9280ea11a734dca7583973bee7b98278138b9ad8','bytes'=>486879342,'lines'=>4641],
        'child'=>['sha256'=>'684472cc095e51ce3445b48ceeeac50c89f88f0123cde48c631af044ba4b079c','bytes'=>88956,'lines'=>7]];
}
function monitor_hook_price81173_hash($value):string {
    return hash('sha256',json_encode($value,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
}
function monitor_hook_price81173_sha($value):bool {
    return is_string($value)&&preg_match('/\A[a-f0-9]{64}\z/D',$value)===1;
}
function monitor_hook_price81173_receipt_valid(array $r,string $platform):bool {
    $max=$platform==='max';
    return ($r['state']??null)==='sent'&&($r['platform']??null)===$platform
        &&($r['logical_id']??null)==='commercial-white-hills-81173-v1'
        &&($r['publication_id']??null)===($max?147:144)
        &&is_int($r['version_id']??null)&&($max?$r['version_id']===8095:$r['version_id']>2214)
        &&($r['message_id']??null)===($max?'mid.ffffb6caf0606fed01a19be8d82f26f3':'38')
        &&($r['post_url']??null)===($max?'https://max.ru/channel_anytour/AaGb6NgvJvM':'https://t.me/any_toour/38')
        &&($r['existing_message_reused']??null)===true&&($r['body_photo_button_verified']??null)===true
        &&($r['price_link_verified']??null)===true&&($r['button_text']??null)==='✈️ Узнать стоимость тура'
        &&is_string($r['button_url']??null)&&str_starts_with($r['button_url'],'https://')
        &&($r['price_link_url']??null)===$r['button_url']
        &&($r['monitor_price']['record_id']??null)==='a95d49d1391292a05d61705bbe200f525ba4d5ae9f7780f1c5615c92e88036a2'
        &&is_string($r['text']??null)&&$r['text']!==''&&($r['text_sha256']??null)===hash('sha256',$r['text'])
        &&$r['text_sha256']===($max?'5669803f9b863a47048286543e60bd7485de1ee9e41218b3ce20ba0c61e29f38':'b04ec195d26ae19fa29f9719b49e62dcbc7eea39ca4820521ecc7ed9f2994bb3')
        &&preg_match($max?'~\Ahttps://max\.ru/id9704048781_1_bot\?start=p_[A-Za-z0-9_-]+\z~D':'~\Ahttps://t\.me/anyru_bot\?start=p_[A-Za-z0-9_-]+\z~D',$r['button_url'])===1;
}
function monitor_hook_price81173_cycle_valid(array $cycle):bool {
    $p=$cycle['recovery']??null;$id=monitor_hook_price81173_identity();
    if(!is_array($p)||($cycle['state']??null)!=='interrupted_reconciled'
        ||($cycle['collector_run_id']??null)!==$id['collector_run_id']||($cycle['night_date']??null)!==$id['night_date']
        ||($p['kind']??null)!=='price81173_original_pair_postfeed_v1'||($p['identity']??null)!==$id
        ||!in_array($p['other_completed_count']??null,[594,595],true)||($p['all_660_completed']??null)!==false
        ||($p['original_rejection']??null)!==['http'=>429,'ok'=>false,'error_code'=>429,'retry_after'=>21]
        ||($p['max_puts']??null)!==0||($p['telegram_recovery_edits']??null)!==1||($p['new_posts']??null)!==0
        ||!monitor_hook_price81173_sha($p['other_completed_sha256']??null)
        ||!monitor_hook_price81173_sha($p['child_terminal_sha256']??null))return false;
    $at=monitor_hook_preflight_utc_time($cycle['reconciled_at']??null);
    if($at===null||$at<monitor_price_time('2026-11-18T00:36:37+00:00'))return false;
    $original=$cycle;unset($original['recovery'],$original['reconciled_at']);$original['state']='started';
    if(($p['original_cycle_sha256']??null)!=='100c06778fd1f73ba0f8531a7c74f1aa8e59cec054f8c1676659b6bd670e5a76'
        ||$p['original_cycle_sha256']!==monitor_hook_price81173_hash($original))return false;
    foreach(['max','telegram'] as $platform)if(!is_array($p['receipts'][$platform]??null)
        ||!monitor_hook_price81173_receipt_valid($p['receipts'][$platform],$platform))return false;
    $f=$p['feed']??null;
    if(!is_array($f)||($f['local_and_public_hashes_verified']??null)!==true
        ||($f['verification_owner']??null)!=='frozen_hook_finish_feed'
        ||($f['prefix10_preserved']??null)!==true
        ||!monitor_hook_price81173_sha($f['appended_global_states_sha256']??null)
        ||!is_string($f['operation']??null)
        ||preg_match('/\Acommercial-channel-hotel-feeds-([0-9]{8})-update[0-9]+\z/D',$f['operation'],$m)!==1
        ||$f['operation']!==monitor_hook_feed_operation($id['operation'],$m[1])
        ||!is_array($f['files']??null)||count($f['files'])!==3)return false;
    $preimages=['hotel-posts-max.xml'=>'80d43159c87426a555bc36bd6444fee6b790ec06a19b389f2c7dd2f3f0b18ec3','hotel-posts-telegram.xml'=>'1f4d3b4d49eddcb5e11231f689b8d6e9ea77ae74fd0f2df382c00a5f9b5ee427','hotel-posts-all.xml'=>'65b13a827a08d1f50284718fdfc0680627e61bdff84fb47bf7e99ef4d3e6900a'];
    $names=[];foreach($f['files'] as $file){
        $name=$file['name']??null;
        if(!in_array($name,['hotel-posts-max.xml','hotel-posts-telegram.xml','hotel-posts-all.xml'],true)
            ||isset($names[$name])||($file['rows']??null)!==($name==='hotel-posts-all.xml'?1340:670)
            ||!monitor_hook_price81173_sha($file['sha256']??null)
            ||($file['expected_previous_sha256']??null)!==($preimages[$name]??null)
            ||!is_int($file['bytes']??null)||$file['bytes']<=0)return false;
        $names[$name]=true;
    }
    return true;
}
/** Only modifies cycle metadata; caller appends under original global/child locks. */
function monitor_hook_close_price81173_cycle(array $state,array $originalState,array $globalPin,array $childPin,array $child,array $feedEvidence,int $now):array {
    $id=monitor_hook_price81173_identity();$cycle=$originalState['nightly_cycle']??null;
    monitor_price_require($globalPin===$id['global']&&$childPin===$id['child'],'hook_price81173_prefix_changed');
    monitor_price_require(is_array($cycle)&&($cycle['state']??null)==='started'
        &&($cycle['collector_run_id']??null)===$id['collector_run_id']&&($cycle['night_date']??null)===$id['night_date']
        &&($cycle['budget_seconds']??null)===1800&&($cycle['finish_reserve_seconds']??null)===300
        &&($state['nightly_cycle']??null)===$cycle&&($state['schema']??null)===1
        &&($originalState['pending']['operation']??null)===$id['operation']
        &&($originalState['pending']['tourvisor_hotel_id']??null)===81173
        &&array_key_exists('pending',$state)&&$state['pending']===null,'hook_price81173_not_terminal');
    $before=$originalState['completed']??[];$after=$state['completed']??[];
    monitor_price_require(count($before)===595&&count($after)===595+(array_key_exists(81173,$before)?0:1)
        &&($after[81173]['operation']??null)===$id['operation']
        &&($after[81173]['feed_operation']??null)===($feedEvidence['operation']??null),'hook_price81173_completion_changed');
    unset($before[81173],$after[81173]);
    $compare=$originalState;$compare['pending']=null;$compare['completed']=$state['completed'];
    monitor_price_require(in_array(count($before),[594,595],true)&&$before===$after&&($originalState['holds']??[])===[]
        &&$compare===$state,'hook_price81173_unrelated_state_changed');
    monitor_price_require(($child['operation']??null)===$id['operation']&&($child['manifest_hash']??null)===$id['manifest_hash']
        &&($child['complete']??null)===true&&($child['feed_binding']['tourvisor_hotel_id']??null)===81173
        &&count($child['posts']??[])===2
        &&($child['reconciliation']['original_rejection']??null)===['http'=>429,'ok'=>false,'error_code'=>429,'retry_after'=>21]
        &&($child['reconciliation']['max_puts']??null)===0
        &&($child['reconciliation']['new_posts']??null)===0
        &&($child['reconciliation']['telegram_recovery_edit_attempts']??null)===1
        &&($child['reconciliation']['max_confirm_calls']??null)===0,'hook_price81173_child_invalid');
    $receipts=[];foreach(['max','telegram'] as $platform){
        $post=$child['posts'][$platform.':commercial-white-hills-81173-v1']??[];$r=$post['receipt']??[];
        monitor_price_require(($post['state']??null)==='confirmed'&&monitor_hook_price81173_receipt_valid($r,$platform),
            'hook_price81173_receipt_invalid');$receipts[$platform]=$r;
    }
    $cycle['state']='interrupted_reconciled';$cycle['reconciled_at']=gmdate('c',$now);
    $cycle['recovery']=['kind'=>'price81173_original_pair_postfeed_v1','identity'=>$id,
        'original_cycle_sha256'=>monitor_hook_price81173_hash($originalState['nightly_cycle']),
        'other_completed_count'=>count($before),'other_completed_sha256'=>monitor_hook_price81173_hash($before),
        'child_terminal_sha256'=>monitor_hook_price81173_hash($child),'receipts'=>$receipts,'feed'=>$feedEvidence,
        'original_rejection'=>['http'=>429,'ok'=>false,'error_code'=>429,'retry_after'=>21],
        'max_puts'=>0,'telegram_recovery_edits'=>1,'new_posts'=>0,'all_660_completed'=>false];
    monitor_price_require(monitor_hook_price81173_cycle_valid($cycle),'hook_price81173_proof_invalid');
    $state['nightly_cycle']=$cycle;return $state;
}

/** Original attempt 44891762210 reached only the read of the saved-price export. */
function monitor_hook_saved_read_failure_proof():array {
    return [
        'kind'=>'saved_price_read_failed_before_edit_v1',
        'run_id'=>'44891762210','job_id'=>'136809068824',
        'result_sha256'=>'93bd5546af4fd6adff04af92492437da2d98d06c5ff7a87e19896f8a0d338cc3',
        'result_at'=>'2026-11-21T10:18:45+00:00',
        'journal'=>['sha256'=>'1d42634f14d9fc461472bc21fc897053166b9a6b1403f07a28f523099a57247f','bytes'=>1874681123,'lines'=>11806],
        'cycle'=>['night_date'=>'2026-11-21','state'=>'started','collector_run_id'=>'44891762210',
            'collection_started_at'=>'2026-11-21T09:56:09+00:00','started_at'=>'2026-11-21T10:13:31+00:00',
            'budget_seconds'=>1800,'finish_reserve_seconds'=>300],
    ];
}

function monitor_hook_saved_read_failure_cycle_valid(array $cycle):bool {
    $proof=monitor_hook_saved_read_failure_proof();
    $closedAt=monitor_hook_preflight_utc_time($cycle['reconciled_at']??null);
    if(($cycle['state']??null)!=='interrupted_reconciled'||($cycle['recovery']??null)!==$proof
        ||$closedAt===null||$closedAt<monitor_price_time($proof['result_at']))return false;
    unset($cycle['recovery'],$cycle['reconciled_at']);
    $cycle['state']='started';
    return $cycle===$proof['cycle'];
}

/** The caller holds the existing exclusive journal lock after checking installed source. */
function monitor_hook_close_saved_read_failure(array $state,array $journalPin,int $now):?array {
    $proof=monitor_hook_saved_read_failure_proof();
    $cycle=$state['nightly_cycle']??null;
    if(!is_array($cycle)||($cycle['collector_run_id']??null)!==$proof['run_id']||($cycle['state']??null)!=='started')return null;
    monitor_price_require($journalPin===$proof['journal']&&$cycle===$proof['cycle']
        &&($state['schema']??null)===1&&array_key_exists('pending',$state)&&$state['pending']===null,
        'hook_saved_read_failure_recovery_state_changed');
    monitor_price_require($now>=monitor_price_time($proof['result_at']),'hook_saved_read_failure_recovery_clock_invalid');
    $cycle['state']='interrupted_reconciled';
    $cycle['recovery']=$proof;
    $cycle['reconciled_at']=gmdate('c',$now);
    $state['nightly_cycle']=$cycle;
    return $state;
}

/** Evidence for the interrupted TV109 feed readback, not a general pending-operation release. */
function monitor_hook_tv109_recovery_proof():array {
    return [
        'kind'=>'tv109_confirmed_feed_readback_v1',
        'collector_run_id'=>'native-top500:bf02c2f3391dab4c067553f50aec1267cfc11118b366ebd1c4e263b3751b6970',
        'native_receipt_sha256'=>'83f70e84dd1aa2eeb0d5754a42cbe9bad550595573fdd3df737e2c46cf6321f0',
        'collection_started_at'=>'2026-12-07T12:15:02+00:00',
        'original_writer_run'=>'47821955262',
        'independent_readback_run'=>'47838237236',
        'journal'=>['sha256'=>'431b6203cd744b1ac3cb8136bc0c372a01eaaa75db5fb90c2ea1d7218f0d2692',
            'bytes'=>3553389693,'lines'=>19976],
        'files'=>[
            'hotel-posts-telegram.xml'=>'6c5d1654c4db6d7336b4a6afe7f452d21e177f7c4912df16eee796995ba9e9f2',
            'hotel-posts-max.xml'=>'39f9466cc6674b9cd9d8effc9b0e9b1bb83a98ec320464e4c549eb46748a593f',
            'hotel-posts-all.xml'=>'a061abf1e6825ca2359a5727cea09b72889392448f23434a77f5b1a10a7c6e4b',
        ],
    ];
}

function monitor_hook_tv109_original_cycle(array $cycle):bool {
    $proof=monitor_hook_tv109_recovery_proof();
    return ($cycle['state']??null)==='started' && ($cycle['night_date']??null)==='2026-12-07'
        && ($cycle['collector_run_id']??null)===$proof['collector_run_id']
        && ($cycle['native_receipt_sha256']??null)===$proof['native_receipt_sha256']
        && ($cycle['collection_started_at']??null)===$proof['collection_started_at']
        && monitor_hook_preflight_utc_time($cycle['started_at']??null)!==null;
}

function monitor_hook_tv109_recovered_cycle_valid(array $cycle):bool {
    if (($cycle['state']??null)!=='interrupted_reconciled'
        || ($cycle['recovery']??null)!==monitor_hook_tv109_recovery_proof()) return false;
    $at=monitor_hook_preflight_utc_time($cycle['reconciled_at']??null);
    if ($at===null || $at<strtotime('2026-12-07T14:08:23Z')) return false;
    $cycle['state']='started';
    return monitor_hook_tv109_original_cycle($cycle);
}

/** Validate the frozen pending record and return its exact feed files for fresh readback. */
function monitor_hook_tv109_pending_files(array $state,array $pin):?array {
    $cycle=$state['nightly_cycle']??null;
    if (!is_array($cycle) || !monitor_hook_tv109_original_cycle($cycle)) return null;
    $proof=monitor_hook_tv109_recovery_proof();
    $pending=$state['pending']??null;
    monitor_price_require($pin===$proof['journal'] && ($state['schema']??null)===1
        && is_array($state['completed']??null) && is_array($pending)
        && ($pending['tourvisor_hotel_id']??null)===109 && ($pending['phase']??null)==='feed_started'
        && !isset($pending['child_failure'])
        && ($pending['collector_cycle']??null)===monitor_hook_preflight_cycle_identity($cycle),
        'hook_tv109_pending_changed_stop');
    $operation=$pending['operation']??'';
    $at=monitor_hook_preflight_utc_time($pending['at']??null);
    monitor_price_require(is_string($operation) && preg_match('/\Acommercial-monitor-price-h109-[a-f0-9]{64}\z/D',$operation)===1
        && $at!==null && $at>=monitor_price_time($cycle['started_at'])
        && ($state['completed'][109]['operation']??null)!==$operation
        && ($pending['feed_operation']??null)===monitor_hook_feed_operation($operation,'20261207'),
        'hook_tv109_pending_changed_stop');
    $files=$pending['files']??[];
    monitor_price_require(is_array($files) && count($files)===count($proof['files']),
        'hook_tv109_feed_evidence_changed_stop');
    $names=[];
    foreach ($files as $file) {
        $name=$file['name']??'';
        monitor_price_require(is_string($name) && isset($proof['files'][$name]) && !isset($names[$name])
            && ($file['sha256']??null)===$proof['files'][$name]
            && is_int($file['bytes']??null) && $file['bytes']>0 && $file['bytes']<=4000000,
            'hook_tv109_feed_evidence_changed_stop');
        $names[$name]=true;
    }
    return $files;
}

/** Commit both terminal fields in one append after exact post and feed readback. */
function monitor_hook_close_tv109_feed(array $state,array $pin,array $verifiedHashes,int $now):array {
    monitor_price_require(monitor_hook_tv109_pending_files($state,$pin)!==null,'hook_tv109_pending_changed_stop');
    $proof=monitor_hook_tv109_recovery_proof();
    $expected=$proof['files'];
    ksort($expected);
    ksort($verifiedHashes);
    monitor_price_require($verifiedHashes===$expected,'hook_tv109_feed_evidence_changed_stop');
    $pending=$state['pending'];
    $when=gmdate('c',$now);
    $cycle=$state['nightly_cycle'];
    $cycle['state']='interrupted_reconciled';
    $cycle['recovery']=$proof;
    $cycle['reconciled_at']=$when;
    monitor_price_require(monitor_hook_tv109_recovered_cycle_valid($cycle),'hook_tv109_recovery_clock_invalid');
    $state['completed'][109]=['operation'=>$pending['operation'],'at'=>$when,'feed_operation'=>$pending['feed_operation']];
    $state['pending']=null;
    $state['nightly_cycle']=$cycle;
    return $state;
}

/** Evidence for the interrupted TV95159 feed readback, not a general pending-operation release. */
function monitor_hook_tv95159_recovery_proof():array {
    return [
        'kind'=>'tv95159_confirmed_feed_readback_v1',
        'collector_run_id'=>'native-top500:0086c7c46d0d5bc4de640f045449268f2657166128157339a113ede977cc1ce6',
        'native_receipt_sha256'=>'e510dd65fde79748ea07a84cf2c9d28f0bbaa3d9e4b51a5a13124df6c72b32fe',
        'collection_started_at'=>'2026-12-08T03:15:01+00:00',
        'original_writer_run'=>'47980233953',
        'independent_readback_run'=>'47981836920',
        'journal_tail'=>'4df464c47782a80bd342617ab96e6601c92d4f48d58c554406dba19e9d63c810',
        'operation'=>'commercial-monitor-price-h95159-331eb974d8d57161984a33f5304422c8638e8cd5a7b6ff69b0f6374c1b750046',
        'feed_operation'=>'commercial-channel-hotel-feeds-20261208-update41942067014914517',
        'files'=>[
            'hotel-posts-telegram.xml'=>'11b6184a80aa64cf0c9c5aa5f2138bc50ada8fa1d456ea4599b7e85187ce5cb6',
            'hotel-posts-max.xml'=>'5a1d1e69cd80dc87577268feeaf4261bc660aec6fab6e1b44d5e8e288173aca5',
            'hotel-posts-all.xml'=>'8c14067dbf539b2ae7e0e0b719ddda5a71b133b7c0fd75400bec0d073516ef41',
        ],
    ];
}

function monitor_hook_tv95159_original_cycle(array $cycle):bool {
    $proof=monitor_hook_tv95159_recovery_proof();
    return ($cycle['state']??null)==='started' && ($cycle['night_date']??null)==='2026-12-08'
        && ($cycle['collector_run_id']??null)===$proof['collector_run_id']
        && ($cycle['native_receipt_sha256']??null)===$proof['native_receipt_sha256']
        && ($cycle['collection_started_at']??null)===$proof['collection_started_at']
        && monitor_hook_preflight_utc_time($cycle['started_at']??null)!==null;
}

function monitor_hook_tv95159_recovered_cycle_valid(array $cycle):bool {
    if (($cycle['state']??null)!=='interrupted_reconciled'
        || ($cycle['recovery']??null)!==monitor_hook_tv95159_recovery_proof()) return false;
    $at=monitor_hook_preflight_utc_time($cycle['reconciled_at']??null);
    if ($at===null || $at<strtotime('2026-12-08T03:51:39Z')) return false;
    $cycle['state']='started';
    return monitor_hook_tv95159_original_cycle($cycle);
}

/** Validate the frozen pending record and return its exact feed files for fresh readback. */
function monitor_hook_tv95159_pending_files(array $state,string $tailHash):?array {
    $cycle=$state['nightly_cycle']??null;
    if (!is_array($cycle) || !monitor_hook_tv95159_original_cycle($cycle)) return null;
    $proof=monitor_hook_tv95159_recovery_proof();
    $pending=$state['pending']??null;
    monitor_price_require($tailHash===$proof['journal_tail'] && ($state['schema']??null)===1
        && is_array($state['completed']??null) && is_array($pending)
        && ($pending['tourvisor_hotel_id']??null)===95159 && ($pending['phase']??null)==='feed_started'
        && !isset($pending['child_failure'])
        && ($pending['collector_cycle']??null)===monitor_hook_preflight_cycle_identity($cycle),
        'hook_tv95159_pending_changed_stop');
    $operation=$pending['operation']??'';
    $at=monitor_hook_preflight_utc_time($pending['at']??null);
    monitor_price_require(is_string($operation) && $operation===$proof['operation']
        && $at!==null && $at>=monitor_price_time($cycle['started_at'])
        && ($state['completed'][95159]['operation']??null)!==$operation
        && ($pending['feed_operation']??null)===$proof['feed_operation'],
        'hook_tv95159_pending_changed_stop');
    $files=$pending['files']??[];
    monitor_price_require(is_array($files) && count($files)===count($proof['files']),
        'hook_tv95159_feed_evidence_changed_stop');
    $names=[];
    foreach ($files as $file) {
        $name=$file['name']??'';
        monitor_price_require(is_string($name) && isset($proof['files'][$name]) && !isset($names[$name])
            && ($file['sha256']??null)===$proof['files'][$name]
            && is_int($file['bytes']??null) && $file['bytes']>0 && $file['bytes']<=4000000,
            'hook_tv95159_feed_evidence_changed_stop');
        $names[$name]=true;
    }
    return $files;
}

/** Commit both terminal fields in one append after exact post and feed readback. */
function monitor_hook_close_tv95159_feed(array $state,string $tailHash,array $verifiedHashes,int $now):array {
    monitor_price_require(monitor_hook_tv95159_pending_files($state,$tailHash)!==null,'hook_tv95159_pending_changed_stop');
    $proof=monitor_hook_tv95159_recovery_proof();
    $expected=$proof['files'];
    ksort($expected);
    ksort($verifiedHashes);
    monitor_price_require($verifiedHashes===$expected,'hook_tv95159_feed_evidence_changed_stop');
    $pending=$state['pending'];
    $when=gmdate('c',$now);
    $cycle=$state['nightly_cycle'];
    $cycle['state']='interrupted_reconciled';
    $cycle['recovery']=$proof;
    $cycle['reconciled_at']=$when;
    monitor_price_require(monitor_hook_tv95159_recovered_cycle_valid($cycle),'hook_tv95159_recovery_clock_invalid');
    $state['completed'][95159]=['operation'=>$pending['operation'],'at'=>$when,'feed_operation'=>$pending['feed_operation']];
    $state['pending']=null;
    $state['nightly_cycle']=$cycle;
    return $state;
}

function monitor_hook_tv630_proof(): array {
    return [
        'collector_run_id'=>'native-top500:22258dae8552a35a1ad59d734b7c7e47a010871ff0d76c36640b4014dfbf5cbf',
        'native_receipt_sha256'=>'b9d31141cbe2b32ed78c41546e68537224219bab9353ce44c09545a1e22242ed',
        'collection_started_at'=>'2026-12-08T04:45:01+00:00',
        'journal_tail'=>'9e200557dfd44524293859ddead9baa7586b58a44a1358a59fae8c93df9adbc2',
        'operation'=>'commercial-monitor-price-h630-fb267281cce1d086bc7a0c84196c2d0eece28a355b32eebb4f2bea2454087ca5',
        'max_url'=>'https://max.ru/channel_anytour/AaHqkMnydfY',
        'max_mid'=>'mid.ffffb6caf0606fed01a1ea90c9f275f6',
        'max_publication_id'=>1983,
        'telegram_url'=>'https://t.me/any_toour/917',
        'prior_caption'=>'a9c9f6ca02b4fbb7aaa3f54aef9ef4faca309c825dca1023d1cf5e10810a81eb',
        'target_caption'=>'170fb84ae86feb325da90256603cc5f56308302e1eaa5f5a481f216d9a372e80',
        'readback_run_id'=>47992793104,
        'files'=>[
            'hotel-posts-max.xml'=>'160307024aca6eee8535f3c5ab59331f6e1b571f140e15dcb9e227cdda1aa08e',
            'hotel-posts-telegram.xml'=>'c1a4ce7bf9419bf8802325a6d19c74b7d0baa393ec0abbdd1cfb93c1172cfeb8',
            'hotel-posts-all.xml'=>'9150defc7fd7320eb36338ee795fc19b8d5124743bca545a2a41e2fc64a73c6b',
        ],
    ];
}

function monitor_hook_tv630_original_cycle(array $cycle): bool {
    $proof=monitor_hook_tv630_proof();
    return ($cycle['state']??null)==='started' && ($cycle['night_date']??null)==='2026-12-08'
        && ($cycle['collector_run_id']??null)===$proof['collector_run_id']
        && ($cycle['native_receipt_sha256']??null)===$proof['native_receipt_sha256']
        && ($cycle['collection_started_at']??null)===$proof['collection_started_at']
        && monitor_hook_preflight_utc_time($cycle['started_at']??null)!==null;
}

function monitor_hook_tv630_held_cycle_valid(array $cycle): bool {
    if (($cycle['state']??null)!=='interrupted_address_held'
        || ($cycle['address_hold']??null)!==monitor_hook_tv630_proof()) return false;
    $at=monitor_hook_preflight_utc_time($cycle['reconciled_at']??null);
    $cycle['state']='started';
    return $at!==null && $at>=strtotime('2026-12-08T05:17:01Z') && monitor_hook_tv630_original_cycle($cycle);
}

function monitor_hook_tv630_original_child(array $child): bool {
    $proof=monitor_hook_tv630_proof();
    $posts=$child['posts']??null;
    if (($child['operation']??null)!==$proof['operation'] || !is_array($posts)
        || array_keys($posts)!==['max:commercial-hotel-630-v1'] || ($child['configs']??null)!==[]
        || !empty($child['complete']) || isset($child['terminal'])) return false;
    $max=$posts['max:commercial-hotel-630-v1'];
    $plan=$max['plan']??[];
    $binding=$child['feed_binding']??[];
    return ($max['state']??null)==='text_edit_returned' && ($max['provider_edit_returned']??null)===false
        && is_int($max['edit_request_start_ms']??null) && !isset($max['receipt'])
        && ($plan['platform']??null)==='max' && ($plan['post_url']??null)===$proof['max_url']
        && ($plan['message_id']??null)===$proof['max_mid'] && ($plan['publication_id']??null)===$proof['max_publication_id']
        && is_string($plan['text']??null) && hash('sha256',$plan['text'])===$proof['target_caption']
        && ($plan['monitor_price']['record_id']??null)===substr($proof['operation'],-64)
        && ($binding['tourvisor_hotel_id']??null)===630 && ($binding['posts']['max']??null)===$proof['max_url']
        && ($binding['posts']['telegram']??null)===$proof['telegram_url'];
}

/** Hold the address across cycles, including later record IDs. Preserve the unresolved child journal. */
function monitor_hook_close_tv630_with_hold(array $state,string $tailHash,array $child,int $now): array {
    $proof=monitor_hook_tv630_proof();
    $cycle=$state['nightly_cycle']??null;
    $pending=$state['pending']??null;
    monitor_price_require($tailHash===$proof['journal_tail'] && ($state['schema']??null)===1
        && is_array($cycle) && monitor_hook_tv630_original_cycle($cycle) && is_array($pending)
        && ($pending['phase']??null)==='post_started' && ($pending['tourvisor_hotel_id']??null)===630
        && ($pending['operation']??null)===$proof['operation'] && !isset($pending['feed_operation'])
        && ($pending['collector_cycle']??null)===monitor_hook_preflight_cycle_identity($cycle)
        && ($pending['child_failure']['error']??null)==='max_content_edit_readback_mismatch'
        && !isset($state['tv630_hold']) && monitor_hook_tv630_original_child($child), 'hook_tv630_original_evidence_changed');
    $cycle['state']='interrupted_address_held';
    $cycle['address_hold']=$proof;
    $cycle['reconciled_at']=gmdate('c',$now);
    monitor_price_require(monitor_hook_tv630_held_cycle_valid($cycle),'hook_tv630_hold_time_invalid');
    $state['nightly_cycle']=$cycle;
    $state['tv630_hold']=$proof;
    $state['pending']=null;
    return $state;
}


/** Reuse the original append-only journal; a later collector never erases replay history. */
function monitor_hook_attempted_collector_runs(array $journalLines,?array $tv1582ClosedCycle=null):array {
    $runs=[];
    foreach($journalLines as $line){
        try{$entry=json_decode($line,true,64,JSON_THROW_ON_ERROR);}catch(Throwable $e){throw new RuntimeException('hook_nightly_history_invalid');}
        monitor_price_require(is_array($entry),'hook_nightly_history_invalid');
        $cycle=$entry['nightly_cycle']??null;if($cycle===null)continue;
        monitor_price_require(is_array($cycle)&&monitor_hook_cycle_id_valid($cycle['collector_run_id']??null,$cycle['collection_started_at']??null)
            &&(in_array($cycle['state']??null,['started','completed','budget_exhausted'],true)
                ||monitor_hook_reconciled_cycle_valid($cycle)||monitor_hook_expired_reconciled_cycle_valid($cycle)
                ||monitor_hook_preflight_cycle_valid($cycle)||monitor_hook_price27316_cycle_valid($cycle)||monitor_hook_price81173_cycle_valid($cycle)
                ||monitor_hook_saved_read_failure_cycle_valid($cycle)||monitor_hook_tv109_recovered_cycle_valid($cycle)||monitor_hook_tv95159_recovered_cycle_valid($cycle)||monitor_hook_tv630_held_cycle_valid($cycle)
                ||monitor_hook_attempt_recovery_cycle_valid($cycle)
                ||($tv1582ClosedCycle!==null && $cycle===$tv1582ClosedCycle && (monitor_tv1582_cycle_valid($cycle)||($cycle['state']??null)==='interrupted_superseded'))),'hook_nightly_history_invalid');
        $runs['run:'.$cycle['collector_run_id']]=true;
        if(isset($cycle['attempt_recovery']['recovery_run_id'])){
            $recovery=$cycle['attempt_recovery']['recovery_run_id'];
            monitor_price_require(monitor_hook_attempt_recovery_cycle_valid($cycle)
                && preg_match('/\Anative-top500:[a-f0-9]{64}\z/D',$recovery)===1,'hook_nightly_history_invalid');
            $runs['run:'.$recovery]=true;
        }
    }
    return $runs;
}
/** Read the original prefix once. The caller owns its lock and closes the stream. */
function monitor_hook_read_history($stream):array {
    monitor_price_require(is_resource($stream)&&get_resource_type($stream)==='stream'&&rewind($stream),'hook_journal_read_failed');
    $hash=hash_init('sha256');$bytes=0;$lines=0;$last=null;$trailingBlankLines=0;$attempted=[];
    $tv1582=null;$tv1582ClosedCycle=null;$tv1582Hold=null;
    while(($line=fgets($stream))!==false){
        monitor_price_require(str_ends_with($line,"\n"),'hook_journal_incomplete_stop');
        hash_update($hash,$line);$bytes+=strlen($line);$lines++;
        if($line==="\n"){
            monitor_price_require($last!==null,'hook_nightly_history_invalid');$trailingBlankLines++;continue;
        }
        monitor_price_require($trailingBlankLines===0,'hook_nightly_history_invalid');
        if($lines===MONITOR_TV1582_GLOBAL_LINES && $bytes===MONITOR_TV1582_GLOBAL_BYTES
            && hash('sha256',$line)===MONITOR_TV1582_GLOBAL_TAIL && hash_final(hash_copy($hash))===MONITOR_TV1582_GLOBAL_SHA){
            $tv1582=monitor_tv1582_start_history(json_decode($line,true,64,JSON_THROW_ON_ERROR));
        }elseif($tv1582!==null && $tv1582ClosedCycle===null){
            $tv1582=monitor_tv1582_advance_history($tv1582,json_decode($line,true,64,JSON_THROW_ON_ERROR));
            $tv1582['offset']=$bytes;
            if($tv1582['stage']==='closed'){
                $tv1582ClosedCycle=$tv1582['previous']['nightly_cycle'];
                $tv1582Hold=$tv1582['previous']['tv1582_hold']??null;
            }
        }elseif($tv1582Hold!==null){
            $entry=json_decode($line,true,64,JSON_THROW_ON_ERROR);
            monitor_price_require(($entry['tv1582_hold']??null)===$tv1582Hold,'hook_tv1582_superseded_hold_changed');
        }
        $attempted+=monitor_hook_attempted_collector_runs([$line],$tv1582ClosedCycle);$last=$line;
    }
    monitor_price_require(feof($stream),'hook_journal_read_failed');
    $result=['state'=>$last===null?null:json_decode($last,true,64,JSON_THROW_ON_ERROR),'attempted_runs'=>$attempted,
        'pin'=>['sha256'=>hash_final($hash),'bytes'=>$bytes,'lines'=>$lines],'trailing_blank_lines'=>$trailingBlankLines];
    if($tv1582!==null && $tv1582ClosedCycle===null)$result['tv1582']=$tv1582;
    return $result;
}
/** Describe this pass without relabelling the legacy process/cycle outcome or public price freshness. */
function monitor_hook_result_summary(array $out):array {
    $inspect=($out['mode']??null)==='read_only_hook_inspection';$skipped=isset($out['skipped']);
    $roster=$out['roster_pairs']??null;$scanned=$out['scanned_pairs']??null;$remaining=$out['remaining_unscanned_pairs']??null;
    $knownScope=is_int($roster)&&$roster>0;
    $scanComplete=!$skipped&&$knownScope&&is_int($scanned)&&is_int($remaining)?$scanned===$roster&&$remaining===0:null;
    $updated=$out['updated_pairs']??null;$unchanged=$out['unchanged_pairs']??null;
    $deferred=$out['deferred']??null;$held=$out['held_pairs']??null;
    $allApplied=($out['ok']??null)===true&&$scanComplete===true&&is_int($updated)&&$updated>=0
        &&is_int($unchanged)&&$unchanged>=0&&$updated+$unchanged===$roster&&$held===0&&$deferred===[];
    $noFresh=0;foreach(is_array($deferred)?$deferred:[] as $item)if(is_array($item)&&($item['reason']??null)==='no_fresh_observation')$noFresh++;
    $status=($out['ok']??null)!==true?'blocked':($skipped?'skipped':($inspect?'inspected':($allApplied?'completed':'partial')));
    return ['result_status'=>$status,'scan_complete'=>$scanComplete,
        'all_pairs_applied_or_unchanged'=>$inspect||$skipped?null:$allApplied,'no_fresh_observation_pairs'=>$noFresh];
}
/** Legacy name/state retained; maintenance follows each original successful collector at any hour. */
function monitor_hook_nightly_gate(array $state,int $now,?string $collectionStartedAt,?string $collectorRunId,array $attemptedRuns=[],?array $nativeReceipt=null):array {
    if($nativeReceipt===null){
        monitor_price_require(is_string($collectorRunId)&&preg_match('/\A[1-9][0-9]{0,19}\z/D',$collectorRunId)===1,'hook_nightly_collector_run_invalid');
    }else{
        monitor_price_require($collectionStartedAt===$nativeReceipt['collection_started_at']&&$collectorRunId===$nativeReceipt['collector_run_id']
            &&monitor_hook_cycle_id_valid($collectorRunId,$collectionStartedAt)&&str_starts_with($collectorRunId,'native-top500:'),
            'hook_native_receipt_invalid');
        monitor_price_require($now+300<$nativeReceipt['deadline'],'hook_native_deadline_elapsed');
    }
    $collectionAt=monitor_price_time($collectionStartedAt);
    monitor_price_require($collectionAt<=$now+60&&$now-$collectionAt<=3600,'hook_nightly_collection_time_invalid');
    $local=(new DateTimeImmutable('@'.$collectionAt))->setTimezone(new DateTimeZone('Europe/Moscow'));
    $night=$local->format('Y-m-d');
    if(($state['pending']??null)!==null)return ['due'=>false,'blocked'=>true,'reason'=>'hook_pending_operation_requires_reconciliation','night_date'=>$night];
    $prior=$state['nightly_cycle']??null;
    if($prior!==null){
        monitor_price_require(is_array($prior)&&is_string($prior['night_date']??null)
            &&preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/D',$prior['night_date'])===1
            &&(in_array($prior['state']??null,['started','completed','budget_exhausted'],true)||monitor_hook_reconciled_cycle_valid($prior)
                ||monitor_hook_expired_reconciled_cycle_valid($prior)||monitor_hook_preflight_cycle_valid($prior)||monitor_hook_price27316_cycle_valid($prior)||monitor_hook_price81173_cycle_valid($prior)
                ||monitor_hook_saved_read_failure_cycle_valid($prior)||monitor_hook_tv109_recovered_cycle_valid($prior)||monitor_hook_tv95159_recovered_cycle_valid($prior)||monitor_hook_tv630_held_cycle_valid($prior)||monitor_tv1582_cycle_valid($prior)
                ||monitor_hook_attempt_recovery_cycle_valid($prior)
                ||(($prior['state']??null)==='interrupted_superseded' && ($prior['collector_run_id']??null)===MONITOR_TV1582_RUN
                    && isset($state['tv1582_hold']) && $state['tv1582_hold']===($prior['tv1582_hold']??null)))
            &&monitor_hook_cycle_id_valid($prior['collector_run_id']??null,$prior['collection_started_at']??null)
            &&is_string($prior['collection_started_at']??null),'hook_nightly_cycle_invalid');
        monitor_price_require($prior['night_date']<=$night,'hook_nightly_clock_moved_back');
        if($prior['state']==='started')return ['due'=>false,'blocked'=>true,
            'reason'=>'hook_nightly_original_attempt_unresolved',
            'night_date'=>$night,'cycle'=>$prior];
    }
    if(isset($attemptedRuns['run:'.$collectorRunId])||($prior['collector_run_id']??null)===$collectorRunId)
        return ['due'=>false,'blocked'=>false,'reason'=>'collector_cycle_already_attempted','night_date'=>$night,'cycle'=>$prior];
    if($prior!==null)monitor_price_require($collectionAt>=monitor_price_time($prior['collection_started_at']),'hook_nightly_clock_moved_back');
    return ['due'=>true,'blocked'=>false,'night_date'=>$night,'cycle'=>[
        'night_date'=>$night,'state'=>'started','collector_run_id'=>$collectorRunId,
        'collection_started_at'=>gmdate('c',$collectionAt),'started_at'=>gmdate('c',$now),
        'budget_seconds'=>1800,'finish_reserve_seconds'=>300,
    ]+($nativeReceipt===null?[]:['native_receipt_sha256'=>$nativeReceipt['receipt_sha256']])];
}
/** Stop admitting new pairs early enough to finish the current original pair. No writer is killed. */
function monitor_hook_pass_policy(bool $nightly,int $rosterCount,int $startedAt):array {
    monitor_price_require(($rosterCount>=1&&$rosterCount<=1000)||($nightly&&$rosterCount===1043),'hook_roster_scope_changed');
    return ['pair_limit'=>$nightly?min($rosterCount,1000):30,'budget_seconds'=>$nightly?1800:480,
        'finish_reserve_seconds'=>$nightly?300:0,'admit_until'=>$startedAt+($nightly?1500:480)];
}
function monitor_hook_can_start_pair(array $policy,int $now,int $updatedPairs):bool {
    return $now<$policy['admit_until']&&$updatedPairs<$policy['pair_limit'];
}
/** Saved exports last 15 minutes; refresh the read-only snapshot before that boundary. */
function monitor_hook_snapshot_refresh_due(int $fetchedAt,int $now):bool {
    return $now-$fetchedAt>=600;
}




/** Only the interrupted operation in independent read 50024242684. No delivery credit. */
function monitor_hook_tv1649_hold(array $state, string $tailHash, string $childHash, array $child,
    array $posts, array $feeds, array $receipt, array $attempted, int $now): array {
    $pending=$state['pending']??[];
    $cycle=$state['nightly_cycle']??[];
    $run=$receipt['collector_run_id']??'';
    $start=monitor_hook_preflight_utc_time($receipt['collection_started_at']??null);
    $finish=monitor_hook_preflight_utc_time($receipt['finished_at']??null);
    monitor_price_require($tailHash==='14250993bd990b48083a391950e205e5b45fcd3ad05e1e567744751f2ef55a9b'
        && $childHash==='b62ff7af83ca7b3cad66d143bddc7cdea299df8e01212d51bcb2ac6245a46c0c'
        && ($cycle['native_receipt_sha256']??null)==='1a79408d737cfb9a773c38fc424c5268dfe892a3fe2571127080d080cafe5bab'
        && ($cycle['collector_run_id']??null)===monitor_hook_native_cycle_id('2026-12-17T09:00:01+00:00')
        && ($pending['tourvisor_hotel_id']??null)===1649 && ($pending['phase']??null)==='post_started'
        && ($pending['operation']??null)==='commercial-monitor-price-h1649-377f19c4fefa98241c52dc729e5cbf26e1a6798a6c9653f7f78355768b829467'
        && ($pending['child_failure']['error']??null)==='max_edit_window_closed'
        && ($child['complete']??false)===false && isset($state['holds'][66860],$state['holds'][68661])
        && !isset($state['feed_batch']) && !isset($state['xml_pending']) && ($state['telegram_pending']??[])===[],
        'hook_tv1649_original_changed');
    monitor_price_require($start!==null && $finish!==null && $start>strtotime('2026-12-17T09:29:52Z')
        && $start<=$finish && $finish<=$now && $now<min($finish+600,$start+1500)
        && $run===monitor_hook_native_cycle_id($receipt['collection_started_at']) && !isset($attempted['run:'.$run])
        && is_int($receipt['deadline']??null) && $now+300<$receipt['deadline']
        && preg_match('/\A[a-f0-9]{64}\z/D',$receipt['receipt_sha256']??'')===1
        && $receipt['receipt_sha256']!==$cycle['native_receipt_sha256'],'hook_tv1649_receipt_stop');
    $phases=[];
    foreach($child['posts']??[] as $entry)$phases[$entry['plan']['platform']]=$entry['state'];
    monitor_price_require(($phases['telegram']??null)==='confirmed' && ($phases['max']??null)==='max_edit_window_closed'
        && ($posts['telegram']??null)==='target' && ($posts['max']??null)==='old'
        && $feeds===array_fill_keys(['hotel-posts-telegram.xml','hotel-posts-max.xml','hotel-posts-all.xml'],'old'),
        'hook_tv1649_readback_stop');
    $next=monitor_hook_apply_attempt_readback($state,$child,$posts,$feeds,$now);
    $reason=$next['holds'][1649]['reason']??null;
    monitor_price_require($reason==='partial_write_or_readback_unavailable','hook_tv1649_hold_stop');
    $next=monitor_hook_close_interrupted_attempt($next,$pending,$child,$reason,$now);
    $next['nightly_cycle']['attempt_recovery']['recovery_run_id']=$run;
    $next['nightly_cycle']['attempt_recovery']['recovery_receipt_sha256']=$receipt['receipt_sha256'];
    return $next;
}
