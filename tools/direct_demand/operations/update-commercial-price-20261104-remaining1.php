<?php
declare(strict_types=1);
// Existing-message editor for the two authorized channels; never creates posts.
require_once __DIR__.'/monitor-price-contract.php';
ini_set('display_errors','0');ini_set('log_errors','0');
$out=['operation'=>APPROVED_UPDATE_OPERATION,'mode'=>'update_existing_hotel_price_block','ok'=>false,'post_write_attempts'=>0,'price_block_updates'=>0,'channels'=>[]];

function need(bool $v,string $reason):void{if(!$v)throw new RuntimeException($reason);}
function durable($f,array $s):void{need(fseek($f,0,SEEK_END)===0,'receipt_write_failed');$raw=json_encode($s,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";need(fwrite($f,$raw)===strlen($raw)&&fflush($f),'receipt_write_failed');if(function_exists('fsync'))need(fsync($f),'receipt_sync_failed');}
function tg(string $method,array $body):array{
 need(in_array($method,['editMessageCaption','editMessageReplyMarkup'],true),'telegram_method_outside_update_scope');
 $ch=curl_init('https://api.telegram.org/bot'.TELEGRAM_BOT_TOKEN.'/'.$method);curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>http_build_query($body),CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>45]);$raw=curl_exec($ch);$http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);$data=is_string($raw)?json_decode($raw,true):null;return ['http'=>$http,'data'=>is_array($data)?$data:[]];
}
/** Both paired and isolated delivery use the same provider and registry checks. */
function monitorEditorTelegram($lock,array &$state,string $key,array $plan,array $p,array $t,array $c,
    array $payload,?array $monitorPrice,bool $monitorMode,$registry,$automation,array &$out):array {
    $intent=$state['posts'][$key]??[];
    need(($intent['state']??null)==='edit_started' && ($intent['plan']??null)===$plan
        && $plan['platform']==='telegram','telegram_intent_changed');
    $body=['chat_id'=>$t['channel'],'message_id'=>$plan['message_id'],'reply_markup'=>json_encode(['inline_keyboard'=>[[['text'=>$payload['button_text'],'url'=>ChannelPostButtonTransport::buttonUrl($p)]]]],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)];
    if($plan['update_text']){$method='editMessageCaption';$body['caption']=$plan['text'];if($monitorMode)$body['caption_entities']=json_encode($plan['price_link']['telegram_entities'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);$out['content_edit_attempts']++;$out['post_write_attempts']++;}else{$method='editMessageReplyMarkup';$out['button_only_edit_attempts']++;}
    // Monotonic time is shared by the child and parent on this host.
    if($monitorMode && defined('APPROVED_PRICE_PARENT_PACING') && APPROVED_PRICE_PARENT_PACING===APPROVED_MANIFEST_SHA256)
        $out['telegram_edit_start_ns']=hrtime(true);
    $response=tg($method,$body);$state['posts'][$key]['provider_response']=$response;$state['posts'][$key]['state']='provider_response_recorded';durable($lock,$state);
    need($response['http']===200&&($response['data']['ok']??false)===true&&is_array($response['data']['result']??null),'telegram_edit_not_confirmed_no_retry');$message=$response['data']['result'];
    need((string)($message['chat']['id']??'')===$t['channel']&&(string)($message['message_id']??'')===$plan['message_id']&&($message['chat']['username']??'')==='any_toour','telegram_response_identity_changed');
    $snap=ChannelPostIncomingAdapter::telegramSnapshot($message);need(is_array($snap)&&snapshotMatches($p,$snap,$plan),'telegram_body_photo_button_mismatch');
    if($monitorMode)need(monitorEditorPriceLinkVerified('telegram',$message,$plan['text'],$plan['price_link']),'telegram_price_link_not_verified_no_retry');
    $snap['content_hash']=ChannelPostIncomingAdapter::contentFingerprint($snap,'',(string)$c['bot_url']);
    $snap['metadata']=array_replace($p['snapshot']['metadata']??[],$snap['metadata']??[]);
    $snap['metadata']['source_event_id']=$payload['operation'].':telegram:'.$plan['message_id'];
    $snap['metadata']['observation_kind']='authorized_admin_content_edit';
    $snap['metadata']=priceObservationMetadata($snap['metadata'],$payload,$monitorPrice);
    $p=$registry->registerPublication('anytour','telegram',$t['bot'],$t['channel'],$plan['message_id'],$snap);
    need(is_array($p)&&(int)$p['publication_id']===$plan['publication_id'],'telegram_registry_receive_failed');
    $confirmationReads=[];
    if($p['state']!=='sent' && $monitorMode && defined('APPROVED_PRICE_TELEGRAM_MANIFEST')){
        $reads=monitor_price_confirmation_reads([ChannelPostButtonTransport::class,'networkRequest'],
            'time',APPROVED_PRICE_PREFLIGHT_RETRY_UNTIL,$confirmationReads);
        $automation=new ChannelPostAutomationService($registry,new ChannelPostButtonTransport($reads));
    }
    if($p['state']!=='sent'){$button=$automation->processPublication('anytour','telegram',$t['bot'],(int)$p['publication_id'],(int)$p['version_id']);if($confirmationReads)$button['confirmation_reads']=$confirmationReads;$state['posts'][$key]['button_result']=$button;durable($lock,$state);need(($button['state']??'')==='sent','telegram_button_outcome_not_confirmed');}
    $p=$registry->publication($plan['publication_id']);need(is_array($p)&&$p['state']==='sent','telegram_registry_not_confirmed');
    return $p;
}

function readMax(string $id):array{need(preg_match('/\A[A-Za-z0-9_.-]{1,191}\z/',$id)===1,'message_id_invalid');$r=ChannelPostApiTransport::buttonRequest('max','GET','/messages/'.$id,[],null);need(empty($r['transport_error'])&&(int)$r['http']===200&&is_array($r['data']),'max_read_failed');return $r['data'];}
function photoSignature(array $snapshot):string{$media=$snapshot['attachments']??[];need(count($media)===1&&($media[0]['type']??'')==='image','expected_one_photo');$m=$media[0];$id=(string)($m['photo_id']??$m['file_unique_id']??'');need($id!==''&&preg_match('/\A[A-Za-z0-9_-]+\z/',$id)===1,'photo_stable_id_missing');return (string)($m['provider']??'').':'.$id;}
function snapshotMatches(array $p,array $snap,array $plan):bool{return ($snap['text']??'')===$plan['text']&&photoSignature($snap)===$plan['photo_signature']&&($snap['post_url']??'')===$plan['post_url']&&ChannelPostIncomingAdapter::containsOnlyButton($snap,ChannelPostButtonTransport::buttonUrl($p),'✈️ Узнать стоимость тура');}
function safeResult(array $p,array $plan):array{$result=['logical_id'=>$plan['logical_id'],'platform'=>$p['platform'],'channel_id'=>$p['channel_id'],'post_url'=>$plan['post_url'],'message_id'=>$plan['message_id'],'publication_id'=>(int)$p['publication_id'],'version_id'=>(int)$p['version_id'],'previous_version_id'=>$plan['old_version_id'],'button_url'=>ChannelPostButtonTransport::buttonUrl($p),'button_text'=>'✈️ Узнать стоимость тура','text_sha256'=>hash('sha256',$plan['text']),'photo_signature'=>$plan['photo_signature'],'source_key'=>$p['source_key'],'content_updated'=>$plan['update_text'],'state'=>'sent','body_photo_button_verified'=>true,'existing_message_reused'=>true];if(isset($plan['monitor_price'])){$result['monitor_price']=$plan['monitor_price'];$result['text']=$plan['text'];}return $result;}

const TV1582_MAX_RECORD = '090be3192ced4be979d94452c63d3243001b8f871e49b24dc7704d79ccd6d943';
const TV1582_ORIGINAL_MANIFEST = '7ad09022bbf0f7a68e652036770f8a3d622b4c6e7aa1a2c548296bc9a63f9770';
const TV1582_ORIGINAL_CHILD = 'faf19be49c5659c9c4aaa53f17ab47956b3e2c8033f39f29bc35153d51c3a059';
const TV1582_MAX_MID = 'mid.ffffb6caf0606fed01a1a3748c2128f9';

function tv1582RecoveryPrice(array $original,array $fresh,int $now):array {
    $generated=monitor_price_time($original['generatedAt']??null);
    $price=monitor_price_observation($original,1582,$generated,false);
    $latest=monitor_price_observation($fresh,1582,$now);
    $observed=monitor_price_time($price['observed_at']);
    need($generated<=$now+60 && $observed<=$now && $now-$observed<$original['observationWindowHours']*3600
        && $price['record_id']===TV1582_MAX_RECORD,'tv1582_original_price_expired_or_changed');
    $old=$price['offer'];$new=$latest['offer'];
    unset($old['ageSecondsAtExport'],$old['expiresAt'],$new['ageSecondsAtExport'],$new['expiresAt']);
    need($new===$old && $latest['record_id']===TV1582_MAX_RECORD,'tv1582_latest_minimum_changed');
    return $price;
}

function tv1582RecoveryPlan(array $state,string $journal,array $row):array {
    $lines=explode("\n",$journal);
    need(array_pop($lines)==='' && in_array(count($lines),[4,5],true),'tv1582_original_child_changed');
    $prefix=implode("\n",array_slice($lines,0,4))."\n";
    need(hash('sha256',$prefix)===TV1582_ORIGINAL_CHILD,'tv1582_original_child_changed');
    $original=json_decode($lines[3],true,64,JSON_THROW_ON_ERROR);
    $key='max:'.$row['key'];
    $entry=$original['posts'][$key]??[];
    $plan=$entry['plan']??[];
    need(($original['manifest_hash']??null)===TV1582_ORIGINAL_MANIFEST
        && ($original['operation']??null)==='commercial-monitor-price-h1582-'.TV1582_MAX_RECORD
        && empty($original['complete']) && array_keys($original['posts']??[])===[$key]
        && ($entry['state']??null)==='text_edit_returned' && ($entry['provider_edit_returned']??null)===true
        && !isset($entry['receipt']) && ($plan['platform']??null)==='max'
        && ($plan['logical_id']??null)==='commercial-voyage-belek-1582-v1'
        && ($plan['publication_id']??null)===380 && ($plan['message_id']??null)===TV1582_MAX_MID
        && ($plan['post_url']??null)==='https://max.ru/channel_anytour/AaGjdIwhKPk'
        && ($plan['photo_signature']??null)==='max:49103924232'
        && ($plan['monitor_price']['record_id']??null)===TV1582_MAX_RECORD,'tv1582_original_child_changed');
    if(count($lines)===5){
        $last=$state['posts'][$key]??[];
        need(($last['state']??null)==='confirmed' && ($last['reconciled_max_child_sha256']??null)===TV1582_ORIGINAL_CHILD
            && is_array($last['receipt']??null),'tv1582_unexpected_child_progress');
        unset($last['receipt'],$last['reconciled_max_child_sha256']);
        $last['state']='text_edit_returned';$state['posts'][$key]=$last;
    }
    need($state===$original,'tv1582_unexpected_child_progress');
    return $plan;
}

function priceObservationMetadata(array $metadata,array $payload,?array $price):array{
    if($price!==null){unset($metadata['price_quote_response_sha256'],$metadata['price_checked_epoch_utc']);$metadata['monitor_price_record_id']=$price['record_id'];$metadata['monitor_price_basis']=$price['price_basis'];$metadata['monitor_price_observed_at_relative']=$price['observed_at'];}
    else{$metadata['price_quote_response_sha256']=$payload['quote_response_sha256'];$metadata['price_checked_epoch_utc']=(string)$payload['quote_epoch_utc'];}
    return $metadata;
}

// BEGIN MONITOR_PRICE_LINK_V1: pure presentation and native readback only.
function monitorEditorPriceLink(string $text,string $platform,string $buttonUrl):array {
    $bases=['max'=>'https://max.ru/id9704048781_1_bot','telegram'=>'https://t.me/anyru_bot'];
    need(isset($bases[$platform])&&preg_match('~\A'.preg_quote($bases[$platform],'~').'\?start=p_[A-Za-z0-9_-]{8,60}\z~D',$buttonUrl)===1,'monitor_price_link_target_invalid');
    need(preg_match('//u',$text)===1,'monitor_price_link_text_invalid');
    $count=preg_match_all('/^💰 (От (?:[0-9]{1,3}(?: [0-9]{3})*|[0-9]+)(?:,[0-9]{1,2})? ₽) за двоих$/mu',$text,$matches,PREG_OFFSET_CAPTURE);
    need($count===1&&substr_count($text,'💰')===1,'monitor_price_link_span_invalid');
    [$label,$byteOffset]=$matches[1][0];
    $prefix=substr($text,0,$byteOffset);$suffix=substr($text,$byteOffset+strlen($label));
    $titleEnd=strpos($prefix,"\n");
    need($titleEnd!==false&&$titleEnd>0,'monitor_price_link_title_invalid');
    $escape=static fn(string $v):string=>htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $utf16=static fn(string $v):int=>preg_match_all('/./us',$v)+preg_match_all('/[\x{10000}-\x{10FFFF}]/u',$v);
    $offset=$utf16($prefix);$length=$utf16($label);
    return ['url'=>$buttonUrl,'label'=>$label,'offset'=>$offset,'length'=>$length,
        'telegram_entities'=>[['type'=>'text_link','offset'=>$offset,'length'=>$length,'url'=>$buttonUrl]],
        'max_html'=>'<b>'.$escape(substr($prefix,0,$titleEnd)).'</b>'.$escape(substr($prefix,$titleEnd))
            .'<a href="'.$escape($buttonUrl).'">'.$escape($label).'</a>'.$escape($suffix)];
}
function monitorEditorPriceLinkVerified(string $platform,array $message,string $text,array $link):bool {
    if(!in_array($platform,['max','telegram'],true))return false;
    $actual=$platform==='max'?($message['body']['text']??null):($message['caption']??null);
    $entities=$platform==='max'?($message['body']['markup']??null):($message['caption_entities']??null);
    if($actual!==$text||!is_array($entities)||!array_is_list($entities))return false;
    $seen=0;$start=$link['offset'];$end=$start+$link['length'];
    foreach($entities as $entity){
        if(!is_array($entity))return false;
        if(($entity['type']??null)!==($platform==='max'?'link':'text_link'))continue;
        $from=$entity[$platform==='max'?'from':'offset']??null;$length=$entity['length']??null;
        if(!is_int($from)||!is_int($length)||$from<0||$length<1)return false;
        if($from<$end&&$from+$length>$start){
            if($from!==$start||$length!==$link['length']||($entity['url']??null)!==$link['url'])return false;
            $seen++;
        }
    }
    return $seen===1;
}
// END MONITOR_PRICE_LINK_V1.

/** Continue only the still-open original operation, with its child journal exclusively locked.
 * The caller must supply the live writer's revocable gate and both provider and feed reads.
 * A partial receipt never sets complete and cannot be consumed by the paired XML writer.
 */
function monitorEditorContinueTelegram($lock,array $pendingState,string $manifest,string $nativeRaw,
    array $plan,array $target,array $channel,$registry,$automation,callable $readback,callable $window,?int $writerDeadline=null):array {
    need(is_resource($lock) && flock($lock,LOCK_EX|LOCK_NB) && rewind($lock),'operation_busy');
    $raw=stream_get_contents($lock);
    need(is_string($raw) && str_ends_with($raw,"\n") && in_array(substr_count($raw,"\n"),[2,3],true),'telegram_original_progress_changed');
    $records=array_map(static fn($line)=>json_decode($line,true,64,JSON_THROW_ON_ERROR),explode("\n",substr($raw,0,-1)));
    $initial=$records[0];$state=end($records);
    $payload=json_decode($manifest,true,64,JSON_THROW_ON_ERROR);
    $row=$payload['rows'][0]??[];
    $key='telegram:'.$row['key'];
    $maxKey='max:'.$row['key'];
    $entry=$state['posts'][$maxKey]??[];
    $prior=$entry;
    unset($prior['provider_edit_returned'],$prior['max_edit_ack']);
    $prior['state']='edit_started';
    need($initial===array_replace($state,['posts'=>[]])
        && (monitor_price_max_closed($entry) ? count($records)===2
            : count($records)===3 && $records[1]===array_replace($state,['posts'=>[$maxKey=>$prior]]))
        && array_keys($state['posts'])===[$maxKey] && !array_key_exists('complete',$state),
        'telegram_original_progress_changed');
    $artifact=$pendingState['pending']['attempt_readback'];
    [$posts,$feeds]=$readback($artifact,$state['operation']);
    $p=$registry->publication($plan['publication_id']);
    $snap=$p['snapshot']??[];
    $address=$artifact['posts']['telegram'];
    $button=ChannelPostButtonTransport::buttonUrl($p);
    need(($target['bot']??null)==='anyru_bot' && ($target['channel']??null)==='-1002262666616'
        && ($target['source']??null)==='tg_anytour_msk' && $p['project_key']==='anytour'
        && $p['bot_key']===$target['bot'] && $p['channel_id']===$target['channel']
        && $p['platform']==='telegram' && $p['state']==='sent' && $p['external_message_id']===$address['mid']
        && (int)$p['publication_id']===$address['publication_id'] && (int)$p['version_id']===$address['version_id']
        && (int)$p['channel']['config_version']===2 && $p['channel']['button_text']===$payload['button_text']
        && $payload['button_text']==='✈️ Узнать стоимость тура' && $button===$address['button']
        && $snap['post_url']===$address['url'] && hash('sha256',$snap['text'])===$address['old']
        && photoSignature($snap)===implode(':',$address['photo']),'telegram_original_target_changed');
    $text=$row['channel_texts']['telegram']['new_text'];
    $price=$entry['plan']['monitor_price'];
    need($plan===['platform'=>'telegram','key'=>$row['key'],'logical_id'=>$row['logical_id'],'message_id'=>$address['mid'],
        'publication_id'=>$address['publication_id'],'old_version_id'=>$address['version_id'],'token'=>$p['start_payload'],
        'post_url'=>$address['url'],'photo_signature'=>photoSignature($snap),'text'=>$text,'update_text'=>true,
        'monitor_price'=>$price,'price_link'=>monitorEditorPriceLink($text,'telegram',$button)],'telegram_original_plan_changed');
    $until=$window();
    need($registry->publication($plan['publication_id'])===$p,'telegram_original_target_changed');
    need(is_int($until) && rewind($lock) && stream_get_contents($lock)===$raw,'telegram_original_progress_changed');
    $now=time();
    monitor_hook_telegram_candidate($pendingState,$state,$manifest,$posts,$feeds,$now,$nativeRaw,$until,$writerDeadline);
    $admitUntil=min($until,($writerDeadline??(monitor_price_time($pendingState['nightly_cycle']['started_at'])+1800))-300);
    $state['posts'][$key]=['state'=>'edit_started','plan'=>$plan,'edit_request_start_ms'=>(int)floor(microtime(true)*1000),
        'provider_write_attempts'=>1];
    durable($lock,$state);
    need(time()<$admitUntil,'hook_candidate_window_closed');
    monitor_price_observation($payload['monitor_snapshot'],$row['tourvisor_hotel_id'],time());
    $out=['content_edit_attempts'=>0,'post_write_attempts'=>0];
    $p=monitorEditorTelegram($lock,$state,$key,$plan,$p,$target,$channel,$payload,$price,true,$registry,$automation??null,$out);
    $resolved=ChannelPostEntryService::resolve('telegram',$plan['token'],$registry);
    need($p['platform']==='telegram' && $p['start_payload']===$plan['token'] && $p['snapshot']['text']===$text
        && photoSignature($p['snapshot'])===$plan['photo_signature'] && $p['snapshot']['post_url']===$plan['post_url']
        && (int)$resolved['publication_id']===$plan['publication_id'] && (int)$resolved['version_id']===(int)$p['version_id']
        && $resolved['snapshot']['text']===$text && $resolved['source_key']===$target['source'],'final_registry_context_mismatch');
    $state['posts'][$key]['state']='confirmed';
    $state['posts'][$key]['receipt']=safeResult($p,$plan)+['price_link_verified'=>true,'price_link_url'=>$button];
    $binding=$state['feed_binding']+['operation'=>$state['operation'],'manifest_hash'=>$state['manifest_hash']];
    need(monitor_price_channel_status($state,$binding,$artifact['posts'],time())===['max'=>'held','telegram'=>'confirmed'],
        'telegram_receipt_changed');
    $state['channel_delivery']=['platform'=>'telegram','targets'=>$artifact['posts'],
        'native_sha256'=>hash('sha256',$nativeRaw),'admit_until'=>$admitUntil];
    durable($lock,$state);
    return $state;
}

/** Independently re-read the real caption batch before this editor can write. */
function captionSource(array $row):array {
    $binding=monitor_price_caption_binding($row);$source=$binding['source'];
    $dir='/var/www/anytoour/data/channel-post-operations/'.$source['operation'];$path=$dir.'/receipt.jsonl';
    need(!is_link(dirname($dir))&&!is_link($dir)&&realpath($dir)===$dir
        &&!is_link($path)&&is_file($path)&&realpath($path)===$path,'canonical_original_receipt_missing');
    $stream=fopen($path,'rb');need(is_resource($stream),'canonical_original_receipt_missing');
    try{
        need(flock($stream,LOCK_SH|LOCK_NB),'hook_caption_source_unresolved_stop');
        $before=fstat($stream);$named=lstat($path);
        need(is_array($before)&&is_array($named)&&$before['ino']===$named['ino']&&$before['dev']===$named['dev']
            &&$before['size']>0&&$before['size']<=134217728,'hook_caption_source_incomplete_stop');
        $journal=monitor_price_caption_journal($stream,$source);
        clearstatcache(true,$path);$after=fstat($stream);$named=lstat($path);
        foreach(['ino','dev','size','mtime','ctime'] as $field)
            need(($after[$field]??null)===$before[$field]&&($named[$field]??null)===$before[$field],'hook_caption_source_unresolved_stop');
        return monitor_price_caption_receipts($row,$journal);
    }finally{flock($stream,LOCK_UN);fclose($stream);}
}

/* A verified withdrawal has its own version and source event. It can never
 * match the initial import version. Pin the six exact original blank captions
 * (including meal normalization), as well as the parent's live snapshot. */
function monitorEditorRetainedRestore(array $p,string $target,array $price,string $manifest,string $approval):bool {
    $tv=$price['tourvisor_hotel_id']??null;
    $pin=match($tv){
        469=>[103,'12',3226,'29380349604764bfbca33cdc41f631ddad5e2e4062932d4f899c6cc5c661a3e8'],
        498=>[137,'34',3230,'f6ac2a7c8b812c1707a72fd07c9af4b1467e53d1e640b918ded9a385e8a520e8'],
        1971=>[106,'15',3278,'3c38ef228c1df4dc8dd930b8131533e154679fdb1a8c807616b93916fea7c7cf'],
        1981=>[119,'25',3280,'19963b26bfd724c356959d0bc8ddb3d02c2720318a9fdc14d5709a6dc3ad4c35'],
        67910=>[101,'10',3358,'8a82f0fa6011957cf25a888a54f495f1a68eb98c79c1c6cf79b5cc497c47524c'],
        68323=>[105,'14',3360,'923492fcb8e886b40349d6357d366c2ce0d252c282d907f8843fd23cc8deec11'],
        default=>null,
    };
    if($pin===null)return false;
    [$pub,$mid,$initial,$blank]=$pin;
    $v=$p['version_id']??null;$s=$p['snapshot']??[];$meta=$s['metadata']??[];
    return ($p['publication_id']??null)===$pub && ($p['external_message_id']??null)===$mid
        && ($p['state']??null)==='sent' && ($p['platform']??null)==='telegram'
        && ($p['channel_id']??null)==='-1002262666616' && ($s['post_url']??null)==='https://t.me/any_toour/'.$mid
        && is_int($v) && is_array($meta) && ($meta['observation_kind']??null)==='authorized_admin_content_edit'
        && !array_intersect_key($meta,array_flip(['monitor_price_record_id','monitor_price_basis','monitor_price_observed_at_relative']))
        && preg_match('/^withdraw-v1:'.$tv.':([1-9][0-9]*):([a-f0-9]{64})$/D',$meta['source_event_id']??'',$m)===1
        && (int)$m[1]>$initial && (int)$m[1]<$v && $m[2]!==$price['record_id']
        && is_string($s['text']??null) && hash('sha256',$s['text'])===$blank
        && preg_replace('/\n\n💰 От [^\n]+(?:\n[^\n]+){5}/u','',$target,-1,$n)===$s['text'] && $n===1
        && hash('sha256',json_encode([$manifest,$tv,$pub,$v,$s],JSON_THROW_ON_ERROR))===$approval;
}

try {
    if(PHP_SAPI!=='cli'||trim((string)shell_exec('git rev-parse HEAD'))!==EXPECTED_INSTALLED_SHA)throw new RuntimeException('installed_source_changed');
    $payload=json_decode(base64_decode(MANIFEST_BASE64,true),true,64,JSON_THROW_ON_ERROR);
    need(defined('APPROVED_MANIFEST_SHA256')&&hash('sha256',base64_decode(MANIFEST_BASE64,true))===APPROVED_MANIFEST_SHA256,'approved_manifest_bytes_changed');
    $monitorMode=($payload['price_basis']??null)==='scheduled_monitor_result';
    $tv1582Recovery=defined('APPROVED_TV1582_MAX_RECOVERY') && APPROVED_TV1582_MAX_RECOVERY===true;
    if($tv1582Recovery){
        need($monitorMode && APPROVED_MANIFEST_SHA256===TV1582_ORIGINAL_MANIFEST
            && APPROVED_UPDATE_TOURVISOR_ID===1582 && APPROVED_UPDATE_OPERATION==='commercial-monitor-price-h1582-'.TV1582_MAX_RECORD
            && defined('APPROVED_TV1582_FRESH_SNAPSHOT_B64'),'tv1582_recovery_scope_changed');
        $fresh=json_decode(base64_decode(APPROVED_TV1582_FRESH_SNAPSHOT_B64,true),true,64,JSON_THROW_ON_ERROR);
        need(is_array($fresh),'tv1582_latest_minimum_changed');
    }
    // Legacy pins remain exact. Monitor mode uses the reviewed installed-source surface.

    $accepted=[
        "integrations/ChannelPostApiTransport.php"=>"704c1587e59a5cff6a33c656296af0cb29b4bfd5",
        "migrations/033_channel_post_context.sql"=>"0530458030a4bfe6b6cc55d1e5e441745c29b947",
        "migrations/036_channel_post_member_delivery.sql"=>"1bda463e52b33130ad12752ddef4ee5c92699c05",
        "migrations/040_channel_post_reconciliation.sql"=>"0f24b838eacd45333c5ade9a2991d060488c6035",
        "services/ChannelPostAdminService.php"=>"b80eefc801054bfe6fdb58ec345ecdf687b2e89a",
        "services/ChannelPostAutomationService.php"=>"f5975ab95de5f45e087eb7a0f768f566c5bca648",
        "services/ChannelPostButtonTransport.php"=>"b6c123069810ad490391e825315abd8567c55310",
        "services/ChannelPostEntryService.php"=>"f0e04e9b4e0ed6859ced96279cbf0619931596e6",
        "services/ChannelPostMaxAlbumRecovery.php"=>"de266cd068587cc3b2ff83f308a966ea66887a04",
        "services/ChannelPostMediaService.php"=>"f794efd0f6f24df916e18909ff6281b0bc928433",
        "services/ChannelPostMemberDeliveryService.php"=>"20c1d7984898b2a5996a5f9e20e4d2d8c20b4778",
        "services/ChannelPostReconciliationService.php"=>"2b559b067a91abb9402a9dc2f3ce75d1ddedc7c3",
        "services/ChannelPostReconciliationState.php"=>"d9583ceca80d1424a44ade3561c21282a23a52f0",
        "services/ChannelPostRegistryService.php"=>"a407757b9ac54a9e286900d34385d519d22b8c84",
        "services/ChannelPostRuntime.php"=>"2f1dd9b77474fdbaa92f0402f3b0aa170c595474",
        "services/ChannelPostTelegramAlbum.php"=>"faa1a14bc279a4af33936282126bf0d46e343040",
        "services/ChannelPostWebhookConfigService.php"=>"d5fdcb056088f1e3a541b4046325d97eef6417d9",
        "services/ConversationDb.php"=>"bb6281faf55aca7beeae7f8a57389d19751936f7",
        "services/MaxTlsConfig.php"=>"032c0211ee3f39c6f0d27c669abd5b467e321dea",
        "services/MaxTransport.php"=>"bfa583167347ff42ed632c52a552e5585bb97de9",
        "services/ProjectConfig.php"=>"538b596981f2c61fbf524e18756bf672578948f6",
    ];
    if($monitorMode)$accepted=array_replace($accepted,[
        // Reviewed PR1572 entry annotations and PR1612 explicit recovery compatibility.
        // Legacy manual pins above remain unchanged; only scheduled monitoring admits these bytes.
        // The /1678 repair and PR1732's /1047 keyboard pilot use separately fenced paths.
        // PRICE retains the ordinary identities and admits these exact runtime files.
        'integrations/ChannelPostApiTransport.php'=>'1398ac908fce80d233950f0988586b7512ac39e1',
        'services/ChannelPostAutomationService.php'=>'9f131fb514cc0261a1e85febba0a516be3eafb91',
        'services/ChannelPostEntryService.php'=>'67495424fdf415b489240e7115e9efedfb1d5c3b',
        'services/ConversationRecordClock.php'=>'8f1d5b9a4888174a0867408594a164fc776ddbe4',
        'services/ChannelPostButtonTransport.php'=>'96732057da765a833df339e41a2c470eaedcec0a',
        'services/ChannelPostMediaService.php'=>'c9e63c252ae819121def5fada285a14283144de7',
        'services/ChannelPostRegistryService.php'=>'7a157f6226baa43d030d6bda65dd2c83bcab24a3',
        'services/ChannelPostReconciliationService.php'=>'9ab5eb8af649a7dd1079071bd086f515f1ffb775',
        'services/MaxTransport.php'=>'9401ae0787779997fe2fa399837e18789d17ca0e',
        'services/ProjectConfig.php'=>'63c17c8103412f8cff8cdcc4bbb062e744106af9',
        'services/ProjectConfiguration.php'=>'07019d473c588e3386ace42977db93092e8112e3',
    ]);
    foreach($accepted as $path=>$blob){
        $actualBlob=trim((string)shell_exec('git hash-object -- '.escapeshellarg($path)));
        if(!monitor_price_surface_blob($monitorMode,$path,$blob,$actualBlob))throw new RuntimeException('publishing_surface_changed');
    }
    ob_start();try {
        require getcwd().'/config.php';
        require_once getcwd().'/services/ChannelPostRuntime.php';
        require_once getcwd().'/services/ChannelPostAdminService.php';
        require_once getcwd().'/services/ChannelPostEntryService.php';
        require_once getcwd().'/services/MaxTransport.php';
        require_once getcwd().'/integrations/ChannelPostApiTransport.php';
        require_once getcwd().'/services/ChannelPostButtonTransport.php';
    } finally {ob_end_clean();}


    need(($payload['operation']??'')===APPROVED_UPDATE_OPERATION&&count($payload['rows']??[])===1,'manifest_scope_changed');$rows=$payload['rows'];
    $telegramDelivery=defined('APPROVED_PRICE_TELEGRAM_MANIFEST');
    if($telegramDelivery)need($monitorMode && !$tv1582Recovery && APPROVED_PRICE_TELEGRAM_MANIFEST===APPROVED_MANIFEST_SHA256
        && array_keys($rows[0]['channel_texts']??[])===['telegram'],'telegram_delivery_scope');
    $monitorPrice=null;
    if($monitorMode){
        need(defined('APPROVED_UPDATE_TOURVISOR_ID')&&is_int(APPROVED_UPDATE_TOURVISOR_ID),'approved_monitor_identity_missing');
        $monitorPrice=$tv1582Recovery?tv1582RecoveryPrice($payload['monitor_snapshot'],$fresh,time()):
            monitor_price_observation($payload['monitor_snapshot']??[],APPROVED_UPDATE_TOURVISOR_ID,time());
        $monitorOperation=monitor_price_operation($monitorPrice);
        if(array_key_exists('telegram_reselection',$payload)){
            need($telegramDelivery&&!$tv1582Recovery&&!defined('APPROVED_TG_RETAINED_RESTORE')&&!defined('APPROVED_TG_OBSERVED_PRIOR'),'telegram_reselection_scope');
            $monitorOperation=monitor_price_reselection_manifest($payload,$monitorPrice,time(),'monitor_price_reselection_read_child');
            need(is_string($monitorOperation),'telegram_reselection_manifest');
        }
        need($payload['operation']===$monitorOperation,'monitor_operation_changed');
        need(is_array($payload['feed_binding']??null)&&($payload['feed_binding']['tourvisor_hotel_id']??null)===APPROVED_UPDATE_TOURVISOR_ID,'monitor_feed_binding_missing');
        foreach($rows as $r){
            $legacyMode=array_key_exists('legacy_proof',$r);$captionMode=array_key_exists('caption_proof',$r);$retainedMode=$legacyMode||$captionMode;
            if($legacyMode)monitor_price_legacy_binding($r);
            if($captionMode)monitor_price_caption_binding($r);
            need(($r['tourvisor_hotel_id']??null)===APPROVED_UPDATE_TOURVISOR_ID&&$r['key']===base64_decode(APPROVED_UPDATE_KEY_B64,true)&&($retainedMode?$r['hotel_id']:(int)$r['hotel_id'])===APPROVED_UPDATE_HOTEL_ID&&$r['logical_id']===base64_decode(APPROVED_UPDATE_LOGICAL_B64,true),'monitor_native_binding_changed');
            foreach($telegramDelivery?['telegram']:['max','telegram'] as $platform){
                $v=$r['channel_texts'][$platform]??[];
                need(is_string($v['old_text']??null)&&is_string($v['new_text']??null)&&hash('sha256',$v['old_text'])===($v['old_text_sha256']??'')&&hash('sha256',$v['new_text'])===($v['new_text_sha256']??'')&&($retainedMode?!array_key_exists('original_text_sha256',$v):preg_match('/\A[a-f0-9]{64}\z/D',$v['original_text_sha256']??'')===1)&&is_int($v['expected_version_id']??null)&&$v['expected_version_id']>0&&is_string($v['expected_post_url']??null),'monitor_channel_text_invalid');
                monitor_price_validate_text($v['new_text'],$monitorPrice);
                need(($payload['feed_binding']['posts'][$platform]??null)===$v['expected_post_url'],'monitor_post_binding_mismatch');
            }
        }
    }else foreach($rows as $r)need($r['key']===base64_decode(APPROVED_UPDATE_KEY_B64,true)&&(int)$r['hotel_id']===APPROVED_UPDATE_HOTEL_ID&&$r['logical_id']===base64_decode(APPROVED_UPDATE_LOGICAL_B64,true)&&hash('sha256',$r['old_text'])===$r['old_text_sha256']&&hash('sha256',$r['new_text'])===$r['new_text_sha256']&&preg_match('/[-\x{2010}-\x{2015}\x{2212}]/u',$r['new_text'])===0&&is_string($r['new_text'])&&strlen(mb_convert_encoding($r['new_text'],'UTF-16LE','UTF-8'))/2<=1024,'prepared_text_invalid');

    if(!$monitorMode){need(($payload['quote_response_sha256']??'')===VERIFIED_QUOTE_RESPONSE_SHA256&&(int)($payload['quote_epoch_utc']??0)===VERIFIED_QUOTE_EPOCH&&(int)$payload['quote_index']===VERIFIED_QUOTE_INDEX,'verified_quote_binding_changed');
    need(time()>=VERIFIED_QUOTE_EPOCH&&time()-VERIFIED_QUOTE_EPOCH<=108000,'verified_quote_too_old_for_edit');}
    $pdo=ConversationDb::connection();
    foreach(['033_channel_post_context.sql','036_channel_post_member_delivery.sql','040_channel_post_reconciliation.sql'] as $m){$q=$pdo->prepare('SELECT checksum FROM schema_migrations WHERE version=?');$q->execute([$m]);need($q->fetchColumn()===hash_file('sha256',getcwd().'/migrations/'.$m),'publishing_schema_not_accepted');}
    need($monitorMode?APPROVED_UPDATE_OPERATION===$monitorOperation:preg_match('/\Acommercial-price-update-20261104-remaining1-h[1-9][0-9]{0,6}-v1\z/D',APPROVED_UPDATE_OPERATION)===1,'invalid_exact_update_operation');$dir='/var/www/anytoour/data/channel-post-operations/'.APPROVED_UPDATE_OPERATION;need(!is_link(dirname($dir))&&!is_link($dir),'invalid_operation_directory');if(isset($payload['telegram_reselection']))need(!file_exists($dir)&&!is_link($dir),'telegram_reselection_unresolved');if(!is_dir($dir))need(!$tv1582Recovery&&mkdir($dir,0700,true),'invalid_operation_directory');need(realpath($dir)===$dir,'invalid_operation_directory');
    $receiptPath=$dir.'/receipt.jsonl';need(!is_link($receiptPath),'invalid_receipt_path');$receiptExisted=is_file($receiptPath);need(!$tv1582Recovery||$receiptExisted,'tv1582_original_child_changed');$lock=fopen($receiptPath,$tv1582Recovery?'r+':'c+');need($lock!==false&&flock($lock,LOCK_EX|LOCK_NB),'operation_busy');$journal=stream_get_contents($lock);need(is_string($journal)&&(!$receiptExisted||$journal!==''),'empty_existing_receipt_unresolved');need($journal===''||str_ends_with($journal,"\n"),'partial_receipt_unresolved');$lines=$journal===''?[]:explode("\n",rtrim($journal,"\n"));$raw=$lines?end($lines):'';$manifestHash=hash('sha256',json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
    $state=$raw===''?['operation'=>$payload['operation'],'manifest_hash'=>$manifestHash,'configs'=>[],'posts'=>[]]:json_decode($raw,true,64,JSON_THROW_ON_ERROR);need(($state['operation']??'')===$payload['operation']&&($state['manifest_hash']??'')===$manifestHash,'operation_scope_changed');if($monitorMode){need(!isset($state['monitor_snapshot'])||$state['monitor_snapshot']===$payload['monitor_snapshot'],'monitor_journal_source_changed');$state['monitor_snapshot']=$payload['monitor_snapshot'];$state['feed_binding']=$payload['feed_binding'];if(array_key_exists('telegram_reselection',$payload)){need(!isset($state['telegram_reselection'])||$state['telegram_reselection']===$payload['telegram_reselection'],'telegram_reselection_journal_changed');$state['telegram_reselection']=$payload['telegram_reselection'];}else need(!array_key_exists('telegram_reselection',$state),'telegram_reselection_journal_changed');}
    $recoveryPlan=$tv1582Recovery?tv1582RecoveryPlan($state,$journal,$rows[0]):null;
    if(!$tv1582Recovery)durable($lock,$state);
    foreach($state['configs'] as $r)need(($r['state']??'')==='confirmed','prior_configuration_outcome_unresolved');
    if(!$tv1582Recovery)foreach($state['posts'] as $r)need(($r['state']??'')==='confirmed','prior_edit_outcome_unresolved');
    $registry=new ChannelPostRegistryService($pdo);$automation=new ChannelPostAutomationService($registry);
    $targets=['max'=>['bot'=>'id9704048781_1_bot','channel'=>'-80492244209683','source'=>'max_anytour_msk1','id'=>9],'telegram'=>['bot'=>'anyru_bot','channel'=>'-1002262666616','source'=>'tg_anytour_msk','id'=>10]];$channels=[];$plans=[];
    if($telegramDelivery)unset($targets['max']);
    $legacyProofs=null;$captionProofs=null;
    if($monitorMode&&array_key_exists('legacy_proof',$rows[0])){
        $legacy=monitor_price_legacy_binding($rows[0]);
        $legacyDir='/var/www/anytoour/data/channel-post-operations/'.$legacy['prior_price']['operation'];$legacyPath=$legacyDir.'/receipt.jsonl';
        need(!is_link(dirname($legacyDir))&&!is_link($legacyDir)&&realpath($legacyDir)===$legacyDir
            &&!is_link($legacyPath)&&is_file($legacyPath)&&realpath($legacyPath)===$legacyPath&&filesize($legacyPath)<=10000000,'canonical_original_receipt_missing');
        $legacyRaw=file_get_contents($legacyPath);need(is_string($legacyRaw),'canonical_original_receipt_missing');
        $legacyProofs=monitor_price_legacy_receipts($rows[0],$legacyRaw);
    }
    if($monitorMode&&array_key_exists('caption_proof',$rows[0]))$captionProofs=captionSource($rows[0]);
    // Resolve the two existing messages and exact retained photos before any provider/configuration write.
    foreach($targets as $platform=>$t){
        $identity=ChannelPostRuntime::identity($platform);need(is_array($identity)&&$identity['project_key']==='anytour'&&$identity['bot_key']===$t['bot'],'configured_bot_changed');
        $channel=$registry->channel('anytour',$platform,$t['bot'],$t['channel']);need(is_array($channel)&&(int)$channel['id']===$t['id']&&$channel['source_key']===$t['source']&&$channel['button_text']===$payload['button_text']&&(int)$channel['config_version']===2,'channel_configuration_changed');
        $channelVerification=(new ChannelPostButtonTransport())->verifyChannel($channel);
        $out['channel_preflight']=monitor_price_channel_preflight($platform,$channelVerification);
        $preflightRetryUntil = defined('APPROVED_PRICE_PREFLIGHT_RETRY_UNTIL') ? APPROVED_PRICE_PREFLIGHT_RETRY_UNTIL : null;
        if (monitor_price_telegram_preflight_can_retry($out['channel_preflight'], $preflightRetryUntil, time())) {
            $out['channel_preflight_initial'] = $out['channel_preflight'];
            $out['channel_preflight'] = monitor_price_channel_preflight($platform, (new ChannelPostButtonTransport())->verifyChannel($channel));
        }
        need($out['channel_preflight']['error']===null,$out['channel_preflight']['error']??'provider_channel_verification_failed');$channels[$platform]=$channel;
        foreach($rows as $r){
            if($monitorMode){$r=array_replace($r,$r['channel_texts'][$platform]);$r['update_text']=$r['new_text']!==$r['old_text'];}
            if($captionProofs!==null){$proof=$captionProofs[$platform];}elseif($legacyProofs!==null){$proof=$legacyProofs[$platform];}else{
            $proofPath='/var/www/anytoour/data/channel-post-operations/'.$r['original_publication_operation'].'/'.$platform.'-'.$r['logical_id'].'-approved.json';
            need(!is_link($proofPath)&&is_file($proofPath),'canonical_original_receipt_missing');
            $prior=json_decode(file_get_contents($proofPath),true,64,JSON_THROW_ON_ERROR);$proof=$prior['receipt']??[];
            need(($prior['state']??'')==='confirmed'&&($prior['text_sha256']??'')===($monitorMode?$r['original_text_sha256']:$r['old_text_sha256'])&&($prior['photo_sha256']??'')===$r['cover_sha256']&&($proof['logical_id']??'')===$r['logical_id']&&(int)($proof['hotel_id']??0)===APPROVED_UPDATE_HOTEL_ID&&($proof['platform']??'')===$platform&&!empty($proof['body_photo_button_verified']),'canonical_original_receipt_mismatch');
            }
            $id=(int)($proof['publication_id']??0);$mid=(string)($proof['message_id']??'');
            $acceptVersion=static function(array $p,string $platform,string $target)use($monitorMode,$monitorPrice,$telegramDelivery,$receiptExisted):bool{
                if(defined('APPROVED_TG_RETAINED_RESTORE')){
                    return $monitorMode && $telegramDelivery && $platform==='telegram' && !$receiptExisted
                        && !defined('APPROVED_TG_OBSERVED_PRIOR') && defined('APPROVED_PRICE_TELEGRAM_MANIFEST')
                        && APPROVED_PRICE_TELEGRAM_MANIFEST===APPROVED_MANIFEST_SHA256
                        && monitorEditorRetainedRestore($p,$target,$monitorPrice,APPROVED_MANIFEST_SHA256,APPROVED_TG_RETAINED_RESTORE);
                }
                if(!defined('APPROVED_TG_OBSERVED_PRIOR'))return $p['state']==='sent';
                return $monitorMode && $telegramDelivery && $platform==='telegram' && !$receiptExisted
                    && defined('APPROVED_PRICE_TELEGRAM_MANIFEST') && APPROVED_PRICE_TELEGRAM_MANIFEST===APPROVED_MANIFEST_SHA256
                    && defined('APPROVED_TG_OBSERVED_PRIOR') && APPROVED_TG_OBSERVED_PRIOR===APPROVED_MANIFEST_SHA256
                    && $target!==($p['snapshot']['text']??null)
                    && monitor_price_observed_prior(APPROVED_UPDATE_TOURVISOR_ID,$p,$monitorPrice);
            };
            $p=$registry->publication($id);need(is_array($p)&&$p['project_key']==='anytour'&&$p['platform']===$platform&&$p['bot_key']===$t['bot']&&$p['channel_id']===$t['channel']&&$p['external_message_id']===$mid&&$p['source_key']===$t['source']&&$acceptVersion($p,$platform,$r['new_text']),'existing_publication_identity_changed');
            if($legacyProofs!==null){
                need(monitor_price_legacy_publication_matches($p,$r,$platform,ChannelPostButtonTransport::buttonUrl($p)),'existing_publication_identity_changed');
                if(!defined('APPROVED_TG_RETAINED_RESTORE') && ($p['snapshot']['metadata']['monitor_price_record_id']??null)===null)
                    need(monitor_price_legacy_initial_caption_matches($p,$r,$platform),'monitor_publication_version_changed');
            }
            if($captionProofs!==null){
                need(monitor_price_caption_publication_matches($p,$r,$platform,ChannelPostButtonTransport::buttonUrl($p),$proof),'existing_publication_identity_changed');
                if(!defined('APPROVED_TG_RETAINED_RESTORE') && ($p['snapshot']['metadata']['monitor_price_record_id']??null)===null)
                    need(monitor_price_caption_initial_caption_matches($p,$r,$platform),'monitor_publication_version_changed');
            }
            $key=$platform.':'.$r['key'];$done=$state['posts'][$key]??null;
            if($monitorMode){need(($p['snapshot']['post_url']??'')===$r['expected_post_url']&&($done||(int)$p['version_id']===$r['expected_version_id']),'monitor_publication_version_changed');}
            need(($p['snapshot']['text']??'')===($done?$r['new_text']:$r['old_text']),'existing_caption_changed');
            $snap=$p['snapshot'];
            if(isset($payload['telegram_reselection'])){
                $decision=$payload['telegram_reselection'];
                need($platform==='telegram'&&!$receiptExisted&&$id===$decision['publication']&&(int)$p['version_id']===$decision['version']
                    &&($snap['metadata']['monitor_price_record_id']??null)===$decision['prior_record']
                    &&monitor_price_reselection_publication_operation($p,APPROVED_UPDATE_TOURVISOR_ID,$decision['prior_record'])===$decision['prior_operation'],'telegram_reselection_prior_changed');
            }
            if($tv1582Recovery){
                $max=$platform==='max';
                need($id===($max?380:378) && $mid===($max?TV1582_MAX_MID:'147') && (int)$p['version_id']===($max?19357:18662)
                    && $snap['post_url']===($max?'https://max.ru/channel_anytour/AaGjdIwhKPk':'https://t.me/any_toour/147')
                    && (($snap['metadata']['monitor_price_record_id']??null)===TV1582_MAX_RECORD)===$max,'tv1582_publication_changed');
                $resolved=ChannelPostEntryService::resolve($platform,$p['start_payload'],$registry);
                need(is_array($resolved) && (int)$resolved['publication_id']===$id && (int)$resolved['version_id']===(int)$p['version_id']
                    && $resolved['source_key']===$t['source'] && $resolved['snapshot']['text']===$snap['text'],'tv1582_token_resolution_changed');
            }
            if($platform==='max'){$originalMax=readMax($mid);
                $maxCreated[$key]=($originalMax['body']['mid']??null)===$mid?($originalMax['timestamp']??null):null;
                $actual=ChannelPostIncomingAdapter::maxSnapshot($originalMax);need(is_array($actual)&&($actual['text']??'')===$snap['text']&&photoSignature($actual)===photoSignature($snap)&&($actual['post_url']??'')===($snap['post_url']??''),'existing_max_readback_changed');}
            $plans[$key]=['platform'=>$platform,'key'=>$r['key'],'logical_id'=>$r['logical_id'],'message_id'=>$mid,'publication_id'=>$id,'old_version_id'=>(int)$p['version_id'],'token'=>$p['start_payload'],'post_url'=>$snap['post_url'],'photo_signature'=>photoSignature($snap),'text'=>$r['new_text'],'update_text'=>$r['update_text']];
            if($monitorMode){
                $plans[$key]['monitor_price']=$monitorPrice;
                $plans[$key]['price_link']=monitorEditorPriceLink($r['new_text'],$platform,ChannelPostButtonTransport::buttonUrl($p));
                // New admitted records may share the same plain caption; formatting still needs an edit.
                // The parent continues to skip every already completed record/operation.
                $plans[$key]['update_text']=true;
            }
            if($tv1582Recovery && $platform==='max'){
                // The original plan binds the pre-edit version. SQL now points to the independently observed edited version.
                $plans[$key]['old_version_id']=$r['expected_version_id'];
                need($plans[$key]===$recoveryPlan,'tv1582_retained_plan_changed');
            }
        }
    }
    $out['preflight_existing_messages']=count($plans);$out['configuration_write_attempts']=0;$out['content_edit_attempts']=0;$out['button_only_edit_attempts']=0;$out['posts']=[];
    if($telegramDelivery)need(count($plans)===1 && !$state['posts'] && empty($state['complete'])
        && time()<APPROVED_PRICE_PREFLIGHT_RETRY_UNTIL,'telegram_delivery_not_admitted');
    foreach($plans as $key=>$plan){
        $adoptMax=$tv1582Recovery && $plan['platform']==='max';
        $out['current']=['platform'=>$plan['platform'],'logical_id'=>$plan['logical_id']];
        if(!$adoptMax){
            if(isset($state['posts'][$key])){$out['posts'][]=$state['posts'][$key]['receipt'];continue;}
        }
        $platform=$plan['platform'];$t=$targets[$platform];$p=$registry->publication($plan['publication_id']);$c=$channels[$platform];need(is_array($p)&&(int)$p['version_id']===($adoptMax?19357:$plan['old_version_id'])&&(!defined('APPROVED_TG_OBSERVED_PRIOR')&&!defined('APPROVED_TG_RETAINED_RESTORE')?$p['state']==='sent':$acceptVersion($p,$platform,$plan['text']))&&(int)$p['channel']['config_version']===2&&$p['channel']['button_text']===$payload['button_text']&&hash_equals((string)$p['start_payload'],(string)$plan['token']),'target_changed_before_edit');
        if($monitorMode){
            if($tv1582Recovery)tv1582RecoveryPrice($payload['monitor_snapshot'],$fresh,time());
            else monitor_price_observation($payload['monitor_snapshot'],APPROVED_UPDATE_TOURVISOR_ID,time());
            need(($plan['price_link']['url']??null)===ChannelPostButtonTransport::buttonUrl($p),'monitor_price_link_target_changed');
        }
        if($platform==='max' && $monitorMode && !$adoptMax){
            $checked=(int)floor(microtime(true)*1000);
            $created=$maxCreated[$key]??null;
            $window=monitor_price_max_window($created,$checked);
            if($window==='max_edit_window_closed'){
                $state['posts'][$key]=['state'=>$window,'plan'=>$plan,'provider_write_attempts'=>0,
                    'created_ms'=>(int)$created,'checked_ms'=>$checked];
                durable($lock,$state);
            }
            need($window==='open',$window);
        }
        if(!$adoptMax){
            $state['posts'][$key]=['state'=>'edit_started','plan'=>$plan,'edit_request_start_ms'=>(int)floor(microtime(true)*1000)];
            if ($monitorMode && !$tv1582Recovery) $state['posts'][$key]['provider_write_attempts']=1;
            durable($lock,$state);$requestStart=$state['posts'][$key]['edit_request_start_ms'];
        }
        if($platform==='telegram'){
            $p=monitorEditorTelegram($lock,$state,$key,$plan,$p,$t,$c,$payload,$monitorPrice??null,$monitorMode,$registry,$automation??null,$out);
        }else{
            if(!$adoptMax){
                if($plan['update_text']){
                    $parts=explode("\n",$plan['text'],2);$html='<b>'.htmlspecialchars($parts[0],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</b>'.(isset($parts[1])?"\n".htmlspecialchars($parts[1],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'):'');$out['content_edit_attempts']++;$out['post_write_attempts']++;
                    if($monitorMode)$html=$plan['price_link']['max_html'];
                    // No attachments field: exact provider photo and existing keyboard are retained.
                    if($monitorMode)need(monitor_price_max_window($created,(int)floor(microtime(true)*1000))==='open','max_window_changed_before_transport');
                    $response=MaxTransport::request('https://platform-api2.max.ru',MAX_SEARCH_TOKEN,'PUT','/messages',['message_id'=>$plan['message_id']],['text'=>$html,'format'=>'html'],null);
                    if ($monitorMode && $response===false) {
                        // Capture transport state immediately, before any follow-up requests.
                        $state['posts'][$key]['max_edit_failure']=monitor_price_max_failure(MaxTransport::lastError());
                    } elseif ($monitorMode) {
                        $state['posts'][$key]['max_edit_ack']=monitor_price_max_ack($response);
                    }
                    $state['posts'][$key]['provider_edit_returned']=is_array($response)||$response===true;$state['posts'][$key]['state']='text_edit_returned';durable($lock,$state);
                    $message=readMax($plan['message_id']);$snap=ChannelPostIncomingAdapter::maxSnapshot($message);need(is_array($snap)&&($snap['text']??'')===$plan['text']&&photoSignature($snap)===$plan['photo_signature']&&($snap['post_url']??'')===$plan['post_url'],'max_content_edit_readback_mismatch');
                    if($monitorMode)need(monitorEditorPriceLinkVerified('max',$message,$plan['text'],$plan['price_link']),'max_price_link_not_verified_no_retry');
                    $snap['content_hash']=ChannelPostIncomingAdapter::contentFingerprint($snap,'',(string)$c['bot_url']);$snap['metadata']=array_replace($p['snapshot']['metadata']??[],$snap['metadata']??[]);$snap['metadata']=priceObservationMetadata($snap['metadata'],$payload,$monitorPrice);$snap['metadata']['source_event_id']=$payload['operation'].':'.$key;$snap['metadata']['observation_kind']='authorized_admin_content_edit';$snap['metadata']['operation_observed_at_ms']=(string)(int)floor(microtime(true)*1000);$snap['metadata']['source_revision_ms']=(string)$requestStart;$snap['metadata']['revision_clock_origin']='authorized_edit_request_start';
                    $p=$registry->registerPublication('anytour','max',$t['bot'],$t['channel'],$plan['message_id'],$snap);
                }else{
                    $message=readMax($plan['message_id']);$p=$registry->registerProviderObservation('anytour',$t['bot'],$c,$message,1);$out['button_only_edit_attempts']++;
                }
                need(is_array($p)&&(int)$p['publication_id']===$plan['publication_id']&&($p['snapshot']['text']??'')===$plan['text'],'max_registry_version_not_current');
                if($p['state']!=='sent'){$button=$automation->processPublication('anytour','max',$t['bot'],(int)$p['publication_id'],(int)$p['version_id']);$state['posts'][$key]['button_result']=$button;durable($lock,$state);need(($button['state']??'')==='sent','max_button_outcome_not_confirmed');}
            }
            $p=$registry->publication($plan['publication_id']);$message=readMax($plan['message_id']);$snap=ChannelPostIncomingAdapter::maxSnapshot($message);need(is_array($snap)&&snapshotMatches($p,$snap,$plan),'max_final_photo_body_button_mismatch');
            if($monitorMode)need(monitorEditorPriceLinkVerified('max',$message,$plan['text'],$plan['price_link']),'max_final_price_link_not_verified_no_retry');
            if($adoptMax)need((int)$p['version_id']===19357 && ($p['snapshot']['metadata']['monitor_price_record_id']??null)===TV1582_MAX_RECORD
                && ($message['body']['mid']??null)===TV1582_MAX_MID,'tv1582_max_confirmation_changed');
        }
        need($p['state']==='sent'&&$p['platform']===$platform&&hash_equals((string)$p['start_payload'],(string)$plan['token'])&&($p['snapshot']['text']??'')===$plan['text']&&photoSignature($p['snapshot'])===$plan['photo_signature']&&($p['snapshot']['post_url']??'')===$plan['post_url'],'final_registry_context_mismatch');
        $resolved=ChannelPostEntryService::resolve($platform,$plan['token'],$registry);need(is_array($resolved)&&(int)$resolved['version_id']===(int)$p['version_id']&&($resolved['snapshot']['text']??'')===$plan['text']&&$resolved['source_key']===$t['source'],'existing_token_new_version_resolution_failed');
        if($adoptMax)tv1582RecoveryPrice($payload['monitor_snapshot'],$fresh,time());
        $receipt=safeResult($p,$plan);if($monitorMode){$receipt['price_link_verified']=true;$receipt['price_link_url']=$plan['price_link']['url'];}
        if($adoptMax && $state['posts'][$key]['state']==='confirmed'){
            need($state['posts'][$key]['receipt']===$receipt,'tv1582_prior_confirmation_changed');
        }else{
            if($adoptMax)$state['posts'][$key]['reconciled_max_child_sha256']=TV1582_ORIGINAL_CHILD;
            $state['posts'][$key]['state']='confirmed';$state['posts'][$key]['receipt']=$receipt;durable($lock,$state);
        }
        $out['posts'][]=$receipt;
        if($adoptMax){
            $out['reconciled_max_version_id']=$receipt['version_id'];
            echo json_encode(['progress'=>'existing_post_reconciled','platform'=>$platform,'logical_id'=>$plan['logical_id'],
                'post_url'=>$plan['post_url'],'version_id'=>$receipt['version_id']],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),PHP_EOL;flush();
            continue;
        }
        $out['price_block_updates']++;
        echo json_encode(['progress'=>'existing_post_updated','platform'=>$platform,'logical_id'=>$plan['logical_id'],'post_url'=>$plan['post_url'],'content_updated'=>$plan['update_text']],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),PHP_EOL;flush();
        // Only a single Telegram edit under the matching native parent can
        // share its cooldown with the parent's readback. Other callers wait here.
        $parentPaces=defined('APPROVED_PRICE_PARENT_PACING') && $telegramDelivery
            && $platform==='telegram' && APPROVED_PRICE_PARENT_PACING===APPROVED_MANIFEST_SHA256;
        if(!$parentPaces && (!$monitorMode||$platform==='telegram'))usleep(3200000);
    }
    $out['ok']=true;$out['new_posts_created']=0;
    $editedPosts=$tv1582Recovery?array_filter($out['posts'],static fn($p)=>$p['platform']==='telegram'):$out['posts'];
    $out['commercial_text_updates']=count(array_filter($editedPosts,static fn($p)=>$p['content_updated']));
    $out['price_block_updates']=$out['commercial_text_updates'];$out['button_only_updates']=count($editedPosts)-$out['commercial_text_updates'];
    $out['installed_sha']=EXPECTED_INSTALLED_SHA;unset($out['current']);$state['complete']=true;durable($lock,$state);
} catch(Throwable $e){$out['error']=preg_match('/\A[a-z][a-z0-9_]{1,100}\z/',$e->getMessage())?$e->getMessage():'bounded_existing_post_update_failed';}
if(isset($lock)&&is_resource($lock)){flock($lock,LOCK_UN);fclose($lock);}
echo json_encode($out,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),PHP_EOL;exit($out['ok']?0:2);

