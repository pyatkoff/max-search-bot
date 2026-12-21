<?php
declare(strict_types=1);
// Only the three previously inspected originals. No authority or current prices in this proof.
// https://github.com/pyatkoff/poisk-turov-test/actions/runs/50538432599/job/155940512253
function priceOriginalBatchProof():array {
    return json_decode(<<<'ORIGINAL_PROOF'
{
  "parent_bytes": 20044721956,
  "receipt_sha256": "82a1c5d11b063e7d679c4871665112ba802968d74c249172a828d2e5536ec880",
  "journal_tail_sha256": "cc8960751821ba6e434cb09f70c6ede2c08109c6cbd36d4994e2a83bc83538d2",
  "settlement_binding": {
    "key": "4a9f9b505c806336021666bd05e2fb9daa5c00cc4df3608ca572d19d70bd1d1d",
    "pending_count": 105,
    "has_marker": false
  },
  "prior_telegram_children": {
    "949": {
      "child_sha256": "be7dc74b9101fba56d1c671d195f64437e6160a4b3f8e78af9c7efa723ced5f4",
      "child_confirmed": false,
      "outcome": {
        "registry": {
          "identity": true,
          "button": true,
          "photo": true,
          "old_version": false,
          "old": false,
          "target": true,
          "record": true,
          "registry_state": "requires_attention",
          "button_state": "requires_attention",
          "button_reason": "provider_read_failed"
        },
        "preview": {
          "eligible": true,
          "digest": "c6d65a9715a00e82fa1ba9a023e875817556e9a4c52eb934e268a8edc7926d7b",
          "delivery_confirmed": false
        },
        "editor": {
          "source": true,
          "window_closed": true,
          "photo": true,
          "old_version_bound": true,
          "no_other_intent": true,
          "price_link": true,
          "registry_scope": true,
          "photo_bound": true,
          "token_bound": true,
          "same_post": true
        }
      },
      "plan": {
        "mode": "registry_preview",
        "age": 84,
        "bytes": 29188,
        "pending_sha256": "6e21901d826ca03b831ec8e60403d5419eb3aa31dff728f2716da84a22f29357"
      }
    },
    "1255": {
      "child_sha256": "6d0130985130b939b0904743128028b541c2415cb03ec12b5377f4b4c75fb887",
      "child_confirmed": false,
      "outcome": {
        "registry": {
          "identity": true,
          "button": true,
          "photo": true,
          "old_version": true,
          "old": true,
          "target": false,
          "record": false,
          "registry_state": "sent"
        },
        "preview": {
          "eligible": false,
          "delivery_confirmed": false
        },
        "editor": {
          "source": true,
          "window_closed": true,
          "photo": true,
          "old_version_bound": true,
          "no_other_intent": true
        }
      },
      "plan": {
        "mode": "no_write_terminal_preview",
        "age": 83,
        "bytes": 3657,
        "pending_sha256": "7daf879a0b9861e06dec06cf6cd907fbd675a26cf49b0c61c368ad3d6d3cc55e"
      }
    },
    "64914": {
      "child_sha256": "42f833d2e9f88e9d829e7a9faaaffe8cac12e428fbd78417acf22f40f4ef8b44",
      "child_confirmed": false,
      "outcome": {
        "registry": {
          "identity": true,
          "button": true,
          "photo": true,
          "old_version": false,
          "old": false,
          "target": true,
          "record": true,
          "registry_state": "requires_attention",
          "button_state": "requires_attention",
          "button_reason": "provider_read_failed"
        },
        "preview": {
          "eligible": true,
          "digest": "3a7e192fe07c39e5743a77cfc730371137b2250ab81329c41c4b471c95f803f6",
          "delivery_confirmed": false
        },
        "editor": {
          "source": true,
          "window_closed": true,
          "photo": true,
          "old_version_bound": true,
          "no_other_intent": true,
          "price_link": true,
          "registry_scope": true,
          "photo_bound": true,
          "token_bound": true,
          "same_post": true
        }
      },
      "plan": {
        "mode": "registry_preview",
        "age": 83,
        "bytes": 30678,
        "pending_sha256": "3b4d5804784391e33ddca748091a3ba542ce68bbfc3af1014333d40c9bf342de"
      }
    }
  }
}
ORIGINAL_PROOF
    ,true,32,JSON_THROW_ON_ERROR);
}

// Only inside the existing native writer, with collector and preparer locks held.
// Grant lifetime is limited by the original permit, even if a later read extends it.
function priceOriginalWindow(string $raw,array $receipt,int $started,array $history,array $expected,Closure $window):array {
    $source=monitor_hook_standalone_receipt($raw,$receipt['receipt_sha256'],$started);
    monitor_price_require($source===$receipt && $source['receipt_sha256']!==$expected['receipt_sha256']
        && $history['pin']['bytes']===$expected['parent_bytes'] && $history['trailing_blank_lines']===0
        && is_array($history['attempted_runs']) && is_array($history['state'])
        && !array_key_exists('price_original_settlement',$history['state']),'original_window_binding');
    $gate=monitor_hook_nightly_gate($history['state'],time(),$source['collection_started_at'],
        $source['collector_run_id'],$history['attempted_runs'],$source);
    monitor_price_require($gate['due']===true && !$gate['blocked'],'original_window_replay');
    $cutoff=$source['deadline']-300;
    $until=null;
    $permit=static function(string $key)use($window,$expected,$cutoff,&$until){
        monitor_price_require($until===null && hash_equals($expected['settlement_binding']['key'],$key),'original_window_changed');
        $expiry=$window();
        monitor_price_require(is_int($expiry)&&time()<min($cutoff,$expiry),'original_window_closed');
        return $until=min($cutoff,$expiry);
    };
    $recheck=static function(int $end)use($window,&$until){
        if($end!==$until||time()>=$end)return false;
        $expiry=$window();
        return is_int($expiry)&&$expiry>=$end&&time()<$end;
    };
    return [$permit,$recheck,$gate['cycle']];
}

function pricePreviewOriginal(PDO $db,int $tv,array $pending,array $child,string $hash,array $publication):array {
    $record=$pending['mark']['record_id']??'';
    $op=$pending['operation']??'';
    $plan=$pending['plan']??[];
    $posts=$child['posts']??[];
    $post=is_array($posts)&&count($posts)===1?array_values($posts)[0]:null;
    $reject=['eligible'=>false,'delivery_confirmed'=>false];
    if(!$db->inTransaction() || !preg_match('/^[a-f0-9]{64}$/D',$hash)
        || !preg_match('/^[a-f0-9]{64}$/D',$record) || $op!=='commercial-monitor-price-h'.$tv.'-'.$record
        || ($child['operation']??null)!==$op || !preg_match('/^[a-f0-9]{64}$/D',$pending['manifest_hash']??'')
        || ($child['manifest_hash']??null)!==$pending['manifest_hash'] || ($child['complete']??false)!==false
        || ($publication['project_key']??null)!=='anytour'||($publication['platform']??null)!=='telegram'
        || ($publication['publication_id']??null)!==($plan['publication_id']??0)
        || ($publication['external_message_id']??null)!==($plan['mid']??'')
        || ($publication['snapshot']['post_url']??null)!==($plan['url']??'')
        || ($post['state']??null)!=='provider_response_recorded'||isset($post['receipt'])
        || ($post['provider_write_attempts']??null)!==1
        || ($post['button_result']['state']??null)!=='requires_attention'
        || ($post['button_result']['reason']??null)!=='provider_read_failed'
        || ($post['plan']['monitor_price']['record_id']??null)!==$record
        || hash('sha256',$post['plan']['text']??'')!==($plan['target']??null))
        return $reject;
    $service=new ChannelPostReconciliationService($db,static function(){throw new RuntimeException('provider_forbidden');});
    $result=$service->confirmTelegramOriginalEdit(
        ['platform'=>'telegram','project_key'=>'anytour','bot_key'=>$publication['bot_key']],
        $publication['publication_id'],$publication['version_id'],(int)$publication['channel']['config_version'],
        ['operation'=>$op,'original_receipt_sha256'=>$hash,'provider_response'=>$post['provider_response'],'plan'=>$post['plan']],
        '',false);
    if(($result['ok']??null)===false && ($result['state']??null)==='requires_attention'
        && ($result['provider_calls']??null)===0 && ($result['provider_writes']??null)===0 && $db->inTransaction()){
        $reason=$result['reason']??'';
        $receipt=$publication['receipt']??[];
        $reads=$receipt['http_results']??[];
        $last=is_array($reads)&&$reads?end($reads):[];
        $message=$post['provider_response']['data']['result']??[];
        $snapshot=$publication['snapshot']??[];
        $observed=ChannelPostIncomingAdapter::telegramSnapshot($message);
        $same=[];
        foreach(['text','attachments','markup','keyboard','post_url'] as $name){
            $same[$name]=is_array($observed)&&array_key_exists($name,$snapshot)
                &&($observed[$name]??null)===$snapshot[$name];
        }
        return $reject+[
            'reason'=>in_array($reason,['exact_original_edit_target_required','target_publication_changed','channel_configuration_changed',
                'original_edit_binding_changed','original_edit_confirmation_not_eligible','original_edit_observation_changed'],true)?$reason:'unavailable',
            'unclaimed'=>!isset($publication['claim_token'])&&!isset($publication['claimed_at']),
            'attempts_valid'=>($publication['attempt_count']??null)===1&&($publication['write_attempts']??null)===0,
            'no_button_write'=>($receipt['write_attempts']??null)===0,
            'expected_count'=>in_array($receipt['request_count']??null,[1,2],true),
            'last_get'=>in_array($last['operation']??null,['bot_identity','channel_rights'],true)?$last['operation']:'other',
            'transport_failure'=>($last['http']??null)===0&&($last['transport_error']??null)===1,
            'raw_equal'=>$message===($snapshot['raw_body']??null),
            'snapshot_equal'=>$same,
            'source_event'=>($snapshot['metadata']['source_event_id']??null)===$op.':telegram:'.$plan['mid'],
            'fingerprint'=>is_array($observed)&&ChannelPostIncomingAdapter::contentFingerprint($observed)===($publication['content_hash']??null)
        ];
    }
    if(($result['ok']??null)!==true || ($result['state']??null)!=='preview'
        || ($result['database_writes']??null)!==0 || ($result['provider_calls']??null)!==0
        || ($result['provider_writes']??null)!==0 || !$db->inTransaction())return $reject;
    return ['eligible'=>true,'digest'=>$result['confirmation_digest'],'delivery_confirmed'=>false];
}

function priceLockedProof(array $state,int $id,string $source,string $history,PDO $previewDb): array {
    $ids=[$id];$registry=new ChannelPostRegistryService($previewDb);
    $proofs=[];
    foreach($ids as $tv){
        $p=$state['telegram_pending'][$tv]??null;
        if($p===null){$proofs[$tv]='not_pending';continue;}
        if(($p['receipt_sha256']??null)!==$source){$proofs[$tv]='different_source';continue;}
        $op=$p['operation']??null;
        $record=$p['mark']['record_id']??null;
        monitor_price_require(is_string($record)&&preg_match('/^[a-f0-9]{64}$/D',$record)===1
            && $op==='commercial-monitor-price-h'.$tv.'-'.$record,'invalid_tg_operation');
        foreach([$p['manifest_hash']??null,$p['plan']['target']??null] as $hash){
            monitor_price_require(is_string($hash)&&preg_match('/^[a-f0-9]{64}$/D',$hash)===1,'invalid_tg_binding');
        }
        $r=['read_sha256'=>hash('sha256',$history)];
        $c=monitor_hook_parse_journal($history,$op);
        monitor_price_require(($c['operation']??null)===$op && ($c['manifest_hash']??null)===$p['manifest_hash'],'tg_child_changed');
        $posts=$c['posts']??[];
        $post=is_array($posts)&&count($posts)===1?array_values($posts)[0]:null;
        $receipt=$post['receipt']??[];
        $ok=($c['complete']??false)===true && ($post['state']??null)==='confirmed'
            && ($receipt['platform']??null)==='telegram'
            && ($receipt['body_photo_button_verified']??null)===true
            && ($receipt['existing_message_reused']??null)===true
            && ($receipt['text_sha256']??null)===$p['plan']['target'];
        monitor_price_require(($c['operation']??null)===$op && ($p['plan']['url']??null)!==null && $r['read_sha256']===([949=>"be7dc74b9101fba56d1c671d195f64437e6160a4b3f8e78af9c7efa723ced5f4",1255=>"6d0130985130b939b0904743128028b541c2415cb03ec12b5377f4b4c75fb887",64914=>"42f833d2e9f88e9d829e7a9faaaffe8cac12e428fbd78417acf22f40f4ef8b44"][$tv]??null),'tg_child_changed');
        $evidence=['pending_at'=>$p['mark']['at'],'price'=>$p['mark']['price'],'observed'=>$p['mark']['observed_at'],'post'=>$p['plan']['url'],
            'old'=>$p['plan']['old'],'target'=>$p['plan']['target'],'keys'=>array_keys($post??[]),'complete'=>($c['complete']??false)===true,
            'platform'=>$receipt['platform']??null,'text_match'=>($receipt['text_sha256']??null)===$p['plan']['target'],
            'photo_button'=>($receipt['body_photo_button_verified']??null)===true,'reused'=>($receipt['existing_message_reused']??null)===true];
        foreach(['state','provider_edit_returned','edit_request_start_ms','telegram_edit_ack','error_code','failure_code'] as $key){
            $v=$post[$key]??null;
            if(is_bool($v)||is_int($v)||(is_string($v)&&preg_match('/^[a-z0-9_]{1,90}$/D',$v)))$evidence[$key]=$v;
        }
        $response=$post['provider_response']??[];
        $message=$response['data']['result']??[];
        $plan=$post['plan']??[];
        $kb=$message['reply_markup']['inline_keyboard']??[];
        $evidence+=['post_count'=>count($c['posts']??[]),'attempts'=>$post['provider_write_attempts']??null,
            'http'=>$response['http']??null,'ok'=>($response['data']['ok']??null)===true,
            'identity'=>($message['chat']['username']??null)==='any_toour' && (string)($message['message_id']??'')===(string)$p['plan']['mid'],
            'caption'=>hash('sha256',$message['caption']??'')===$p['plan']['target'],
            'photo'=>count($message['photo']??[])>0,'button'=>count($kb)===1 && count($kb[0])===1 && ($kb[0][0]['url']??null)===$p['plan']['button']
                && ($kb[0][0]['text']??null)==='✈️ Узнать стоимость тура',
            'plan_bound'=>($plan['publication_id']??null)===$p['plan']['publication_id'] && ($plan['post_url']??null)===$p['plan']['url']
                && hash('sha256',$plan['text']??'')===$p['plan']['target'],
            'button_fields'=>array_keys($post['button_result']??[]),'edit_date'=>$message['edit_date']??null,
            'button_hash'=>hash('sha256',$p['plan']['button']),'record_keys'=>array_keys($c)];
        $states=[];
        foreach(explode("\n",rtrim($history,"\n")) as $line){
            $entry=json_decode($line,true,64,JSON_THROW_ON_ERROR);
            monitor_price_require(($entry['operation']??null)===$op && ($entry['manifest_hash']??null)===$p['manifest_hash'],'tg_child_changed');
            $items=$entry['posts']??[];
            if(!$items)$states[]='empty';
            foreach($items as $item)$states[]=$item['state']??'unknown';
        }
        $evidence['states']=$states;
        $pub=$registry->publication($p['plan']['publication_id']);
        $snap=$pub['snapshot']??[];
        $photo=$snap['attachments'][0]??[];
        $id=$photo['photo_id']??$photo['file_unique_id']??null;
        $digest=hash('sha256',$snap['text']??'');
        $evidence['registry']=[
            'identity'=>($pub['platform']??null)==='telegram' && ($pub['external_message_id']??null)===$p['plan']['mid'] && ($snap['post_url']??null)===$p['plan']['url'],
            'button'=>is_array($pub)&&ChannelPostButtonTransport::buttonUrl($pub)===$p['plan']['button'],
            'photo'=>count($snap['attachments']??[])===1&&($photo['type']??null)==='image'&&[$photo['provider']??null,$id]===$p['plan']['photo'],
            'old_version'=>(int)($pub['version_id']??0)===$p['plan']['version_id'],
            'old'=>$digest===$p['plan']['old'],'target'=>$digest===$p['plan']['target'],
            'record'=>($snap['metadata']['monitor_price_record_id']??null)===$record];
        foreach(['registry_state'=>$pub['state']??null,'button_state'=>$post['button_result']['state']??null,'button_reason'=>$post['button_result']['reason']??null] as $k=>$val){
            if(is_string($val)&&preg_match('/^[a-z0-9_]{1,120}$/D',$val))$evidence['registry'][$k]=$val;
        }
        if ($tv===1255) {
            monitor_price_require($states===['empty'] && !$posts,'history_changed');
            $prefix=monitor_hook_no_write_prefix($history,$op);
            $s=$prefix['state']['monitor_snapshot'];
            $v=monitor_price_observation($s,1255,monitor_price_time($s['generatedAt']),false);
            $expiry=monitor_price_time($v['offer']['expiresAt']);
            $evidence['no_write']=['lines'=>$prefix['lines'],'expires'=>gmdate('c',$expiry),'expired'=>time()>$expiry,
                'same_mark'=>$v['price']==$p['mark']['price'] && $v['observed_at']===$p['mark']['observed_at'] && $v['record_id']===$p['mark']['record_id'],
                'same_source'=>($p['receipt_sha256']??null)===$source];
            $evidence['preview']=['eligible'=>false,'delivery_confirmed'=>false];
        } else {
            monitor_price_require(in_array($tv,[949,64914],true) && $states===['empty','edit_started','provider_response_recorded','provider_response_recorded'],'history_changed');
            $evidence['preview']=pricePreviewOriginal($previewDb,$tv,$p,$c,$r['read_sha256'],$pub);
        }
        $evidence['editor']=[
            'source'=>$p['receipt_sha256']===$source,
            'window_closed'=>is_int($p['until']??null) && $p['until']<time(),
            'photo'=>price_editor_photoSignature($snap)===implode(':',$p['plan']['photo']),
            'old_version_bound'=>$tv===1255 ? $pub['version_id']===$p['plan']['version_id'] : ($plan['old_version_id']??null)===$p['plan']['version_id'],
            'no_other_intent'=>!isset($state['pending'])&&!isset($state['feed_batch'])&&!isset($state['xml_pending'])&&($state['holds'][$tv]['operation']??null)!==$op
        ];
        if($tv!==1255){
            $link=monitorEditorPriceLink($plan['text'],'telegram',$p['plan']['button']);
            $evidence['editor']+=['price_link'=>$link===($plan['price_link']??null) && monitorEditorPriceLinkVerified('telegram',$message,$plan['text'],$link),
                'registry_scope'=>$pub['bot_key']==='anyru_bot' && $pub['source_key']==='tg_anytour_msk'
                    && $pub['channel_id']==='-1002262666616' && $pub['external_message_id']===$p['plan']['mid']
                    && $pub['snapshot']['text']===$plan['text'] && $pub['snapshot']['post_url']===$plan['post_url']
                    && is_int($p['plan']['publication_id']),
                'photo_bound'=>price_editor_photoSignature($snap)===($plan['photo_signature']??null),
                'token_bound'=>is_string($plan['token']??null)&&hash_equals($pub['start_payload'],$plan['token']),
                'same_post'=>($plan['post_url']??null)===$snap['post_url'] && (string)$plan['message_id']===$p['plan']['mid']];
        }
        $proofs[$tv]=['child_sha256'=>$r['read_sha256'],'child_confirmed'=>$ok,'outcome'=>$evidence];
    }
    return $proofs[$tv];
}
function priceFreshReader(PDO $previewDb,array $expected,array $lockedState):Closure {
 return static function(int $tv,array $p,string $history,int $deadline)use($previewDb,$expected,$lockedState){
    $mid=([949=>'438',64914=>'426',1255=>'578'])[$tv]??null;
    $q=$p['plan'];
    monitor_price_require($mid!==null && $q['mid']===$mid && $q['url']==='https://t.me/any_toour/'.$mid
        && $p===$lockedState['telegram_pending'][$tv] && time()<$deadline && $previewDb->inTransaction()
        && hash('sha256',$history)===$expected['prior_telegram_children'][$tv]['child_sha256'],'fresh_binding');
    $proof=priceLockedProof($lockedState,$tv,$p['receipt_sha256'],$history,$previewDb);
    hook_load_telegram_reader();
    $at=gmdate('c');
    $html=PromotedHotelPriceWriter::publicBytes('https://t.me/s/any_toour/'.$mid);
    $caption=hook_attempt_telegram_caption($html,'any_toour',$mid,$q['button']);
    monitor_price_require(time()<$deadline && $previewDb->inTransaction(),'fresh_elapsed');
    return [$proof,['tv'=>$tv,'url'=>$q['url'],'photos'=>1,'buttons'=>1,'at'=>$at,
        'hash'=>hash('sha256',$caption),'button_hash'=>hash('sha256',$q['button'])]];
 };
}
/** Enter after the ordinary writer gate, before its first durable cycle row.
 * The same append consumes the receipt and records the recovery batch. */
function priceStartOriginalCycle(PDO $db,string $root,$parent,array $expected,array $history,
    array $cycle,Closure $permit,Closure $recheck,Closure $read):array {
    $state=$history['state'];
    $binding=$expected['settlement_binding'];
    monitor_price_require(is_resource($parent)&&$binding['has_marker']===false
        && count($state['telegram_pending'])===$binding['pending_count']
        && !array_key_exists('price_original_settlement',$state)
        && $cycle['state']==='started' && !isset($history['attempted_runs']['run:'.$cycle['collector_run_id']])
        && $cycle['native_receipt_sha256']!==$expected['receipt_sha256'],'original_cycle_changed');
    $audit=null;
    $durable=static function($key,$until)use($binding,$recheck,$cycle,$state,$expected,$parent,&$audit){
        monitor_price_require(hash_equals($binding['key'],$key)&&$audit===null
            && fstat($parent)['size']===$expected['parent_bytes'],'original_cycle_changed');
        $audit=['key'=>$key,'parent_tail'=>$expected['journal_tail_sha256'],'deadline'=>$until,
            'at'=>gmdate('c'),'receipt'=>$cycle['native_receipt_sha256']];
        $state['nightly_cycle']=$cycle;
        $state['price_original_settlement']=$audit;
        $line=json_encode($state,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\n";
        monitor_price_require($recheck($until)===true && time()<$until,'original_window_closed');
        hook_append($parent,$state);
        monitor_price_require(fseek($parent,$expected['parent_bytes'])===0
            && stream_get_contents($parent,strlen($line)+1)===$line,'inspect_original_marker');
        return true;
    };
    [$batch,$child]=priceBindOriginalGrant($expected,$durable,$recheck);
    $finish=priceRegistryFinish($db,$child,$recheck);
    $apply=static function($lock,$before,$children,$until,$plans)use(&$audit,$cycle,$finish,$parent,$state){
        monitor_price_require($lock===$parent && $before===$state && $audit!==null,'original_context_changed');
        $before['nightly_cycle']=$plans[1255][1]['nightly_cycle']=$cycle;
        $before['price_original_settlement']=$plans[1255][1]['price_original_settlement']=$audit;
        return $finish($lock,$before,$children,$until,$plans);
    };
    return priceLockSettlement($root,$expected,$permit,$batch,pricePrepareOriginals($expected,$read,$apply),$parent);
}

function priceRecoverNativeBatch($parent,string $root,array $history,string $raw,array $receipt,
    int $started,Closure $window,array $cycle):array {
    $expected=priceOriginalBatchProof();
    [$permit,$verify,$gate]=priceOriginalWindow($raw,$receipt,$started,$history,$expected,$window);
    monitor_price_require($gate['collector_run_id']===$cycle['collector_run_id']
        && $gate['native_receipt_sha256']===$cycle['native_receipt_sha256'],'original_cycle_changed');
    $service=getcwd().'/services/ChannelPostReconciliationService.php';
    monitor_price_require(hook_git(['hash-object','--',$service],'hook_runtime_changed')==='9ab5eb8af649a7dd1079071bd086f515f1ffb775','hook_runtime_changed');
    foreach(['services/ChannelPostAdminService.php','services/ChannelPostEntryService.php',
        'integrations/ChannelPostApiTransport.php','services/ChannelPostButtonTransport.php',
        'services/ChannelPostReconciliationService.php'] as $file)require_once getcwd().'/'.$file;
    $db=ConversationDb::connection();
    $reader=priceFreshReader($db,$expected,$history['state']);
    $read=static function(...$args)use($db,$reader){
        monitor_price_require(!$db->inTransaction() && $db->exec('SET TRANSACTION READ ONLY')!==false
            && $db->beginTransaction(),'original_preview_transaction');
        try{return $reader(...$args);}
        finally{monitor_price_require($db->inTransaction()&&$db->rollBack(),'original_preview_rollback');}
    };
    return priceStartOriginalCycle($db,$root,$parent,$expected,$history,$cycle,$permit,$verify,$read);
}
