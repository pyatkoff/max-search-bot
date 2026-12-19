<?php
declare(strict_types=1);
// Separate library for native recovery. No entry point and no automatic execution.

/** Enter only from the native recovery carrier after its timer, preparer and collector locks.
 * Holds the parent and all original children through the final readback.
 * The upstream one-use permit must be consumed durably by the carrier. */
function priceLockSettlement(string $root,array $expected,Closure $permit,Closure $consume,Closure $prepare,$parentLock=null):mixed {
    $locks=[];$bound=[];
    try {
        $open=static function(string $path,int $bytes,string $sha,bool $parent=false)use(&$locks,&$bound,$parentLock){
            clearstatcache(true,$path);
            monitor_price_require(realpath($path)===$path&&!is_link($path)&&is_file($path),'original_path');
            if($parent && $parentLock!==null){
                $f=$parentLock;
                monitor_price_require(is_resource($f),'original_parent_missing');
            }else{
                $f=fopen($path,'r+b');
                monitor_price_require(is_resource($f),'original_open');
                $locks[]=$f;
                monitor_price_require(flock($f,LOCK_EX|LOCK_NB),'original_busy');
            }
            $a=fstat($f);$b=lstat($path);
            monitor_price_require($a['nlink']===1 && $a['size']===$bytes && $bytes>0 && $a['dev']===$b['dev'] && $a['ino']===$b['ino'],'original_identity');
            $offset=$parent?max(0,$bytes-4194304):0;
            monitor_price_require(($parent||$bytes<=10000000)&&fseek($f,$offset)===0,'original_size');
            $raw=stream_get_contents($f,$bytes-$offset+1);
            monitor_price_require(strlen($raw)===$bytes-$offset && str_ends_with($raw,"\n"),'original_truncated');
            $split=strrpos(substr($raw,0,-1),"\n");
            monitor_price_require($offset===0||$split!==false,'original_tail');
            $line=$split===false?$raw:substr($raw,$split+1);
            monitor_price_require(hash_equals($sha,hash('sha256',$parent?$line:$raw)),'original_changed');
            $bound[]=[$f,$path,$a,$offset,hash('sha256',$raw)];
            return [$f,json_decode($line,true,64,JSON_THROW_ON_ERROR),$parent?null:$raw];
        };
        [$parent,$state]=$open($root.'/monitor-price-after-collection-v1.jsonl',$expected['parent_bytes'],$expected['journal_tail_sha256'],true);
        monitor_price_require(!array_key_exists('price_original_settlement',$state)
            && !isset($state['pending'])&&!isset($state['feed_batch'])&&!isset($state['xml_pending'])
            && ($state['nightly_cycle']['state']??null)==='budget_exhausted'
            && ($state['nightly_cycle']['native_receipt_sha256']??null)===$expected['receipt_sha256']
            && isset($state['holds'][66860],$state['holds'][68661]),'original_active');
        $children=[];$identity=[];
        foreach([949,1255,64914] as $tv){
            $p=$state['telegram_pending'][$tv]??null;
            $e=$expected['prior_telegram_children'][$tv];
            $record=$p['mark']['record_id']??'';
            monitor_price_require(is_string($record)&&preg_match('/^[a-f0-9]{64}$/D',$record)===1
                && ($p['receipt_sha256']??null)===($tv===949?'aa8f613e14cf0fc463323a105d0ee9279236372defd9c7ae26620b705bdc833c':'3ff114e7cfb50a993b8321e77a5625490b51000885b8add6dedd0f193e1b9392')
                && $p['operation']==='commercial-monitor-price-h'.$tv.'-'.$record
                && $e['child_confirmed']===false && $e['plan']['mode']===($tv===1255?'no_write_terminal_preview':'registry_preview')
                && hash_equals($e['plan']['pending_sha256'],hash('sha256',json_encode($p,JSON_THROW_ON_ERROR))),'original_binding');
            $identity[$tv]=[$p['operation'],$p['receipt_sha256'],$p['manifest_hash'],$e['child_sha256'],$e['plan']['pending_sha256']];
            $children[$tv]=$open($root.'/'.$p['operation'].'/receipt.jsonl',$e['plan']['bytes'],$e['child_sha256']);
            $c=$children[$tv][1];
            monitor_price_require($c['operation']===$p['operation']&&$c['manifest_hash']===$p['manifest_hash']&&($c['complete']??false)===false&&!isset($c['terminal']),'original_already_settled');
        }
        // A later inspection or timer tick must not reissue the same operations.
        $digest=hash('sha256',json_encode($identity,JSON_THROW_ON_ERROR));
        $until=$permit($digest);
        monitor_price_require(is_int($until)&&time()<$until,'missing_or_expired_admission');
        // Validate every pending child before burning the one-use permit.
        // Preparation only receives copies. No writable handle is exposed here.
        $originals=[];
        foreach($children as $tv=>$child)$originals[$tv]=$child[2];
        $apply=$prepare($state,$originals,$until);
        monitor_price_require($apply instanceof Closure && time()<$until,'original_preflight_failed');
        foreach($bound as [$f,$path,$a,$offset,$hash]){
            clearstatcache(true,$path);
            $named=lstat($path);$opened=fstat($f);
            foreach(['dev','ino','size','mtime','ctime','nlink'] as $k)
                monitor_price_require($named[$k]===$a[$k]&&$opened[$k]===$a[$k],'original_replaced');
            monitor_price_require(fseek($f,$offset)===0&&hash('sha256',stream_get_contents($f,$a['size']-$offset+1))===$hash,'original_changed');
        }
        monitor_price_require(time()<$until&&$consume($digest,$until)===true&&time()<$until,'admission_not_consumed');
        return $apply($parent,$state,$children,$until);
    }finally{
        foreach(array_reverse($locks) as $f)if(is_resource($f))fclose($f);
    }
}

// Locks are acquired by priceLockSettlement. Re-read all destinations and registry
// previews before admitting the original operation. Do not retain earlier previews as grants.
function pricePrepareOriginals(array $expected,Closure $read,Closure $finish):Closure {
    return static function(array $state,array $raw,int $until)use($expected,$read,$finish):Closure{
        $fresh=[];
        foreach([949,64914,1255] as $tv){
            monitor_price_require(time()<$until,'original_review_expired');
            [$proof,$public]=$read($tv,$state['telegram_pending'][$tv],$raw[$tv],$until);
            $previous=$expected['prior_telegram_children'][$tv];
            monitor_price_require($proof['child_sha256']===$previous['child_sha256']
                && $proof['outcome']['preview']===$previous['outcome']['preview']
                && $proof['outcome']['editor']===$previous['outcome']['editor']
                && !in_array(false,$proof['outcome']['editor'],true)
                && $proof['outcome']['registry']===$previous['outcome']['registry']
                && $proof['child_confirmed']===false,'original_preview_drift');
            $proof['plan']=$previous['plan'];
            $fresh[$tv]=[$proof,$public];
        }
        $plans=[];$at=gmdate('c');
        foreach($fresh as $tv=>[$proof,$public]){
            $plans[$tv]=$tv===1255
                ? monitor_price_expired_telegram($state,$raw[$tv],$proof,$public,$at)
                : monitor_price_original_evidence($tv,$state,$raw[$tv],$proof,$public,$at);
        }
        return static function($lock,$current,$children,$deadline)use($state,$plans,$finish,$fresh,$until){
            monitor_price_require($deadline===$until && $state===$current && time()<$deadline,'original_context_changed');
            foreach($fresh as [, $post]){
                $age=time()-monitor_price_time($post['at']);
                monitor_price_require($age>=0&&$age<=120,'original_review_expired');
            }
            return $finish($lock,$state,$children,$deadline,$plans);
        };
    };
}

/** Registry only. Caller owns the existing journal locks and single-use admission.
 * A registry result is never a completed child or a delivery receipt. */
function priceConfirmOriginal(PDO $db,array $pub,array $evidence,string $digest,Closure $consume):array {
    if($db->inTransaction() || ($pub['platform']??null)!=='telegram' || ($pub['project_key']??null)!=='anytour'
        || ($pub['state']??null)!=='requires_attention' || !preg_match('/^[a-f0-9]{64}$/D',$digest))
        throw new RuntimeException('original_scope_changed');
    $service=new ChannelPostReconciliationService($db,static function(){throw new RuntimeException('provider_forbidden');});
    $args=[['platform'=>'telegram','project_key'=>'anytour','bot_key'=>$pub['bot_key']],
        $pub['publication_id'],$pub['version_id'],(int)$pub['channel']['config_version'],$evidence,$digest];
    $before=$service->confirmTelegramOriginalEdit(...$args);
    if(($before['ok']??null)!==true || $before['state']!=='preview' || $before['database_writes']!==0
        || $before['provider_calls']!==0 || $before['provider_writes']!==0 || $before['confirmation_digest']!==$digest)
        throw new RuntimeException('original_preview_changed');
    if($consume($evidence['operation'],$evidence['original_receipt_sha256'],$digest)!==true)
        throw new RuntimeException('admission_missing');
    $args[]=true;
    $after=$service->confirmTelegramOriginalEdit(...$args);
    if(($after['ok']??null)!==true || $after['state']!=='sent' || $after['database_writes']!==1
        || $after['provider_calls']!==0 || $after['provider_writes']!==0 || $after['confirmation_digest']!==$digest)
        throw new RuntimeException('inspect_original_do_not_repeat');
    $current=(new ChannelPostRegistryService($db))->publication($pub['publication_id']);
    return priceVerifyOriginalRegistry($current,$pub,$evidence);
}

// Readback is independently callable after an uncertain result. Never repeats confirmation.
function priceVerifyOriginalRegistry(?array $current,array $pub,array $evidence):array {
    $event=$evidence['operation'].':telegram:'.$pub['external_message_id'];
    $responseHash=hash('sha256',json_encode($evidence['provider_response'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
    $receipt=$current['receipt']??[];
    if(($current['state']??null)!=='sent' || $current['version_id']!==$pub['version_id']
        || $current['publication_id']!==$pub['publication_id'] || $current['platform']!=='telegram'
        || $current['project_key']!=='anytour' || $current['bot_key']!==$pub['bot_key']
        || $current['external_message_id']!==$pub['external_message_id']
        || ($receipt['verified']??null)!==true || ($receipt['reconciled']??null)!==true
        || ($receipt['content_preserved']??null)!==true || ($receipt['button_verified']??null)!==true
        || ($receipt['source_event_id']??null)!==$event || ($current['snapshot']['metadata']['source_event_id']??null)!==$event
        || ($receipt['original_response_sha256']??null)!==$responseHash
        || ($receipt['previous_failure']['state']??null)!=='requires_attention'
        || ($receipt['previous_failure']['write_attempts']??null)!==0
        || $current['content_hash']!==$pub['content_hash'] || $current['snapshot']!==$pub['snapshot']
        || ($receipt['confirmation_kind']??null)!=='telegram_original_edit_after_read_failure'
        || ($receipt['original_receipt_sha256']??null)!==$evidence['original_receipt_sha256']
        || ($receipt['previous_failure']['reason']??null)!=='provider_read_failed'
        || ($receipt['write_attempts']??null)!==0 || ($receipt['request_count']??null)!==0)
        throw new RuntimeException('original_readback_incomplete_do_not_repeat');
    return $current;
}

// A grant must already have been verified by the native carrier.
// Retain one irreversible audit record under the original parent lock before touching any child.
function priceSettlementMarker(array $expected, Closure $permit, Closure $recheck, Closure $finish):array {
    $proof=$expected['settlement_binding'];
    $key=$proof['key']??'';
    monitor_price_require(($proof['has_marker']??null)===false && is_string($key)
        && preg_match('/^[a-f0-9]{64}$/D',$key)===1,'inspect_prior_marker');
    $deadline=null;
    $check=static function($actual)use($key,$permit,&$deadline){
        monitor_price_require(hash_equals($key,$actual)&&$deadline===null,'original_batch_changed');
        return $deadline=$permit($key);
    };
    $apply=static function($lock,$state,$children,$until,$plans)use(&$deadline,$expected,$key,$proof,$recheck,$finish){
        monitor_price_require(is_int($deadline)&&$deadline===$until&&time()<$until
            && !array_key_exists('price_original_settlement',$state)
            && count($state['telegram_pending'])===$proof['pending_count']
            && fstat($lock)['size']===$expected['parent_bytes'],'original_batch_drift');
        $audit=['key'=>$key,'parent_tail'=>$expected['journal_tail_sha256'],'deadline'=>$until,'at'=>gmdate('c')];
        $state['price_original_settlement']=$audit;
        $plans[1255][1]['price_original_settlement']=$audit;
        $line=json_encode($state,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\n";
        monitor_price_require($recheck($until)===true&&time()<$until,'original_batch_expired');
        hook_append($lock,$state);
        monitor_price_require(fseek($lock,$expected['parent_bytes'])===0
            && stream_get_contents($lock,strlen($line)+1)===$line && time()<$until,'inspect_original_marker');
        return $finish($lock,$state,$children,$until,$plans);
    };
    return [$check,$apply];
}

// Only called inside priceLockSettlement after durable consumption. Never retry on error.
function priceFinishOriginals(Closure $confirm,Closure $readback,Closure $recheck):Closure {
    return static function($parent,$state,$children,$until,$plans)use($confirm,$readback,$recheck){
        $valid=static fn()=>monitor_price_require(time()<$until && $recheck($until)===true && time()<$until,'settlement_deadline');
        $encode=static fn($s)=>json_encode($s,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
        $verify=static function($file,$offset,$raw){
            monitor_price_require(fstat($file)['size']===$offset+strlen($raw)&&fseek($file,$offset)===0
                && stream_get_contents($file,strlen($raw)+1)===$raw,'settlement_inspect_original');
        };
        $offset=fstat($parent)['size'];
        foreach([1255,949,64914] as $tv){
            $valid();
            [$file,$child,$prefix]=$children[$tv];
            $verify($file,0,$prefix);
            $p=$state['telegram_pending'][$tv];
            $op=$p['operation'];
            if($tv===1255){
                [$line,$next]=$plans[$tv];
                $raw=$prefix.$line;
                $parsed=monitor_hook_parse_journal($raw,$op);
                monitor_price_require($parsed['terminal']['state']==='abandoned_before_write'
                    && $parsed['_terminal_journal_sha256']===$next['telegram_abandoned'][$op]['journal_sha256'],'terminal_changed');
                $valid();
                price_editor_durable($file,json_decode($line,true,64,JSON_THROW_ON_ERROR));
                $verify($file,0,$raw);
                $state=$next;
            }else{
                $plan=$plans[$tv];
                monitor_price_require($plan['evidence']['operation']===$op && $plan['delivery_confirmed']===false
                    && $plan['evidence']['original_receipt_sha256']===hash('sha256',$prefix),'settlement_binding');
                $receipt=$confirm($p,$plan,$until);
                monitor_price_require($receipt['platform']==='telegram' && $receipt['body_photo_button_verified']===true
                    && $receipt['existing_message_reused']===true && $receipt['price_link_verified']===true
                    && $receipt['text_sha256']===$p['plan']['target'] && $receipt['post_url']===$p['plan']['url']
                    && (string)$receipt['message_id']===$p['plan']['mid'] && $receipt['publication_id']===$p['plan']['publication_id'],
                    'settlement_receipt_changed');
                $key=array_key_first($child['posts']);
                $child['posts'][$key]['state']='confirmed';
                $child['posts'][$key]['receipt']=$receipt;
                $child['complete']=true;
                $valid();
                price_editor_durable($file,$child);
                $verify($file,0,$prefix.$encode($child));
                monitor_price_require($readback($p)==='target','settlement_read_original');
                $state['telegram_confirmed'][$tv]=array_replace($p['mark'],['at'=>gmdate('c')]);
                unset($state['telegram_pending'][$tv]);
            }
            $valid();
            hook_append($parent,$state);
            $line=$encode($state);
            $verify($parent,$offset,$line);
            $offset+=strlen($line);
        }
        return $state;
    };
}

function priceRegistryFinish(PDO $db,Closure $consume,Closure $recheck):Closure {
    $registry=new ChannelPostRegistryService($db);
    return priceFinishOriginals(static function($p,$item,$until)use($db,$registry,$consume){
        $e=$item['evidence'];
        $plan=$e['plan'];
        $pub=$registry->publication($plan['publication_id']);
        $link=monitorEditorPriceLink($plan['text'],'telegram',$p['plan']['button']);
        monitor_price_require($link===$plan['price_link'] && monitorEditorPriceLinkVerified('telegram',
            $e['provider_response']['data']['result'],$plan['text'],$link)
            && $pub['bot_key']==='anyru_bot' && $pub['source_key']==='tg_anytour_msk'
            && $pub['channel_id']==='-1002262666616' && $pub['external_message_id']===$p['plan']['mid']
            && $pub['start_payload']===$plan['token'] && $pub['snapshot']['text']===$plan['text']
            && $pub['snapshot']['post_url']===$plan['post_url']
            && price_editor_photoSignature($pub['snapshot'])===$plan['photo_signature'],'settlement_context_changed');
        $current=priceConfirmOriginal($db,$pub,$e,$item['digest'],
            static fn(...$args)=>time()<$until && $consume(...$args)===true && time()<$until);
        $resolved=ChannelPostEntryService::resolve('telegram',$plan['token'],$registry);
        monitor_price_require($resolved['source_key']==='tg_anytour_msk' && $resolved['snapshot']['text']===$plan['text']
            && (int)$resolved['version_id']===(int)$current['version_id']
            && ChannelPostButtonTransport::buttonUrl($current)===$p['plan']['button'],'settlement_resolution_changed');
        return price_editor_safeResult($current,$plan)+['price_link_verified'=>true,'price_link_url'=>$link['url']];
    },static fn($p)=>hook_attempt_post_readback($registry,'telegram',$p['plan'],$p['mark']['record_id']),$recheck);
}

// Adapts the carrier's durable consume operation. No grant can originate here.
// The stable batch key excludes the timer tick. A partial batch is never reissued.
function priceBindOriginalGrant(array $expected,Closure $durable,Closure $recheck):array {
    $proofs=$expected['prior_telegram_children'];
    $tickets=[];
    $used=false;
    $deadline=0;
    $batch=static function(string $key,int $until)use(&$tickets,&$used,&$deadline,$durable,$recheck,$proofs){
        if($used||time()>=$until||!preg_match('/^[a-f0-9]{64}$/D',$key))return false;
        $used=true;
        $bound=[];
        foreach([949,64914] as $tv){
            $child=$proofs[$tv];
            $preview=$child['outcome']['preview'];
            $sha=$child['child_sha256'];
            if($child['child_confirmed']!==false||$preview['eligible']!==true||$preview['delivery_confirmed']!==false
                || !preg_match('/^[a-f0-9]{64}$/D',$sha)||!preg_match('/^[a-f0-9]{64}$/D',$preview['digest'])
                || isset($bound[$sha]))return false;
            $bound[$sha]=[$tv,$preview['digest']];
        }
        if($recheck($until)!==true||time()>=$until||$durable($key,$until)!==true||time()>=$until)return false;
        $deadline=$until;
        $tickets=$bound;
        return true;
    };
    $child=static function(string $op,string $sha,string $digest)use(&$tickets,&$deadline,$recheck){
        if(time()>=$deadline||!isset($tickets[$sha]))return false;
        [$tv,$bound]=$tickets[$sha];
        unset($tickets[$sha]);
        return preg_match('/^commercial-monitor-price-h'.$tv.'-[a-f0-9]{64}$/D',$op)===1
            && hash_equals($bound,$digest)&&$recheck($deadline)===true&&time()<$deadline;
    };
    return [$batch,$child];
}

function priceRecoverLockedOriginals(PDO $db,string $root,array $expected,Closure $permit,Closure $durable,Closure $recheck,Closure $read):array {
    [$batch,$child]=priceBindOriginalGrant($expected,$durable,$recheck);
    [$check,$finish]=priceSettlementMarker($expected,$permit,$recheck,priceRegistryFinish($db,$child,$recheck));
    return priceLockSettlement($root,$expected,$check,$batch,pricePrepareOriginals($expected,$read,$finish));
}
