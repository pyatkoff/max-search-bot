<?php
declare(strict_types=1);
// Pure transition. The caller must lock both original journals and verify current registry and public post.
// No provider, database or journal writes. A terminal receipt is never publication credit.
function monitor_price_expired_telegram(array $state,string $raw,array $proof,array $public,string $at):array {
    $tv=1255;
    $pending=$state['telegram_pending'][$tv]??null;
    $op=$pending['operation']??'';
    $plan=$pending['plan']??[];
    $mark=$pending['mark']??[];
    $w=$proof['outcome'];
    $when=monitor_price_time($at);
    $read=monitor_price_time($public['at']??null);
    monitor_price_require(!isset($state['pending'])&&!isset($state['feed_batch'])&&!isset($state['xml_pending'])
        && !isset($state['telegram_abandoned'][$op]) && ($state['holds'][$tv]['operation']??null)!==$op
        && ($state['telegram_confirmed'][$tv]['record_id']??null)!==($mark['record_id']??null)
        && ($pending['receipt_sha256']??null)==='3ff114e7cfb50a993b8321e77a5625490b51000885b8add6dedd0f193e1b9392'
        && $op==='commercial-monitor-price-h1255-'.$mark['record_id']
        && is_int($pending['until']) && $pending['until']<$read && $read<=$when && $when-$read<=120,
        'pending_changed');
    monitor_price_require(is_string($plan['old']??null) && is_string($plan['target']??null)
        && preg_match('/^[a-f0-9]{64}$/D',$plan['old'])===1 && preg_match('/^[a-f0-9]{64}$/D',$plan['target'])===1
        && ($plan['mid']??null)==='578' && is_string($plan['button']??null) && $plan['button']!=='','invalid_plan');
    $prefix=monitor_hook_no_write_prefix($raw,$op);
    $s=$prefix['state']['monitor_snapshot'];
    $v=monitor_price_observation($s,$tv,monitor_price_time($s['generatedAt']),false);
    monitor_price_require($prefix['sha256']===$proof['child_sha256'] && $prefix['lines']===1
        && $pending['manifest_hash']===$prefix['state']['manifest_hash']
        && $mark['price']===$v['price'] && $mark['observed_at']===$v['observed_at']
        && $w['price']===$mark['price'] && $w['observed']===$mark['observed_at'] && $w['pending_at']===$mark['at']
        && $w['states']===['empty'] && $w['post_count']===0 && $w['attempts']===null && $proof['child_confirmed']===false
        && monitor_price_time($v['offer']['expiresAt'])<$read && $w['no_write']['expired']===true
        && monitor_price_time($w['no_write']['expires'])===monitor_price_time($v['offer']['expiresAt'])
        && $w['no_write']['same_mark']===true && $w['no_write']['same_source']===true
        && ($state['completed'][$tv]['operation']??null)!==$op,'prefix_changed');
    $r=$w['registry'];
    monitor_price_require($r['identity']===true && $r['photo']===true && $r['button']===true
        && $r['old_version']===true && $r['old']===true && $r['target']===false && $r['record']===false && $r['registry_state']==='sent'
        && $public['tv']===$tv && $public['url']==='https://t.me/any_toour/578' && $public['url']===$plan['url']
        && $plan['url']===$w['post'] && $public['photos']===1 && $public['buttons']===1
        && $public['button_hash']===hash('sha256',$plan['button']) && $public['button_hash']===$w['button_hash']
        && $public['hash']===$plan['old'] && $public['hash']===$w['old'] && $plan['target']===$w['target']
        && $plan['old']!==$plan['target'],'old_post_changed');
    $digest=hash('sha256',json_encode([$pending,$proof,$public],JSON_THROW_ON_ERROR));
    $line=monitor_hook_terminal_line($raw,$op,$at,'expired_observation_after_no_write_failure',['readback_evidence_sha256'=>$digest]);
    $parsed=monitor_hook_parse_journal($raw.$line,$op);
    monitor_price_require(($parsed['terminal']['state']??null)==='abandoned_before_write' && ($parsed['complete']??false)===false,'invalid_terminal');
    $state['telegram_abandoned'][$op]=['original'=>$pending,'terminal'=>$parsed['terminal'],'journal_sha256'=>$parsed['_terminal_journal_sha256']];
    unset($state['telegram_pending'][$tv]);
    return [$line,$state];
}

/** Prepare evidence for confirmTelegramOriginalEdit. Caller still needs the locked original,
 * a fresh preview from the registry and one-use admission. No transport or storage here. */
function monitor_price_original_evidence(int $tv,array $state,string $raw,array $proof,array $public,string $at):array {
    $source=[
        949=>['438','aa8f613e14cf0fc463323a105d0ee9279236372defd9c7ae26620b705bdc833c'],
        64914=>['426','3ff114e7cfb50a993b8321e77a5625490b51000885b8add6dedd0f193e1b9392'],
    ];
    monitor_price_require(isset($source[$tv]),'original_tv_unknown');
    [$mid,$receipt]=$source[$tv];
    $p=$state['telegram_pending'][$tv]??[];
    $record=$p['mark']['record_id']??'';
    $op=$p['operation']??'';
    $plan=$p['plan']??[];
    $read=monitor_price_time($public['at']??null);
    $now=monitor_price_time($at);
    monitor_price_require(!isset($state['pending'])&&!isset($state['feed_batch'])&&!isset($state['xml_pending'])
        && ($state['holds'][$tv]['operation']??null)!==$op && ($state['completed'][$tv]['operation']??null)!==$op
        && !isset($state['telegram_abandoned'][$op]) && ($state['telegram_confirmed'][$tv]['record_id']??null)!==$record
        && preg_match('/^[a-f0-9]{64}$/D',$record)===1 && $op==='commercial-monitor-price-h'.$tv.'-'.$record
        && ($p['receipt_sha256']??null)===$receipt && is_int($p['until']??null) && $p['until']<$read
        && $read<=$now && $now-$read<=120 && ($proof['child_confirmed']??null)===false
        && hash('sha256',$raw)===($proof['child_sha256']??null)
        && hash('sha256',json_encode($p,JSON_THROW_ON_ERROR))===($proof['plan']['pending_sha256']??null)
        && ($proof['plan']['mode']??null)==='registry_preview' && ($proof['plan']['bytes']??null)===strlen($raw)
        && str_ends_with($raw,"\n") && substr_count($raw,"\n")===4,'original_binding_changed');
    $url='https://t.me/any_toour/'.$mid;
    monitor_price_require(($public['tv']??null)===$tv && ($public['url']??null)===$url
        && ($plan['mid']??null)===$mid && ($plan['url']??null)===$url && ($public['photos']??null)===1
        && ($public['buttons']??null)===1 && is_string($plan['button']??null) && $plan['button']!==''
        && ($public['button_hash']??null)===hash('sha256',$plan['button'])
        && ($public['hash']??null)===$plan['target'] && $plan['old']!==$plan['target'],'public_original_changed');
    $digest=$proof['outcome']['preview']['digest']??'';
    monitor_price_require(($proof['outcome']['preview']['eligible']??null)===true
        && ($proof['outcome']['preview']['delivery_confirmed']??null)===false
        && preg_match('/^[a-f0-9]{64}$/D',$digest)===1,'original_preview_missing');
    $steps=[null,'edit_started','provider_response_recorded','provider_response_recorded'];
    $prior=null;$key=null;
    foreach(explode("\n",substr($raw,0,-1)) as $i=>$line){
        $child=json_decode($line,true,64,JSON_THROW_ON_ERROR);
        monitor_price_require(($child['operation']??null)===$op && ($child['manifest_hash']??null)===$p['manifest_hash']
            && !array_key_exists('complete',$child) && !array_key_exists('terminal',$child)
            && is_array($child['posts']??null) && count($child['posts'])===($i===0?0:1),'original_history_changed');
        if($i===0)continue;
        $key??=array_key_first($child['posts']);
        $post=$child['posts'][$key]??[];
        monitor_price_require(($post['state']??null)===$steps[$i] && !array_key_exists('receipt',$post)
            && ($post['provider_write_attempts']??null)===1 && ($post['plan']['monitor_price']['record_id']??null)===$record
            && ($i===1 || $prior['plan']===$post['plan']) && ($i!==3 || $prior['provider_response']===$post['provider_response']),
            'original_attempt_changed');
        $prior=$post;
    }
    $editor=$post['plan'];
    $response=$post['provider_response'];
    $message=$response['data']['result']??[];
    monitor_price_require(($post['button_result']['state']??null)==='requires_attention'
        && ($post['button_result']['reason']??null)==='provider_read_failed'
        && $editor['platform']==='telegram' && $editor['publication_id']===$plan['publication_id']
        && $editor['old_version_id']===$plan['version_id'] && $editor['post_url']===$url && (string)$editor['message_id']===$mid
        && $response['http']===200 && $response['data']['ok']===true && ($message['chat']['username']??null)==='any_toour'
        && (string)$message['message_id']===$mid && $message['caption']===$editor['text']
        && hash('sha256',$editor['text'])===$plan['target'],'original_response_changed');
    return ['evidence'=>['operation'=>$op,'original_receipt_sha256'=>$proof['child_sha256'],
        'provider_response'=>$response,'plan'=>$editor],'digest'=>$digest,'delivery_confirmed'=>false];
}
