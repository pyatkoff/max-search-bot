<?php
declare(strict_types=1);

/** Input/receipt checks shared by the existing post editor and static-feed writer.
 * No supplier calls, database writes, credentials, scheduler or publication transport.
 */
function monitor_price_require(bool $ok,string $reason):void {
    if(!$ok)throw new RuntimeException($reason);
}
/** The sole alternate reviewed blob is APP #2197's managerContext read.
 * Legacy editors and all other monitored inputs keep their exact pins.
 */
function monitor_price_surface_blob(bool $monitor,string $path,string $pin,string $actual):bool {
    if(!$monitor || $path!=='services/ChannelPostRegistryService.php')return $actual===$pin;
    return $pin==='7a157f6226baa43d030d6bda65dd2c83bcab24a3'
        && ($actual===$pin || $actual==='2e27216ae957b206d57094fbbc66a00a626e5ba1');
}
/** Preserve only bounded transport diagnostics. A failed PUT never authorizes replay. */
function monitor_price_max_failure(?array $failure): array {
    $status=$failure['http_code']??null;
    $category=$failure['category']??null;
    return [
        'http_code'=>is_int($status) && ($status===0 || ($status>=300 && $status<=599)) ? $status : null,
        'category'=>in_array($category,['temporary','blocked','suspended','unavailable'],true) ? $category : 'unknown',
    ];
}

/** MAX Message.timestamp is creation time in ms. An edit event cannot extend it. */
function monitor_price_max_window(mixed $created,int $now):string {
    if(is_string($created) && preg_match('/^[1-9][0-9]{12}$/D',$created))$created=(int)$created;
    if(!is_int($created) || $created<1000000000000 || $created>$now)return 'max_creation_unknown';
    return $now-$created>=7*86400000?'max_edit_window_closed':'open';
}

function monitor_price_max_closed(array $entry):bool {
    return array_keys($entry)===['state','plan','provider_write_attempts','created_ms','checked_ms']
        && $entry['state']==='max_edit_window_closed' && ($entry['plan']['platform']??null)==='max'
        && $entry['provider_write_attempts']===0 && is_int($entry['checked_ms']) && is_int($entry['created_ms'])
        && monitor_price_max_window($entry['created_ms'],$entry['checked_ms'])==='max_edit_window_closed';
}

// A 2xx status alone does not establish that MAX accepted the edit.
function monitor_price_max_ack(mixed $response): string {
    $success=is_array($response)?($response['success']??null):null;
    return match ($success) {
        true=>'accepted', false=>'rejected', default=>'unknown',
    };
}

function monitor_price_max_attempt_summary(array $child): ?array {
    foreach ($child['posts']??[] as $entry) {
        if (($entry['plan']['platform']??null)!=='max' || ($entry['state']??null)!=='text_edit_returned'
            || ($entry['provider_write_attempts']??null)!==1) continue;
        if (($entry['provider_edit_returned']??null)===true) {
            $ack=$entry['max_edit_ack']??null;
            return ['http_class'=>'2xx','ack'=>in_array($ack,['accepted','rejected'],true)?$ack:'unknown'];
        }
        if (($entry['provider_edit_returned']??null)!==false) continue;
        $failure=$entry['max_edit_failure']??null;
        return monitor_price_max_failure(is_array($failure)?$failure:null);
    }
    return null;
}

/** Bounded verifyChannel evidence only; never retain provider payloads, paths or identities. */
function monitor_price_channel_preflight(string $platform,array $verification):array {
    $states=['ready','unknown','requires_attention'];
    $denied=['channel_admin_required','channel_read_permission_required','channel_edit_permission_required'];
    $identity=['unsupported_platform','invalid_channel_id','canonical_bot_url_mismatch','invalid_expected_public_channel_url',
        'canonical_bot_identity_mismatch','membership_identity_mismatch','channel_type_mismatch','public_channel_identity_mismatch'];
    $reasons=array_merge(['capability_verified','provider_read_failed','verification_failure','request_budget_exhausted'],$denied,$identity);
    $state=in_array($verification['state']??null,$states,true)?$verification['state']:'unknown';
    $reason=in_array($verification['reason']??null,$reasons,true)?$verification['reason']:'unrecognized_verification_result';
    // Accept the same safe projection when carrying the child result into its parent journal.
    $receipt=array_key_exists('receipt',$verification)?$verification['receipt']:$verification;
    $receipt=is_array($receipt)?$receipt:[];$http=$receipt['http_results']??null;
    $reads=$receipt['request_count']??null;$writes=$receipt['write_attempts']??null;
    $out=['platform'=>in_array($platform,['max','telegram'],true)?$platform:'unknown','state'=>$state,'reason'=>$reason,
        'request_count'=>is_int($reads)&&$reads>=0&&$reads<=5?$reads:null,
        'write_attempts'=>is_int($writes)&&$writes>=0&&$writes<=1?$writes:null,
        'http_results'=>[],'http_results_truncated'=>($receipt['http_results_truncated']??false)===true||(is_array($http)&&count($http)>5)];
    $valid=is_array($http)&&array_is_list($http)&&!$out['http_results_truncated']&&$out['platform']!=='unknown'
        &&($verification['state']??null)===$state&&($verification['reason']??null)===$reason
        &&(!array_key_exists('receipt_valid',$receipt)||$receipt['receipt_valid']===true)
        &&$out['request_count']!==null&&$out['request_count']===count($http)&&$out['write_attempts']===0;
    foreach(is_array($http)?array_slice($http,0,5):[] as $item){
        $item=is_array($item)?$item:[];
        $operation=in_array($item['operation']??null,['bot_identity','channel_rights','channel_type'],true)?$item['operation']:'unknown';
        $status=$item['http']??null;$transport=$item['transport_error']??null;
        $status=is_int($status)&&$status>=0&&$status<=599?$status:null;$transport=is_bool($transport)?$transport:null;
        $valid=$valid&&$operation!=='unknown'&&$status!==null&&$transport!==null;
        $out['http_results'][]=['operation'=>$operation,'http'=>$status,'transport_error'=>$transport];
    }
    $error='provider_channel_verification_failed';
    if($state==='unknown'&&in_array($reason,['provider_read_failed','verification_failure'],true))$error='provider_channel_preflight_unavailable';
    elseif($state==='requires_attention'&&in_array($reason,$denied,true))$error='provider_channel_permission_denied';
    elseif($state==='requires_attention'&&in_array($reason,$identity,true))$error='provider_channel_identity_mismatch';
    elseif($state==='requires_attention'&&$reason==='request_budget_exhausted')$error='provider_channel_preflight_unavailable';
    elseif($state==='ready'&&$reason==='capability_verified'&&$valid)$error=null;
    $out['receipt_valid']=$valid;$out['error']=$error;return $out;
}
/** Retry only the proved transient getChat failure, within the original admission window. */
function monitor_price_telegram_preflight_can_retry(array $preflight, ?int $deadline, int $now): bool
{
    // At most three read requests at six seconds each, plus one second of margin.
    return $deadline !== null && $now + 19 < $deadline
        && $preflight['platform'] === 'telegram'
        && $preflight['state'] === 'unknown'
        && $preflight['reason'] === 'provider_read_failed'
        && $preflight['receipt_valid'] === true
        && $preflight['write_attempts'] === 0
        && $preflight['http_results'] === [
            ['operation'=>'bot_identity','http'=>200,'transport_error'=>false],
            ['operation'=>'channel_rights','http'=>200,'transport_error'=>false],
            ['operation'=>'channel_type','http'=>0,'transport_error'=>true],
        ];
}
// After editMessageCaption the returned keyboard has already been checked.
// Only identity and rights reads may reach Telegram during this confirmation.
// One transport timeout can consume one spare request. Never retry a response.
function monitor_price_confirmation_reads(callable $send, callable $clock, int $until, array &$audit): Closure
{
    $audit=[];
    $next='getMe';
    $retried=false;
    return static function(string $platform,string $method,string $path,array $query,?array $body)
        use ($send,$clock,$until,&$audit,&$next,&$retried):array {
        monitor_price_require($platform==='telegram' && $method==='POST' && $query===[] && $path===$next
            && ($path==='getMe' ? $body===[] :
                ($path==='getChatMember' && ($body['chat_id']??null)==='-1002262666616'
                && is_int($body['user_id']??null) && $body['user_id']>0 && count($body)===2)),
            'unexpected_confirmation_request');
        $next=$path==='getMe'?'getChatMember':null;
        $read=static function()use($send,$platform,$method,$path,$query,$body,&$audit):array {
            $r=$send($platform,$method,$path,$query,$body);
            $audit[]=['path'=>$path,'http'=>(int)($r['http']??0),'transport_error'=>($r['transport_error']??true)===true];
            return $r;
        };
        $r=$read();
        $reserve=$path==='getMe'?13:7;
        if(!$retried && ($r['http']??null)===0 && ($r['transport_error']??null)===true
            && array_key_exists('data',$r) && $r['data']===null && $clock()+$reserve<$until){
            $retried=true;
            return $read();
        }
        return $r;
    };
}

/** Exact compatibility for five accepted pre-batch publications; publisher null is a real role. */
function monitor_price_legacy_binding(array $row):array {
    $roles=[310=>null,469=>null,498=>228,1971=>null,1981=>877];
    $tv=$row['tourvisor_hotel_id']??null;$b=$row['legacy_proof']??null;
    $why='canonical_original_receipt_mismatch';
    monitor_price_require(is_int($tv)&&array_key_exists($tv,$roles)&&is_array($b)
        &&($b['schema_version']??null)===1&&($b['kind']??null)==='confirmed_legacy_price_receipt_v1'
        &&($b['native_hotel_id']??null)===$tv&&($b['expected_country_id']??null)===1
        &&array_key_exists('hotel_id',$row)&&$row['hotel_id']===$roles[$tv]
        &&array_key_exists('publisher_hotel_id',$b)&&$b['publisher_hotel_id']===$roles[$tv]
        &&($b['identity_provenance']??null)===($roles[$tv]===null?'accepted_native_catalog_read':'accepted_typed_bridge')
        &&!array_key_exists('original_publication_operation',$row)&&!array_key_exists('cover_sha256',$row)
        &&!array_key_exists('original_text_sha256',$row),'canonical_original_receipt_mismatch');
    $prior=$b['prior_price']??[];$contexts=$b['contexts']??[];
    monitor_price_require(($prior['operation']??null)==='commercial-price-update-20261105-legacy9-pass1-h'.$tv.'-v1'
        &&($prior['source_key']??null)==='legacy-'.$tv
        &&is_string($prior['manifest_hash']??null)&&preg_match('/\A[a-f0-9]{64}\z/D',$prior['manifest_hash'])===1
        &&is_string($prior['text_sha256']??null)&&preg_match('/\A[a-f0-9]{64}\z/D',$prior['text_sha256'])===1
        &&is_string($b['context_frame_sha256']??null)&&preg_match('/\A[a-f0-9]{64}\z/D',$b['context_frame_sha256'])===1
        &&is_array($contexts)&&count($contexts)===2&&isset($contexts['max'],$contexts['telegram'])
        &&($row['key']??null)==='prior-priced-search-link-'.$tv&&is_string($row['logical_id']??null),$why);
    foreach(['max','telegram'] as $platform){
        $p=$contexts[$platform];$source=$platform==='max'?'max_anytour_msk1':'tg_anytour_msk';
        monitor_price_require(is_array($p)&&is_int($p['publication_id']??null)&&$p['publication_id']>0
            &&is_int($p['version_id']??null)&&$p['version_id']>0
            &&is_int($p['baseline_version_id']??null)&&$p['baseline_version_id']>$p['version_id']
            &&($p['logical_id']??null)===$row['logical_id']&&($p['source_key']??null)===$source
            &&is_string($p['message_id']??null)&&preg_match('/\A[A-Za-z0-9_.-]{1,191}\z/D',$p['message_id'])===1
            &&is_string($p['photo_signature']??null)&&preg_match('/\A'. $platform.':[A-Za-z0-9_-]+\z/D',$p['photo_signature'])===1
            &&is_string($p['post_url']??null)&&($row['posts'][$platform]??null)===$p['post_url'],$why);
        foreach(['start_payload_sha256','button_url_sha256','baseline_text_sha256'] as $field)
            monitor_price_require(is_string($p[$field]??null)&&preg_match('/\A[a-f0-9]{64}\z/D',$p[$field])===1,$why);
        $prefix=$platform==='max'?'https://max.ru/channel_anytour/':'https://t.me/any_toour/';
        monitor_price_require(str_starts_with($p['post_url'],$prefix)
            &&preg_match('/\A[A-Za-z0-9_-]+\z/D',substr($p['post_url'],strlen($prefix)))===1,$why);
        if(array_key_exists('expected_text_sha256',$row))monitor_price_require(($row['expected_text_sha256'][$platform]??null)===$p['baseline_text_sha256'],$why);
    }
    monitor_price_require($contexts['max']['publication_id']!==$contexts['telegram']['publication_id'],$why);
    return $b;
}

/** Read-only parser for the original own price journal, not a replacement sender receipt. */
function monitor_price_legacy_receipts(array $row,string $raw):array {
    $b=monitor_price_legacy_binding($row);$prior=$b['prior_price'];$why='canonical_original_receipt_mismatch';
    monitor_price_require($raw!==''&&strlen($raw)<=10000000&&str_ends_with($raw,"\n"),'hook_legacy_source_incomplete_stop');
    $last=null;$completed=null;
    foreach(explode("\n",substr($raw,0,-1)) as $line){
        try{$entry=json_decode($line,true,64,JSON_THROW_ON_ERROR);}catch(Throwable $e){throw new RuntimeException('hook_legacy_source_incomplete_stop');}
        monitor_price_require(is_array($entry)&&($entry['operation']??null)===$prior['operation']
            &&($entry['manifest_hash']??null)===$prior['manifest_hash'],$why);
        monitor_price_require($completed===null||$completed===$entry,'hook_legacy_source_unresolved_stop');
        if(($entry['complete']??false)===true)$completed=$entry;
        $last=$entry;
    }
    monitor_price_require(($last['complete']??false)===true&&is_array($last['posts']??null)
        &&count($last['posts'])===2&&is_array($last['configs']??null),'hook_legacy_source_unresolved_stop');
    foreach($last['configs'] as $config)monitor_price_require(($config['state']??null)==='confirmed','hook_legacy_source_unresolved_stop');
    $receipts=[];
    foreach(['max','telegram'] as $platform){
        $member=$last['posts'][$platform.':'.$prior['source_key']]??[];$r=$member['receipt']??[];$c=$b['contexts'][$platform];
        monitor_price_require(($member['state']??null)==='confirmed','hook_legacy_source_unresolved_stop');
        foreach(['publication_id','message_id','version_id','logical_id','source_key','post_url','photo_signature'] as $field)
            monitor_price_require(($r[$field]??null)===$c[$field],$why);
        monitor_price_require(($r['platform']??null)===$platform&&($r['state']??null)==='sent'
            &&($r['body_photo_button_verified']??null)===true&&($r['existing_message_reused']??null)===true
            &&($r['text_sha256']??null)===$prior['text_sha256']&&is_string($r['button_url']??null)
            &&hash_equals($c['button_url_sha256'],hash('sha256',$r['button_url'])),$why);
        $receipts[$platform]=$r;
    }
    return $receipts;
}

/** Immutable physical identity/photo/token; initial caption is pinned separately from later monitor receipts. */
function monitor_price_legacy_publication_matches(array $p,array $row,string $platform,string $buttonUrl):bool {
    $b=monitor_price_legacy_binding($row);$c=$b['contexts'][$platform]??null;$s=$p['snapshot']??[];
    if(!is_array($c))return false;
    $media=$s['attachments']??[];$m=$media[0]??[];
    if(!is_array($media)||count($media)!==1||($m['type']??null)!=='image')return false;
    $photo=(string)($m['provider']??'').':'.(string)($m['photo_id']??$m['file_unique_id']??'');
    return ($p['project_key']??null)==='anytour'&&($p['platform']??null)===$platform&&($p['state']??null)==='sent'
        &&($p['bot_key']??null)===($platform==='max'?'id9704048781_1_bot':'anyru_bot')
        &&($p['channel_id']??null)===($platform==='max'?'-80492244209683':'-1002262666616')
        &&(int)($p['publication_id']??0)===$c['publication_id']&&($p['external_message_id']??null)===$c['message_id']
        &&($p['source_key']??null)===$c['source_key']&&($s['post_url']??null)===$c['post_url']
        &&empty($p['claim_token'])&&empty($p['claimed_at'])&&$photo===$c['photo_signature']
        &&is_string($p['start_payload']??null)&&$p['start_payload']!==''
        &&hash_equals($c['start_payload_sha256'],hash('sha256',$p['start_payload']))
        &&hash_equals($c['button_url_sha256'],hash('sha256',$buttonUrl));
}
function monitor_price_legacy_initial_caption_matches(array $p,array $row,string $platform):bool {
    $b=monitor_price_legacy_binding($row);$c=$b['contexts'][$platform]??null;$s=$p['snapshot']??[];
    return is_array($c)&&($s['metadata']['monitor_price_record_id']??null)===null
        &&(int)($p['publication_id']??0)===$c['publication_id']&&(int)($p['version_id']??0)===$c['baseline_version_id']
        &&is_string($s['text']??null)&&hash_equals($c['baseline_text_sha256'],hash('sha256',$s['text']));
}
/** The original caption editor used manifest_sha256, never a publisher hotel identity. */
function monitor_price_caption_source(array $source):void {
    $pins=[
        'commercial-content-quality-20261108-cohort159-batch002-v1'=>'323ae3b92705ab9b97035227da5df7353f942b1790aae087795607e8d8e34403',
        'commercial-content-quality-20261108-cohort159-batch006-v1'=>'f8e313cbdd57bd7df1431cc5301c4d9bb6839dfcfa24b0dcc44cbe8e4ad3bd78',
    ];
    monitor_price_require(count($source)===4&&is_string($source['operation']??null)&&isset($pins[$source['operation']])
        &&($source['manifest_sha256']??null)===$pins[$source['operation']]
        &&($source['installed_sha']??null)==='160e019701165cd53dd5a9be0fa3db533d82120e'
        &&($source['row_count']??null)===50,'canonical_original_receipt_mismatch');
}
function monitor_price_caption_receipt_fields():array {
    return ['hotel_id','platform','publication_id','previous_version_id','version_id','message_id','post_url',
        'text_sha256','previous_text_sha256','photo_signature','previous_attachments_sha256','attachments_sha256',
        'button_url_sha256','button_text','source_key','state','body_photo_button_verified','formatting_verified',
        'existing_message_reused','existing_token_resolves_to_current_version'];
}
/** Only these three imported pairs lack an original sender; native identity is independently pinned. */
function monitor_price_caption_binding(array $row):array {
    $scope=[381=>['rehana','at-hotel-rehana',71,104,'002'],67910=>['rixos','at-hotel-rixos',70,101,'006'],68323=>['solara','at-hotel-solara',72,105,'006']];
    $tv=$row['tourvisor_hotel_id']??null;$b=$row['caption_proof']??null;$why='canonical_original_receipt_mismatch';
    monitor_price_require(is_int($tv)&&isset($scope[$tv])&&is_array($b)
        &&($b['schema_version']??null)===1&&($b['kind']??null)==='confirmed_caption_receipt_v1'
        &&($b['native_hotel_id']??null)===$tv&&array_key_exists('hotel_id',$row)&&$row['hotel_id']===null
        &&array_key_exists('publisher_hotel_id',$b)&&$b['publisher_hotel_id']===null
        &&($b['identity_provenance']??null)==='accepted_native592_post_binding'
        &&($b['native_projection_sha256']??null)==='f017b9445949557199053b852cec3881bfeb0c36602aef8ad18f9db55cdcb19f'
        &&($row['key']??null)===$scope[$tv][0]&&($row['logical_id']??null)===$scope[$tv][1],$why);
    foreach(['original_publication_operation','original_text_sha256','cover_sha256','legacy_proof'] as $field)
        monitor_price_require(!array_key_exists($field,$row),$why);
    monitor_price_require(is_array($b['source']??null),$why);monitor_price_caption_source($b['source']);
    monitor_price_require($b['source']['operation']==='commercial-content-quality-20261108-cohort159-batch'.$scope[$tv][4].'-v1'
        &&is_array($b['contexts']??null)&&count($b['contexts'])===2&&isset($b['contexts']['max'],$b['contexts']['telegram']),$why);
    foreach(['max','telegram'] as $i=>$platform){
        $c=$b['contexts'][$platform];
        monitor_price_require(is_array($c)&&count($c)===count(monitor_price_caption_receipt_fields())
            &&count(array_diff(monitor_price_caption_receipt_fields(),array_keys($c)))===0
            &&$c['hotel_id']===$tv&&$c['platform']===$platform&&$c['publication_id']===$scope[$tv][$i+2]
            &&is_int($c['previous_version_id'])&&$c['previous_version_id']>0&&is_int($c['version_id'])&&$c['version_id']>$c['previous_version_id']
            &&is_string($c['message_id'])&&preg_match('/\A[A-Za-z0-9_.-]{1,191}\z/D',$c['message_id'])===1
            &&is_string($c['post_url'])&&($row['posts'][$platform]??null)===$c['post_url']
            &&is_string($c['photo_signature'])&&preg_match('/\A'.$platform.':[A-Za-z0-9_-]+\z/D',$c['photo_signature'])===1
            &&$c['source_key']===($platform==='max'?'max_anytour_msk1':'tg_anytour_msk')
            &&$c['state']==='sent'&&$c['button_text']==='✈️ Узнать стоимость тура',$why);
        foreach(['text_sha256','previous_text_sha256','previous_attachments_sha256','attachments_sha256','button_url_sha256'] as $field)
            monitor_price_require(is_string($c[$field])&&preg_match('/\A[a-f0-9]{64}\z/D',$c[$field])===1,$why);
        foreach(['body_photo_button_verified','formatting_verified','existing_message_reused','existing_token_resolves_to_current_version'] as $field)
            monitor_price_require($c[$field]===true,$why);
        $prefix=$platform==='max'?'https://max.ru/channel_anytour/':'https://t.me/any_toour/';
        monitor_price_require(str_starts_with($c['post_url'],$prefix)&&preg_match('/\A[A-Za-z0-9_-]+\z/D',substr($c['post_url'],strlen($prefix)))===1
            &&($platform!=='telegram'||$c['post_url']===$prefix.$c['message_id']),$why);
        if(array_key_exists('expected_text_sha256',$row))monitor_price_require(($row['expected_text_sha256'][$platform]??null)===$c['text_sha256'],$why);
    }
    return $b;
}
/** Read a caller-owned locked stream; no paths, writes or network. Cache the returned terminal by source pins. */
function monitor_price_caption_journal($stream,array $source):array {
    monitor_price_caption_source($source);$why='hook_caption_source_incomplete_stop';
    monitor_price_require(is_resource($stream)&&get_resource_type($stream)==='stream'&&ftell($stream)===0,$why);
    $stat=fstat($stream);monitor_price_require(is_array($stat)&&is_int($stat['size']??null)&&$stat['size']>0&&$stat['size']<=134217728,$why);
    $bytes=0;$last=null;$terminal=null;
    while(($line=fgets($stream))!==false){
        $bytes+=strlen($line);monitor_price_require($bytes<=134217728&&str_ends_with($line,"\n"),$why);
        try{$entry=json_decode($line,true,128,JSON_THROW_ON_ERROR);}catch(Throwable $e){throw new RuntimeException($why);}
        monitor_price_require(is_array($entry),'canonical_original_receipt_mismatch');
        foreach($source as $field=>$value)monitor_price_require(($entry[$field]??null)===$value,'canonical_original_receipt_mismatch');
        monitor_price_require(is_bool($entry['complete']??null)&&is_array($entry['posts']??null)&&count($entry['posts'])<=$source['row_count']
            &&empty($entry['error']),'hook_caption_source_unresolved_stop');
        monitor_price_require($terminal===null||$terminal===$entry,'hook_caption_source_unresolved_stop');
        foreach($entry['posts'] as $post)monitor_price_require(is_array($post)&&in_array($post['state']??null,['edit_started','provider_response_recorded','text_edit_returned','confirmed'],true),'hook_caption_source_unresolved_stop');
        if($entry['complete'])$terminal=$entry;
        $last=$entry;
    }
    monitor_price_require(feof($stream)&&$bytes===$stat['size'],$why);
    monitor_price_require(is_array($last)&&($last['complete']??false)===true&&count($last['posts'])===$source['row_count'],'hook_caption_source_unresolved_stop');
    foreach($last['posts'] as $key=>$post){$r=$post['receipt']??[];
        monitor_price_require(($post['state']??null)==='confirmed'&&is_array($r)&&($r['state']??null)==='sent'
            &&in_array($r['platform']??null,['max','telegram'],true)&&is_int($r['publication_id']??null)&&$r['publication_id']>0
            &&$key===$r['platform'].':'.$r['publication_id'],'hook_caption_source_unresolved_stop');
        foreach(['body_photo_button_verified','formatting_verified','existing_message_reused','existing_token_resolves_to_current_version'] as $field)
            monitor_price_require(($r[$field]??null)===true,'hook_caption_source_unresolved_stop');
    }
    return $last;
}
/** Select the exact pair from the original full terminal, retaining only a hash of its saved token. */
function monitor_price_caption_receipts(array $row,array $journal):array {
    $b=monitor_price_caption_binding($row);$why='canonical_original_receipt_mismatch';
    foreach($b['source'] as $field=>$value)monitor_price_require(($journal[$field]??null)===$value,$why);
    monitor_price_require(($journal['complete']??false)===true&&is_array($journal['posts']??null)&&count($journal['posts'])===$b['source']['row_count'],'hook_caption_source_unresolved_stop');
    $receipts=[];
    foreach(['max','telegram'] as $platform){
        $c=$b['contexts'][$platform];$post=$journal['posts'][$platform.':'.$c['publication_id']]??[];$r=$post['receipt']??[];$plan=$post['plan']??[];
        monitor_price_require(($post['state']??null)==='confirmed'&&is_array($r)&&count($r)===count($c)&&is_array($plan),$why);
        foreach($c as $field=>$value)monitor_price_require(array_key_exists($field,$r)&&$r[$field]===$value,$why);
        foreach(['hotel_id','platform','publication_id','message_id','post_url','source_key','photo_signature','button_url_sha256','button_text'] as $field)
            monitor_price_require(($plan[$field]??null)===$c[$field],$why);
        monitor_price_require(($plan['version_id']??null)===$c['previous_version_id']
            &&($plan['new_text_sha256']??null)===$c['text_sha256']&&($plan['old_text_sha256']??null)===$c['previous_text_sha256']
            &&($plan['attachments_sha256']??null)===$c['previous_attachments_sha256']
            &&is_string($plan['new_text']??null)&&hash_equals($c['text_sha256'],hash('sha256',$plan['new_text']))
            &&is_string($plan['old_text']??null)&&hash_equals($c['previous_text_sha256'],hash('sha256',$plan['old_text']))
            &&is_string($plan['token']??null)&&preg_match('/\Ap_[A-Za-z0-9_-]{8,60}\z/D',$plan['token'])===1
            &&is_string($plan['button_url']??null)&&hash_equals($c['button_url_sha256'],hash('sha256',$plan['button_url']))
            &&str_ends_with($plan['button_url'],'?start='.rawurlencode($plan['token'])),$why);
        $r['start_payload_sha256']=hash('sha256',$plan['token']);$receipts[$platform]=$r;
    }
    return $receipts;
}
function monitor_price_caption_publication_matches(array $p,array $row,string $platform,string $buttonUrl,array $sourceReceipt):bool {
    $b=monitor_price_caption_binding($row);$c=$b['contexts'][$platform]??null;$s=$p['snapshot']??[];
    if(!is_array($c))return false;
    foreach($c as $field=>$value)if(($sourceReceipt[$field]??null)!==$value)return false;
    $media=$s['attachments']??[];$m=$media[0]??[];
    if(!is_array($media)||count($media)!==1||($m['type']??null)!=='image')return false;
    $photo=(string)($m['provider']??'').':'.(string)($m['photo_id']??$m['file_unique_id']??'');
    return ($p['project_key']??null)==='anytour'&&($p['platform']??null)===$platform&&($p['state']??null)==='sent'
        &&($p['bot_key']??null)===($platform==='max'?'id9704048781_1_bot':'anyru_bot')
        &&($p['channel_id']??null)===($platform==='max'?'-80492244209683':'-1002262666616')
        &&(int)($p['publication_id']??0)===$c['publication_id']&&($p['external_message_id']??null)===$c['message_id']
        &&($p['source_key']??null)===$c['source_key']&&($s['post_url']??null)===$c['post_url']&&$photo===$c['photo_signature']
        &&empty($p['claim_token'])&&empty($p['claimed_at'])&&is_string($p['start_payload']??null)
        &&is_string($sourceReceipt['start_payload_sha256']??null)
        &&hash_equals($sourceReceipt['start_payload_sha256'],hash('sha256',$p['start_payload']))
        &&hash_equals($c['button_url_sha256'],hash('sha256',$buttonUrl));
}
function monitor_price_caption_initial_caption_matches(array $p,array $row,string $platform):bool {
    $b=monitor_price_caption_binding($row);$c=$b['contexts'][$platform]??null;$s=$p['snapshot']??[];
    return is_array($c)&&($s['metadata']['monitor_price_record_id']??null)===null
        &&(int)($p['publication_id']??0)===$c['publication_id']&&(int)($p['version_id']??0)===$c['version_id']
        &&is_string($s['text']??null)&&hash_equals($c['text_sha256'],hash('sha256',$s['text']));
}
function monitor_price_time($value):int {
    monitor_price_require(is_string($value)&&preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})\z/D',$value)===1,'monitor_time_invalid');
    $time=strtotime($value);monitor_price_require($time!==false,'monitor_time_invalid');return $time;
}
function monitor_price_observation(array $snapshot,int $tourvisorId,int $now,bool $requireExportFresh=true):array {
    monitor_price_require(($snapshot['format']??null)==='anytour-hotel-monitor-prices-v1'
        &&($snapshot['identityNamespace']??null)==='tourvisor'&&($snapshot['source']??null)==='scheduled_monitor'
        &&in_array($snapshot['observationWindowHours']??null,[24,36],true)&&($snapshot['supplierRequests']??null)===0&&($snapshot['writes']??null)===0
        &&($snapshot['timeBasis']??null)==='database-relative; stored observation timezone is not asserted','monitor_source_invalid');
    // Keep the window recorded with each snapshot; new policy never extends an old receipt.
    $maximumAge=$snapshot['observationWindowHours']*3600;
    $source=parse_url((string)($snapshot['sourceUrl']??''));
    monitor_price_require(is_array($source)&&($source['scheme']??'')==='https'&&($source['host']??'')==='anytoour.ru'
        &&($source['path']??'')==='/data/hotel-monitor-prices-read-v1.php'&&!isset($source['user'])&&!isset($source['pass'])&&!isset($source['port'])&&!isset($source['fragment']),'monitor_source_url_invalid');
    $scope=$snapshot['scope']??[];$item=$snapshot['item']??[];$offers=$item['offers']??[];
    monitor_price_require($tourvisorId>0&&in_array($tourvisorId,$scope['tourvisorHotelIds']??[],true)&&($item['tourvisorHotelId']??null)===$tourvisorId
        &&($item['state']??null)==='observed'&&count($offers)>=1&&count($offers)<=3,'monitor_identity_invalid');
    monitor_price_require(($scope['departureId']??null)===1&&($scope['adults']??null)===2&&($scope['childrenCount']??null)===0
        &&($scope['currency']??null)==='RUB'&&($scope['nightsFrom']??null)===5&&($scope['nightsTo']??null)===14,'monitor_scope_invalid');
    $generated=monitor_price_time($snapshot['generatedAt']??null);$previous=0.;$seen=[];
    foreach($offers as $offer){
        $price=$offer['price']??null;$id=$offer['recordId']??null;
        monitor_price_require((is_int($price)||is_float($price))&&is_finite((float)$price)&&$price>0&&$price>=$previous
            &&abs($price*100-round($price*100))<0.00001&&is_string($id)&&preg_match('/\A[a-f0-9]{64}\z/D',$id)===1&&!isset($seen[$id]),'monitor_price_invalid');
        $previous=(float)$price;$seen[$id]=true;
        monitor_price_require(($offer['tourvisorHotelId']??null)===$tourvisorId&&($offer['departureId']??null)===1
            &&($offer['adults']??null)===2&&($offer['childrenCount']??null)===0&&($offer['currency']??null)==='RUB'
            &&is_int($offer['nights']??null)&&$offer['nights']>=5&&$offer['nights']<=14
            &&is_string($offer['tourId']??null)&&$offer['tourId']!==''&&is_string($offer['roomType']??null)&&trim($offer['roomType'])!==''
            &&isset(monitor_price_meals()[$offer['mealId']??0]),'monitor_terms_invalid');
        $day=$offer['departureDate']??'';
        monitor_price_require(is_string($day)&&preg_match('/\A\d{4}-\d{2}-\d{2}\z/D',$day)===1
            &&checkdate((int)substr($day,5,2),(int)substr($day,8,2),(int)substr($day,0,4))&&$day>=($scope['dateFrom']??'9999')&&$day<=($scope['dateTo']??''),'monitor_departure_invalid');
        foreach(['currentPriceVerified','fullPackagePriceVerified','availabilityVerified'] as $flag)monitor_price_require(($offer[$flag]??null)===false,'monitor_verification_claim_invalid');
        monitor_price_require(array_key_exists('fuelIncluded',$offer)&&$offer['fuelIncluded']===null
            &&($offer['source']??null)==='scheduled_monitor'&&($offer['priceKind']??null)==='listing_observation','monitor_price_basis_invalid');
        $age=$offer['ageSecondsAtExport']??null;$expiry=monitor_price_time($offer['expiresAt']??null);
        monitor_price_require(is_int($age)&&$age>=0&&$age<$maximumAge&&$generated<=$now+60&&$age+max(0,$now-$generated)<$maximumAge
            &&$expiry>=$generated&&$expiry-$generated<=min(900,$maximumAge-$age)&&(!$requireExportFresh||$expiry>$now),'monitor_price_expired');
    }
    $minimum=$offers[0];
    return ['record_id'=>$minimum['recordId'],'tourvisor_hotel_id'=>$tourvisorId,'tour_id'=>$minimum['tourId'],'price'=>$minimum['price'],'currency'=>'RUB',
        'observed_at'=>gmdate('Y-m-d\TH:i:s\Z',$generated-$minimum['ageSecondsAtExport']),
        'price_basis'=>'scheduled_monitor_result','fuel_added_separately'=>false,'full_package_price_verified'=>false,'availability_verified'=>false,'offer'=>$minimum];
}
function monitor_price_meals():array {return [2=>'Без питания',3=>'Завтраки',4=>'Завтрак и ужин',5=>'Полный пансион',7=>'Всё включено',9=>'Ультра всё включено'];}
function monitor_price_amount($price):string {return rtrim(rtrim(number_format((float)$price,2,'.',''),'0'),'.');}
function monitor_price_operation(array $price):string {return 'commercial-monitor-price-h'.$price['tourvisor_hotel_id'].'-'.$price['record_id'];}
function monitor_price_validate_text(string $text,array $price):void {
    $o=$price['offer'];$normal=str_replace(["\u{00a0}","\u{202f}"],' ',$text);
    $amount=number_format((float)$price['price'],(floor((float)$price['price'])===(float)$price['price'])?0:2,',',' ');
    $amount=rtrim(str_contains($amount,',')?rtrim($amount,'0'):$amount,',');
    $day=implode('.',array_reverse(explode('-',$o['departureDate'])));$n=$o['nights'];$night=$n>=11&&$n<=14?'ночей':($n%10===1?'ночь':(in_array($n%10,[2,3,4],true)?'ночи':'ночей'));
    $block="💰 От $amount ₽ за двоих\n✈️ Вылет из Москвы $day · $n $night\n👥 2 взрослых\n🛏 ".$o['roomType']."\n🍽 ".monitor_price_meals()[$o['mealId']];
    $closings=[
        140=>'✈️ Подберём категорию под состав семьи и рассчитаем тур в Golden Beach с перелётом на ваши даты.',
        386=>'✈️ Подберём категорию и расположение номера, рассчитаем тур с перелётом на ваши даты.',
        1033=>'✈️ Подберём семейный номер в Barut Hemera и рассчитаем тур с перелётом на ваши даты.',
        1095=>'✈️ Подберём тур в Side Star Resort с перелётом и подходящим номером. Рассчитаем полную стоимость на вашу семью.',
        8053=>'✈️ Подберём номер и питание, рассчитаем тур с перелётом на ваши даты.',
        33313=>'✈️ Подберём номер и питание в Sugar Marina Surf, рассчитаем тур с перелётом на ваши даты и состав семьи.',
        58987=>'✈️ Подберём номер и питание в Seashells, рассчитаем тур с перелётом на ваши даты.',
    ];
    $ctaCount=substr_count($normal,'Узнать стоимость тура')
        +substr_count($normal,'✈️ Подберём подходящий номер и рассчитаем тур с перелётом на ваши даты.');
    $closingAllowed=true;
    foreach($closings as $tv=>$closing){$n=substr_count($normal,$closing);$ctaCount+=$n;
        if($n>0&&(($price['tourvisor_hotel_id']??null)!==$tv||!str_ends_with($normal,"\n\n".$closing)))$closingAllowed=false;
    }
    monitor_price_require(preg_match('/\A✈️ Туры в [^\r\n]+\n/u',$normal)===1&&!preg_match('/с перел[её]том/u',explode("\n",$normal)[0])
        &&substr_count($normal,$block)===1&&substr_count($normal,'💰')===1&&$ctaCount===1&&$closingAllowed
        &&str_contains($normal,'Цена найдена мониторингом '),'monitor_text_conditions_mismatch');
    monitor_price_require(mb_strlen($text,'UTF-8')>0&&strlen(mb_convert_encoding($text,'UTF-16LE','UTF-8'))/2<=1024,'monitor_caption_too_long');
}
/** The original TV2458 edit predates the accepted Telegram feed destination. */
function monitor_price_tv2458_recovery_binding(array $binding): ?array {
    if (($binding['operation'] ?? null) !== 'commercial-monitor-price-h2458-9e05cc0ad6b5dcf866ab5db7f42a81961a2dfbf04845b4627868165f2552201f'
        || ($binding['manifest_hash'] ?? null) !== '0d6087ce9a9d1d07704b2d9afd84703eb56f79d73cc2adf051f57b5ce4ff9e23'
        || ($binding['tourvisor_hotel_id'] ?? null) !== 2458
        || ($binding['offer_ids']['telegram'] ?? null) !== 'tg_2458'
        || ($binding['posts']['telegram'] ?? null) !== 'https://t.me/any_toour/686'
        || ($binding['destinations']['telegram'] ?? null) !== 'https://t.me/any_toour/686') {
        return null;
    }
    $binding['destinations']['telegram'] = 'https://t.me/anytour/1272';
    return $binding;
}

/** The original TV50261 edit used the small-channel post before its accepted transfer. */
function monitor_price_tv50261_recovery_binding(array $binding): ?array {
    if (($binding['operation'] ?? null) !== 'commercial-monitor-price-h50261-b75055b01e24e6d3f5674560bc9b6226f629739849c1f4d612336b95c358c854'
        || ($binding['manifest_hash'] ?? null) !== '07960a85bbbb232820c1f1cc0451726967b817eda1658d4e63acaa27546569da'
        || ($binding['tourvisor_hotel_id'] ?? null) !== 50261
        || ($binding['offer_ids']['telegram'] ?? null) !== 'tg_50261'
        || ($binding['posts']['telegram'] ?? null) !== 'https://t.me/any_toour/713'
        || ($binding['destinations']['telegram'] ?? null) !== 'https://t.me/any_toour/713') {
        return null;
    }
    $binding['destinations']['telegram'] = 'https://t.me/anytour/1725';
    return $binding;
}

/** Translate only the three saved feed bindings superseded by Step 3.2. */
function monitor_price_pending_transfer_recovery_binding(array $binding): ?array {
    $id = $binding['tourvisor_hotel_id'] ?? null;
    if (!is_int($id)) {
        return null;
    }
    $recovery = match ($id) {
        2490 => [
            'commercial-monitor-price-h2490-174fa0be38ece44f62884e9fed991eaa352d02be2165b5a50c76e4f0a12459b3',
            'bb91b009207777b593ed699c986747674c7fa8b25186173538ecedd675e7c5f4',
            'https://t.me/any_toour/685',
            'https://t.me/anytour/912',
        ],
        2588 => [
            'commercial-monitor-price-h2588-22c3be001f9b169a74b963d8082000099a57dcc2ce6ab747980ce51f09592466',
            '2526857ff3660e09ee413c66c96994f70877e105c1543144031d2a4bdcd1b1cb',
            'https://t.me/any_toour/689',
            'https://t.me/anytour/346',
        ],
        32322 => [
            'commercial-monitor-price-h32322-7fae2edc297f5b8e1c22587d348d6c50111a93b70b85e0e24d04c98783652d07',
            '0fde8c88129a51af31b385ae335a9e4ee368d6bac30e14bbc0006bc12c31005d',
            'https://t.me/any_toour/682',
            'https://t.me/anytour/1603',
        ],
        default => null,
    };
    if ($recovery === null) {
        return null;
    }
    [$operation, $manifest, $previous, $current] = $recovery;
    if (($binding['operation'] ?? null) !== $operation
        || ($binding['manifest_hash'] ?? null) !== $manifest
        || ($binding['offer_ids']['telegram'] ?? null) !== 'tg_'.$id
        || ($binding['posts']['telegram'] ?? null) !== $previous
        || ($binding['destinations']['telegram'] ?? null) !== $previous) {
        return null;
    }
    $binding['destinations']['telegram'] = $current;
    return $binding;
}

function monitor_price_journal_selection(array $journal,array $binding,int $now):array {
    monitor_price_require(is_array($journal['monitor_snapshot']??null),'monitor_posts_not_confirmed');
    $snapshot=$journal['monitor_snapshot'];
    $generated=monitor_price_time($snapshot['generatedAt']??null);
    monitor_price_require($generated<=$now+60,'monitor_price_expired');
    // Revalidate the complete export as it existed when the editor selected the minimum.
    $price=monitor_price_observation($snapshot,(int)($binding['tourvisor_hotel_id']??0),$generated,false);
    // The confirmed caption contains only this observation. Alternatives may expire
    // after the posts were written and cannot invalidate this still-current price.
    $observed=monitor_price_time($price['observed_at']);
    monitor_price_require($observed<=$now&&$now-$observed<$snapshot['observationWindowHours']*3600,'monitor_price_expired');
    monitor_price_require(($journal['operation']??'')===monitor_price_operation($price)&&($binding['operation']??'')===$journal['operation']
        &&is_string($binding['manifest_hash']??null)&&hash_equals($journal['manifest_hash']??'',$binding['manifest_hash']),'monitor_journal_binding_changed');
    $expectedBinding=$binding;unset($expectedBinding['operation'],$expectedBinding['manifest_hash']);
    $originalBinding=$journal['feed_binding']??null;
    monitor_price_require(is_array($originalBinding),'monitor_feed_binding_changed');
    $originalWithIdentity=$originalBinding+['operation'=>$journal['operation'],'manifest_hash'=>$journal['manifest_hash']];
    monitor_price_require($originalBinding===$expectedBinding
        ||monitor_price_tv2458_recovery_binding($originalWithIdentity)===$binding
        ||monitor_price_tv50261_recovery_binding($originalWithIdentity)===$binding
        ||monitor_price_pending_transfer_recovery_binding($originalWithIdentity)===$binding,'monitor_feed_binding_changed');
    return $price;
}

function monitor_price_channel_receipt(array $post,array $binding,array $price):array {
    $r=$post['receipt']??[];
    $channel=$r['platform']??'';
    monitor_price_require(($post['state']??'')==='confirmed'&&in_array($channel,['max','telegram'],true)
            &&($r['state']??'')==='sent'&&($r['existing_message_reused']??false)===true&&($r['body_photo_button_verified']??false)===true
            &&($r['monitor_price']??null)===$price&&is_string($r['text']??null)&&hash('sha256',$r['text'])===($r['text_sha256']??'')
            &&($r['post_url']??'')===($binding['posts'][$channel]??null),'monitor_receipt_mismatch');
    monitor_price_validate_text($r['text'],$price);
    return $r;
}

/** Read-only projection. Neither a missing intent nor a hold grants a write. */
function monitor_price_channel_status(array $journal,array $binding,array $targets,int $now):array {
    $price=monitor_price_journal_selection($journal,$binding,$now);
    monitor_price_require(is_array($journal['posts']??null) && count($journal['posts'])<=2
        && (!array_key_exists('complete',$journal) || is_bool($journal['complete'])) && !isset($journal['terminal']),'monitor_channel_journal_invalid');
    $channels=[];
    foreach ($journal['posts'] as $entry) {
        $plan=$entry['plan']??[];
        $channel=$plan['platform']??null;
        $state=$entry['state']??null;
        monitor_price_require(in_array($channel,['max','telegram'],true) && !isset($channels[$channel])
            && ($plan['monitor_price']??null)===$price
            && is_string($plan['post_url']??null) && $plan['post_url']===($binding['posts'][$channel]??null)
            && (monitor_price_max_closed($entry) || (($entry['provider_write_attempts']??null)===1
            && in_array($state,['edit_started','confirmed',$channel==='max'?'text_edit_returned':'provider_response_recorded'],true))),
            'monitor_channel_journal_invalid');
        $target=$targets[$channel]??[];
        monitor_price_require(is_string($plan['text']??null) && is_string($plan['message_id']??null)
            && ($target['mid']??null)===$plan['message_id'] && ($target['url']??null)===$plan['post_url']
            && is_int($plan['publication_id']??null) && ($target['publication_id']??null)===$plan['publication_id']
            && ($target['target']??null)===hash('sha256',$plan['text']),'monitor_channel_identity_changed');
        if ($state!=='confirmed') {
            monitor_price_require(!isset($entry['receipt']),'monitor_channel_journal_invalid');
            $channels[$channel]='held';
            continue;
        }
        $r=monitor_price_channel_receipt($entry,$binding,$price);
        monitor_price_require($r['platform']===$channel && ($r['price_link_verified']??null)===true
            && ($r['text']??null)===$plan['text']
            && $plan['message_id']===($r['message_id']??null)
            && $plan['publication_id']===($r['publication_id']??null),'monitor_channel_identity_changed');
        $channels[$channel]='confirmed';
    }
    $channels+=['telegram'=>'not_attempted','max'=>'not_attempted'];
    monitor_price_require(empty($journal['complete']) || ($channels['max']==='confirmed' && $channels['telegram']==='confirmed'),'monitor_posts_not_confirmed');
    return $channels;
}

/** Feed accepts only a completed two-channel journal from the existing editor. */
function monitor_price_confirmed_journal(array $journal,array $binding,int $now):array {
    monitor_price_require(($journal['complete']??false)===true&&isset($journal['monitor_snapshot'])&&is_array($journal['monitor_snapshot']),'monitor_posts_not_confirmed');
    $price=monitor_price_journal_selection($journal,$binding,$now);
    $receipts=[];
    foreach($journal['posts']??[] as $post){
        $r=monitor_price_channel_receipt($post,$binding,$price);
        monitor_price_require(!isset($receipts[$r['platform']]),'monitor_receipt_mismatch');
        $receipts[$r['platform']]=$r;
    }
    monitor_price_require(count($receipts)===2,'monitor_posts_not_confirmed');
    return ['price'=>$price,'binding'=>$binding,'receipts'=>$receipts];
}
/** Only a durable Telegram confirmation after a proved MAX refusal may use this narrower feed scope. */
function monitor_price_telegram_update(array $journal,array $binding,int $now):array {
    $proof=$journal['channel_delivery']??[];
    monitor_price_require(($proof['platform']??null)==='telegram' && !array_key_exists('complete',$journal)
        && is_int($proof['admit_until']??null) && $now<$proof['admit_until']
        && preg_match('/\A[a-f0-9]{64}\z/D',$proof['native_sha256']??'')===1
        && is_array($proof['targets']??null) && ($journal['configs']??null)===[],
        'monitor_telegram_scope_invalid');
    $status=monitor_price_channel_status($journal,$binding,$proof['targets'],$now);
    monitor_price_require($status===['max'=>'held','telegram'=>'confirmed'],'monitor_telegram_scope_invalid');
    [$max,$telegram]=array_values($journal['posts']);
    $receipt=$telegram['receipt'];$target=$proof['targets']['telegram'];
    $price=monitor_price_observation($journal['monitor_snapshot'],$binding['tourvisor_hotel_id'],$now);
    monitor_price_require((monitor_price_max_closed($max) || ($max['state']==='text_edit_returned' && ($max['max_edit_ack']??null)==='rejected'
        && ($max['provider_edit_returned']??null)===true && !isset($max['max_edit_failure'])))
        && ($receipt['previous_version_id']??null)===$target['version_id'] && is_int($receipt['version_id']??null)
        && $receipt['version_id']>0 && $receipt['version_id']!==$target['version_id']
        && ($receipt['price_link_url']??null)===$target['button'] && ($receipt['button_url']??null)===$target['button']
        && $receipt['monitor_price']===$price && ($binding['offer_ids']['telegram']??null)==='tg_'.$binding['tourvisor_hotel_id'],
        'monitor_telegram_confirmation_invalid');
    return ['binding'=>$binding,'price'=>$price,'receipts'=>['telegram'=>$receipt]];
}

function monitor_price_render_telegram(string $original,array $update,string $name,int $at):string {
    monitor_price_require(array_keys($update['receipts'])===['telegram'],'monitor_telegram_scope_invalid');
    if($name==='hotel-posts-max.xml')return $original;
    return monitor_price_render_offers($original,[$update],$name,$at,['telegram']);
}

/** Render both views of a single verified address without touching the other channel. */
function monitor_price_preview_channel(array $files,array $journal,array $binding,array $targets,string $channel,int $at):array {
    $status=monitor_price_channel_status($journal,$binding,$targets,$at);
    monitor_price_require(($status[$channel]??null)==='confirmed','monitor_channel_not_confirmed');
    $tv=$binding['tourvisor_hotel_id']??null;
    $offer=($channel==='max'?'max_':'tg_').$tv;
    monitor_price_require(is_int($tv) && $tv>0 && ($binding['offer_ids'][$channel]??null)===$offer,
        'monitor_feed_target_invalid');
    $selected=null;
    foreach ($journal['posts'] as $entry) {
        if ($entry['plan']['platform']===$channel) $selected=$entry['receipt'];
    }
    monitor_price_require(is_array($selected),'monitor_channel_not_confirmed');
    $update=['price'=>$selected['monitor_price'],'binding'=>$binding,'receipts'=>[$channel=>$selected]];
    $result=[];
    foreach (['hotel-posts-'.$channel.'.xml','hotel-posts-all.xml'] as $file) {
        monitor_price_require(is_string($files[$file]??null),'monitor_feed_invalid');
        $result[$file]=monitor_price_render_offers($files[$file],[$update],$file,$at,[$channel]);
    }
    return $result;
}

/**
 * A deployed rewrite, never a request header, switches authority. Both the
 * planner and the child check the complete release. Installing the reader
 * alone leaves the original static publication and recovery rules in force.
 */
function monitor_price_previous_excluded():array{return array_fill_keys([269,302,330,541,548,560,622,671,731,783,796,797,968,1672,1998,2026,2045,2061,2077,2413,2478,2693,2721,2822,2968,2980,2981,2986,2990,3006,3018,3021,3022,3027,3034,3726,3737,4262,4272,4283,4339,4403,7449,7458,7470,7856,7871,7889,7935,8017,8019,8020,8033,8094,8105,8169,9395,9401,11401,12117,12141,12201,13935,15799,15852,15857,15859,15862,17683,20963,22718,22785,22789,23253,23264,23723,23738,23755,23756,23760,24925,28505,28662,32213,32226,32412,33306,35036,36449,37172,37470,38640,40860,40880,40895,40897,40908,40913,41494,42534,42552,43743,44420,44984,45232,45287,45544,45733,46569,47185,47213,47460,47461,49176,49251,49287,50533,50546,50652,51931,52102,52256,53706,54709,55550,55569,55570,56471,57326,57332,57466,57631,58538,58676,60132,60163,60589,60787,60788,61602,61615,61633,62503,62505,62816,62819,63689,63901,64528,64555,64624,64632,64775,65251,66371,66375,66450,66611,66666,67048,68194,68663,69444,70050,70572,70778,71256,72910,74019,74110,74114,74122,74123,74239,74509,75658,75800,76208,77810,78456,78834,79974,80057,80074,80656,80748,80757,80856,81449,82422,82545,82631,82676,83059,97001,99319,99608,100893,102031,102191,102321,102527,102774,103021,103124,103272,103273,103396,103745,104035,104048,104626,108039,109149,109889,110940,111488,111489,112109,112365,112772,113096,113553,115812,115905,116451,116764,116893,121699,125787,126013,126101,126329,127009,127988,128830,129510,130774,131884,132315,158417],true);}
function monitor_price_excluded47():array{return array_fill_keys([269,302,330,342,541,548,560,622,671,731,738,783,796,797,968,1028,1258,1465,1554,1672,1998,2026,2045,2061,2077,2413,2478,2693,2721,2822,2948,2968,2980,2981,2984,2986,2990,3006,3018,3021,3022,3027,3034,3726,3737,4262,4272,4283,4339,4369,4403,7449,7458,7470,7856,7871,7889,7898,7935,8017,8019,8020,8033,8094,8105,8169,9228,9395,9401,11401,12117,12141,12170,12201,13841,13935,15799,15852,15857,15859,15862,16943,17683,20963,22718,22771,22785,22789,23253,23264,23721,23723,23738,23755,23756,23760,24925,27647,28505,28662,32213,32226,32412,33306,33311,35036,36449,37165,37172,37470,38640,40860,40880,40895,40897,40908,40913,41494,42509,42534,42552,43537,43743,44420,44442,44984,45232,45287,45544,45733,46569,47185,47213,47460,47461,47466,49176,49251,49287,50533,50546,50652,51931,52102,52256,53706,54709,55550,55569,55570,56471,57326,57332,57466,57631,58538,58676,60132,60163,60589,60787,60788,61602,61615,61633,62503,62505,62816,62819,63689,63901,64528,64555,64624,64632,64775,65249,65251,66371,66375,66450,66558,66561,66611,66666,67048,68194,68663,69130,69444,70050,70572,70778,71256,72910,74019,74110,74114,74122,74123,74239,74509,75658,75800,76121,76125,76208,77810,78456,78834,79974,80057,80074,80656,80748,80757,80856,81449,82106,82422,82545,82631,82676,83059,97001,99319,99608,100893,102031,102191,102321,102527,102774,103021,103124,103130,103222,103272,103273,103396,103733,103745,104035,104048,104626,108039,108372,109149,109849,109889,110555,110940,111414,111488,111489,112109,112365,112751,112772,113096,113292,113553,113788,115812,115905,116451,116757,116764,116893,118713,121699,125550,125787,126013,126101,126102,126329,126756,127009,127988,128156,128830,129510,130774,131884,132315,143790,158417],true);}

// The five archived IDs stay out of both edit queues even while the old
// renderer is still installed. Only projection validation depends on its version.
function monitor_price_owner_excluded():array {
    static $excluded=null;
    if($excluded===null){
        $excluded=monitor_price_excluded47()+array_fill_keys([2803,22940,24744,28668,109335],true);
        ksort($excluded,SORT_NUMERIC);
    }
    return $excluded;
}

function monitor_price_live_mode(bool $requireReady=false):string {
    $root=getcwd();
    $route=$root.'/feed/.htaccess';
    clearstatcache(true,$route);
    if(!file_exists($route)&&!is_link($route))return 'static';
    // Match complete releases. A mix is unsafe even if every file is known.
    $max=[
        'feed/.htaccess'=>'1d10ca9896b374cf532b42ab748397a31fa5ee25a951bc1ae27ce7ad33d1137f',
        'feed/hotel-offers.php'=>'866bde5a2049f85eb6403c3611151dbc26b6f68f2f92efdde0d9c710d1b63f3e',
        'services/HotelOfferFeed.php'=>'f01f661874f2c1557235302a0b284890e8eedea2b8b9be8f8adb9c00cc66459b',
    ];
    $both=[
        'feed/.htaccess'=>'35701adf209d24a330a2691e2c68898b0cad87b7308894b16d1519bbd57c14c6',
        'feed/hotel-offers.php'=>'4f299d0f633546daf44769ddd2019a518aab98fac6276f0a5962fa0a5cf91fa5',
        'services/HotelOfferFeed.php'=>'a49fb70b1f71112387fd5fdcb54aec89a89384b37590751032f1d526e3d6429f',
    ];
    // Only the reviewed READY endpoint renderer, with the exact existing both-channel rules.
    $bothReady=$both;
    $bothReady['services/HotelOfferFeed.php']='bdc15a61aa9a7cab050daec3634e15cd29680d23e932b04bf3e54d0b653bfb91';
    $bothExcluded=$bothReady;$bothExcluded['services/HotelOfferFeed.php']='f598f1066b7665e38b9aceae0a12b947035e0db3da45490d6d07969d18ac266e';
    $bothOriginals=$bothExcluded;$bothOriginals['services/HotelOfferFeed.php']='e97b0c7ba3542c6813f5cd19002ea76932c168083262a5d3fcbed1023289c0d3';
    $bothFiltered=$bothOriginals;$bothFiltered['services/HotelOfferFeed.php']='0e7935fbd36040df9195c6ad95350539a8ed4650f7ab927180922cdab5af1b4e';
    $deployed=[];
    foreach(array_keys($max) as $file){
        $path=$root.'/'.$file;
        clearstatcache(true,$path);
        monitor_price_require(realpath($path)===$path&&!is_link($path)&&is_file($path)
            &&filesize($path)<262144,'hook_public_feed_readback_pending');
        $deployed[$file]=hash_file('sha256',$path);
    }
    $bothRecovered=$bothFiltered;
    $bothRecovered['services/HotelOfferFeed.php']='5f9ab8c4c0f4d9637c9f1997814a5c7405b979f0ceb77a2a9d5c71503ed71253';
    $excluded47=$bothFiltered;$excluded47['services/HotelOfferFeed.php']='13ec20b700077849adc46306d0ab38dbe3bb7a590354908699f5cdf31da39c00';
    // Original posts for the verified blocked copies. Both renderers retain all 288 exclusions.
    $originals47=$excluded47;
    $originals47['services/HotelOfferFeed.php']='d81aea39f8eb4aeb84c2b437ddaab97197a6df39377dc51a40bfee829884736a';
    // The opt-in is evaluated only by the exact renderer. Both OFF and ON
    // require the entire five-file release, never a partial file transfer.
    $next=$both;
    $next['feed/hotel-offers.php']='1693bf87a029e6e6ef2cd72c5db7b7bf74ea6599d3d5e05a9252bd0104a3aba6';
    $next['services/HotelOfferFeed.php']='9fe2e3c78f00e9d4563d270e890917f3efaecec9aab078e326b3bc1c974d1486';
    $ads=$next;
    $ads['services/HotelOfferFeed.php']='1819a79c1a55e8bf9e21813044d6ecdd2b578268cb241cd7686cf9b0aa1a9123';
    $archived=$ads;
    $archived['services/HotelOfferFeed.php']='b9191adb5d60e8f1101885e19234859d29becd1522f9f2400aebfcec7452ea7e';
    $owner5=$deployed===$archived;
    $priced=$deployed===$ads||$owner5;
    $supplement=$deployed===$next||$priced;
    foreach([
        'services/Max190FeedSupplement.php'=>'1cbaa2ee89a27200742fde9957172b86ee594f9f211305fe3ec0ac44d23f4171',
        'resources/max190-feed-supplement.json'=>'f51fbfc3fd31cbd488498927b65a49e9fcfae09e4886863b134553097b351827',
    ] as $file=>$digest){
        $path=$root.'/'.$file;
        clearstatcache(true,$path);
        monitor_price_require($supplement
            ? realpath($path)===$path&&!is_link($path)&&is_file($path)&&filesize($path)<262144&&hash_file('sha256',$path)===$digest
            : !file_exists($path)&&!is_link($path),'hook_public_feed_readback_pending');
    }
    $extended=$deployed===$excluded47 || $deployed===$originals47 || $supplement;
    $filtered=$deployed===$bothFiltered||$deployed===$bothRecovered||$extended;
    $originals=$deployed===$bothOriginals||$filtered;
    monitor_price_require($deployed===$max||$deployed===$both||$deployed===$bothReady||$deployed===$bothExcluded||$originals,'hook_public_feed_readback_pending');
    // READY writers share the same complete-release whitelist. Do not duplicate renderer digests in callers.
    monitor_price_require(!$requireReady||$deployed===$bothReady||$deployed===$bothExcluded||$originals,'hook_ready_public_renderer_required');
    // Bind this process to the exact renderer before queue selection, including activity reads.
    if($originals){
        $reader=$root.'/services/HotelOfferFeed.php';
        require_once $reader;
        monitor_price_require((new \ReflectionClass(HotelOfferFeed::class))->getFileName()===$reader
            && defined(HotelOfferFeed::class.'::TELEGRAM_ORIGINALS')
            && method_exists(HotelOfferFeed::class,'expandedEnabled')===$supplement
            && method_exists(HotelOfferFeed::class,'routeXml')===$priced,'hook_public_feed_readback_pending');
        if(!defined('PRICE_TG_ORIGINALS')){
            monitor_price_require(!defined('PRICE_TG_HIDE_CONFLICTS'),'hook_public_feed_readback_pending');
            define('PRICE_TG_ORIGINALS',HotelOfferFeed::TELEGRAM_ORIGINALS);
            if($filtered)define('PRICE_TG_HIDE_CONFLICTS',true);
            if($extended)define('PRICE_TG_EXCLUSION47',true);
            if($owner5)define('PRICE_TG_EXCLUSION5',true);
        }
        monitor_price_require(PRICE_TG_ORIGINALS===HotelOfferFeed::TELEGRAM_ORIGINALS,'hook_public_feed_readback_pending');
    }else monitor_price_require(!defined('PRICE_TG_ORIGINALS'),'hook_public_feed_readback_pending');
    monitor_price_require(defined('PRICE_TG_HIDE_CONFLICTS')===($filtered),'hook_public_feed_readback_pending');
    monitor_price_require(defined('PRICE_TG_EXCLUSION47')===($extended),'hook_public_feed_readback_pending');
    monitor_price_require(defined('PRICE_TG_EXCLUSION5')===$owner5,'hook_public_feed_readback_pending');
    // A worker cannot reload a PHP class or switch catalogue midway through a batch.
    if(!defined('PRICE_ADS_PRICED_ONLY'))define('PRICE_ADS_PRICED_ONLY',$priced);
    monitor_price_require(PRICE_ADS_PRICED_ONLY===$priced,'hook_public_feed_readback_pending');
    $active=$supplement&&HotelOfferFeed::expandedEnabled();
    if(!defined('PRICE_MAX170_ACTIVE'))define('PRICE_MAX170_ACTIVE',$active);
    monitor_price_require(PRICE_MAX170_ACTIVE===$active,'hook_public_feed_readback_pending');
    return $deployed===$max?'max':'both';
}
function monitor_price_live_max():bool {
    return monitor_price_live_mode()!=='static';
}
function monitor_price_live_feed(string $file):bool {
    $mode=monitor_price_live_mode();
    return $mode!=='static'&&($file!=='hotel-posts-telegram.xml'||$mode==='both');
}

/** Still validate every destination in both processes. With live MAX, only
 * Telegram blocks may change on disk. The MAX file is reused byte for byte.
 */
function monitor_price_render_feed(string $xml,array $updates,string $name,int $at):string {
    $both=monitor_price_render_offers($xml,$updates,$name,$at,['max','telegram']);
    if(!monitor_price_live_max()||$name==='hotel-posts-telegram.xml')return $both;
    return $name==='hotel-posts-max.xml'?$xml:monitor_price_render_offers($xml,$updates,$name,$at,['telegram']);
}

function monitor_price_render_offers(string $xml,array $updates,string $name,int $at,array $channels):string {
    monitor_price_require(in_array($channels,[['max','telegram'],['max'],['telegram']],true),'monitor_feed_target_invalid');
    monitor_price_require(in_array($name,['hotel-posts-max.xml','hotel-posts-telegram.xml','hotel-posts-all.xml'],true)
        &&stripos($xml,'<!DOCTYPE')===false&&stripos($xml,'<!ENTITY')===false&&stripos($xml,'available=')===false,'monitor_feed_invalid');
    $dom=new DOMDocument();$prior=libxml_use_internal_errors(true);
    try{$loaded=$dom->loadXML($xml,LIBXML_NONET);}finally{libxml_clear_errors();libxml_use_internal_errors($prior);}
    monitor_price_require($loaded&&$dom->documentElement?->tagName==='yml_catalog','monitor_feed_invalid');
    $elements=[];foreach($dom->getElementsByTagName('offer') as $e){$id=$e->getAttribute('id');monitor_price_require($id!==''&&!isset($elements[$id]),'monitor_feed_duplicate');$elements[$id]=$e;}
    $targets=[];
    foreach($updates as $update)foreach($channels as $channel){
        if(($name==='hotel-posts-max.xml'&&$channel!=='max')||($name==='hotel-posts-telegram.xml'&&$channel!=='telegram'))continue;
        $b=$update['binding'];$id=$b['offer_ids'][$channel]??'';$url=$b['destinations'][$channel]??'';
        monitor_price_require(is_string($id)&&preg_match('/\A'.($channel==='max'?'max':'tg').'_[A-Za-z0-9_-]+\z/D',$id)===1&&!isset($targets[$id])&&isset($elements[$id]),'monitor_feed_target_invalid');
        $e=$elements[$id];$urls=$e->getElementsByTagName('url');
        monitor_price_require($urls->length===1&&$urls->item(0)->textContent===$url&&$e->getElementsByTagName('description')->length===1
            &&$e->getElementsByTagName('price')->length<=1&&$e->getElementsByTagName('currencyId')->length<=1,'monitor_feed_destination_changed');
        $text=$update['descriptions'][$channel]??$update['receipts'][$channel]['text'];$targets[$id]=['price'=>$update['price']['price'],'text'=>$text];
    }
    monitor_price_require(count($targets)>0,'monitor_feed_targets_empty');$found=[];
    $next=preg_replace_callback('/<offer id="([A-Za-z0-9_-]+)">.*?<\/offer>/s',static function(array $m)use($targets,&$found):string{
        $id=$m[1];if(!isset($targets[$id]))return $m[0];monitor_price_require(!isset($found[$id]),'monitor_feed_duplicate');$found[$id]=true;
        $block=preg_replace('/\s*<(price|currencyId|description)>.*?<\/\1>/s','',$m[0]);
        monitor_price_require(is_string($block)&&substr_count($block,'</url>')===1,'monitor_feed_block_invalid');
        $value=$targets[$id];$addition="\n        <price>".monitor_price_amount($value['price'])."</price>\n        <currencyId>RUB</currencyId>\n        <description>".htmlspecialchars($value['text'],ENT_XML1|ENT_QUOTES,'UTF-8').'</description>';
        return str_replace('</url>','</url>'.$addition,$block);
    },$xml);
    monitor_price_require(is_string($next)&&count($found)===count($targets),'monitor_feed_target_not_patched');
    $date=(new DateTimeImmutable('@'.$at))->setTimezone(new DateTimeZone('Europe/Moscow'))->format('Y-m-d H:i');
    $next=preg_replace('/<yml_catalog date="[^"<>]+">/','<yml_catalog date="'.$date.'">',$next,1,$changed);
    monitor_price_require(is_string($next)&&$changed===1,'monitor_feed_date_invalid');return $next;
}


function monitor_price_xml_calculation(array $proof,string $receipt,int $now):array {
    $tv=$proof['binding']['tourvisor_hotel_id']??0;
    monitor_price_require(preg_match('/^[a-f0-9]{64}$/D',$receipt)===1 && ($proof['receipt_sha256']??null)===$receipt
        && ($proof['binding']['offer_ids']['max']??null)==='max_'.$tv
        && ($proof['binding']['offer_ids']['telegram']??null)==='tg_'.$tv,'xml_source_binding_invalid');
    $price=monitor_price_observation($proof['snapshot'],$tv,$now);
    monitor_price_require($proof['operation']===monitor_price_operation($price),'xml_record_changed');
    foreach(['telegram','max'] as $channel)monitor_price_validate_text($proof['descriptions'][$channel],$price);
    return ['binding'=>$proof['binding'],'price'=>$price,'descriptions'=>$proof['descriptions']];
}

/** A Telegram-only price selection may return to a previously completed raw record.
 * Its edit identity is the exact current publication transition, not the raw row.
 * This helper is a source prototype; no writer call site admits it yet. */
function monitor_price_reselection_identity(array $price,array $proof):?string {
    try {
        $shape=['kind','hotel','publication','version','url','prior_record','prior_operation','prior_receipt','target_receipt','old_caption','new_caption','ready_generation','ready_receipt','decision_started','prior_confirmed','admit_until','expires_at'];
        if(array_keys($proof)!==$shape||$proof['kind']!=='telegram-ready-reselection-v1')return null;
        $id=$price['tourvisor_hotel_id']??null;$record=$price['record_id']??null;
        if(!is_int($id)||$id<1||in_array($id,[630,1582,2591,66860,68661],true)||$proof['hotel']!==$id||!is_int($proof['publication'])||$proof['publication']<1||!is_int($proof['version'])||$proof['version']<1)return null;
        $sha=static fn($v)=>is_string($v)&&preg_match('/\A[a-f0-9]{64}\z/D',$v)===1;
        foreach([$record,$proof['prior_record'],$proof['prior_receipt'],$proof['target_receipt'],$proof['old_caption'],$proof['new_caption'],$proof['ready_generation'],$proof['ready_receipt']] as $v)if(!$sha($v))return null;
        if($record===$proof['prior_record']||$proof['old_caption']===$proof['new_caption']||$proof['prior_receipt']===$proof['target_receipt'])return null;
        if(!is_string($proof['url'])||preg_match('~\Ahttps://t\.me/(?:anytour|any_toour)/[1-9][0-9]*\z~D',$proof['url'])!==1)return null;
        $legacy='commercial-monitor-price-h'.$id.'-'.$proof['prior_record'];
        if(!is_string($proof['prior_operation'])||preg_match('~\A'.preg_quote($legacy,'~').'(?:-d[a-f0-9]{64})?\z~D',$proof['prior_operation'])!==1)return null;
        foreach(['decision_started','prior_confirmed','admit_until'] as $k)if(!is_int($proof[$k])||$proof[$k]<1)return null;
        if($proof['decision_started']<=$proof['prior_confirmed']||$proof['admit_until']<=$proof['decision_started']||!is_string($proof['expires_at']))return null;
        $expiry=monitor_price_time($proof['expires_at']);$observed=monitor_price_time($price['observed_at']??null);
        if($expiry<=$proof['decision_started']||$observed>$proof['decision_started']||$observed<=$proof['decision_started']-129600||$proof['expires_at']!==($price['offer']['expiresAt']??null))return null;
        // Stable across READY refreshes while this exact prior publication version and target record remain unchanged.
        $identity=[1,$id,$record,$proof['publication'],$proof['version'],$proof['url'],$proof['prior_record'],$proof['prior_operation'],$proof['prior_receipt'],$proof['target_receipt'],$proof['old_caption'],$proof['new_caption']];
        return 'commercial-monitor-price-h'.$id.'-'.$record.'-d'.hash('sha256',json_encode($identity,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
    }catch(Throwable $e){return null;}
}
function monitor_price_reselection_admitted(array $price,array $proof,int $now):?string {
    $op=monitor_price_reselection_identity($price,$proof);if($op===null)return null;
    try{
        if($now<$proof['decision_started']||$now>=$proof['admit_until']||$now>=monitor_price_time($proof['expires_at'])||$now-monitor_price_time($price['observed_at'])>=129600)return null;
        return $op;
    }catch(Throwable $e){return null;}
}

/** Validate immutable historical Telegram terminal evidence, not the current provider state.
 * No receipt from another post, an unresolved operation, or an incomplete edit can serve. */
function monitor_price_reselection_terminal(array $journal,int $id,string $record,string $url,int $publication):?array {
    try {
        $operation=$journal['operation']??null;
        if($id<1||$publication<1||!preg_match('/\A[a-f0-9]{64}\z/D',$record)||!is_string($operation)
            ||preg_match('~\A'.preg_quote('commercial-monitor-price-h'.$id.'-'.$record,'~').'(?:-d[a-f0-9]{64})?\z~D',$operation)!==1
            ||($journal['complete']??null)!==true||isset($journal['terminal'])||($journal['configs']??null)!==[]
            ||!is_array($journal['posts']??null)||count($journal['posts'])<1||count($journal['posts'])>2
            ||!preg_match('/\A[a-f0-9]{64}\z/D',$journal['manifest_hash']??'')
            ||($journal['feed_binding']['tourvisor_hotel_id']??null)!==$id
            ||($journal['feed_binding']['posts']['telegram']??null)!==$url)return null;
        if(!preg_match('~\Ahttps://t\.me/(?:anytour|any_toour)/([1-9][0-9]*)\z~D',$url,$match))return null;
        $matchPost=null;
        foreach($journal['posts'] as $entry){$r=$entry['receipt']??null;if(!is_array($r)||($entry['state']??null)!=='confirmed')return null;
            if(($r['platform']??null)!=='telegram')continue;
            if($matchPost!==null||($r['state']??null)!=='sent'||($r['existing_message_reused']??null)!==true||($r['body_photo_button_verified']??null)!==true
                ||($r['post_url']??null)!==$url||($r['publication_id']??null)!==$publication||(string)($r['message_id']??'')!==$match[1]
                ||!is_int($r['version_id']??null)||$r['version_id']<1||!is_int($r['previous_version_id']??null)||$r['previous_version_id']<1||$r['previous_version_id']>=$r['version_id']
                ||($r['monitor_price']['tourvisor_hotel_id']??null)!==$id||($r['monitor_price']['record_id']??null)!==$record
                ||!is_string($r['text']??null)||!is_string($r['text_sha256']??null)||hash('sha256',$r['text'])!==$r['text_sha256'])return null;
            if(array_key_exists('provider_write_attempts',$entry)&&$entry['provider_write_attempts']!==1)return null;
            $matchPost=$r;
        }
        if($matchPost===null)return null;
        // A typed prior must carry its immutable proof; integrity of that proof is checked on receipt read.
        $typed=$operation!=='commercial-monitor-price-h'.$id.'-'.$record;
        if($typed){if(count($journal['posts'])!==1||!is_array($journal['telegram_reselection']??null))return null;
            $proof=$journal['telegram_reselection'];if(monitor_price_reselection_identity($matchPost['monitor_price'],$proof)!==$operation)return null;}
        elseif(isset($journal['telegram_reselection']))return null;
        return ['operation'=>$operation,'manifest_hash'=>$journal['manifest_hash'],'receipt_sha256'=>hash('sha256',json_encode($journal,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)),'version'=>$matchPost['version_id'],'caption_sha256'=>$matchPost['text_sha256']];
    }catch(Throwable $e){return null;}
}

/** Validate the pair of exact historical terminal receipts before accepting a new edit manifest.
 * The caller still must check live READY, registry version, source event, photo/button and lock.
 * The callback reads only existing child journals, never starts a provider operation. */
function monitor_price_reselection_manifest(array $payload,array $price,int $now,callable $read):?string {
    try {
        $proof=$payload['telegram_reselection']??null;if(!is_array($proof))return null;
        $op=monitor_price_reselection_admitted($price,$proof,$now);
        if($op===null||($payload['operation']??null)!==$op||($payload['price_basis']??null)!=='scheduled_monitor_result'
            ||!is_array($payload['rows']??null)||count($payload['rows'])!==1)return null;
        $row=$payload['rows'][0];$texts=$row['channel_texts']??null;$id=$proof['hotel'];$url=$proof['url'];
        if(($row['tourvisor_hotel_id']??null)!==$id||!is_array($texts)||array_keys($texts)!==['telegram']
            ||($payload['feed_binding']['tourvisor_hotel_id']??null)!==$id||($payload['feed_binding']['posts']['telegram']??null)!==$url)return null;
        $v=$texts['telegram'];if(!is_array($v)||($v['expected_version_id']??null)!==$proof['version']||($v['expected_post_url']??null)!==$url
            ||!is_string($v['old_text']??null)||!is_string($v['new_text']??null)||hash('sha256',$v['old_text'])!==$proof['old_caption']||hash('sha256',$v['new_text'])!==$proof['new_caption']
            ||($v['old_text_sha256']??null)!==$proof['old_caption']||($v['new_text_sha256']??null)!==$proof['new_caption'])return null;
        $a=$read(monitor_price_operation($price));$b=$read($proof['prior_operation']);if(!is_array($a)||!is_array($b))return null;
        $target=monitor_price_reselection_terminal($a,$id,$price['record_id'],$url,$proof['publication']);
        $prior=monitor_price_reselection_terminal($b,$id,$proof['prior_record'],$url,$proof['publication']);
        if($target===null||$prior===null||$target['version']>=$prior['version']||$prior['version']!==$proof['version']
            ||$target['receipt_sha256']!==$proof['target_receipt']||$prior['receipt_sha256']!==$proof['prior_receipt']
            ||$prior['caption_sha256']!==$proof['old_caption'])return null;
        return $op;
    }catch(Throwable $e){return null;}
}
/** Source-only child-reader prototype. File scope is closed to exact operation grammar. */
function monitor_price_reselection_read_child(string $operation):?array {
    $file=null;
    try {
        if(!preg_match('/\Acommercial-monitor-price-h[1-9][0-9]*-[a-f0-9]{64}(?:-d[a-f0-9]{64})?\z/D',$operation))return null;
        $dir='/var/www/anytoour/data/channel-post-operations/'.$operation;$path=$dir.'/receipt.jsonl';
        if(realpath($dir)!==$dir||is_link($dir)||realpath($path)!==$path||!is_file($path)||is_link($path))return null;
        $file=fopen($path,'rb');if(!is_resource($file)||!flock($file,LOCK_SH|LOCK_NB))return null;
        $stat=fstat($file);if(!is_array($stat)||$stat['size']<1||$stat['size']>10000000)return null;
        $raw=stream_get_contents($file,10000001);$after=fstat($file);
        if(!is_string($raw)||strlen($raw)!==$stat['size']||!str_ends_with($raw,"\n")||$after['size']!==$stat['size']||$after['ino']!==$stat['ino'])return null;
        $last=null;$manifest=null;foreach(explode("\n",substr($raw,0,-1)) as $line){$j=json_decode($line,true,64,JSON_THROW_ON_ERROR);
            if(!is_array($j)||($j['operation']??null)!==$operation||!is_string($j['manifest_hash']??null)||!preg_match('/\A[a-f0-9]{64}\z/D',$j['manifest_hash'])||($manifest!==null&&$manifest!==$j['manifest_hash']))return null;
            if($last!==null&&($last['telegram_reselection']??null)!==($j['telegram_reselection']??null))return null;
            $last=$j;$manifest=$j['manifest_hash'];}
        return $last;
    }catch(Throwable $e){return null;}finally{if(is_resource($file)){flock($file,LOCK_UN);fclose($file);}}
}

/** Current post provenance chooses its typed child by exact registry source event.
 * Legacy metadata continues to use the original raw-record operation. */
function monitor_price_reselection_publication_operation(array $publication,int $id,string $record):?string {
    if($id<1||!preg_match('/\A[a-f0-9]{64}\z/D',$record))return null;
    $legacy='commercial-monitor-price-h'.$id.'-'.$record;
    if(($publication['platform']??null)!=='telegram')return $legacy;
    $event=$publication['snapshot']['metadata']['source_event_id']??null;
    // Do not infer a typed journal for ordinary metadata. Any claimed typed
    // operation must bind the same record, hotel and provider message ID.
    if(!is_string($event)||!preg_match('/\Acommercial-monitor-price-h[1-9][0-9]*-[a-f0-9]{64}-d/',$event))return $legacy;
    $mid=$publication['external_message_id']??null;if(!is_string($mid)||!preg_match('/\A[1-9][0-9]*\z/D',$mid))return null;
    if(!preg_match('~\A('.preg_quote($legacy,'~').'-d[a-f0-9]{64}):telegram:'.preg_quote($mid,'~').'\z~D',$event,$m))return null;
    return $m[1];
}
function monitor_price_reselection_current_caption(array $publication,array $row,array $journal):bool {
    try{
        $id=$row['tourvisor_hotel_id']??null;$s=$publication['snapshot']??[];$record=$s['metadata']['monitor_price_record_id']??null;$pub=$publication['publication_id']??null;
        if(!is_int($id)||!is_string($record)||!is_int($pub)||$pub<1||($publication['project_key']??null)!=='anytour'||($publication['platform']??null)!=='telegram'||($publication['state']??null)!=='sent'
            ||!is_string($s['post_url']??null)||($row['posts']['telegram']??null)!==$s['post_url']||!is_string($s['text']??null))return false;
        $op=monitor_price_reselection_publication_operation($publication,$id,$record);
        if($op===null||$op==='commercial-monitor-price-h'.$id.'-'.$record||($journal['operation']??null)!==$op||($journal['feed_binding']??null)!==($row['feed_binding']??null))return false;
        $proof=monitor_price_reselection_terminal($journal,$id,$record,$s['post_url'],$pub);
        return $proof!==null&&($proof['version']??null)===($publication['version_id']??null)&&$proof['caption_sha256']===hash('sha256',$s['text']);
    }catch(Throwable $e){return false;}
}
/** An existing typed pending may be verified but never re-enter the editor. */
function monitor_price_reselection_pending_child(int $id,array $pending,array $child):bool {
    try{
        $proof=$pending['telegram_reselection']??null;$mark=$pending['mark']??null;$plan=$pending['plan']??null;
        if(!is_array($proof)||!is_array($mark)||!is_array($plan)||$proof['hotel']!==$id||$proof['ready_receipt']!==($pending['receipt_sha256']??null)
            ||($child['telegram_reselection']??null)!==$proof||($child['manifest_hash']??null)!==($pending['manifest_hash']??null)||($child['operation']??null)!==($pending['operation']??null)
            ||($plan['url']??null)!==$proof['url']||($plan['publication_id']??null)!==$proof['publication']||($plan['version_id']??null)!==$proof['version']
            ||($plan['old']??null)!==$proof['old_caption']||($plan['target']??null)!==$proof['new_caption'])return false;
        $r=array_values($child['posts']??[])[0]['receipt']??null;$price=$r['monitor_price']??null;
        if(!is_array($price)||($price['tourvisor_hotel_id']??null)!==$id||($price['record_id']??null)!==($mark['record_id']??null)||($price['observed_at']??null)!==($mark['observed_at']??null)||($price['price']??null)!==($mark['price']??null)
            ||($r['previous_version_id']??null)!==$proof['version'])return false;
        $terminal=monitor_price_reselection_terminal($child,$id,$price['record_id'],$proof['url'],$proof['publication']);
        return $terminal!==null&&$terminal['operation']===$pending['operation']&&$terminal['caption_sha256']===$proof['new_caption'];
    }catch(Throwable $e){return false;}
}

/** A confirmed typed current mark points to the actual latest child, never the older raw record child. */
function delivery_current_original_operation(array $state,array $price):string {
    $legacy=monitor_price_operation($price);$tv=$price['tourvisor_hotel_id'];$mark=$state['telegram_confirmed'][$tv]??null;
    if(!is_array($mark)||!isset($mark['operation'])||($mark['record_id']??null)!==$price['record_id'])return $legacy;
    if($mark['operation']===$legacy)return $legacy;
    monitor_price_require(is_string($mark['operation'])&&preg_match('~\A'.preg_quote($legacy,'~').'-d[a-f0-9]{64}\z~D',$mark['operation'])===1,'telegram_reselection_mark_invalid');
    foreach(['record_id','observed_at','price'] as $k)monitor_price_require(($mark[$k]??null)===($price[$k]??null),'telegram_reselection_mark_invalid');
    return $mark['operation'];
}

/** Verify an authenticated caption with an unresolved pre-write button read. */
function monitor_price_observed_prior(int $tv,array $p,array $price):bool {
    $mid=match($tv){2591=>'775',66860=>'827',default=>null};
    $s=$p['snapshot']??[];$meta=$s['metadata']??[];
    $record=$meta['monitor_price_record_id']??null;
    if($mid===null || !is_string($record) || !preg_match('/\A[a-f0-9]{64}\z/D',$record))return false;
    $op='commercial-monitor-price-h'.$tv.'-'.$record;
    $path='/var/www/anytoour/data/channel-post-operations/'.$op.'/receipt.jsonl';
    $file=null;
    try{
        clearstatcache(true,$path);
        if(realpath($path)!==$path || !is_file($path) || is_link($path))return false;
        $file=fopen($path,'rb');
        if(!is_resource($file) || !flock($file,LOCK_SH|LOCK_NB))return false;
        $opened=fstat($file);
        $raw=stream_get_contents($file,1048577);
        if(!is_string($raw) || strlen($raw)>1048576 || strlen($raw)!==($opened['size']??null)
            || !str_ends_with($raw,"\n"))return false;
        // Exact full JSONL pins from the original hold. Never accept a prefix or a reconstructed receipt.
        $digest=hash('sha256',$raw);
        if($tv===2591){
            if($record!=='a791a7471d91f67b290d8698c363d96c8d574d29831fb4775009bed6d2eeba56'
                || $digest!=='5e82812a2164b28a8fd558da078b2e0b1bbdf0812d1a638da59605f2a607edb6')return false;
        }elseif(hash('sha256',$op.'|'.$digest)!=='4f41aaca1dc78b36352921264c307a616604f74f061b8c7c0b6fbc455c1d6b75')return false;
        $lines=explode("\n",substr($raw,0,-1));
        $prior=json_decode(end($lines),true,64,JSON_THROW_ON_ERROR);
        $url='https://t.me/any_toour/'.$mid;
        $logical='commercial-hotel-'.$tv.'-v1';
        $entry=$prior['posts']['telegram:'.$logical]??[];
        $plan=$entry['plan']??[];$button=$entry['button_result']??[];
        $response=$entry['provider_response']??[];$message=$response['data']['result']??null;
        $id=$plan['publication_id']??null;$version=$button['version_id']??null;
        if(($prior['operation']??null)!==$op || ($prior['complete']??false)!==false || isset($prior['terminal'])
            || ($prior['feed_binding']['tourvisor_hotel_id']??null)!==$tv
            || ($prior['feed_binding']['posts']['telegram']??null)!==$url
            || ($prior['feed_binding']['destinations']['telegram']??null)!==$url
            || ($entry['state']??null)!=='provider_response_recorded' || array_key_exists('receipt',$entry)
            || ($entry['provider_write_attempts']??null)!==1 || ($plan['platform']??null)!=='telegram'
            || ($plan['logical_id']??null)!==$logical || ($plan['message_id']??null)!==$mid || ($plan['post_url']??null)!==$url
            || !is_int($id) || $id<1 || !is_int($version) || !is_int($plan['old_version_id']??null)
            || $version<=$plan['old_version_id'] || ($button['publication_id']??null)!==$id
            || ($button['state']??null)!=='requires_attention' || ($button['reason']??null)!=='provider_read_failed'
            || ($button['reconcile_only']??null)!==false || ($button['receipt']['write_attempts']??null)!==0
            || ($response['http']??null)!==200 || ($response['data']['ok']??null)!==true || !is_array($message)
            || ($message['message_id']??null)!==(int)$mid || (string)($message['chat']['id']??'')!=='-1002262666616'
            || ($message['chat']['type']??null)!=='channel' || ($message['chat']['username']??null)!=='any_toour'
            || !is_int($message['edit_date']??null))return false;
        $old=monitor_price_observation($prior['monitor_snapshot'],$tv,monitor_price_time($prior['monitor_snapshot']['generatedAt']),false);
        $now=time();$observed=monitor_price_time($price['observed_at']??null);
        $next=$price['record_id']??null;
        if($old!==($plan['monitor_price']??null) || $old['record_id']!==$record
            || ($price['tourvisor_hotel_id']??null)!==$tv || ($price['price_basis']??null)!=='scheduled_monitor_result'
            || !is_string($next) || !preg_match('/\A[a-f0-9]{64}\z/D',$next) || $next===$record
            || ($price['offer']['recordId']??null)!==$next || ($price['offer']['tourvisorHotelId']??null)!==$tv
            || $observed<=max(monitor_price_time($old['observed_at']),$message['edit_date'])
            || $observed>$now || $observed<=$now-129600 || monitor_price_time($price['offer']['expiresAt']??null)<=$now)return false;
        $channel=$p['channel']??[];$label='✈️ Узнать стоимость тура';
        if(($p['state']??null)!=='requires_attention' || ($p['error_reason']??null)!=='provider_read_failed'
            || ($p['write_attempts']??null)!==0 || ($p['receipt']['write_attempts']??null)!==0
            || ($p['claim_token']??null)!==null || ($p['claimed_at']??null)!==null
            || ($p['publication_id']??null)!==$id || ($p['version_id']??null)!==$version
            || ($p['project_key']??null)!=='anytour' || ($p['platform']??null)!=='telegram'
            || ($p['bot_key']??null)!=='anyru_bot' || ($p['source_key']??null)!=='tg_anytour_msk'
            || ($p['channel_id']??null)!=='-1002262666616' || ($p['external_message_id']??null)!==$mid
            || (int)($channel['id']??0)!==10 || (int)($channel['config_version']??0)!==2
            || ($channel['button_text']??null)!==$label || ($channel['bot_url']??null)!=='https://t.me/anyru_bot'
            || ($channel['canonical_bot_username']??null)!=='anyru_bot'
            || ($p['start_payload']??null)!==($plan['token']??null) || ($s['post_url']??null)!==$url
            || ($meta['source_event_id']??null)!==$op.':telegram:'.$mid
            || ($meta['observation_kind']??null)!=='authorized_admin_content_edit'
            || ($meta['monitor_price_basis']??null)!==$old['price_basis']
            || ($meta['monitor_price_observed_at_relative']??null)!==$old['observed_at']
            || ($meta['capability']??null)!=='supported' || !empty($meta['media_group_id']))return false;
        $buttonUrl=ChannelPostButtonTransport::buttonUrl($p);
        $snap=ChannelPostIncomingAdapter::telegramSnapshot($message);
        $text=$plan['text']??null;
        if(!is_string($text) || !is_array($snap) || ($s['text']??null)!==$text || $snap['text']!==$text
            || $snap['post_url']!==$url || count($snap['attachments'])!==1
            || ($plan['photo_signature']??null)!=='telegram:'.$snap['attachments'][0]['file_unique_id']
            || !ChannelPostIncomingAdapter::containsOnlyButton($snap,$buttonUrl,$label)
            || ($p['content_hash']??null)!==ChannelPostIncomingAdapter::contentFingerprint($snap,'',$channel['bot_url']))return false;
        foreach(['raw_body','format','attachments','markup','keyboard'] as $field)
            if(($s[$field]??null)!==$snap[$field])return false;
        $link=monitorEditorPriceLink($text,'telegram',$buttonUrl);
        if(($plan['price_link']['url']??null)!==$buttonUrl || $snap['markup']!=$link['telegram_entities']
            || !monitorEditorPriceLinkVerified('telegram',$message,$text,$link))return false;
        // Recheck the live pointer and every outstanding claim on this publication, including older versions.
        $db=ConversationDb::connection();
        if($db->inTransaction())return false;
        $q=$db->prepare("SELECT v.snapshot_json FROM post_publications pp
            JOIN post_versions v ON v.publication_id=pp.id AND v.id=pp.current_version_id
            WHERE pp.id=? AND pp.post_channel_id=10 AND pp.external_message_id=? AND pp.start_payload=? AND v.id=?
              AND v.state='requires_attention' AND v.error_reason='provider_read_failed' AND v.write_attempts=0
              AND NOT EXISTS (SELECT 1 FROM post_versions h WHERE h.publication_id=pp.id AND
                (h.state IN ('pending','claimed','write_started','unknown') OR h.claim_token IS NOT NULL OR h.claimed_at IS NOT NULL))");
        if(!$q->execute([$id,$mid,$p['start_payload'],$version]))return false;
        $json=$q->fetchColumn();$q->closeCursor();
        if(!is_string($json) || json_decode($json,true,64,JSON_THROW_ON_ERROR)!==$s)return false;
        clearstatcache(true,$path);
        $after=fstat($file);$named=lstat($path);
        foreach(['dev','ino','size','mtime','ctime'] as $k)
            if(!isset($opened[$k]) || $opened[$k]!==($after[$k]??null) || $opened[$k]!==($named[$k]??null))return false;
        return realpath($path)===$path;
    }catch(Throwable){return false;}
    finally{if(is_resource($file))fclose($file);}
}

