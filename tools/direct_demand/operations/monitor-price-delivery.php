<?php
declare(strict_types=1);
require_once __DIR__.'/monitor-price-expiry.php';

// Called only under the existing native collector receipt and exclusive writer lock.
// MAX2 is a reader of the saved observations. There is deliberately no MAX sender here.
function delivery_reason(Throwable $error):string {
    return monitor_hook_fixed_child_error($error->getMessage())??'delivery_unavailable';
}

function delivery_newer(?array $last,array $price):bool {
    return $last===null || ($last['record_id']!==$price['record_id']
        && monitor_price_time($last['observed_at'])<monitor_price_time($price['observed_at']));
}

function delivery_mark(array $price):array {
    return array_intersect_key($price,array_flip(['record_id','observed_at','price']))+['at'=>gmdate('c')];
}

function delivery_xml_input(array $proofs,string $receipt,array $originals,int $at):array {
    $updates=[];$files=[];
    foreach($proofs as $proof)$updates[]=monitor_price_xml_calculation($proof,$receipt,$at);
    foreach($originals as $name=>$before){
        $after=monitor_price_render_feed($before,$updates,$name,$at);
        $files[]=['name'=>$name,'sha256'=>hash('sha256',$after),'bytes'=>strlen($after),
            'rows'=>substr_count($after,'<offer id="'),'expected_previous_sha256'=>hash('sha256',$before),
            'content_base64'=>base64_encode($after)];
    }
    return ['schema_version'=>3,'operation'=>monitor_hook_feed_operation($receipt.implode(',',array_column($proofs,'operation')),gmdate('Ymd',$at)),
        'files'=>$files,'generated_at'=>gmdate('Y-m-d\TH:i:s\Z',$at),'price_updates'=>$proofs];
}

function delivery_xml_verify(array $pending,int $deadline):array {
    $checked=[];
    hook_need(count($pending['files'])===3,'xml_manifest_missing');
    foreach($pending['files'] as $name=>$hash){
        hook_need(hash('sha256',hook_read(getcwd().'/feed/'.$name,4000000))===$hash,'xml_local_changed');
        hook_verify_public_feed('https://app.anytoour.ru/feed/'.$name,$hash,$deadline);
        $checked[$name]=gmdate('c');
    }
    return $checked;
}

function delivery_confirm_xml(array &$state,$lock,array &$out,int $deadline):void {
    $pending=$state['xml_pending'];
    $checked=hook_measure($out,'xml_readback',fn()=>delivery_xml_verify($pending,$deadline));
    foreach($pending['marks'] as $tv=>$mark){
        $state['xml_confirmed'][$tv]=array_replace($mark,['at'=>gmdate('c')]);
        $out['channel_delivery']['xml']['confirmed'][]=$tv;
    }
    $out['channel_delivery']['xml']['batches'][]=['operation'=>$pending['operation'],'files'=>$pending['files'],'at'=>gmdate('c'),
        'receipt_sha256'=>$pending['receipt_sha256'],'verified_at'=>$checked];
    unset($state['xml_pending']);
    hook_append($lock,$state);
}

/** A read-only HOTEL destination. This is deliberately separate from every post editor. */
function delivery_hotel_xml_scope():array {
    static $routes;
    return $routes??=json_decode(base64_decode(HOOK_HOTEL_XML_B64,true),true,32,JSON_THROW_ON_ERROR);
}

/** Consume only a matching native confirmation. Leave unresolved intent and all journal holds intact. */
function delivery_hotel_ready(array &$waiting,array $state,int $current,array $confirmedAfterLag):array {
    $ready=[];
    foreach([$current,...$confirmedAfterLag] as $tv){
        if(!isset($waiting[$tv]) || isset($state['telegram_pending'][$tv]) || delivery_held($state,$tv)
            || ($state['telegram_confirmed'][$tv]['record_id']??null)!==$waiting[$tv])continue;
        $ready[]=$tv;
        unset($waiting[$tv]);
    }
    return $ready;
}

function delivery_hotel_original(array $post,string $url,int $until):string {
    hook_need(time()+15<$until,'hook_route_deadline');
    $button=ChannelPostButtonTransport::buttonUrl($post);
    hook_need($button!=='' && hook_attempt_photo($post['snapshot'])!==null
        && preg_match('~\Ahttps://t\.me/(any_toour|anytour)/([1-9][0-9]{0,9})\z~D',$url,$m)===1
        && $m[2]===($post['external_message_id']??null),'hotel_xml_post_changed');
    hook_load_telegram_reader();
    $html=PromotedHotelPriceWriter::publicBytes('https://t.me/s/'.$m[1].'/'.$m[2]);
    hook_route_check('telegram','hotel_xml_original',$url,hook_route_telegram_url($html,$m[1],$m[2]));
    $label=ChannelPostButtonTransport::buttonLabel($post);
    $labels=$m[1]==='anytour'?['✈️ Узнать стоимость тура','✈️ Рассчитать на мои даты']:['✈️ Узнать стоимость тура'];
    hook_need(in_array($label,$labels,true),'hotel_xml_button_changed');
    $caption=hook_attempt_telegram_caption($html,$m[1],$m[2],$button,$label);
    hook_need($caption!=='' && $caption===($post['snapshot']['text']??null),'hotel_xml_original_changed');
    return $caption;
}

/** Never return a replacement row to Telegram, legacy holds, or a child journal. */
function delivery_hotel_xml_binding(array $row,array $feeds,array $price,int $until):array {
    $tv=$row['tourvisor_hotel_id'];
    $route=delivery_hotel_xml_scope()[$tv];
    hook_need($route['blocked']===false,'hotel_xml_map_missing');
    hook_need($price['tourvisor_hotel_id']===$tv && monitor_hook_telegram_redirect($tv)===null
        && hash('sha256',json_encode($row,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES))===$route['row_sha256'],
        'hotel_xml_source_changed');
    // These are the two accepted HOTEL maps, scoped to this check only.
    hook_need(hook_git(['hash-object','--','hotel-posts-telegram-main19.php','hotel-posts-main-channels.php'],
        'hotel_xml_map_missing')==="e1abef13712c71bed708877da9d70fa42ef060b1\nb32c1c3f64fc2154e727a51aaa545cb8862e086a",'hotel_xml_map_changed');
    $copy=$row;
    $copy['feed_binding']['destinations']['telegram']=$route['url'];
    $checked=hook_route_row($copy,$feeds,static fn()=>throw new RuntimeException('hotel_xml_scope_overlap'));
    $registry=new ChannelPostRegistryService(ConversationDb::connection());
    $source=hook_context($row,$registry,null,true)['telegram'];
    $target=$registry->publication($route['publication_id']);
    monitor_hook_check_transferred_telegram_target($target,$tv,
        [$route['source_url'],$route['url'],$route['publication_id'],$route['mid']]);
    hook_need(($source['snapshot']['post_url']??null)===$route['source_url']
        && (string)$source['publication_id']===(string)$route['source_publication_id']
        && (string)$source['channel_id']==='-1002262666616'
        && (string)($source['snapshot']['metadata']['hotel_catalog_id']??'')===(string)$tv
        && (string)($target['snapshot']['metadata']['hotel_catalog_id']??'')===(string)$tv
        && (string)$target['publication_id']===(string)$route['publication_id']
        && (string)$target['version_id']===(string)$route['version']
        && ctype_digit((string)$source['version_id']) && (int)$source['version_id']>=$route['source_version']
        && ($source['snapshot']['metadata']['monitor_price_record_id']??null)===$price['record_id'],
        'hotel_xml_registry_changed');
    $draft=monitor_hook_draft($row['templates']['telegram'],$price);
    hook_need(delivery_hotel_original($source,$route['source_url'],$until)===$draft,'hotel_xml_terms_changed');
    $caption=delivery_hotel_original($target,$route['url'],$until);
    // Promotional destinations can have no price. Never infer one from their caption.
    if(isset($target['snapshot']['metadata']['monitor_price_record_id'])
        || preg_match('/₽|💰|\bRUB\b|\bруб|\d\s*р\.|(?:цена|стоимость|от)\s*[:—-]?\s*\d|\d[\d\s]*\sза двоих|Цена найдена мониторингом/iu',$caption)!==0){
        hook_need($caption===$draft && ($target['snapshot']['metadata']['monitor_price_record_id']??null)===$price['record_id'],
            'hotel_xml_conflicting_price');
    }
    hook_need(time()<$until,'hook_route_deadline');
    return $checked['feed_binding'];
}

function delivery_xml(array $batch,array &$state,$lock,string $installed,array $receipt,Closure $permit,array &$out,int $until):void {
    $feeds=[];$originals=[];$proofs=[];$marks=[];
    hook_route_feeds($feeds,$until);
    foreach(array_keys($feeds['local']) as $file)$originals[$file]=hook_read(getcwd().'/feed/'.$file,4000000);
    foreach($batch as $tv=>[$row,$snapshot,$price]){
        if(!delivery_newer($state['xml_confirmed'][$tv]??null,$price))continue;
        try{
            if(isset(delivery_hotel_xml_scope()[$tv])){
                $confirmed=$state['telegram_confirmed'][$tv]??[];
                hook_need($tv===$row['tourvisor_hotel_id'] && $tv===$price['tourvisor_hotel_id']
                    && !isset($state['telegram_pending'][$tv]) && !delivery_held($state,$tv)
                    && ($confirmed['record_id']??null)===$price['record_id']
                    && ($confirmed['price']??null)===$price['price']
                    && ($confirmed['observed_at']??null)===$price['observed_at'],'hotel_xml_source_pending');
                $binding=hook_measure($out,'hotel_xml_readback',fn()=>delivery_hotel_xml_binding($row,$feeds,$price,$until));
            }else{
                $binding=hook_route_row($row,$feeds,static function(int $id){
                    return (new ChannelPostRegistryService(ConversationDb::connection()))->publication($id);
                })['feed_binding'];
            }
            $texts=[];
            foreach(['telegram','max'] as $channel)$texts[$channel]=monitor_hook_draft($row['templates'][$channel],$price);
            $proofs[]=['operation'=>monitor_price_operation($price),'receipt_sha256'=>$receipt['receipt_sha256'],
                'binding'=>$binding,'snapshot'=>$snapshot,'descriptions'=>$texts];
            $marks[$tv]=delivery_mark($price);
        }catch(Throwable $e){$out['channel_delivery']['xml']['held'][$tv]=delivery_reason($e);}
    }
    if(!$proofs)return;
    $input=delivery_xml_input($proofs,$receipt['receipt_sha256'],$originals,time());
    $raw=json_encode($input,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    $until=min($until,$permit());
    hook_need(hook_runtime()===$installed,'hook_native_runtime_changed');
    hook_need(time()<$until,'xml_permit_expired');
    foreach($proofs as $proof)monitor_price_xml_calculation($proof,$receipt['receipt_sha256'],time());
    $state['xml_pending']=['operation'=>$input['operation'],'receipt_sha256'=>$receipt['receipt_sha256'],
        'marks'=>$marks,'files'=>array_column($input['files'],'sha256','name')];
    hook_append($lock,$state);
    hook_measure($out,'feed_write',fn()=>hook_child(base64_decode(HOOK_WRITER_B64,true),[
        'EXPECTED_INSTALLED_SHA'=>$installed,'APPROVED_PRICE_XML_RECEIPT'=>$receipt['receipt_sha256'],
        'APPROVED_PRICE_XML_UNTIL'=>$until,'PUBLIC_STATIC_FEED_OPERATION'=>$input['operation'],
        'PUBLIC_STATIC_FEED_INPUT_SHA256'=>hash('sha256',$raw),'PUBLIC_STATIC_FEED_INPUT_B64'=>base64_encode($raw)]));
    delivery_confirm_xml($state,$lock,$out,$receipt['deadline']);
}

// A refusal is not an edit receipt. Persist the provider's cooldown under
// the parent lock, without settling or repeating the original intent.
function delivery_telegram_refusal(?array $child,array $pending,array &$state,$lock,array &$out):void {
    if(!isset($pending['manifest_hash']) || ($child['manifest_hash']??null)!==$pending['manifest_hash']
        || !is_array($child['posts']??null) || count($child['posts'])!==1)return;
    $reply=array_values($child['posts'])[0]['provider_response']??[];
    if(($reply['http']??null)!==429 && ($reply['data']['error_code']??null)!==429)return;
    $delay=$reply['data']['parameters']['retry_after']??null;
    $now=time();
    // Never round down a provider delay at a wall-clock second boundary.
    // If Telegram gave no delay, stop this run and allow at least one minute.
    $seconds=is_int($delay) && $delay>0?$delay:60;
    $until=$seconds>=PHP_INT_MAX-$now?PHP_INT_MAX:$now+$seconds+1;
    $state['telegram_retry_until']=max($state['telegram_retry_until']??0,$until);
    $out['channel_delivery']['telegram']['rate_limited']=true;
    if(is_int($delay) && $delay>0)$out['channel_delivery']['telegram']['retry_after']=$delay;
    hook_append($lock,$state);
    throw new RuntimeException('telegram_child_unresolved');
}

function delivery_telegram_blocked(array $state,array &$out,int $now):bool {
    if(!array_key_exists('telegram_retry_until',$state))return false;
    $until=$state['telegram_retry_until'];
    if(is_int($until) && $until>0 && $now>=$until)return false;
    $out['channel_delivery']['telegram']['rate_limited']=true;
    if(is_int($until) && $until>$now)$out['channel_delivery']['telegram']['retry_after']=$until-$now;
    return true;
}

/** Recognition only for an already durable pending intent. No write permission. */
function delivery_pending_operation_matches(int $tv,array $pending):bool {
    $record=$pending['mark']['record_id']??null;
    if(!is_string($record)||!preg_match('/\A[a-f0-9]{64}\z/D',$record))return false;
    if(!array_key_exists('telegram_reselection',$pending))return ($pending['operation']??null)==='commercial-monitor-price-h'.$tv.'-'.$record;
    $proof=$pending['telegram_reselection'];if(!is_array($proof)||($proof['hotel']??null)!==$tv||($proof['ready_receipt']??null)!==($pending['receipt_sha256']??null))return false;
    $price=['tourvisor_hotel_id'=>$tv,'record_id'=>$record,'observed_at'=>$pending['mark']['observed_at']??null,'offer'=>['expiresAt'=>$proof['expires_at']??null]];
    $op=monitor_price_reselection_identity($price,$proof);
    return $op!==null&&($pending['operation']??null)===$op&&($pending['plan']['url']??null)===($proof['url']??null)
        &&($pending['plan']['publication_id']??null)===($proof['publication']??null)&&($pending['plan']['version_id']??null)===($proof['version']??null)
        &&($pending['plan']['old']??null)===($proof['old_caption']??null)&&($pending['plan']['target']??null)===($proof['new_caption']??null);
}

/** Prepared and dispatch-started are separately durable under the parent lock.
 * Only a persisted prepared state proves that the editor could not have been invoked. */
function delivery_reselection_dispatch_start(int $tv,array &$state,$lock,int $until):void {
    $pending=$state['telegram_pending'][$tv]??null;
    hook_need(is_array($pending)&&isset($pending['telegram_reselection'])&&delivery_pending_operation_matches($tv,$pending)
        &&($pending['telegram_dispatch']??null)==='prepared'&&is_resource($lock)&&time()+15<$until,'telegram_reselection_dispatch_unavailable');
    $next=$state;$next['telegram_pending'][$tv]['telegram_dispatch']='started';
    hook_append($lock,$next);$state=$next;
}
function delivery_reselection_undispatched_plan(array $state,int $tv,string $url,array $evidence,int $now):?array {
    $pending=$state['telegram_pending'][$tv]??null;
    if(!is_array($pending)||!isset($pending['telegram_reselection'])||($pending['telegram_dispatch']??null)!=='prepared'
        ||!delivery_pending_operation_matches($tv,$pending)||($pending['plan']['url']??null)!==$url||$url===''
        ||!is_int($pending['until']??null)||$pending['until']>=$now||isset($state['pending'])||isset($state['feed_batch'])||isset($state['xml_pending'])
        ||isset($state['telegram_verify'][$tv])||isset($state['telegram_withdrawal'][$tv])
        ||($state['holds'][$tv]['operation']??null)===$pending['operation']||($state['completed'][$tv]['operation']??null)===$pending['operation']
        ||!price_ready_pass_sha($pending['manifest_hash']??null)||!price_ready_pass_sha($pending['receipt_sha256']??null))return null;
    $proof=$pending['telegram_reselection'];$prior=$state['telegram_confirmed'][$tv]??null;
    if(!is_array($prior)||($prior['record_id']??null)!==$proof['prior_record']
        ||($prior['operation']??('commercial-monitor-price-h'.$tv.'-'.$proof['prior_record']))!==$proof['prior_operation']
        ||monitor_hook_preflight_utc_time($prior['at']??null)!==$proof['prior_confirmed']
        ||$evidence!==['child_absent'=>true,'old_public_and_registry'=>true,'dispatch'=>'prepared'])return null;
    $digest=hash('sha256',json_encode(['telegram_reselection_undispatched_v1',$pending,$evidence],JSON_THROW_ON_ERROR));
    if(isset($state['telegram_reselection_undispatched'][$digest]))return null;
    $next=$state;$next['telegram_reselection_undispatched'][$digest]=['original'=>$pending,'evidence'=>$evidence,'at'=>gmdate('c',$now)];
    unset($next['telegram_pending'][$tv]);return $next;
}
function delivery_reselection_child_absent(string $op):bool {
    if(!preg_match('/\Acommercial-monitor-price-h[1-9][0-9]*-[a-f0-9]{64}-d[a-f0-9]{64}\z/D',$op))return false;
    $path='/var/www/anytoour/data/channel-post-operations/'.$op;clearstatcache(true,$path);
    return !file_exists($path)&&!is_link($path)&&hook_journal($op)===null;
}
function delivery_reselection_retire_undispatched(int $tv,string $url,$registry,array &$state,$lock,array &$out,int $until):bool {
    $evidence=['child_absent'=>true,'old_public_and_registry'=>true,'dispatch'=>'prepared'];
    if(!is_resource($lock)||time()+45>=$until||delivery_reselection_undispatched_plan($state,$tv,$url,$evidence,time())===null)return false;
    $pending=$state['telegram_pending'][$tv];$op=$pending['operation'];
    if(!delivery_reselection_child_absent($op))return false;
    if(hook_attempt_post_readback($registry,'telegram',$pending['plan'],$pending['mark']['record_id'],null,$until)!=='old')return false;
    if(time()>=$until||!delivery_reselection_child_absent($op))return false;
    $next=delivery_reselection_undispatched_plan($state,$tv,$url,$evidence,time());if($next===null)return false;
    hook_append($lock,$next);$state=$next;$out['telegram_verification']['retired_no_write'][]=$tv;return true;
}

function delivery_confirm_telegram(int $tv,$registry,array &$state,$lock,array &$out,bool $prior=false,
    ?array &$deferred=null,?string $retryPin=null,?string &$readStatus=null,bool $batchAllowed=false,
    ?int $verifyUntil=null,?array &$pages=null,bool $deferCheckpoint=false):void {
    hook_need(!$deferCheckpoint||($prior&&$verifyUntil!==null),'telegram_verification_checkpoint_context');
    $pending=$state['telegram_pending'][$tv];
    if(isset($pending['telegram_reselection'])){
        hook_need(($pending['telegram_dispatch']??null)==='started'&&delivery_pending_operation_matches($tv,$pending),'telegram_reselection_dispatch_unproven');
        $dir='/var/www/anytoour/data/channel-post-operations/'.$pending['operation'];
        // A crash after mkdir, before the first receipt, is ambiguous. Retain the operation; isolate this row.
        if(is_dir($dir)&&!is_link($dir)&&!file_exists($dir.'/receipt.jsonl')&&!is_link($dir.'/receipt.jsonl'))throw new RuntimeException('telegram_reselection_ambiguous_dispatch');
    }
    $child=hook_journal($pending['operation']);
    if(!$prior && $retryPin===null)delivery_telegram_refusal($child,$pending,$state,$lock,$out);
    hook_need(($child['complete']??false)===true && $child['manifest_hash']===$pending['manifest_hash']
        && count($child['posts'])===1,'telegram_child_unresolved');
    $typed=array_key_exists('telegram_reselection',$pending);
    if($typed)hook_need(delivery_pending_operation_matches($tv,$pending)&&monitor_price_reselection_pending_child($tv,$pending,$child),'telegram_reselection_receipt_changed');
    else hook_need(!isset($child['telegram_reselection']),'telegram_reselection_receipt_changed');
    $post=array_values($child['posts'])[0];
    hook_need($post['state']==='confirmed' && $post['receipt']['platform']==='telegram'
        && $post['receipt']['body_photo_button_verified']===true && $post['receipt']['existing_message_reused']===true
        && $post['receipt']['text_sha256']===$pending['plan']['target'],'telegram_receipt_changed');
    $r=$post['receipt'];
    $plan=$pending['plan'];
    $version=(!$prior || $verifyUntil!==null) && is_int($r['version_id']??null) && is_int($plan['version_id']??null)
        && $r['version_id']>$plan['version_id'] && ($r['previous_version_id']??null)===$plan['version_id']
        && ($r['publication_id']??null)===($plan['publication_id']??0)
        && ($r['message_id']??null)===($plan['mid']??'') && ($r['post_url']??null)===($plan['url']??'')
        && ($r['monitor_price']['record_id']??null)===$pending['mark']['record_id']
        ? $r['version_id'] : null;
    $pin=static fn()=>hash('sha256',json_encode([$pending,$child],JSON_THROW_ON_ERROR));
    if($retryPin!==null)hook_need($version!==null && hash_equals($retryPin,$pin()),'telegram_receipt_changed');
    // Batch only complete, version-bound receipts. Pending remains durable
    // until the public page AND current registry match the original child.
    $now=time();
    $batch=intdiv($now+329,30)*30;
    if($verifyUntil!==null){
        hook_need($prior && $version!==null && time()+45<$verifyUntil
            && ($r['monitor_price']['price']??null)===$pending['mark']['price']
            && ($r['monitor_price']['observed_at']??null)===$pending['mark']['observed_at'],
            'telegram_receipt_changed');
    }elseif(defined('PRICE_SEPARATE_VERIFY') && PRICE_SEPARATE_VERIFY && !$prior && $retryPin===null){
        hook_need($version!==null,'telegram_receipt_changed');
        $state['telegram_verify'][$tv]=['due'=>$batch,'pin'=>$pin(),'retry'=>$now+900];
        $out['channel_delivery']['telegram']['held'][$tv]='telegram_readback_pending';
        return;
    }
    if($batchAllowed && !$prior && $version!==null && $retryPin===null && $deferred!==null
        && $batch+45<($pending['until']??0)){
        $deferred[$tv]=[$batch,$pin(),$now+900];
        $out['channel_delivery']['telegram']['held'][$tv]='telegram_readback_pending';
        return;
    }
    $read=static fn()=>hook_attempt_post_readback($registry,'telegram',$plan,$pending['mark']['record_id'],$version);
    if($verifyUntil!==null){
        $read=static function()use($registry,$plan,$pending,$version,&$pages){
            return hook_attempt_post_readback($registry,'telegram',$plan,$pending['mark']['record_id'],$version,null,$pages);
        };
    }
    $readStatus=$status=hook_measure($out,'telegram_readback',$read);
    if($verifyUntil!==null)hook_need(time()<$verifyUntil,'telegram_verification_deadline');
    if(!$prior && $retryPin===null && $status!=='target'){
        $out['channel_delivery']['telegram']['first_read'][$tv]=$status;
        if($status==='stale_public' && $version!==null && $deferred!==null){
            $deferred[$tv]=[time()+60,$pin()];
        }
    }
    if($verifyUntil===null && $retryPin!==null)hook_need(time()<$pending['until'],'telegram_permit_expired');
    if($verifyUntil===null && $retryPin===null && $status==='old' && time()+45<($pending['until']??0)){
        sleep(3);
        $status=hook_measure($out,'telegram_readback',$read);
    }
    hook_need($status==='target','telegram_readback_changed');
    if(isset($state['telegram_withdrawal'][$tv]) || isset($pending['withdrawal_pin'])){
        $withdrawn=$state['telegram_withdrawal'][$tv]??null;
        hook_need(isset($withdrawn['confirmed']) && ($pending['withdrawal_pin']??null)===tg279Hash($withdrawn)
            && $plan['version_id']===$withdrawn['registered'] && $version!==null,'withdraw_restore_receipt');
        unset($state['telegram_withdrawal'][$tv]);
        $out['telegram_withdrawal']['restored'][]=$tv;
    }
    if($typed){$p=$registry->publication($plan['publication_id']);$b=$child['feed_binding'];
        hook_need(is_array($p)&&($p['version_id']??null)===$r['version_id']&&monitor_price_reselection_current_caption($p,['tourvisor_hotel_id'=>$tv,'posts'=>$b['posts'],'feed_binding'=>$b],$child),'telegram_reselection_current_caption_changed');}
    $state['telegram_confirmed'][$tv]=array_replace($pending['mark'],['at'=>gmdate('c')]);
    if($typed)$state['telegram_confirmed'][$tv]['operation']=$pending['operation'];
    if($prior){if(!$deferCheckpoint)$out['channel_delivery']['prior_telegram']['confirmed'][]=$tv;}
    else {
        $out['channel_delivery']['telegram']['confirmed'][]=$tv;
        $out['channel_delivery']['telegram']['verified_at'][$tv]=$state['telegram_confirmed'][$tv]['at'];
    }
    unset($state['telegram_pending'][$tv],$state['telegram_verify'][$tv]);
    // Only the read-only batch verifier can defer this already confirmed child.
    // The writer's pre-edit and post-edit durable checkpoints stay unchanged.
    if(!$deferCheckpoint)hook_append($lock,$state);
}

// A stale intent that never reached an editor write is not a successful post.
// The full child prefix, current old registry and public caption must agree.
function delivery_expired_empty_pending_plan(array $state,int $tv,string $url,string $raw,string $readback,int $now):?array {
    if($readback!=='old'||isset($state['pending'])||isset($state['feed_batch'])||isset($state['xml_pending'])||isset($state['telegram_verify'][$tv]))return null;
    $pending=$state['telegram_pending'][$tv]??null;
    $mark=$pending['mark']??[];$plan=$pending['plan']??[];$op=$pending['operation']??null;$record=$mark['record_id']??null;
    if(!is_array($pending)||!is_string($record)||preg_match('/^[a-f0-9]{64}$/D',$record)!==1
        ||$op!=='commercial-monitor-price-h'.$tv.'-'.$record||$url===''||($plan['url']??null)!==$url
        ||!is_int($pending['until']??null)||$pending['until']>=$now
        ||preg_match('/^[a-f0-9]{64}$/D',$pending['receipt_sha256']??'')!==1
        ||preg_match('/^[a-f0-9]{64}$/D',$pending['manifest_hash']??'')!==1
        ||isset($state['telegram_abandoned'][$op])
        ||($state['holds'][$tv]['operation']??null)===$op||($state['completed'][$tv]['operation']??null)===$op
        ||($state['telegram_confirmed'][$tv]['record_id']??null)===$record
        ||($plan['old']??null)===($plan['target']??null)
        ||preg_match('/^[a-f0-9]{64}$/D',$plan['old']??'')!==1||preg_match('/^[a-f0-9]{64}$/D',$plan['target']??'')!==1)return null;
    try{
        $child=monitor_hook_parse_journal($raw,$op);$line=null;
        if(isset($child['terminal'])){
            // Recover only our exact prior append after a crash before parent commit.
            if(($child['terminal']['reason']??null)!=='expired_observation_after_no_write_failure')return null;
            $end=strrpos(substr($raw,0,-1),"\n");if($end===false)return null;
            $prefix=monitor_hook_no_write_prefix(substr($raw,0,$end+1),$op);
        }else $prefix=monitor_hook_no_write_prefix($raw,$op);
        $s=$prefix['state']['monitor_snapshot'];$price=monitor_price_observation($s,$tv,monitor_price_time($s['generatedAt']),false);
        if($prefix['state']['manifest_hash']!==$pending['manifest_hash']
            ||($prefix['state']['feed_binding']['posts']['telegram']??null)!==$url
            ||isset($prefix['state']['feed_operation'])
            ||$price['record_id']!==$record||$price['price']!==($mark['price']??null)||$price['observed_at']!==($mark['observed_at']??null)
            ||monitor_price_time($price['offer']['expiresAt'])>=$now)return null;
        $digest=hash('sha256',json_encode(['expired_empty_telegram_v1',$pending,$prefix['sha256'],'old'],JSON_THROW_ON_ERROR));
        if(isset($child['terminal'])){
            if(($child['terminal']['readback_evidence_sha256']??null)!==$digest)return null;
        }else{
            $line=monitor_hook_terminal_line($raw,$op,gmdate('c',$now),'expired_observation_after_no_write_failure',['readback_evidence_sha256'=>$digest]);
            $child=monitor_hook_parse_journal($raw.$line,$op);
        }
        $next=$state;$next['telegram_abandoned'][$op]=['original'=>$pending,'terminal'=>$child['terminal'],'journal_sha256'=>$child['_terminal_journal_sha256']];
        unset($next['telegram_pending'][$tv]);
        return ['line'=>$line,'next'=>$next,'child_sha256'=>$child['_terminal_journal_sha256']];
    }catch(RuntimeException|TypeError|JsonException){return null;}
}

/** These two historic intents expired on 20 Dec and have missing originals.
 * Quarantine means UNKNOWN history retained, never no-write or confirmation.
 * The new price gets normal admission only with an exact current preimage,
 * no active/UNKNOWN registry versions, and a distinct live READY offer. */
function delivery_quarantine_legacy_pending_plan(array $state,int $tv,string $url,array $price,array $evidence,int $now):?array {
    $reviewed=[82212=>['version'=>35967,'until'=>1797734870,'url'=>'https://t.me/any_toour/887'],
        13853=>['version'=>34076,'until'=>1797788485,'url'=>'https://t.me/any_toour/1111']];
    $exact=$reviewed[$tv]??null;$pending=$state['telegram_pending'][$tv]??null;
    if($exact===null||!is_array($pending)||isset($state['pending'])||isset($state['feed_batch'])||isset($state['xml_pending'])
        ||isset($state['telegram_verify'][$tv])||$url!==$exact['url']||($pending['until']??null)!==$exact['until']
        ||$pending['until']>=($now-86400))return null;
    $plan=$pending['plan']??[];$mark=$pending['mark']??[];$op=$pending['operation']??null;$record=$mark['record_id']??null;
    if(!is_string($record)||preg_match('/^[a-f0-9]{64}$/D',$record)!==1||$op!=='commercial-monitor-price-h'.$tv.'-'.$record
        ||($plan['url']??null)!==$url||($plan['version_id']??null)!==$exact['version']
        ||preg_match('/^[a-f0-9]{64}$/D',$pending['receipt_sha256']??'')!==1||preg_match('/^[a-f0-9]{64}$/D',$pending['manifest_hash']??'')!==1
        ||($state['holds'][$tv]['operation']??null)===$op||($state['completed'][$tv]['operation']??null)===$op
        ||isset($state['telegram_abandoned'][$op])||isset($state['telegram_quarantine'][$op])
        ||($state['telegram_confirmed'][$tv]['record_id']??null)===$record
        ||($price['tourvisor_hotel_id']??null)!==$tv||preg_match('/^[a-f0-9]{64}$/D',$price['record_id']??'')!==1
        ||$price['record_id']===$record||($plan['old']??null)===($plan['target']??null)
        ||preg_match('/^[a-f0-9]{64}$/D',$plan['old']??'')!==1||preg_match('/^[a-f0-9]{64}$/D',$plan['target']??'')!==1)return null;
    if((!is_int($price['price']??null)&&!is_float($price['price']??null))||!is_finite($price['price'])||$price['price']<=0)return null;
    try{$observed=monitor_price_time($price['observed_at']);
        if($observed<=monitor_price_time($mark['observed_at'])||$observed>$now||$now-$observed>=36*3600
        ||monitor_price_time($price['offer']['expiresAt'])<=$now)return null;}catch(Throwable){return null;}
    if($evidence!==['child_missing'=>true,'active_or_unknown'=>0,'old_public_and_registry'=>true,'live_xml'=>true,'new_child_missing'=>true])return null;
    $replacement=array_intersect_key($price,array_flip(['tourvisor_hotel_id','record_id','observed_at','price']));
    $next=$state;$next['telegram_quarantine'][$op]=['original'=>$pending,'status'=>'historical_unknown_missing_child',
        'replacement_mark'=>$replacement,'evidence'=>$evidence,'at'=>gmdate('c',$now),
        'evidence_sha256'=>hash('sha256',json_encode(['historical_unknown_v1',$pending,$replacement,$evidence],JSON_THROW_ON_ERROR))];
    unset($next['telegram_pending'][$tv]);return $next;
}
function delivery_quarantine_legacy_pending(array $row,array $price,array &$state,$lock,array &$out,Closure $permit,string $installed,int $until):bool {
    $tv=$row['tourvisor_hotel_id'];if(!in_array($tv,[82212,13853],true)||!is_resource($lock)||time()+45>=$until
        ||!in_array($tv,$out['channel_delivery']['xml']['confirmed']??[],true))return false;
    $evidence=['child_missing'=>true,'active_or_unknown'=>0,'old_public_and_registry'=>true,'live_xml'=>true,'new_child_missing'=>true];
    $url=$row['posts']['telegram']??'';if(delivery_quarantine_legacy_pending_plan($state,$tv,$url,$price,$evidence,time())===null)return false;
    $p=$state['telegram_pending'][$tv];$op=$p['operation'];$new=monitor_price_operation($price);
    // The parent lock is already owned. A missing child is not an empty child;
    // any actual file or symlink precludes this strictly historical quarantine.
    $oldPath='/var/www/anytoour/data/channel-post-operations/'.$op.'/receipt.jsonl';
    if(is_link($oldPath)||hook_journal($op)!==null||hook_journal($new)!==null)return false;
    $db=ConversationDb::connection();$registry=new ChannelPostRegistryService($db);$plan=$p['plan'];
    $q=$db->prepare("SELECT COUNT(*) FROM post_versions WHERE publication_id=? AND (state IN ('claimed','write_started','unknown') OR claim_token IS NOT NULL OR claimed_at IS NOT NULL)");
    $q->execute([(int)$plan['publication_id']]);if((int)$q->fetchColumn()!==0)return false;
    $before=$registry->publication((int)$plan['publication_id']);if(!is_array($before)||($before['state']??null)!=='sent'||(int)($before['version_id']??0)!==$plan['version_id'])return false;
    if(hook_attempt_post_readback($registry,'telegram',$plan,$p['mark']['record_id'],null,$until)!=='old')return false;
    $until=min($until,$permit());if(time()+15>=$until||hook_runtime()!==$installed)return false;
    // Recheck claims and the exact preimage after the public read. No old edit is retried.
    $after=$registry->publication((int)$plan['publication_id']);$q->execute([(int)$plan['publication_id']]);
    if($after!==$before||(int)$q->fetchColumn()!==0||is_link($oldPath)||hook_journal($op)!==null||hook_journal($new)!==null)return false;
    $next=delivery_quarantine_legacy_pending_plan($state,$tv,$url,$price,$evidence,time());if($next===null)return false;
    $state=$next;hook_append($lock,$state);$out['channel_delivery']['telegram']['historic_unknown_quarantined'][]=$tv;return true;
}

// The verifier owns the exact parent lock; acquire the child lock separately.
// A missing child is never interpreted as an empty child. Never contact an editor.
function delivery_retire_expired_empty_pending(int $tv,string $url,ChannelPostRegistryService $registry,array &$state,$lock,array &$out,int $until):bool {
    $pending=$state['telegram_pending'][$tv]??null;$op=$pending['operation']??null;
    if(!is_resource($lock)||!is_array($pending)||isset($state['telegram_verify'][$tv])
        ||!is_int($pending['until']??null)||$pending['until']>=time()||time()+45>=$until
        ||!is_string($op)||preg_match('/\\Acommercial-monitor-price-h'.$tv.'-[a-f0-9]{64}\\z/D',$op)!==1)return false;
    $path='/var/www/anytoour/data/channel-post-operations/'.$op.'/receipt.jsonl';
    if(realpath($path)!==$path||is_link($path)||!is_file($path))return false;
    $child=fopen($path,'r+b');if(!is_resource($child))return false;
    try{
        if(!flock($child,LOCK_EX|LOCK_NB))return false;
        $a=fstat($child);$b=lstat($path);
        if($a['ino']!==$b['ino']||$a['dev']!==$b['dev']||$a['nlink']!==1||$a['size']<=0||$a['size']>10000000)return false;
        $raw=stream_get_contents($child,$a['size']+1);
        if(!is_string($raw)||strlen($raw)!==$a['size'])return false;
        // First prove the child without any network read. Only an eligible proof
        // gets a fresh exact old-registry/public-caption check before recording.
        if(delivery_expired_empty_pending_plan($state,$tv,$url,$raw,'old',time())!==null){
            $status=hook_attempt_post_readback($registry,'telegram',$pending['plan'],$pending['mark']['record_id'],null,$until);
            $plan=delivery_expired_empty_pending_plan($state,$tv,$url,$raw,$status,time());
        }else{
            $plan=delivery_refused_429_plan($state,$tv,$url,$raw,$a['mtime'],time(),
                static fn($token)=>delivery_refused_old_post($registry,$pending,$token,$until));
        }
        if($plan===null||time()>=$until)return false;
        clearstatcache(true,$path);$named=lstat($path);$opened=fstat($child);
        foreach(['dev','ino','size','mtime','ctime','nlink'] as $k)if($named[$k]!==$a[$k]||$opened[$k]!==$a[$k])return false;
        if(fseek($child,0)!==0||stream_get_contents($child,$a['size']+1)!==$raw)return false;
        if($plan['line']!==null)price_editor_durable($child,json_decode($plan['line'],true,64,JSON_THROW_ON_ERROR));
        hook_need(fseek($child,0)===0&&hash('sha256',stream_get_contents($child))===$plan['child_sha256'],'telegram_expired_terminal_changed');
        hook_append($lock,$plan['next']);$state=$plan['next'];
        $out['telegram_verification'][isset($plan['refused'])?'retired_refused_429':'retired_no_write'][]=$tv;
        return true;
    }finally{flock($child,LOCK_UN);fclose($child);}
}

// Read only already-recorded Telegram edits. The caller owns the exclusive
// checked journal and the same runtime pins as the publisher. No permit can
// be minted or consumed here. An expired edit window is never used for writes.
function delivery_verify_batch(array $roster,array &$state,$lock,array &$out,int $until,int $limit=250):void {
    hook_need(is_resource($lock) && $limit>=1 && $limit<=1043
        && is_array($state['telegram_pending']??[]) && is_array($state['telegram_verify']??[]),
        'hook_journal_verification_context');
    $until=min($until,time()+300);
    // Verification is a separate CLI process and never enables a publisher.
    $routes=class_exists(TelegramDeliveryRoutes::class,false)
        && method_exists(TelegramDeliveryRoutes::class,'adRoute') && isset($state['telegram_ads']['scope'])
        && $state['telegram_ads']['scope']===TelegramDeliveryRoutes::digest();
    if($routes)TelegramDeliveryRoutes::all();
    $urls=[];
    foreach($roster as $row){
        $tv=$row['tourvisor_hotel_id'];
        hook_need(is_int($tv) && $tv>0 && !array_key_exists($tv,$urls),'hook_journal_verification_roster');
        $urls[$tv]=$row['posts']['telegram']??null;
    }
    $due=[];
    foreach($state['telegram_pending']??[] as $tv=>$pending){
        if(!isset($urls[$tv]) || (in_array($tv,[630,1582,2591,66860,68661],true)
            && !delivery_historical_pending($state,$tv,$urls[$tv])))continue;
        // The pre-edit intent survives even when the editor or parent was
        // interrupted before scheduling verification. It never grants a retry.
        $at=monitor_price_time($pending['mark']['at']??null);
        $ticket=$state['telegram_verify'][$tv]??null;
        $next=$ticket['due']??($at+300);
        hook_need(is_int($next) && $next>=$at+300 && ($ticket===null || (is_array($ticket)
            && preg_match('/^[a-f0-9]{64}$/D',$ticket['pin']??'')===1)),'hook_journal_verification_ticket');
        // Keep the journal readable by the previous verifier (due >= mark+300).
        // Only a pinned first ticket has the original rounded batch timestamp.
        $retry=$ticket['retry']??null;
        if(is_int($retry) && isset($ticket['due'])){
            $issued=$retry-900;
            if($issued>=$at && $next===intdiv($issued+329,30)*30)$next-=240;
            // An early stale read stores its real retry below the legacy floor.
            elseif($next===$at+300 && $retry>=$at+120 && $retry<$next)$next=$retry;
        }
        if($next<=time())$due[$tv]=$next;
    }
    asort($due,SORT_NUMERIC);
    $pages=[];$checked=0;$dirty=false;$verifiedBatch=[];$batchStarted=null;
    // Persist verified readbacks in bounded groups. Retained pending intents are
    // safe on crash: the next verifier can only re-read the existing child,
    // never contact an editor. The original journal format and writer unchanged.
    $publishBatch=static function()use(&$verifiedBatch,&$batchStarted,&$dirty,&$out):void{
        foreach($verifiedBatch as $tv=>$proof){
            $out['telegram_verification']['verified'][$tv]=$proof;
            $out['channel_delivery']['prior_telegram']['confirmed'][]=$tv;
        }
        $verifiedBatch=[];$batchStarted=null;$dirty=false;
    };
    $flush=static function()use(&$verifiedBatch,&$dirty,&$state,$lock,$until,$publishBatch,&$out):void{
        if(!$verifiedBatch&&(!$dirty||time()>=$until))return;
        // Never report a verification until the corresponding full checkpoint
        // is durably appended. This is not a new edit or a renewed permit.
        hook_append($lock,$state);
        $out['telegram_verification']['journal_checkpoints']=($out['telegram_verification']['journal_checkpoints']??0)+1;
        $publishBatch();
    };
    foreach($due as $tv=>$at){
        if($checked>=$limit || time()+45>=$until)break;
        $checked++;
        $pending=$state['telegram_pending'][$tv];
        $ticket=$state['telegram_verify'][$tv]??null;
        $status=null;
        $ok=delivery_guard(function()use($tv,$urls,$pending,$ticket,&$state,$lock,&$out,$until,&$pages,&$status){
            $record=$pending['mark']['record_id']??'';
            hook_need(preg_match('/^[a-f0-9]{64}$/D',$record)===1
                && preg_match('/^[a-f0-9]{64}$/D',$pending['receipt_sha256']??'')===1
                && preg_match('/^[a-f0-9]{64}$/D',$pending['manifest_hash']??'')===1
                && delivery_pending_operation_matches($tv,$pending)
                && is_string($urls[$tv]) && $urls[$tv]!=='' && ($pending['plan']['url']??null)===$urls[$tv]
                && ($state['holds'][$tv]['operation']??null)!==$pending['operation'],'telegram_prior_binding_changed');
            $registry=new ChannelPostRegistryService(ConversationDb::connection());
            if(isset($pending['telegram_reselection'])){
                if(delivery_reselection_retire_undispatched($tv,$urls[$tv],$registry,$state,$lock,$out,$until))return;
            }elseif(delivery_retire_expired_empty_pending($tv,$urls[$tv],$registry,$state,$lock,$out,$until))return;
            delivery_confirm_telegram($tv,$registry,$state,$lock,$out,true,retryPin:$ticket['pin']??null,
                readStatus:$status,verifyUntil:$until,pages:$pages,deferCheckpoint:true);
        },$out,'prior_telegram',$tv);
        if($ok && (in_array($tv,$out['telegram_verification']['retired_no_write']??[],true)
            ||in_array($tv,$out['telegram_verification']['retired_refused_429']??[],true))){
            // Retirement already durably appended the entire state; do not
            // repeat it. It also covers any previous staged confirmations.
            $publishBatch();
        }elseif($ok){
            $batchStarted??=time();$dirty=true;
            $verifiedBatch[$tv]=[
                'receipt_sha256'=>$pending['receipt_sha256'],'record_id'=>$pending['mark']['record_id'],
                'at'=>$state['telegram_confirmed'][$tv]['at'],
                'ad_route'=>$routes
                    ? TelegramDeliveryRoutes::adRoute($tv,$pending['plan']['url']) : null];
        }elseif($ticket!==null && $status==='stale_public' && time()<$until){
            $retry=time()+60;
            $state['telegram_verify'][$tv]['retry']=$retry;
            $state['telegram_verify'][$tv]['due']=max(monitor_price_time($pending['mark']['at'])+300,$retry);
            $dirty=true;
        }
        if(count($verifiedBatch)>=8||($batchStarted!==null&&time()-$batchStarted>=10))$flush();
    }
    $flush();
    $out['telegram_verification']['checked']=$checked;
    $out['telegram_verification']['due_at_start']=count($due);
    $out['telegram_verification']['pending']=count($state['telegram_pending']??[]);
    $out['telegram_verification']['public_gets']=$pages['gets']??0;
}

// Keep the route's existing 15-second reserve through the durable intent.
// Validate at the actual wall time so the clock-skew allowance never grows.
function delivery_queue_observation(array $snapshot,int $tv,int $now):array {
    $candidate=monitor_price_observation($snapshot,$tv,$now);
    // The exported dateFrom is historical. Keep the same 15 s edit reserve
    // when the live feed rolls its earliest departure at Moscow midnight.
    $day=(new \DateTimeImmutable('@'.($now+15)))->setTimezone(new \DateTimeZone('Europe/Moscow'))->format('Y-m-d');
    hook_need($candidate['offer']['departureDate']>$day,'monitor_departure_invalid');
    foreach($snapshot['item']['offers'] as $offer){
        hook_need(monitor_price_time($offer['expiresAt'])>$now+15,'monitor_price_expiring');
    }
    return $candidate;
}

// Read due batches under the original lock. No editor,
// collection, permit renewal or sleep. A later pass still owns any unresolved intent.
function delivery_public_lag(array &$deferred,array &$state,$lock,array &$out,array $receipt,int $until):void {
    if(!$deferred)return;
    // A retry can have a later deadline than subsequent first reads.
    uasort($deferred,static fn($a,$b)=>$a[0]<=>$b[0]);
    while($deferred && time()+45<$until){
        $tv=array_key_first($deferred);
        [$due,$pin]=$deferred[$tv];
        $retry=$deferred[$tv][2]??null;
        if(time()<$due)return;
        unset($deferred[$tv]);
        $pending=$state['telegram_pending'][$tv]??null;
        $source=$receipt['receipt_sha256']??null;
        if(!is_array($pending) || !is_string($source) || ($pending['receipt_sha256']??null)!==$source
            || ($state['nightly_cycle']['native_receipt_sha256']??null)!==$source
            || ($state['nightly_cycle']['state']??null)!=='started'
            || ($out['channel_delivery']['telegram']['held'][$tv]??null)!==($retry===null?'telegram_readback_changed':'telegram_readback_pending')
            || time()+45>=($pending['until']??0))continue;
        $status=null;
        if(delivery_guard(function()use($tv,&$state,$lock,&$out,$pin,&$status){
            $registry=new ChannelPostRegistryService(ConversationDb::connection());
            delivery_confirm_telegram($tv,$registry,$state,$lock,$out,false,retryPin:$pin,readStatus:$status);
        },$out,'telegram',$tv)){
            unset($out['channel_delivery']['telegram']['held'][$tv]);
            $out['channel_delivery']['telegram']['confirmed_after_lag'][]=$tv;
        }elseif($retry!==null && $status==='stale_public'
            && time()<$retry && $retry+45<min($until,$pending['until'])
            && ($out['channel_delivery']['telegram']['held'][$tv]??null)==='telegram_readback_changed'){
            $deferred[$tv]=[$retry,$pin];
        }
    }
}

// A retained export may expire while earlier Telegram operations are checked.
// A new local export must describe the very same observation, including its time.
function delivery_queue_snapshot(array $snapshot,array $price,int $tv,?Closure $reload):array {
    try{
        $candidate=delivery_queue_observation($snapshot,$tv,time());
    }catch(RuntimeException $error){
        if($reload===null || !in_array($error->getMessage(),['monitor_price_expired','monitor_price_expiring'],true))throw $error;
        $snapshot=$reload($tv);
        $candidate=delivery_queue_observation($snapshot,$tv,time());
    }
    $identity=static function(array $value):array {
        unset($value['offer']['expiresAt'],$value['offer']['ageSecondsAtExport']);
        return $value;
    };
    hook_need($identity($candidate)===$identity($price),'monitor_price_expired');
    return [$snapshot,$candidate];
}

// Only the observation time may differ. Never advance the confirmation or
// report a delivery for a skipped edit. Refresh the actual caption after a day.
function delivery_same_telegram_offer(array $row,array $post,?array $confirmed,array $price,int $now,?array $journal,bool $clockRefresh=false):bool {
    if(!isset($confirmed['record_id'],$confirmed['price'],$confirmed['observed_at'])
        || $confirmed['price']!==$price['price']
        || ($post['snapshot']['metadata']['monitor_price_record_id']??null)!==$confirmed['record_id'])return false;
    if($clockRefresh && intdiv(monitor_price_time($price['observed_at']),60)>intdiv(monitor_price_time($confirmed['observed_at']),60))return false;
    $age=$now-monitor_price_time($confirmed['observed_at']);
    if($age<0 || $age>=86400 || ($journal['monitor_snapshot']['observationWindowHours']??null)!==36)return false;
    $previous=array_replace($price,['observed_at'=>$confirmed['observed_at']]);
    if($post['snapshot']['text']!==monitor_hook_draft($row['templates']['telegram'],$previous))return false;
    // hook_context already checked identity and caption. A manual correction
    // or an older receipt without a verified link still needs the normal path.
    foreach($journal['posts']??[] as $entry){
        $r=$entry['receipt']??[];
        if(($entry['state']??null)!=='confirmed' || ($r['platform']??null)!=='telegram')continue;
        return ($r['version_id']??null)===(int)$post['version_id']
            && ($r['price_link_verified']??false)===true
            && ($r['price_link_url']??null)===ChannelPostButtonTransport::buttonUrl($post)
            && ($r['monitor_price']['record_id']??null)===$confirmed['record_id']
            && ($r['monitor_price']['price']??null)===$confirmed['price']
            && ($r['monitor_price']['observed_at']??null)===$confirmed['observed_at'];
    }
    return false;
}

// One lock, one channel. Start conservatively each run. After each five
// validated child responses cut 50 ms, never reaching 20 edits in less
// than a minute. A missing/invalid stamp resets the run and charges the
// full baseline after the response. Drain even on the last edit.
function delivery_telegram_pacer(Closure $clock,Closure $wait):Closure {
    $due=0;$streak=0;
    return static function(bool $finished,?int $started=null)use(&$due,&$streak,$clock,$wait):void {
        if($finished){
            $now=$clock();
            $valid=$started!==null && $started>0 && $started<=$now;
            $streak=$valid?min(15,$streak+1):0;
            $interval=3200000000-50000000*intdiv($streak,5);
            $due=max($due,($valid?$started:$now)+$interval);
            return;
        }
        while($due && ($ns=$due-$clock())>0)$wait(intdiv($ns+999,1000));
        $due=0;
    };
}

function delivery_telegram(array $row,array $snapshot,array $price,array &$state,$lock,string $installed,
    array $receipt,Closure $permit,array &$out,int $until,?Closure $reload=null,?array &$deferred=null,?Closure $pace=null):void {
    $tv=$row['tourvisor_hotel_id'];
    $registry=new ChannelPostRegistryService(ConversationDb::connection());
    if(isset($state['telegram_pending'][$tv])){
        if(defined('PRICE_SEPARATE_VERIFY') && PRICE_SEPARATE_VERIFY){
            $out['channel_delivery']['telegram']['held'][$tv]='telegram_readback_pending';
            return;
        }
        // This read settles a previously started edit, never the queued offer.
        $pending=$state['telegram_pending'][$tv];
        $record=$pending['mark']['record_id']??null;
        $source=$pending['receipt_sha256']??null;
        $url=$row['posts']['telegram']??null;
        hook_need(is_string($source) && preg_match('/^[a-f0-9]{64}$/D',$source)===1
            && is_string($url) && $url!=='' && ($pending['plan']['url']??null)===$url
            && is_string($record) && preg_match('/^[a-f0-9]{64}$/D',$record)===1
            && delivery_pending_operation_matches($tv,$pending)
            && ($state['holds'][$tv]['operation']??null)!==$pending['operation'],
            'telegram_prior_binding_changed');
        delivery_confirm_telegram($tv,$registry,$state,$lock,$out,true);
        $out['channel_delivery']['telegram']['held'][$tv]='telegram_prior_only';
        return;
    }
    $op=monitor_price_operation($price);
    // The operation embeds the exact hotel and record ID, independent of the READY generation.
    hook_need(($state['telegram_quarantine'][$op]['status']??null)!=='telegram_refused_429','telegram_prior_unresolved');
    $prior=hook_journal($op);
    $last=$state['telegram_confirmed'][$tv]??null;
    $tie=!delivery_newer($last,$price);
    $historicalReselection=false;
    if($prior!==null){
        hook_need(($prior['complete']??false)===true,'telegram_prior_unresolved');
        // Only the explicitly admitted independent READY writer may select a new transition.
        $historicalReselection=defined('PRICE_PRIMARY_RESELECTION_ENABLED')&&PRICE_PRIMARY_RESELECTION_ENABLED===true
            &&is_array($last)&&($last['record_id']??null)!==$price['record_id']&&is_resource($lock)
            &&defined('PRICE_SEPARATE_VERIFY')&&PRICE_SEPARATE_VERIFY&&price_ready_reselection_current_decision($state,$receipt,$price,hash_file('sha256',__FILE__),time());
        if(!$historicalReselection){$out['channel_delivery']['telegram']['existing'][]=$tv;return;}
    }
    if($tie && (($receipt['kind']??null)!=='ready-generation-v2' || !is_resource($lock)
        || !defined('PRICE_SEPARATE_VERIFY') || !PRICE_SEPARATE_VERIFY || !price_ready_reselected($state,$receipt,$price,hash_file('sha256',__FILE__),time())))return;
    // Reject expired queued exports before the provider lookup. Keep the
    // final check after the permit because the read itself can take time.
    [$snapshot,$price]=delivery_queue_snapshot($snapshot,$price,$tv,$reload);
    hook_need(time()+15<$until,'hook_route_deadline');
    $journal=null;$observedPrior=null;$noPages=null;
    $restoring=array_key_exists($tv,$state['telegram_withdrawal']??[]);
    if($restoring){
        hook_need(is_resource($lock) && defined('PRICE_SEPARATE_VERIFY') && PRICE_SEPARATE_VERIFY
            && ($receipt['kind']??null)==='ready-generation-v2','withdraw_restore_scope');
        [$post,$revision]=TelegramWithdrawal::restore($row,$state,$receipt,$snapshot,$price,$registry,$until);
        $context=['telegram'=>$post];

    }elseif(in_array($tv,[2591,66860],true) && !isset($state['telegram_confirmed'][$tv])){
        // A saved Telegram response can prove the old caption even when the
        // subsequent button read failed. Never declare that old version sent.
        $binding=delivery_historical_binding($state,$tv);
        $proof=hook_original_proofs($row,true)['telegram'];
        $observed=$registry->publication((int)$proof['publication_id']);
        hook_need($binding!==null && $binding['feed_binding']===$row['feed_binding']
            && ($receipt['kind']??null)==='ready-generation-v2' && is_resource($lock)
            && defined('PRICE_SEPARATE_VERIFY') && PRICE_SEPARATE_VERIFY
            && price_ready_pass_matches($state,$receipt,hash_file('sha256',__FILE__))
            && !isset($state['telegram_verify'][$tv]) && !isset($state['telegram_ads']['pending'][$tv])
            && delivery_distinct_observation($binding,$binding['at'],$price)
            && is_array($observed) && (string)$proof['message_id']===$observed['external_message_id']
            && monitor_price_observed_prior($tv,$observed,$price),'telegram_prior_binding_changed');
        $observedPrior=$price;
        $context=['telegram'=>$observed];
    }else $context=hook_context($row,$registry,null,true,$journal);
    $p=$context['telegram'];
    if($tie)hook_need(is_array($journal) && ($p['snapshot']['metadata']['monitor_price_record_id']??null)===$last['record_id']
        && delivery_completed_current_telegram($row,['tourvisor_hotel_id'=>$tv]+$last,$journal),'telegram_prior_binding_changed');
    if($tie && $last['price']===$price['price']
        && $p['snapshot']['text']===monitor_hook_draft($row['templates']['telegram'],array_replace($price,['observed_at'=>$last['observed_at']]))){
        $out['channel_delivery']['telegram']['unchanged_terms'][]=$tv;
        return;
    }
    if(delivery_same_telegram_offer($row,$p,$state['telegram_confirmed'][$tv]??null,$price,time(),$journal,($receipt['kind']??null)==='ready-generation-v2')){
        $out['channel_delivery']['telegram']['unchanged_terms'][]=$tv;
        return;
    }
    if($pace!==null)$pace(false);
    hook_need(time()+15<$until,'hook_route_deadline');
    // Check route and caption on the same fresh public copy immediately before the permit.
    $r=array_intersect_key($row,array_flip(['key','hotel_id','tourvisor_hotel_id','logical_id','original_publication_operation','cover_sha256']));$r['channel_texts']=[];
    if(array_key_exists('legacy_proof',$row)){$r['legacy_proof']=$row['legacy_proof'];$r['posts']=$row['posts'];}
    if(array_key_exists('caption_proof',$row)){$r['caption_proof']=$row['caption_proof'];$r['posts']=$row['posts'];}
    foreach($context as $channel=>$p){$text=monitor_hook_draft($row['templates'][$channel],$price);$old=$p['snapshot']['text'];
        $r['channel_texts'][$channel]=['old_text'=>$old,'old_text_sha256'=>hash('sha256',$old),'new_text'=>$text,'new_text_sha256'=>hash('sha256',$text)];
        if(!array_key_exists('legacy_proof',$row)&&!array_key_exists('caption_proof',$row))$r['channel_texts'][$channel]['original_text_sha256']=$row['original_text_sha256'];
        $r['channel_texts'][$channel]['expected_version_id']=(int)$p['version_id'];$r['channel_texts'][$channel]['expected_post_url']=$row['posts'][$channel];}
    $input=['operation'=>$op,'price_basis'=>'scheduled_monitor_result','monitor_snapshot'=>$snapshot,'button_text'=>'✈️ Узнать стоимость тура','feed_binding'=>$row['feed_binding'],'rows'=>[$r]];
    $transition=null;
    if($historicalReselection){
        hook_need(isset($journal)&&is_array($journal)&&is_array($prior),'telegram_reselection_receipts');
        $transition=price_ready_reselection_transition($state,$receipt,$price,$row,$p,$journal,$prior,$text,hash_file('sha256',__FILE__),time());
        hook_need(is_array($transition),'telegram_reselection_proof');
        $op=$transition['operation'];hook_need(hook_journal($op)===null&&!file_exists('/var/www/anytoour/data/channel-post-operations/'.$op)&&!is_link('/var/www/anytoour/data/channel-post-operations/'.$op),'telegram_reselection_unresolved');
        $input['operation']=$op;$input['telegram_reselection']=$transition['proof'];
    }
    $raw=json_encode($input,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    $plan=['publication_id'=>(int)$p['publication_id'],'version_id'=>(int)$p['version_id'],
        'mid'=>$p['external_message_id'],'url'=>$row['posts']['telegram'],'old'=>hash('sha256',$old),
        'target'=>hash('sha256',$text),'photo'=>hook_attempt_photo($p['snapshot']),'button'=>ChannelPostButtonTransport::buttonUrl($p)];
    hook_need($plan['photo']!==null && $plan['button']!=='','telegram_original_changed');
    if($observedPrior!==null)hook_need(($binding['telegram']??null)===array_intersect_key($plan,
        array_flip(['publication_id','version_id','photo','button'])),'telegram_prior_binding_changed');
    // One bounded recovery for a transient public GET in this pass. No intent
    // exists yet. The second probe repeats all identity and caption checks.
    try{
        $readback=hook_attempt_post_readback($registry,'telegram',$plan,$price['record_id'],null,$until,$noPages,$observedPrior);
    }catch(RuntimeException $failure){
        if($failure->getMessage()!=='public_http_read_failed'
            || isset($out['channel_delivery']['telegram']['read_pause'])
            || time()+95>=$until)throw $failure;
        $out['channel_delivery']['telegram']['read_pause']=true;
        if(sleep(61)!==0 || time()+30>=$until)throw $failure;
        $readback=hook_attempt_post_readback($registry,'telegram',$plan,$price['record_id'],null,$until,$noPages,$observedPrior);
        $out['channel_delivery']['telegram']['read_recovered']=$tv;
    }
    hook_need($readback==='old','telegram_original_changed');
    $until=min($until,$permit());
    hook_need(hook_runtime()===$installed,'hook_native_runtime_changed');
    $now=time();
    hook_need($now+15<$until,'telegram_permit_expired');
    delivery_queue_observation($snapshot,$tv,$now);
    if($tie || $historicalReselection || $observedPrior!==null){
        if($tie)hook_need(price_ready_reselected($state,$receipt,$price,hash_file('sha256',__FILE__),time()),'telegram_prior_binding_changed');
        delivery_recheck_selected_live($row,$state,$receipt,$snapshot,$price,$until);
        hook_need($old!==$text && hook_runtime()===$installed && time()+15<min($until,$permit()),'telegram_permit_expired');
    }
    if($historicalReselection){
        $verifiedPrior=hook_journal($transition['proof']['prior_operation']);$verifiedTarget=hook_journal(monitor_price_operation($price));$verifiedPublication=$registry->publication($plan['publication_id']);
        hook_need(is_array($verifiedPrior)&&is_array($verifiedTarget)&&is_array($verifiedPublication)&&price_ready_reselection_transition($state,$receipt,$price,$row,$verifiedPublication,$verifiedPrior,$verifiedTarget,$text,hash_file('sha256',__FILE__),time())===$transition&&hook_journal($op)===null&&!file_exists('/var/www/anytoour/data/channel-post-operations/'.$op)&&!is_link('/var/www/anytoour/data/channel-post-operations/'.$op),'telegram_reselection_proof_changed');
    }
    $hash=hash('sha256',$raw);
    if($restoring)$withdrawalPin=TelegramWithdrawal::beforeRestore($tv,$state,$receipt,$snapshot,$price,$revision,$row,$until);
    $state['telegram_pending'][$tv]=['operation'=>$op,'manifest_hash'=>$hash,'receipt_sha256'=>$receipt['receipt_sha256'],
        'plan'=>$plan,'mark'=>delivery_mark($price),'until'=>$until];
    if($restoring)$state['telegram_pending'][$tv]['withdrawal_pin']=$withdrawalPin;
    if($historicalReselection){$state['telegram_pending'][$tv]['telegram_reselection']=$transition['proof'];$state['telegram_pending'][$tv]['telegram_dispatch']='prepared';}
    hook_append($lock,$state);
    $constants=[
        'EXPECTED_INSTALLED_SHA'=>$installed,'APPROVED_UPDATE_OPERATION'=>$op,'APPROVED_UPDATE_TOURVISOR_ID'=>$tv,
        'APPROVED_UPDATE_HOTEL_ID'=>$row['hotel_id'],'APPROVED_UPDATE_KEY_B64'=>base64_encode($row['key']),
        'APPROVED_UPDATE_LOGICAL_B64'=>base64_encode($row['logical_id']),'APPROVED_MANIFEST_SHA256'=>$hash,
        'APPROVED_PRICE_TELEGRAM_MANIFEST'=>$hash,'MANIFEST_BASE64'=>base64_encode($raw),
        'APPROVED_PRICE_PREFLIGHT_RETRY_UNTIL'=>$until];
    if($observedPrior!==null)$constants['APPROVED_TG_OBSERVED_PRIOR']=$hash;
    // Only the just-verified blank version may replace a retained initial caption.
    if($restoring && (isset($row['legacy_proof'])||isset($row['caption_proof'])))
        $constants['APPROVED_TG_RETAINED_RESTORE']=tg279Hash([$hash,$tv,$p['publication_id'],$p['version_id'],$p['snapshot']]);
    if($pace!==null)$constants['APPROVED_PRICE_PARENT_PACING']=$hash;
    delivery_edit_once($tv,$registry,$state,$lock,$out,$until,static function()use($constants,$pace){
        // Only a successful child can supply timing credit. Failures (including
        // HTTP 429), missing or stale timestamps always retain the full pause.
        $before=hrtime(true);
        $started=null;
        try{
            $result=hook_child(base64_decode(HOOK_EDITOR_B64,true),$constants);
            $stamp=$result['telegram_edit_start_ns']??null;
            unset($result['telegram_edit_start_ns']);
            if(is_int($stamp) && $stamp>=$before)$started=$stamp;
            return $result;
        }finally{if($pace!==null)$pace(true,$started);}
    },$deferred);
}

/** A child may exit after durably recording success but before returning its result.
 * Read exactly once under the original lock. Never re-enter the editor on failure. */
function delivery_edit_once(int $tv,$registry,array &$state,$lock,array &$out,int $until,Closure $edit,?array &$deferred=null):void {
    $lost=false;
    if(isset($state['telegram_pending'][$tv]['telegram_reselection']))delivery_reselection_dispatch_start($tv,$state,$lock,$until);
    try{
        hook_measure($out,'post_edit',$edit);
    }catch(RuntimeException $error){
        // Only these errors occur after proc_close. All other failures propagate.
        if(!in_array($error->getMessage(),['hook_child_failed_read_original_journal','hook_child_output_invalid'],true))throw $error;
        if(time()+15 >= $until){
            // The final edit can consume the readback budget. Inspect only
            // its local receipt for a rate limit; do not make a public call.
            $pending=$state['telegram_pending'][$tv];
            delivery_telegram_refusal(hook_journal($pending['operation']),$pending,$state,$lock,$out);
            throw $error;
        }
        $lost=true;
    }
    delivery_confirm_telegram($tv,$registry,$state,$lock,$out,false,$deferred,batchAllowed:!$lost);
    if($lost && !isset($state['telegram_pending'][$tv]))$out['channel_delivery']['telegram']['recovered_after_exit'][]=$tv;
}

function delivery_guard(callable $work,array &$out,string $channel,int $tv):bool {
    try{$work();return true;}
    catch(Throwable $error){
        $raw=$error->getMessage();
        // A revocation or changed READY authority applies to the whole writer.
        // Never translate it into a local address failure and continue.
        if(in_array($raw,['ready_pass_authority','ready_pass_policy_invalid','ready_pass_policy_expired',
                'hook_ready_scope_changed','hook_ready_receipt_changed','hook_ready_public_renderer_required'],true))throw $error;
        $code=delivery_reason($error);
        if(str_starts_with($code,'hook_journal') || str_starts_with($code,'hook_native_')
            || $code==='hook_feed55_scope_changed_stop')throw $error;
        $out['channel_delivery'][$channel]['held'][$tv]=$code;
        return false;
    }
}

function delivery_held(array $state,int $tv):bool {
    return isset($state['holds'][$tv]) || ($tv===630 && isset($state['tv630_hold']))
        || ($tv===1582 && isset($state['tv1582_hold']));
}

/** Classify the original operation only. No replay, hold removal or publication grant. */
function delivery_original_max_attempt(int $tv,array $hold,array $child,array $binding):array {
    $artifact=$hold['readback']??[];
    monitor_price_require(monitor_hook_hold_reason($tv,$hold,$child)==='unconfirmed_provider_attempt_unchanged'
        && ($binding['tourvisor_hotel_id']??null)===$tv && ($child['feed_binding']??null)===$binding
        && ($artifact['binding']??null)===$binding && ($artifact['manifest_hash']??null)===$child['manifest_hash']
        && count($child['posts'])===1 && empty($child['complete']) && !isset($child['feed_operation']),
        'legacy_binding_unverified');
    $at=monitor_price_time($hold['created_at']);
    // Historical selection is evaluated at the original hold. Never return the old price.
    $channels=monitor_price_channel_status($child,$binding+['operation'=>$child['operation'],
        'manifest_hash'=>$child['manifest_hash']],$artifact['posts'],$at);
    $max=array_values($child['posts'])[0];
    monitor_price_require($channels===['max'=>'held','telegram'=>'not_attempted']
        && $max['state']==='text_edit_returned' && ($max['provider_edit_returned']??null)===true
        && !isset($max['max_edit_failure'])
        && $max['edit_request_start_ms']<($at+1)*1000,'legacy_max_outcome_uncertain');
    return [$at,$max];
}

function monitor_hook_max_only_refusal(int $tv,array $hold,array $child,array $binding):int {
    [$at,$max]=delivery_original_max_attempt($tv,$hold,$child,$binding);
    monitor_price_require(($max['max_edit_ack']??null)==='rejected','legacy_max_outcome_uncertain');
    return $at;
}

/** No ACK is never a refusal. Only the original recovery path can record a second
 * unchanged read of both posts and all three feeds. The MAX operation stays held.
 * Require a new collection and a distinct observation after that last read. */
function delivery_rechecked_max_scope(int $tv,array $hold,array $child,array $binding):int {
    [$at,$max]=delivery_original_max_attempt($tv,$hold,$child,$binding);
    $last=monitor_hook_preflight_utc_time($hold['rechecked_at']??null);
    $cycles=$hold['recheck_cycles']??null;
    monitor_price_require(!array_key_exists('max_edit_ack',$max)
        && !array_key_exists('max_edit_failure',$max) && !array_key_exists('feed_operation',$child)
        && !array_key_exists('receipt',$max) && ($hold['recheck_after_cycles']??null)===2
        && is_array($cycles) && count($cycles)===2 && $last!==null && $last>$at,
        'legacy_readback_unverified');
    foreach($cycles as $id=>$checked){
        monitor_price_require($checked===true && preg_match('/\A(?:[1-9][0-9]{0,19}|native-top500:[a-f0-9]{64})\z/D',(string)$id)===1,
            'legacy_cycle_unverified');
    }
    return $last;
}

/** A registered XML redirect never becomes the Telegram edit target. */
function delivery_original_binding(array $row,array $child,?Closure $route):array {
    $base=$row['feed_binding'];
    $original=$child['feed_binding']??null;
    if($original===$base)return $base;
    $tv=$row['tourvisor_hotel_id'];
    monitor_price_require($route!==null && monitor_hook_transferred_telegram_target($tv)!==null
        && monitor_hook_apply_telegram_redirect($row)['feed_binding']===$original,'legacy_binding_unverified');
    $current=$route($row);
    monitor_price_require($current['posts']===$row['posts'] && $current['feed_binding']===$original,
        'legacy_binding_unverified');
    return $original;
}

/** Resolve scope under the existing exclusive lock. The old operation stays held forever.
 * Neither a missing receipt nor the absence of a Telegram intent alone is enough. */
function delivery_legacy_scope(array $state,array $row,array $receipt,?Closure $route=null,?string &$gate=null):?int {
    $tv=$row['tourvisor_hotel_id'];
    $h=$state['holds'][$tv]??null;
    $gate='legacy_hold_not_eligible';
    if(in_array($tv,[630,1582,2591,66860,68661],true)){$gate='protected_tvid';return null;}
    if(!is_array($h)){$gate='legacy_hold_missing';return null;}
    if(($h['reason']??null)!=='unconfirmed_provider_attempt_unchanged')return null;
    if(isset($state['pending']) || isset($state['feed_batch'])){$gate='existing_operation_pending';return null;}
    if(($state['completed'][$tv]['operation']??null)===($h['operation']??null)){$gate='original_already_completed';return null;}
    if(!is_string($h['operation']??null) || !is_array($row['feed_binding']??null)){$gate='hold_binding_invalid';return null;}
    $gate='original_journal_missing';
    $child=hook_journal($h['operation']);
    if($child===null)return null;
    try{
        $entry=array_values($child['posts']??[])[0]??[];
        $gate='legacy_binding_unverified';
        $binding=delivery_original_binding($row,$child,$route);
        $gate='legacy_max_proof_unverified';
        $at=array_key_exists('max_edit_ack',$entry)
            ? monitor_hook_max_only_refusal($tv,$h,$child,$binding)
            : delivery_rechecked_max_scope($tv,$h,$child,$binding);
        $gate='collection_not_new_after_proof';
        $start=delivery_source_epoch($receipt);
        if($start!==null && $at<$start){$gate=null;return $at;}
        return null;
    }catch(RuntimeException|TypeError $e){return null;}
}

/** A mixed historical operation may be globally incomplete because MAX's
 * edit window was closed, although Telegram has a fully bound receipt.
 * It is NOT authority to retry the same edit, and no old hold is removed. */
function delivery_closed_max_confirmed_telegram(array $child):bool {
    $posts=$child['posts']??null;
    if(!is_array($posts)||count($posts)!==2)return false;
    $by=[];
    foreach($posts as $post){
        $p=$post['plan']['platform']??null;
        if(!in_array($p,['max','telegram'],true)||isset($by[$p]))return false;
        $by[$p]=$post;
    }
    if(!isset($by['max'],$by['telegram'])||!monitor_price_max_closed($by['max']))return false;
    $entry=$by['telegram'];$p=$entry['plan'];$r=$entry['receipt']??[];
    $url=$p['post_url']??null;
    if(($entry['state']??null)!=='confirmed'||($entry['provider_write_attempts']??null)!==1
        ||!is_string($url)||preg_match('~^https://t[.]me/(anytour|any_toour)/([1-9][0-9]*)$~D',$url,$m)!==1
        ||($r['platform']??null)!=='telegram'||($r['post_url']??null)!==$url
        ||($r['message_id']??null)!==$m[2]||($p['message_id']??null)!==$m[2]
        ||($r['body_photo_button_verified']??null)!==true||($r['existing_message_reused']??null)!==true
        ||!is_int($r['publication_id']??null)||$r['publication_id']<=0
        ||($p['publication_id']??null)!==$r['publication_id']
        ||!is_int($r['version_id']??null)||!is_int($r['previous_version_id']??null)
        ||$r['version_id']<=$r['previous_version_id']||($p['old_version_id']??null)!==$r['previous_version_id']
        ||!is_string($p['text']??null)||($r['text_sha256']??null)!==hash('sha256',$p['text'])
        ||!is_string($p['photo_signature']??null)||($r['photo_signature']??null)!==$p['photo_signature']
        ||!is_array($p['monitor_price']??null)||($r['monitor_price']??null)!==$p['monitor_price'])return false;
    return true;
}

/** A completed Telegram receipt remains valid caption provenance when only
 * MAX prevented the historical composite operation from completing. This
 * exception never admits a manual text/version change or a new MAX write. */
function delivery_partial_telegram_caption_matches(array $publication,array $row,array $child):bool {
    $tv=$row['tourvisor_hotel_id']??null;$s=$publication['snapshot']??[];
    $record=$s['metadata']['monitor_price_record_id']??null;
    if(!is_int($tv)||!is_string($record)||preg_match('/\A[a-f0-9]{64}\z/D',$record)!==1
        ||($child['operation']??null)!=='commercial-monitor-price-h'.$tv.'-'.$record
        ||(array_key_exists('complete',$child)&&$child['complete']!==false)||isset($child['terminal'])||isset($child['feed_operation'])
        ||($child['configs']??null)!==[]||($child['feed_binding']??null)!==($row['feed_binding']??null)
        ||!delivery_closed_max_confirmed_telegram($child)
        ||($publication['project_key']??null)!=='anytour'||($publication['platform']??null)!=='telegram'
        ||($publication['state']??null)!=='sent'||($s['post_url']??null)!==($row['posts']['telegram']??null)
        ||!is_string($s['text']??null))return false;
    foreach($child['posts'] as $entry){$r=$entry['receipt']??[];
        if(($r['platform']??null)!=='telegram')continue;
        return ($r['publication_id']??null)===(int)($publication['publication_id']??0)
            &&($r['message_id']??null)===($publication['external_message_id']??null)
            &&($r['post_url']??null)===$s['post_url']
            &&($r['version_id']??null)===(int)($publication['version_id']??0)
            &&($r['text']??null)===$s['text']&&($r['text_sha256']??null)===hash('sha256',$s['text'])
            &&($r['monitor_price']['tourvisor_hotel_id']??null)===$tv
            &&($r['monitor_price']['record_id']??null)===$record;
    }
    return false;
}

// Same-publication technical versions are not manual caption changes.
// Require the original complete receipt and identical current visible content;
// every intervening version (bounded, all sent) must preserve the identity.
// Caller still performs live preflight immediately before the ordinary editor.
function delivery_lineage_photo_signature(array $snapshot):string {
    $media=$snapshot['attachments']??[];$m=is_array($media)?($media[0]??[]):[];$id=is_array($m)?($m['photo_id']??$m['file_unique_id']??null):null;
    return is_array($media)&&count($media)===1&&is_array($m)&&($m['type']??null)==='image'&&is_string($id)&&preg_match('/^[A-Za-z0-9_-]+$/D',$id)===1
        ? (string)($m['provider']??'').':'.$id : '';
}
function delivery_same_caption_lineage_receipt(array $p,array $row,array $child,string $button,string $photo):?array {
    $tv=$row['tourvisor_hotel_id']??null;$s=$p['snapshot']??[];$rId=$s['metadata']['monitor_price_record_id']??null;
    if(!is_int($tv)||!is_string($rId)||preg_match('/^[a-f0-9]{64}$/D',$rId)!==1||!is_string($s['text']??null)
        ||($child['complete']??false)!==true||isset($child['terminal'])
        ||($child['operation']??null)!=='commercial-monitor-price-h'.$tv.'-'.$rId
        ||($child['feed_binding']??null)!==($row['feed_binding']??null)
        ||($p['project_key']??null)!=='anytour'||($p['platform']??null)!=='telegram'||($p['state']??null)!=='sent'
        ||($s['post_url']??null)!==($row['posts']['telegram']??null)||$button===''||$photo==='')return null;
    $matched=[];
    foreach($child['posts']??[] as $entry){$r=$entry['receipt']??[];if(($r['platform']??null)==='telegram')$matched[]=[$entry,$r];}
    if(count($matched)!==1)return null;[$entry,$r]=$matched[0];
    $from=$r['version_id']??null;$to=(int)($p['version_id']??0);
    if(($entry['state']??null)!=='confirmed'||($r['body_photo_button_verified']??null)!==true||($r['existing_message_reused']??null)!==true
        ||($r['publication_id']??null)!==(int)($p['publication_id']??0)||($r['message_id']??null)!==($p['external_message_id']??null)
        ||($r['post_url']??null)!==$s['post_url']||($r['text']??null)!==$s['text']||($r['text_sha256']??null)!==hash('sha256',$s['text'])
        ||($r['button_url']??null)!==$button||($r['photo_signature']??null)!==$photo
        ||($r['monitor_price']['tourvisor_hotel_id']??null)!==$tv||($r['monitor_price']['record_id']??null)!==$rId
        ||!is_int($from)||$from<=0||$to<=$from)return null;
    return ['publication_id'=>(int)$p['publication_id'],'from'=>$from,'to'=>$to,'text'=>$s['text'],'url'=>$s['post_url'],'record'=>$rId,'photo'=>$photo];
}
function delivery_same_caption_lineage_versions(array $proof,array $versions,Closure $photo):bool {
    if(count($versions)<2||count($versions)>24)return false;
    $last=0;
    foreach($versions as $v){$id=$v['id']??null;$s=$v['snapshot']??null;
        if(!is_int($id)||$id<=$last||!is_array($s)||($v['state']??null)!=='sent'||($v['publication_id']??null)!==$proof['publication_id']
            ||($v['claim_token']??null)!==null||($v['claimed_at']??null)!==null
            ||($s['text']??null)!==$proof['text']||($s['post_url']??null)!==$proof['url']
            ||($s['metadata']['monitor_price_record_id']??null)!==$proof['record']||$photo($s)!==$proof['photo'])return false;
        $last=$id;
    }
    return $versions[0]['id']===$proof['from']&&$last===$proof['to'];
}

/** Historical global hold with a proven MAX-only, closed-MAX/confirmed-Telegram, or no-write child.
 * An uncertain MAX write is not replayed or cleared. It never grants a copy
 * edit. Only a different new original Telegram operation may be admitted. */
function delivery_independent_original_proof(int $tv,array $hold,array $child):?int {
    try{
        $why=monitor_hook_hold_reason($tv,$hold,$child);
        if(($child['feed_binding']['tourvisor_hotel_id']??null)!==$tv
            || ($child['complete']??false)!==false || ($child['configs']??null)!==[]
            || isset($child['feed_operation']))return null;
        if($why==='abandoned_before_write'){
            if(($child['posts']??null)!==[])return null;
            return monitor_hook_preflight_utc_time($hold['at']??null);
        }
        // The evidence hash validates exact operation, unique platform,
        // planned URL, record and attempted write (or closed MAX window).
        // A missing plan or an unresolved Telegram attempt never grants a new turn.
        $posts=$child['posts']??null;
        if($why==='partial_write_or_readback_unavailable' && delivery_closed_max_confirmed_telegram($child))
            return monitor_hook_preflight_utc_time($hold['created_at']??null);
        if(!is_array($posts)||count($posts)!==1)return null;
        $post=array_values($posts)[0];
        if(($post['plan']['platform']??null)!=='max')return null;
        if(isset($post['receipt']) && (($post['receipt']['platform']??null)!=='max'
            || ($post['receipt']['post_url']??null)!==($post['plan']['post_url']??null)))return null;
        return monitor_hook_preflight_utc_time($hold['created_at']??null);
    }catch(RuntimeException|TypeError|JsonException){return null;}
}

function delivery_independent_original_scope(array $state,array $row,array $receipt,Closure $route,?string &$gate):?int {
    $tv=$row['tourvisor_hotel_id'];
    $h=$state['holds'][$tv]??null;
    if(in_array($tv,[630,1582,2591,66860,68661],true)||!is_array($h)
        || isset($state['pending'])||isset($state['feed_batch'])||isset($state['telegram_pending'][$tv])
        ||isset($state['telegram_verify'][$tv])
        ||!is_string($h['operation']??null)
        ||($state['completed'][$tv]['operation']??null)===$h['operation'])return null;
    $child=hook_journal($h['operation']);
    if($child===null)return null;
    $at=delivery_independent_original_proof($tv,$h,$child);
    if($at===null)return null;
    try{
        $current=$route($row);
        if($current['posts']!==$row['posts']
            || !monitor_hook_receipt_feed_binding_matches($child['feed_binding'],$current))return null;
        $start=delivery_source_epoch($receipt);
        if($start===null||$at>=$start)return null;
        $gate=null;return $at;
    }catch(RuntimeException|TypeError|JsonException){return null;}
}

/** For READY, the independently materialized table has a real source
 * epoch. Never synthesize a collection start or native collector receipt. */
function delivery_source_epoch(array $receipt):?int {
    if(($receipt['kind']??null)==='ready-generation-v2'){
        $epoch=$receipt['source_epoch']??null;
        return is_int($epoch)&&$epoch>0?$epoch:null;
    }
    return monitor_hook_preflight_utc_time($receipt['collection_started_at']??null);
}

function delivery_distinct_observation(array $hold,int $at,array $price):bool {
    return monitor_price_time($price['observed_at'])>$at && monitor_price_operation($price)!==$hold['operation'];
}

/** Six signed legacy ad copies predate transferred targets. Only the XML
 * destination may differ. Never hand a native Telegram turn to this path. */
function delivery_legacy_copy_scope(array $state,array $row,array $receipt,Closure $route,?string &$gate):?int {
    if($gate!=='legacy_binding_unverified' || !defined('PRICE_TG_ADS_ENABLED') || PRICE_TG_ADS_ENABLED!==true)return null;
    $tv=$row['tourvisor_hotel_id'];
    $s=TelegramCopyRoster::all()[$tv]??null;
    $ads=$state['telegram_ads']??[];
    $prior=$ads['confirmed'][$tv]??$ads['previous'][$tv]??null;
    if(($s['group']??null)!=='legacy' || isset($s['hold']) || $s['previous_price']!==true
        || monitor_hook_transferred_telegram_target($tv)!==null
        || monitor_hook_legacy_telegram_redirect($tv)!==[$row['posts']['telegram']??null,$s['url']]
        || ($ads['scope']??null)!==TelegramDeliveryRoutes::digest()
        || isset($state['xml_pending']) || isset($state['tv'.$tv.'_hold'])
        || isset($state['telegram_pending'][$tv]) || isset($state['telegram_verify'][$tv])
        || array_key_exists($tv,$ads['held']??[]) || array_key_exists($tv,$ads['pending']??[])
        || !is_array($prior) || ($prior['state']??null)!=='verified'
        || ($prior['platform']??null)!=='telegram' || ($prior['url']??null)!==$s['url']
        || !is_int($prior['at']??null) || $prior['at']<=0 || !is_int($prior['new_version']??null))return null;
    try{
        if(!TelegramDeliveryStore::originalEditor($s) || !TelegramDeliveryRoutes::adRoute($tv,$s['url']))return null;
        $current=$route($row);
        if($current!==monitor_hook_apply_telegram_redirect($row))return null;
        $post=delivery_route_publication($tv,$s['publication'],$ads);
        monitor_hook_check_transferred_telegram_target($post,$tv,[$row['posts']['telegram'],$s['url'],$s['publication'],$s['mid']]);
        if(($post['version_id']??null)!==$prior['new_version'] || !is_string($post['snapshot']['text']??null)
            || ($prior['next_hash']??null)!==hash('sha256',$post['snapshot']['text']))return null;
        if(!array_key_exists('record_id',$prior))tg218Promoted($s,$prior,$post['version_id']);
        elseif(($prior['tv']??null)!==$tv || ($prior['mid']??null)!==$s['mid']
            || ($prior['publication_id']??null)!==$s['publication']
            || !preg_match('/\A[a-f0-9]{64}\z/D',$prior['record_id']??''))return null;
    }catch(RuntimeException|TypeError|JsonException){return null;}
    // Same immutable child, exact redirected binding, unchanged refusal or
    // recheck proof and a newer collection. No second redirect is possible.
    return delivery_legacy_scope($state,$current,$receipt,null,$gate);
}

/** An old MAX hold must not re-block a completed current Telegram operation.
 * This is only receipt classification for an existing exact post. It gives no
 * permission to resend, rewrite a price mark, clear a hold or edit a copy. */
function delivery_completed_current_telegram(array $row,array $price,array $child):bool {
    $tv=$row['tourvisor_hotel_id']??null;$url=$row['posts']['telegram']??null;
    if(!is_int($tv)||($price['tourvisor_hotel_id']??null)!==$tv||!is_string($url)
        ||preg_match('~^https://t[.]me/(anytour|any_toour)/([1-9][0-9]*)$~D',$url,$m)!==1
        ||($child['complete']??false)!==true||isset($child['terminal'])
        ||!is_array($child['posts']??null))return false;
    $typed=isset($child['telegram_reselection']);
    if(!$typed&&($child['operation']??null)!==monitor_price_operation($price))return false;
    if($typed&&isset($price['operation'])&&$price['operation']!==($child['operation']??null))return false;
    $found=false;
    foreach($child['posts'] as $post){
        $r=$post['receipt']??[];
        if(($r['platform']??null)!=='telegram')continue;
        if($found||($post['state']??null)!=='confirmed'||($r['post_url']??null)!==$url
            ||($r['message_id']??null)!==$m[2]||($r['existing_message_reused']??null)!==true
            ||($r['body_photo_button_verified']??null)!==true
            ||!is_int($r['publication_id']??null)||$r['publication_id']<=0
            ||!is_int($r['version_id']??null)||!is_int($r['previous_version_id']??null)
            ||$r['version_id']<=$r['previous_version_id'])return false;
        foreach(['record_id','observed_at','price'] as $field)
            if(!isset($price[$field])||($r['monitor_price'][$field]??null)!==$price[$field])return false;
        if($typed&&monitor_price_reselection_terminal($child,$tv,$price['record_id'],$url,$r['publication_id'])===null)return false;
        $found=true;
    }
    return $found;
}

/** Select at most the original number of distinct pairs for both writers combined.
 * Keep over-limit pairs first in the next scan, without altering any delivery marks. */
function delivery_admit_batch(array $batch,int $remaining,array &$out):array {
    if(count($batch)<=$remaining)return $batch;
    $out['bounded_pass_stopped']=true;
    foreach(array_slice($batch,$remaining,null,true) as $tv=>$_){
        $out['deferred'][]=['tourvisor_hotel_id'=>$tv,'reason'=>'delivery_pair_limit'];
    }
    return array_slice($batch,0,$remaining,true);
}

/** The journal owns only the turns. No prior payload, receipt or authority
 * can be promoted to a new edit. Rebind every TVID to this admitted snapshot.
 * A partial scan cannot erase turns it did not inspect. */
function delivery_resume_fifo(array $eligible,array &$state,array $roster,array $unknown,array &$out,array $activity=[],?array &$clocks=null):array {
    $old=$state['telegram_waiting_ids']??[];
    hook_need(is_array($old) && array_is_list($old) && count($old)<=1043
        && !array_filter($old,static fn($id)=>!is_int($id)||$id<1)
        && count(array_unique($old))===count($old),'hook_telegram_fifo_invalid');
    $scope=array_fill_keys(array_column($roster,'tourvisor_hotel_id'),true);
    $prior=array_fill_keys($old,true);
    $pending=($state['telegram_pending']??[])+($state['telegram_verify']??[]);
    $blocked=array_intersect_key($eligible,$pending);
    $eligible=array_diff_key($eligible,$pending);
    // Each admitted TVID owns exactly one current minimum. The persisted FIFO
    // contains IDs only. Neither old payloads nor XML confirmations are edits.
    $queue=[];
    foreach($old as $id)if(isset($eligible[$id]))$queue[$id]=$eligible[$id];
    $queue+=$eligible;
    $priority=$coalesced=[];
    $now=time();
    // Scheduling hints only. Bound optional local receipt reads even on a
    // cold filesystem. No new state or prior offer is carried into delivery.
    $hintDeadline=hrtime(true)+250000000;
    foreach($queue as $id=>$item){
        $last=$state['telegram_confirmed'][$id]??null;
        $next=$item[2]??null;
        if(!isset($last['record_id'],$last['observed_at'],$last['price'],$last['at'],
                $next['record_id'],$next['observed_at'],$next['price'])
            || ($item[0]['tourvisor_hotel_id']??null)!==$id || ($next['tourvisor_hotel_id']??null)!==$id
            || !isset($scope[$id]) || isset($state['holds'][$id]) || isset($state['tv'.$id.'_hold']))continue;
        foreach([$last,$next] as $mark){
            if(!is_string($mark['record_id']) || !preg_match('/\A[a-f0-9]{64}\z/D',$mark['record_id'])
                || (!is_int($mark['price'])&&!is_float($mark['price']))
                || !is_finite($mark['price']) || $mark['price']<=0)continue 2;
        }
        try{
            $then=monitor_price_time($last['observed_at']);
            $at=monitor_price_time($last['at']);
            $observed=monitor_price_time($next['observed_at']);
        }catch(\RuntimeException|\TypeError){continue;}
        if($at>$now || $then>$at+60 || $observed>$now+60)continue;
        if($last['record_id']===$next['record_id']){
            // Only retire an exact, already confirmed Telegram observation.
            // A new record with the same amount still needs the full caption,
            // link, freshness and receipt checks in delivery_same_telegram_offer.
            if($last['observed_at']===$next['observed_at'] && $last['price']===$next['price']){
                $coalesced[]=$id;
                unset($eligible[$id],$queue[$id]);
            }
            continue;
        }
        $delta=abs($next['price']-$last['price']);
        // Ordering hint only. The actual editor still validates the entire caption.
        if($clocks!==null && $delta==0 && $now-$then<86400 && intdiv($observed,60)>intdiv($then,60)){
            $clocks[$id]=$then;
        }
        if($now-$then>=129600){
            $priority[$id]=3;
        }elseif($delta>0){
            // Expiry can select an older observation. Rank both directions
            // by relative change. The READY reselection guard still applies.
            $priority[$id]=2+$delta/($last['price']+$delta);
        }elseif(isset($next['offer']) && is_array($next['offer']) && hrtime(true)<$hintDeadline
            && function_exists('hook_journal') && function_exists('delivery_current_original_operation')){
            try{
                $op=delivery_current_original_operation($state,['tourvisor_hotel_id'=>$id]+$last);
                $child=hook_journal($op);
                $previous=$child['monitor_snapshot']['item']['offers'][0]??null;
                if(($child['complete']??false)!==true || ($previous['recordId']??null)!==$last['record_id']
                    || ($previous['tourvisorHotelId']??null)!==$id)continue;
                foreach(['departureDate','nights','roomType','mealId'] as $field){
                    if(isset($previous[$field],$next['offer'][$field]) && $previous[$field]!==$next['offer'][$field]){
                        if($clocks!==null)unset($clocks[$id]);
                        $priority[$id]=1;
                        break;
                    }
                }
            }catch(RuntimeException|TypeError){
                // Keep the FIFO turn. The actual editor must verify the receipt.
            }
        }
    }
    $retain=array_intersect_key($prior,$scope,array_fill_keys($unknown,true));
    $turns=$retain+$blocked+$eligible;
    $state['telegram_waiting_ids']=array_keys(array_intersect_key($prior,$turns)+$turns);
    $out['channel_delivery']['telegram_unread_ids']=array_keys($retain);
    $out['channel_delivery']['telegram_verifying_ids']=array_keys($blocked);
    $out['channel_delivery']['telegram_retired_ids']=array_keys(array_diff_key($prior,$turns));
    $out['channel_delivery']['telegram_coalesced_ids']=$coalesced;
    // Keep the durable turn order independent of the current price ranking.
    // Always spend the first turn on the oldest row, even with a one-row
    // budget. Interleave at most one large relative change per FIFO turn.
    // PHP's stable sort preserves FIFO among equal increases and decreases.
    if($activity)return TelegramDeliveryRoutes::order($queue,$activity,$priority);
    if(!$priority)return $queue;
    arsort($priority,SORT_NUMERIC);
    $ordered=[];
    foreach($queue as $id=>$item){
        if(isset($ordered[$id]))continue;
        $ordered[$id]=$item;
        while(($candidate=key($priority))!==null){
            next($priority);
            if(isset($ordered[$candidate]))continue;
            $ordered[$candidate]=$queue[$candidate];
            break;
        }
    }
    return $ordered;
}

function delivery_finish_turn(array &$state,int $tv,?string $reason=null,bool $scoped=false):void {
    // When interrupted, the original durable intent still excludes this TVID.
    $key=array_search($tv,$state['telegram_waiting_ids'],true);
    hook_need($key!==false,'hook_telegram_turn_missing');
    array_splice($state['telegram_waiting_ids'],$key,1);
    // A public read failure is not a completed delivery. Yield to unvisited
    // IDs and let the next verified receipt supply a fresh eligible offer.
    if($reason==='public_http_read_failed' && ($scoped || !delivery_held($state,$tv))
        && !isset($state['telegram_pending'][$tv]) && !isset($state['telegram_verify'][$tv])){
        $state['telegram_waiting_ids'][]=$tv;
    }
}

function delivery_order_telegram(array $queue,array $state,array $receipt):array {
    $rank=$state['telegram_checked']??[];
    uksort($queue,static fn($a,$b)=>($rank[$a]??0)<=>($rank[$b]??0));
    // Keep an oldest-first turn for every round. A queued offer would otherwise
    // skip the earlier original-only read until its normal turn, possibly for days.
    $started=delivery_source_epoch($receipt);
    if($started!==null){
        $prior=$waiting=$ordered=[];
        foreach($queue as $tv=>[,,$price]){
            $pending=$state['telegram_pending'][$tv]??null;
            if($pending!==null){
                $source=$pending['receipt_sha256']??null;
                if(is_string($source) && preg_match('/\A[a-f0-9]{64}\z/D',$source)===1
                    && $source!==$receipt['receipt_sha256'])$prior[]=$tv;
                continue;
            }
            $xml=$state['xml_confirmed'][$tv]??null;
            $tg=$state['telegram_confirmed'][$tv]??null;
            // Only a previously confirmed, identical XML observation can be waiting.
            if(isset($xml['at'],$xml['record_id'],$xml['price'],$xml['observed_at'],$tg['record_id'],$tg['observed_at'])
                && $xml['record_id']===$price['record_id']
                && $xml['price']===$price['price'] && $xml['observed_at']===$price['observed_at']
                && (monitor_hook_preflight_utc_time($xml['at'])??$started)<$started){
                try{if(delivery_newer($tg,$price))$waiting[]=$tv;}
                catch(RuntimeException|TypeError){continue;} // Leave malformed marks to the regular guard.
            }
        }
        foreach(array_keys($queue) as $i=>$oldest){
            foreach([$prior[$i]??null,$waiting[$i]??null,$oldest] as $id){
                if($id!==null)$ordered[$id]=$queue[$id];
            }
        }
        $queue=$ordered;
        // A terminal hint changes only the order of today's eligible offers.
        // Keep every pending original in its exact slot, even if its binding is bad.
        $tail=$state['telegram_waiting_ids']??[];
        if(is_array($tail) && $tail && count($tail)<=1000 && array_values($tail)===$tail
            && !array_filter($tail,static fn($id)=>!is_int($id) || $id<=0)
            && count(array_unique($tail))===count($tail)){
            $offers=array_diff_key($ordered,$state['telegram_pending']??[]);
            $turns=array_keys(array_intersect_key($offers,array_flip($tail))+$offers);
            $queue=[];$n=0;
            foreach($ordered as $id=>$_){
                if(isset($offers[$id]))$id=$turns[$n++];
                $queue[$id]=$ordered[$id];
            }
        }
        unset($ordered,$prior,$waiting);
    }
    return $queue;
}

/** A small, per-receipt XML buffer. Never delay the scan or wait for another cycle.
 * A local export can take six 12s reads (one group plus the smaller fallback).
 * Only carry a group into the next read with at least 150s to expiry and cutoff.
 * The actual writer still checks every export and the three original routes afresh. */
function delivery_xml_batches(array $batch,array $confirmed,array &$buffer,int $now,int $cutoff,bool $last):array {
    $changed=[];$expires=$cutoff;$ready=[];
    try{
        foreach($batch as $tv=>$entry){
            if(!delivery_newer($confirmed[$tv]??null,$entry[2]))continue;
            $changed[$tv]=$entry;
            foreach($entry[1]['item']['offers'] as $offer){
                $expires=min($expires,monitor_price_time($offer['expiresAt']));
            }
        }
    }catch(RuntimeException|TypeError){
        // Keep malformed data in its original batch, under the normal writer guard.
        $changed=$batch;$expires=0;
    }
    if($buffer && (count($buffer['rows'])+count($changed)>25 || $now+150>=min($buffer['expires'],$expires)
        || $now-$buffer['since']>=30)){
        $ready[]=$buffer['rows'];
        $buffer=[];
    }
    if(!$buffer && !$changed)return $ready;
    if(!$buffer)$buffer=['since'=>$now,'expires'=>$expires,'groups'=>0,'rows'=>[]];
    $buffer['rows']+=$changed;
    $buffer['expires']=min($buffer['expires'],$expires);
    $buffer['groups']++;
    if($last || $buffer['groups']>=3 || count($buffer['rows'])===25 || $now+150>=$buffer['expires']){
        $ready[]=$buffer['rows'];
        $buffer=[];
    }
    return $ready;
}

/** Read-only projection. Never rewrite a stored caption, receipt or explicit HOTEL field. */
function delivery_route_publication(int $tv,int $id,array $ads):?array {
    $db=ConversationDb::connection();
    $post=(new ChannelPostRegistryService($db))->publication($id);
    $meta=$post['snapshot']['metadata']??null;
    if(!is_array($meta) || array_key_exists('hotel_catalog_id',$meta)
        || !isset($ads['confirmed'][$tv]['observed_event']))return $post;
    $s=TelegramCopyRoster::all()[$tv]??null;
    if(($s['publication']??null)!==$id || isset($s['hold']))return $post;
    $row=TelegramDeliveryStore::records($db,[$tv=>$s])[$tv][0];
    return TelegramDeliveryJournal::observedRoute($tv,$post,$ads,$row);
}

function delivery_route_reader(int $cutoff,?array $routeFeeds=[],array $ads=[]):Closure {
    $route=static function(array $row)use(&$routeFeeds,$cutoff,$ads):array{
        monitor_price_require($routeFeeds!==null && time()<$cutoff,'hook_route_deadline');
        try{
            hook_route_feeds($routeFeeds,$cutoff);
        }catch(RuntimeException $e){
            // Do not refetch a failed shared snapshot for each held hotel.
            $routeFeeds=null;
            throw $e;
        }
        return hook_route_row($row,$routeFeeds,static fn(int $id)=>
            delivery_route_publication($row['tourvisor_hotel_id'],$id,$ads));
    };
    return $route;
}

/** The live renderer hashes its revision with the ordered (TVID, recordId)
 * catalogue. HotelOfferFeed::verify checked all three bodies independently,
 * including the combined renderer's exact MAX subset. Keep this read-only
 * proof separate from xml_confirmed, which describes physical writes. */
function delivery_live_catalogue(array $evidence,array $receipt,array &$out,int $cutoff):array {
    $files=$bodies=$times=[];
    $pending='hook_public_feed_readback_pending';
    $snapshot=$evidence['hotel-posts-all.xml']['snapshot']??[];
    $max=$snapshot['maxRevision']??null;$tg=$snapshot['revision']??null;
    hook_need(is_string($max)&&is_string($tg)&&preg_match('/^[a-f0-9]{64}$/D',$max)===1
        &&preg_match('/^[a-f0-9]{64}$/D',$tg)===1&&count($evidence)===3,$pending);
    $supplement=defined('PRICE_MAX170_ACTIVE')&&PRICE_MAX170_ACTIVE?HotelOfferFeed::max190Revision($snapshot):null;
    foreach(['telegram','max','all'] as $name){
        $file='hotel-posts-'.$name.'.xml';
        $proof=$evidence[$file]??[];
        hook_need(($proof['file']??null)===$file && ($proof['mode']??null)==='both'
            && $proof['max']===($name==='telegram'?null:$max)
            && $proof['telegram']===($name==='max'?null:$tg)
            && ($proof['supplement']??null)===($name==='telegram'?null:$supplement)
            && hash('sha256',hook_read(getcwd().'/feed/'.$file,4000000))===$proof['template'],$pending);
        $files[$file]=$proof['template'];$bodies[$file]=$proof['public'];$times[$file]=$proof['at'];
    }
    hook_need(time()<$cutoff&&monitor_price_live_mode()==='both',$pending);
    $offers=[];
    $generated=monitor_price_time($snapshot['generatedAt']);
    foreach($snapshot['items'] as $item){
        if(!isset($item['offers'][0]))continue;
        $offer=$item['offers'][0];
        $offers[$item['tourvisorHotelId']]=[$offer,gmdate('Y-m-d\TH:i:s\Z',$generated-$offer['ageSecondsAtExport'])];
    }
    $out['channel_delivery']['xml']['batches'][]=['mode'=>'live_read_only','files'=>$files,'public_sha256'=>$bodies,
        'max_revision'=>$max,'telegram_revision'=>$tg,'at'=>gmdate('c'),'receipt_sha256'=>$receipt['receipt_sha256'],
        'verified_at'=>$times]+($supplement===null?[]:['max_supplement_revision'=>$supplement]);
    return $offers;
}

function delivery_live_match(int $tv,array $row,array $price,array $offers,array $feeds,array $state,array &$out,int $until):void {
    hook_need(isset($offers[$tv])&&$row['tourvisor_hotel_id']===$tv&&$price['tourvisor_hotel_id']===$tv,
        'xml_source_binding_invalid');
    [$offer,$seen]=$offers[$tv];
    hook_need($offer['recordId']===$price['record_id']&&$offer['price']===$price['price']
        &&$seen===$price['observed_at']&&monitor_price_time($offer['expiresAt'])>time(),'xml_record_changed');
    foreach(['tourvisorHotelId','departureDate','departureId','adults','childrenCount','currency','tourId',
        'nights','mealId','roomType','observedAtRaw'] as $field){
        hook_need(isset($offer[$field])&&$offer[$field]===($price['offer'][$field]??null),'xml_record_changed');
    }
    // Keep every HOTEL redirect and conflict guard. A missing original holds
    // only this evidence, without adding an XML write after Telegram settles.
    if(isset(delivery_hotel_xml_scope()[$tv]) && !(defined('PRICE_TG_ORIGINALS') && isset(PRICE_TG_ORIGINALS[$tv]))){
        hook_need(!delivery_hotel_xml_scope()[$tv]['blocked'],'hotel_xml_map_missing');
        $confirmed=$state['telegram_confirmed'][$tv]??[];
        hook_need(!isset($state['telegram_pending'][$tv])&&!delivery_held($state,$tv)
            &&($confirmed['record_id']??null)===$price['record_id']&&($confirmed['price']??null)===$price['price']
            &&($confirmed['observed_at']??null)===$price['observed_at'],'hotel_xml_source_pending');
        hook_measure($out,'hotel_xml_readback',fn()=>delivery_hotel_xml_binding($row,$feeds,$price,$until));
    }else{
        $ads=defined('PRICE_TG_ADS_ENABLED') && PRICE_TG_ADS_ENABLED ? ($state['telegram_ads']??[]) : [];
        hook_route_row($row,$feeds,static fn(int $id)=>delivery_route_publication($tv,$id,$ads));
    }
    hook_need(time()<$until,'hook_route_deadline');
    $out['channel_delivery']['xml']['confirmed'][]=$tv;
}

/** Prepare only from the saved monitor's ordered offer set. */
function delivery_select_minima(array $rows,array $snapshots):array {
    $entries=[];
    foreach($rows as $row){
        $tv=$row['tourvisor_hotel_id'];
        $snapshot=$snapshots[$tv]??null;
        if($snapshot===null){$entries[$tv]=null;continue;}
        if(($snapshot['item']['state']??null)==='no_fresh_observation'){
            $entries[$tv]=['deferred'=>'no_fresh_observation'];continue;
        }
        try{
            $price=monitor_price_observation($snapshot,$tv,time());
            $entries[$tv]=['snapshot'=>$snapshot,'minimum'=>$price];
        }catch(RuntimeException|TypeError $error){
            $entries[$tv]=['deferred'=>delivery_reason($error)];
        }
    }
    return $entries;
}

function hook_deliver_channels(array $roster,DateTimeImmutable $today,array $policy,array &$state,$lock,
    string $installed,array $receipt,Closure $permit,array &$out,Closure $calculated,?array $pinnedReady=null):void {
    $readyMode=($receipt['kind']??null)==='ready-generation-v2';
    if($readyMode){
        hook_need($pinnedReady!==null&&is_resource($lock)
            &&price_ready_pass_matches($state,$receipt,hash_file('sha256',__FILE__))
            &&monitor_price_live_mode()==='both'&&defined('PRICE_SEPARATE_VERIFY')&&PRICE_SEPARATE_VERIFY
            &&!isset($state['xml_pending']),'hook_ready_receipt_changed');
    }else{
        hook_need($pinnedReady===null&&preg_match('/^[a-f0-9]{64}$/D',$receipt['receipt_sha256']??'')===1
            && ($state['nightly_cycle']['native_receipt_sha256']??null)===$receipt['receipt_sha256']
            && is_string($receipt['collector_run_id']??null)
            && ($receipt['collector_run_id']??null)===($state['nightly_cycle']['collector_run_id']??null)
            && ($state['nightly_cycle']['state']??null)==='started','hook_native_receipt_changed');
    }
    $scanLimit=$policy['pair_limit'];
    if(count($roster)===1043){
        hook_need($scanLimit===1000 && ($out['feed55_admitted_pairs']??null)===43,'hook_feed55_scope_changed_stop');
        // Only the pinned and admitted extension can expand the read side.
        $scanLimit=count($roster);
    }
    $out['channel_delivery']=['max'=>['mode'=>'mini_app_read_only','post_writes'=>0],'xml'=>[],'telegram'=>[]];
    $until=min($policy['admit_until'],$receipt['deadline']-($readyMode?60:300));
    $out['snapshot_reads']=0;
    $xmlReady=true;
    hook_need(($state['xml_pending']['kind']??null)!=='max_expiry','expiry_recovery_required');
    if(isset($state['xml_pending'])){
        $xmlReady=delivery_guard(function()use(&$state,$lock,&$out,$receipt){
            delivery_confirm_xml($state,$lock,$out,$receipt['deadline']);
        },$out,'xml',0);
    }
    $queue=[];$originals=[];$deferredXml=[];$maxOnly=[];$copyProofs=[];$completedOriginals=[];$independentOriginals=[];$historical=[];
    $roster=monitor_hook_order($roster,$state['delivery_scanned']??[]);
    // Reserve half the remaining window for Telegram. Neither provider is contacted by the XML writer.
    $cutoff=time()+intdiv(max(0,$until-time()),2);
    // Only the pinned three-feed renderer publishes directly from SQL. A pending
    // legacy intent above is always reconciled first. Never fall back to a
    // physical write if a live read is incomplete or changes revision.
    $liveXml=is_resource($lock)&&monitor_price_live_mode()==='both';
    $liveFeeds=[];$liveOffers=[];
    if($liveXml&&$xmlReady){
        $xmlReady=delivery_guard(function()use(&$liveFeeds,&$liveOffers,$cutoff,$receipt,&$out){
            $evidence=[];
            hook_route_feeds($liveFeeds,$cutoff,$evidence);
            $liveOffers=delivery_live_catalogue($evidence,$receipt,$out,$cutoff);
        },$out,'xml',0);
    }
    $route=delivery_route_reader($cutoff,$liveFeeds,
        $liveXml && defined('PRICE_TG_ADS_ENABLED') && PRICE_TG_ADS_ENABLED ? ($state['telegram_ads']??[]) : []);
    $xmlBuffer=[];$expiryEntries=[];$legacyCopies=[];
    $scans=array_chunk(array_slice($roster,0,$scanLimit),25);
    foreach($scans as $pos=>$rows){
        if(time()>=$cutoff){$out['bounded_pass_stopped']=true;break;}
        // Keep the original scan boundaries and rotation, even for an entirely held group.
        $wanted=[];$scoped=[];$scopeGates=[];
        foreach($rows as $row){
            $tv=$row['tourvisor_hotel_id'];
            if(isset(monitor_price_owner_excluded()[$tv]))continue;
            if(delivery_held($state,$tv) || ($readyMode && in_array($tv,[630,1582,2591,66860,68661],true))){
                $gate=null;
                $at=delivery_legacy_scope($state,$row,$receipt,$route,$gate);
                if($at===null && $gate==='legacy_binding_unverified' && $liveXml && $xmlReady && $liveFeeds){
                    $at=delivery_legacy_copy_scope($state,$row,$receipt,$route,$gate);
                    if($at!==null)$legacyCopies[$tv]=true;
                }
                if($at===null && $liveXml && $xmlReady && $liveFeeds){
                    $at=delivery_independent_original_scope($state,$row,$receipt,$route,$gate);
                    if($at!==null)$independentOriginals[$tv]=true;
                }
                if($at===null && $readyMode && $liveXml && $xmlReady && $liveFeeds && in_array($tv,[630,1582,2591,66860,68661],true)){
                    $at=delivery_historical_telegram_scope($state,$row,$receipt,$route,$gate);
                    if($at!==null)$historical[$tv]=$independentOriginals[$tv]=true;
                }
                if($at===null){$scopeGates[$tv]=$gate??'legacy_gate_unknown';continue;}
                $scoped[$tv]=$at;
            }
            $wanted[]=$row;
        }
        $snapshots=[];
        if($wanted){
            $out['snapshot_reads']++;
            $snapshots=$calculated($wanted);
        }
        $batch=[];
        foreach($rows as $row){
            $tv=$row['tourvisor_hotel_id'];
            if(isset(monitor_price_owner_excluded()[$tv])){++$out['scanned_pairs'];continue;}
            if(!in_array($tv,[630,1582,2591,66860,68661],true) && isset($state['telegram_pending'][$tv]))$originals[$tv]=$row['posts']['telegram']??null;
            $out['scanned_pairs']++;
            // Reuse only the explicit negative result of this already-scanned
            // batch. Never read or calculate a second time for expiry.
            $expiryEntries[$tv]=($snapshots[$tv]??null)===['deferred'=>'no_fresh_observation']?$snapshots[$tv]:null;
            if((delivery_held($state,$tv) || isset($scopeGates[$tv])) && !isset($scoped[$tv])){
                $out['held_pairs']++;$out['held_ids'][]=$tv;
                $out['channel_delivery']['hold_gate_reasons'][$tv]=$scopeGates[$tv]??'legacy_gate_unknown';
                continue;
            }
            $entry=$snapshots[$tv]??null;
            if($entry===null || isset($entry['held'])){$out['source_unread_ids'][]=$tv;continue;}
            if(isset($entry['deferred'])){
                $out['deferred'][]=['tourvisor_hotel_id'=>$tv,'reason'=>$entry['deferred']];continue;
            }
            try{
                $snapshot=$entry['snapshot'];
                $price=$entry['minimum'];
                hook_need(monitor_price_observation($snapshot,$tv,time())===$price,'price_minima_changed');
                $reason=monitor_hook_known_failure($row,$price);
                hook_need($reason===null,$reason??'hook_known_failure');
                if(isset($scoped[$tv])){
                    $binding=isset($historical[$tv])?delivery_historical_binding($state,$tv):$state['holds'][$tv];
                    if($binding===null||!delivery_distinct_observation($binding,$scoped[$tv],$price)){
                        $out['held_pairs']++;$out['held_ids'][]=$tv;
                        $out['channel_delivery']['hold_gate_reasons'][$tv]='distinct_observation_missing';
                        continue;
                    }
                    $original=hook_journal(delivery_current_original_operation($state,$price));
                    if($original!==null){
                        $spec=$liveXml && defined('PRICE_TG_ADS_ENABLED') && PRICE_TG_ADS_ENABLED
                            ? (TelegramCopyRoster::all()[$tv]??null) : null;
                        $pin=$spec===null?null:TelegramDeliveryRoutes::originalProof($spec,$state,$row['posts']['telegram'],$price,$original);
                        if($pin!==null && !isset($historical[$tv]) && (!isset($independentOriginals[$tv])
                            || ($readyMode && TelegramDeliveryRoutes::partialTarget($tv)))){
                            $copyProofs[$tv]=$pin;
                        }elseif(delivery_completed_current_telegram($row,$price,$original)){
                            // Accept the completed original for this read-only reconciliation.
                            // The ordinary Telegram path will recognize the existing operation.
                            $completedOriginals[$tv]=true;
                            $out['channel_delivery']['legacy_current_telegram_completed'][]=$tv;
                        }else{
                            $out['held_pairs']++;$out['held_ids'][]=$tv;
                            $out['channel_delivery']['hold_gate_reasons'][$tv]='original_operation_proof_missing';
                            continue;
                        }
                    }
                    $out['channel_delivery']['legacy_max_only'][]=$tv;
                    if(isset($independentOriginals[$tv]))$out['channel_delivery']['independent_original_from_old_hold'][]=$tv;
                }
                $batch[$tv]=[$row,$snapshot,$price];
            }catch(Throwable $error){$out['deferred'][]=['tourvisor_hotel_id'=>$tv,'reason'=>delivery_reason($error)];}
        }
        $admitted=delivery_admit_batch($batch,$policy['pair_limit']-count($queue),$out);
        foreach($rows as $row){
            $tv=$row['tourvisor_hotel_id'];
            if(!isset($batch[$tv]) || isset($admitted[$tv]))$state['delivery_scanned'][$tv]=['at'=>gmdate('c')];
        }
        $batch=$admitted;
        $queue+=$batch;
        if($liveXml){
            foreach($batch as $id=>[$native,$export,$offer]){
                if(!$xmlReady||time()>=$cutoff){
                    $out['channel_delivery']['xml_waiting_ids'][]=$id;
                    if(isset($historical[$id]))unset($queue[$id]);
                    continue;
                }
                $matched=delivery_guard(function()use($id,$native,$offer,$liveOffers,$liveFeeds,&$state,&$out,$cutoff){
                    delivery_live_match($id,$native,$offer,$liveOffers,$liveFeeds,$state,$out,$cutoff);
                },$out,'xml',$id);
                if(!$matched && isset($historical[$id]))unset($queue[$id]);
                // Keep the original held. Only a different, fully confirmed
                // Telegram observation can qualify its separately registered copy.
                if($matched && isset($independentOriginals[$id],$copyProofs[$id])){
                    $proof=['at'=>$scoped[$id],'origin'=>$native['posts']['telegram'],
                        'hold_hash'=>tg279Hash($state['holds'][$id]),'receipt'=>$receipt['receipt_sha256'],
                        'minimum'=>array_intersect_key($offer,array_flip(['tourvisor_hotel_id','record_id','observed_at','price'])),
                        'copy_binding'=>$native['feed_binding'],'original_sha'=>$copyProofs[$id]];
                    if(TelegramDeliveryRoutes::maxOnlyMatches(TelegramCopyRoster::all()[$id],$state,$proof,$offer)){
                        $maxOnly[$id]=$proof;
                        $legacyCopies[$id]=true;
                    }
                }
                // Only this pass: legacy scope, distinct observation, empty child,
                // admitted pair and a live match. Never reconstruct from saved IDs.
                if($matched && isset($scoped[$id]) && !isset($independentOriginals[$id]) && !isset($completedOriginals[$id]) && defined('PRICE_TG_ADS_ENABLED') && PRICE_TG_ADS_ENABLED
                    && isset(TelegramCopyRoster::all()[$id])){
                    $maxOnly[$id]=['at'=>$scoped[$id],'origin'=>$native['posts']['telegram']??null,
                        'hold_hash'=>tg279Hash($state['holds'][$id]),'receipt'=>$receipt['receipt_sha256'],
                        'minimum'=>array_intersect_key($offer,array_flip(['tourvisor_hotel_id','record_id','observed_at','price']))];
                    if(isset($copyProofs[$id]))$maxOnly[$id]['original_sha']=$copyProofs[$id];
                }
            }
            continue;
        }
        // Only these HOTEL exceptions need a confirmed current source before XML.
        // Leave the original Telegram rows, relative order and ordinary XML pass intact.
        if($batch)foreach(array_intersect_key($batch,delivery_hotel_xml_scope()) as $id=>$item){
            unset($batch[$id]);
            if(!delivery_newer($state['xml_confirmed'][$id]??null,$item[2]))continue;
            if(delivery_hotel_xml_scope()[$id]['blocked']){
                $out['channel_delivery']['xml']['held'][$id]='hotel_xml_map_missing';
            }else{
                $deferredXml[$id]=$item[2]['record_id'];
                $out['channel_delivery']['xml']['held'][$id]='hotel_xml_source_pending';
            }
        }
        $groups=delivery_xml_batches($batch,$state['xml_confirmed']??[],$xmlBuffer,time(),$cutoff,
            !$xmlReady || $pos===array_key_last($scans));
        foreach($groups as $changes){
            if(!$xmlReady || time()>=$cutoff){
                foreach($changes as $tv=>$_)$out['channel_delivery']['xml_waiting_ids'][]=$tv;
                if(time()>=$cutoff)$out['bounded_pass_stopped']=true;
                continue;
            }
            $xmlReady=delivery_guard(function()use($changes,&$state,$lock,$installed,$receipt,$permit,&$out,$cutoff){
                delivery_xml($changes,$state,$lock,$installed,$receipt,$permit,$out,$cutoff);
            },$out,'xml',array_key_first($changes));
        }
    }
    // A slow read or writer can consume the remaining half-window. Do not retry.
    foreach($xmlBuffer['rows']??[] as $tv=>$_)$out['channel_delivery']['xml_waiting_ids'][]=$tv;
    // Evaluate the final pair only after fresh XML replacements. Never spend the
    // reserved Telegram window, manufacture a minimum or clear a prior hold.
    // The live response enforces offer expiry on each read. Never erase its MAX templates.
    if($xmlReady&&is_resource($lock)&&!isset($out['reconciled_xml_expiry'])&&!monitor_price_live_max()){
        try{
            delivery_expiry_run($roster,$expiryEntries,$state,$lock,$out,$receipt,$installed,$permit,$cutoff);
        }catch(Throwable $error){
            $code=delivery_reason($error);
            // Once intent exists there is no blind retry or competing writer.
            if(isset($state['xml_pending'])||(!str_starts_with($code,'expiry_')
                &&$code!=='hook_public_feed_readback_pending'))throw $error;
            $out['channel_delivery']['xml']['expiry_deferred']=$code;
        }
    }
    // A held or unchanged record can disappear from the new-offer queue.
    // Reconcile only the prior child. Never give this path a writer or a new price.
    $separate=defined('PRICE_SEPARATE_VERIFY') && PRICE_SEPARATE_VERIFY;
    if(!$separate)foreach($originals as $tv=>$url){
        if(time()+15>=$until)break;
        if(isset($queue[$tv]))continue;
        delivery_guard(function()use($tv,$url,&$state,$lock,&$out,$receipt){
            $pending=$state['telegram_pending'][$tv];
            $record=$pending['mark']['record_id']??'';
            $source=$pending['receipt_sha256']??'';
            hook_need(is_string($source) && preg_match('/^[a-f0-9]{64}$/D',$source)===1
                && $source!==$receipt['receipt_sha256'] && is_string($url) && $url!==''
                && ($pending['plan']['url']??null)===$url
                && is_string($record) && preg_match('/^[a-f0-9]{64}$/D',$record)===1
                && delivery_pending_operation_matches($tv,$pending)
                && ($state['holds'][$tv]['operation']??null)!==$pending['operation'],
                'telegram_prior_binding_changed');
            $registry=new ChannelPostRegistryService(ConversationDb::connection());
            delivery_confirm_telegram($tv,$registry,$state,$lock,$out,true);
        },$out,'prior_telegram',$tv);
    }
    if($legacyCopies){
        $queue=array_diff_key($queue,$legacyCopies);
        $out['channel_delivery']['legacy_copy_only']=array_keys(array_intersect_key($maxOnly,$legacyCopies));
    }
    if($separate&&$liveXml){
        foreach([82212,13853] as $tv)if(isset($queue[$tv],$state['telegram_pending'][$tv])){
            [$row,,$price]=$queue[$tv];
            delivery_guard(function()use($row,$price,&$state,$lock,&$out,$permit,$installed,$until){
                delivery_quarantine_legacy_pending($row,$price,$state,$lock,$out,$permit,$installed,$until);
            },$out,'telegram',$tv);
        }
    }
    $queue=delivery_order_telegram($queue,$state,$receipt);
    if($separate){
        $unknown=array_merge($out['source_unread_ids']??[],
            array_column(array_slice($roster,$out['scanned_pairs']),'tourvisor_hotel_id'));
        foreach($out['deferred']??[] as $skip){
            if($skip['reason']!=='no_fresh_observation')$unknown[]=$skip['tourvisor_hotel_id'];
        }
        $activity=[];
        if(defined('PRICE_TG_ADS_ENABLED')&&PRICE_TG_ADS_ENABLED){
            try{$activity=TelegramDeliveryStore::activity(ConversationDb::connection());}
            catch(PDOException){$out['telegram_ads']['activity_unavailable']=true;}
            $out['telegram_ads']['active_publications']=count($activity);
            // The original and the ad copy have different post IDs and receipts.
            // A disabled, blocked or unreachable copy never retires an original.
        }
        $clocks=$readyMode?[]:null;
        $queue=delivery_resume_fifo($queue,$state,$roster,$unknown,$out,
            $activity ? TelegramDeliveryRoutes::primaryActivity($activity,$roster) : [],$clocks);
        // Checkpoint before the first provider contact, including zero-budget passes.
        hook_append($lock,$state);
    }
    $groups=array_chunk($queue,25,true);
    $index=[];
    foreach($groups as $i=>$group)foreach($group as $id=>$item)$index[$id]=$i;
    $exports=[];
    $reload=$readyMode?null:static function(int $tv)use($index,&$groups,&$exports,$until,&$out):array {
        hook_need(time()+15<$until,'hook_route_deadline');
        $i=$index[$tv];
        if(!isset($exports[$i])){
            // Re-read only an independently READY generation. No raw source
            // lookup or collector lock; failed or expired rows wait next turn.
            $exports[$i]=[];$out['snapshot_reads']++;
            $ids=array_column(array_column($groups[$i],0),'tourvisor_hotel_id');
            $ready=hook_measure($out,'monitor_read',fn()=>price_vitrine_db_snapshot(v2_data_db(),$ids,time()));
            foreach($ready['entries'] as $id=>$item)if(is_array($item)&&isset($item['snapshot']))$exports[$i][$id]=$item['snapshot'];
        }
        hook_need(isset($exports[$i][$tv]),'monitor_price_expired');
        return $exports[$i][$tv];
    };
    $deferred=[];
    $checked=0;
    $pace=delivery_telegram_pacer(static fn()=>hrtime(true),static function(int $us)use(&$out){
        hook_measure($out,'telegram_cooldown',static fn()=>usleep($us));
    });
    $settle=static function(int $tv)use(&$out,&$deferred,&$state,$lock,$receipt,$until,&$xmlReady,&$deferredXml,
        &$queue,$installed,$permit,$reload,&$groups,$index):void{
        $lagIndex=count($out['channel_delivery']['telegram']['confirmed_after_lag']??[]);
        delivery_public_lag($deferred,$state,$lock,$out,$receipt,$until);
        if(!$xmlReady || !$deferredXml)return;
        // A confirmed lagging source can belong to a different queued hotel.
        $late=array_slice($out['channel_delivery']['telegram']['confirmed_after_lag']??[],$lagIndex);
        foreach(delivery_hotel_ready($deferredXml,$state,$tv,$late) as $id){
            unset($out['channel_delivery']['xml']['held'][$id]);
            delivery_guard(function()use($id,$queue,&$state,$lock,$installed,$receipt,$permit,&$out,$until,$reload){
                [$native,$export,$offer]=$queue[$id];
                [$export,$offer]=delivery_queue_snapshot($export,$offer,$id,$reload);
                delivery_xml([$id=>[$native,$export,$offer]],$state,$lock,$installed,$receipt,$permit,$out,$until);
            },$out,'xml',$id);
            unset($groups[$index[$id]][$id]);
            if(isset($state['xml_pending'])){$xmlReady=false;break;}
        }
    };
    try{
        // Share the original lock, rate limiter, provider budget and verified receipt.
        // Keep time for both queues when the native writer shares a short slot.
        if($separate && $xmlReady && $liveXml && defined('PRICE_TG_ADS_ENABLED') && PRICE_TG_ADS_ENABLED){
            if($readyMode && count($roster)===1043 && ($out['scanned_pairs']??0)===1043
                && empty($out['bounded_pass_stopped']) && empty($out['channel_delivery']['xml_waiting_ids'])){
                $stop=min($until,time()+180);
                if(!empty($policy['native_slot']) && $queue && $until-time()>120)$stop=min($stop,$until-35);
                TelegramWithdrawal::run($roster,$pinnedReady,$state,$lock,$out,$receipt,$permit,$installed,$pace,
                    $stop);
            }
            $adsUntil=$queue ? time()+intdiv(max(0,$until-time()),2) : $until;
            if($readyMode && !empty($policy['native_slot']) && $queue){
                // Copies reserve 75 s, originals 15 s. Divide the useful remainder
                // only when there is time for both. Never extend the writer window.
                $now=time();
                $useful=$until-$now-75-15;
                // New copy edits are discovered inside run(), after this split.
                // A zero backlog therefore says nothing about a fresh batch.
                // Offer the same window on its first pass and on retries. Keep
                // the short-slot split, and return unused time to originals.
                if($useful>=3){
                    // Keep the full 75 s copy guard and at least 20 s for
                    // originals on long slots. Unused time returns immediately.
                    $adsUntil=max($now+75+intdiv($useful,3),$until-20);
                }
            }
            TelegramDelivery::run($state,$lock,$out,$permit,$installed,$receipt,$pace,$adsUntil,$activity,$maxOnly,$pinnedReady);
        }
        $legacy=array_fill_keys($out['channel_delivery']['legacy_max_only']??[],true);
        // Keep the old URL's FIFO turn if its distinct approved ad copy
        // has not yet had its turn. All offers and permissions expire normally.
        $later=array_intersect_key($queue,$maxOnly,array_flip($state['telegram_ads']['waiting']??[]));
        if(!empty($clocks))$queue=TelegramDeliveryRoutes::clockTurns($queue,$clocks,$later);
        if($later)$queue=array_diff_key($queue,$later)+$later;
        $failedReads=0;
        foreach($queue as $tv=>[$row,$snapshot,$price]){
            if(isset($later[$tv]) || time()+15>=$until || delivery_telegram_blocked($state,$out,time())){
                $out['bounded_pass_stopped']=true;break;
            }
            // A successful original-only read does not inspect the current
            // offer. Preserve its turn. Rotate unresolved originals normally.
            $wasPending=isset($state['telegram_pending'][$tv]);
            $checkedAt=time();
            if(!$wasPending)$state['telegram_checked'][$tv]=$checkedAt;
            $ok=delivery_guard(function()use($row,$snapshot,$price,&$state,$lock,$installed,$receipt,$permit,&$out,$until,$reload,&$deferred,$pace){
                delivery_telegram($row,$snapshot,$price,$state,$lock,$installed,$receipt,$permit,$out,$until,$reload,$deferred,$pace);
            },$out,'telegram',$tv);
            if($wasPending && !$ok)$state['telegram_checked'][$tv]=$checkedAt;
            // Preserve the export of a HOTEL source until the late read can settle it.
            if(!isset($deferredXml[$tv]))unset($groups[$index[$tv]][$tv]);
            $checked++;
            if($separate){
                $why=$ok?null:($out['channel_delivery']['telegram']['held'][$tv]??null);
                delivery_finish_turn($state,$tv,$why,isset($legacy[$tv]));
                $failedReads=$why==='public_http_read_failed'?$failedReads+1:0;
                if($failedReads>=3){$out['bounded_pass_stopped']=true;break;}
            }
            else $settle($tv);
            if(!empty($out['channel_delivery']['telegram']['rate_limited'])){
                $out['bounded_pass_stopped']=true;
                break;
            }
        }
    }finally{$pace(false);}
    // No more edits can drive the last public readbacks. Wait at most once,
    // only after draining the queue. Do not spend another intent's reserve.
    if(!$separate && $deferred && $checked===count($queue)){
        $now=time();
        $times=[];
        $limit=$until;
        foreach($deferred as $id=>[$at]){
            $pending=$state['telegram_pending'][$id]??null;
            if(($pending['receipt_sha256']??null)!==$receipt['receipt_sha256'])continue;
            $end=min($until,$pending['until']??0);
            if($at+45>=$end)continue;
            $limit=min($limit,$end);
            $times[]=$at;
        }
        // A shorter permit may still leave time for the front of the tail.
        $due=$now;
        foreach($times as $at)if($at+45<$limit && $at<=$now+60)$due=max($due,$at);
        if($due>$now){
            hook_measure($out,'telegram_tail_wait',static fn()=>sleep($due-$now));
        }
        // No current TVID here. Only verified late originals can release HOTEL XML.
        if(time()+45<$until)$settle(0);
    }
    $out['channel_delivery']['source_records']=count($queue);
    $out['channel_delivery']['telegram_checked_records']=$checked;
    $out['channel_delivery']['telegram_waiting_ids']=array_slice(array_keys($queue),$checked);
    // Persist only unvisited IDs in the existing terminal append. Never reuse offers or permits.
    if($separate){
        $out['channel_delivery']['telegram_backlog_ids']=$state['telegram_waiting_ids'];
    }elseif($out['channel_delivery']['telegram_waiting_ids'])$state['telegram_waiting_ids']=$out['channel_delivery']['telegram_waiting_ids'];
    else unset($state['telegram_waiting_ids']);
    $out['bounded_pass_stopped']=!empty($out['bounded_pass_stopped']) || $out['scanned_pairs']<count($roster);
    // READY reports count events in this pass. A finished queue with no
    // events is different from one that could not be inspected. Preserve
    // pending marks, any explicit values and the original result status.
    if($readyMode && $xmlReady && !$out['bounded_pass_stopped'] && $checked===count($queue)){
        $out['channel_delivery']['xml']+=['confirmed'=>[]];
        $out['channel_delivery']['telegram']+=['existing'=>[],'unchanged_terms'=>[],'held'=>[]];
        $ads=$out['telegram_ads']??[];
        if(isset($ads['revision'],$ads['waiting'],$ads['pending']) && empty($ads['unresolved'])
            && empty($ads['feed_unavailable']) && empty($ads['ready_unavailable']) && empty($ads['source_unavailable'])){
            $out['telegram_ads']+=['registered'=>[]];
        }
    }
}

/**
 * Primary Telegram posts only. The caller owns the exclusive writer lock.
 * Unknown results stay fenced. A second generation never retries an edit.
 */

function delivery_recheck_selected_live(array $row,array $state,array $receipt,array $snapshot,array $price,int $until):void {
    $tv=$row['tourvisor_hotel_id'];
    [$xml,$telegram,$all]=TelegramDelivery::read($until);
    $items=array_column($xml['items'],null,'tourvisorHotelId');
    $fresh=price_vitrine_db_snapshot(v2_data_db(),[$tv],time());
    hook_need(price_ready_pass_matches($state,$receipt,hash_file('sha256',__FILE__)) && time()<$receipt['admit_until']
        && $fresh['generation']===$receipt['generation'] && $fresh['source_epoch']===$receipt['source_epoch']
        && ($xml['readyGeneration']??null)===$receipt['generation']
        && count($items)===1589 && count($xml['items'])===1589 && isset($items[$tv],$telegram[$tv],$all[$tv])
        && $telegram[$tv]===$all[$tv] && TelegramDeliveryRoutes::adRoute($tv,$telegram[$tv]['url'])
        && isset($fresh['entries'][$tv]['minimum'])
        && time()+15<$until,'hook_ready_receipt_changed');
    price_vitrine_telegram_item($tv,['snapshot'=>$snapshot,'minimum'=>$price],$items[$tv],$xml['generatedAt'],time());
    price_vitrine_telegram_item($tv,$fresh['entries'][$tv],$items[$tv],$xml['generatedAt'],time());
}

/** Read only the original receipts. Keep their unresolved states and never replay an editor. */
function delivery_historical_binding(array $state,int $tv):?array {
    if(!in_array($tv,[630,1582,2591,66860,68661],true)||($state['schema']??null)!==1)return null;
    try{
        [$key,$max,$mid]=match($tv){
            630=>['commercial-hotel-630-v1','AaHqkMnydfY','917'],
            1582=>['voyage-belek','AaGjdIwhKPk','147'],
            2591=>['commercial-hotel-2591-v1','AaHp6rt9fyg','775'],
            66860=>['commercial-hotel-66860-v1','AaHqRG4QLAY','827'],
            68661=>['commercial-hotel-68661-v1','AaHR2BwWCmU','588'],
        };
        $urls=['max'=>'https://max.ru/channel_anytour/'.$max,'telegram'=>'https://t.me/any_toour/'.$mid];
        $special=$state['tv'.$tv.'_hold']??null;
        $normal=$state['holds'][$tv]??null;
        $telegram=null;
        if($tv===2591||$tv===66860){
            if($special!==null||!is_array($normal)
                ||($normal['reason']??null)!=='partial_write_or_readback_unavailable')return null;
            $op=$normal['operation']??null;
            $at=monitor_hook_preflight_utc_time($normal['created_at']??null);
            if(!is_string($op)||preg_match('/\Acommercial-monitor-price-h'.$tv.'-[a-f0-9]{64}\z/D',$op)!==1
                ||$at===null||$at<strtotime($tv===2591?'2026-12-11T02:30:02Z':'2026-12-14T06:08:53Z'))return null;
            // Bind the entire retained file, including its prefix and trailing newline.
            $raw=hook_read('/var/www/anytoour/data/channel-post-operations/'.$op.'/receipt.jsonl');
            $digest=hash('sha256',$raw);
            $seal=$tv===2591?$digest:hash('sha256',$op.'|'.$digest);
            $child=monitor_hook_parse_journal($raw,$op);
            if(monitor_hook_hold_reason($tv,$normal,$child)!==$normal['reason'])return null;
            $telegram=delivery_historical_button_evidence($tv,$child,$seal);
            if($telegram===null)return null;
        }elseif($tv===68661){
            if($special!==null||!is_array($normal)
                ||($normal['reason']??null)!=='partial_write_or_readback_unavailable')return null;
            $op=$normal['operation']??null;
            $at=monitor_hook_preflight_utc_time($normal['created_at']??null);
            if(!is_string($op)||preg_match('/\Acommercial-monitor-price-h68661-[a-f0-9]{64}\z/D',$op)!==1
                ||$at===null||$at<strtotime('2026-12-15T01:26:06Z'))return null;
            $child=hook_journal($op);
            if(!is_array($child)||monitor_hook_hold_reason($tv,$normal,$child)!==$normal['reason'])return null;
            $post=array_values($child['posts'])[0];$button=$post['button_result']??[];
            if(($post['state']??null)!=='text_edit_returned'||($post['provider_edit_returned']??null)!==true
                ||($post['provider_write_attempts']??null)!==1
                ||($child['monitor_snapshot']['item']['offers'][0]['recordId']??null)!==substr($op,-64)
                ||($button['state']??null)!=='requires_attention'||($button['reason']??null)!=='provider_read_failed'
                ||($button['reconcile_only']??null)!==false||($button['receipt']['request_count']??null)!==2
                ||($button['receipt']['write_attempts']??null)!==0)return null;
        }elseif($tv===630){
            if($normal!==null||$special!==monitor_hook_tv630_proof())return null;
            $op=$special['operation'];$child=hook_journal($op);
            if(!is_array($child)||!monitor_hook_tv630_original_child($child))return null;
            $at=strtotime('2026-12-08T05:17:01Z');
        }else{
            $pending=$special['pending']??[];$proof=$special['proof']??[];
            $op=MONITOR_TV1582_OPERATION;
            $at=monitor_hook_preflight_utc_time($special['verified_at']??null);
            if($normal!==null||$at===null||$at<strtotime('2026-12-01T00:00:00Z')
                ||($pending['operation']??null)!==$op||($pending['tourvisor_hotel_id']??null)!==1582
                ||($pending['phase']??null)!=='post_started'||isset($pending['feed_operation'])
                ||($pending['child_failure']['exit_code']??null)!==2
                ||($pending['child_failure']['error']??null)!=='max_read_failed'
                ||array_keys($proof)!==['replacement_record','child_sha256','max_version','telegram_version']
                ||!price_ready_pass_sha($proof['replacement_record'])||$proof['replacement_record']===substr($op,-64)
                ||$proof['child_sha256']!=='faf19be49c5659c9c4aaa53f17ab47956b3e2c8033f39f29bc35153d51c3a059'
                ||$proof['max_version']!==19357||$proof['telegram_version']!==18662)return null;
            // Bind the entire retained four-line file, never just its prefix.
            $raw=hook_read('/var/www/anytoour/data/channel-post-operations/'.$op.'/receipt.jsonl');
            if(substr_count($raw,"\n")!==4||monitor_tv1582_retained_child_hash($raw)!==$proof['child_sha256'])return null;
            $child=monitor_hook_parse_journal($raw,$op);
            if(($child['manifest_hash']??null)!=='7ad09022bbf0f7a68e652036770f8a3d622b4c6e7aa1a2c548296bc9a63f9770'
                ||($child['posts']['max:voyage-belek']['plan']['publication_id']??null)!==380
                ||($child['posts']['max:voyage-belek']['plan']['message_id']??null)!=='mid.ffffb6caf0606fed01a1a3748c2128f9')return null;
        }
        $b=$child['feed_binding']??null;$post=$child['posts']['max:'.$key]??null;
        if(($state['completed'][$tv]['operation']??null)===$op||($child['operation']??null)!==$op
            ||($child['complete']??false)!==false||($child['configs']??null)!==[]
            ||isset($child['terminal'])||isset($child['feed_operation'])||count($child['posts'])!==($telegram===null?1:2)
            ||!is_array($post)||($telegram===null&&isset($post['receipt']))||($post['plan']['platform']??null)!=='max'
            ||($post['plan']['post_url']??null)!==$urls['max']
            ||($post['plan']['monitor_price']['record_id']??null)!==substr($op,-64)
            ||($b['tourvisor_hotel_id']??null)!==$tv||($b['posts']??null)!==$urls
            ||($b['offer_ids']['telegram']??null)!=='tg_'.$tv||($b['offer_ids']['max']??null)!=='max_'.$tv
            ||($b['destinations']['telegram']??null)!==$urls['telegram'])return null;
        return ['operation'=>$op,'at'=>$at,'feed_binding'=>$b,'key'=>$key,
            'logical_id'=>$tv===1582?'commercial-voyage-belek-1582-v1':$key]+($telegram===null?[]:['telegram'=>$telegram]);
    }catch(RuntimeException|TypeError|JsonException){return null;}
}

/* The editor's old Telegram response is identity evidence only. Neither
 * it nor a failed button read counts as a delivered offer or a retry permit. */
function delivery_historical_button_evidence(int $tv,array $child,string $seal):?array {
    if($tv===2591){
        if($seal!=='5e82812a2164b28a8fd558da078b2e0b1bbdf0812d1a638da59605f2a607edb6'
            ||($child['operation']??null)!=='commercial-monitor-price-h2591-a791a7471d91f67b290d8698c363d96c8d574d29831fb4775009bed6d2eeba56')return null;
        $mid='775';
    }elseif($tv===66860&&$seal==='4f41aaca1dc78b36352921264c307a616604f74f061b8c7c0b6fbc455c1d6b75'){
        $mid='827';
    }else return null;
    $key='commercial-hotel-'.$tv.'-v1';
    $max=$child['posts']['max:'.$key]??[];$r=$max['receipt']??[];
    $tg=$child['posts']['telegram:'.$key]??[];$plan=$tg['plan']??[];
    $response=$tg['provider_response']??[];$msg=$response['data']['result']??[];
    $button=$tg['button_result']??[];$url=$plan['price_link']['url']??null;
    $entities=$plan['price_link']['telegram_entities']??null;
    $kb=$msg['reply_markup']['inline_keyboard']??null;$photo=$plan['photo_signature']??null;
    if(($max['state']??null)!=='confirmed'||($max['plan']['logical_id']??null)!==$key
        ||($r['state']??null)!=='sent'||($r['platform']??null)!=='max'
        ||($r['body_photo_button_verified']??null)!==true||($r['price_link_verified']??null)!==true
        ||!is_string($r['message_id']??null)||$r['message_id']!==($max['plan']['message_id']??null)
        ||!is_int($r['publication_id']??null)||$r['publication_id']!==($max['plan']['publication_id']??null)
        ||!is_int($r['previous_version_id']??null)||$r['previous_version_id']!==($max['plan']['old_version_id']??null)
        ||($tg['state']??null)!=='provider_response_recorded'||isset($tg['receipt'])
        ||($plan['platform']??null)!=='telegram'||($plan['logical_id']??null)!==$key
        ||($plan['post_url']??null)!=='https://t.me/any_toour/'.$mid||($plan['message_id']??null)!==$mid
        ||!is_int($plan['publication_id']??null)||$plan['publication_id']<1
        ||!is_int($plan['old_version_id']??null)||$plan['old_version_id']<1
        ||($response['http']??null)!==200||($response['data']['ok']??null)!==true
        ||(string)($msg['message_id']??'')!==$mid||(string)($msg['chat']['id']??'')!=='-1002262666616'
        ||($msg['chat']['type']??null)!=='channel'||($msg['chat']['username']??null)!=='any_toour'
        ||!is_string($plan['text']??null)||$plan['text']===''||($msg['caption']??null)!==$plan['text']
        ||!is_string($photo)||!str_starts_with($photo,'telegram:')||strlen($photo)<=9
        ||!is_array($msg['photo']??null)||!in_array(substr($photo,9),array_column($msg['photo'],'file_unique_id'),true)
        ||!is_string($url)||!preg_match('~^https://t[.]me/anyru_bot[?]start=p_[A-Za-z0-9_-]{24}$~D',$url)
        ||!is_array($kb)||count($kb)!==1||!is_array($kb[0]??null)||count($kb[0])!==1
        ||($kb[0][0]['text']??null)!=='✈️ Узнать стоимость тура'||($kb[0][0]['url']??null)!==$url
        ||!is_array($entities)||count($entities)!==1||($entities[0]['type']??null)!=='text_link'
        ||($entities[0]['url']??null)!==$url||($msg['caption_entities']??null)!=$entities
        ||($button['publication_id']??null)!==$plan['publication_id']
        ||!is_int($button['version_id']??null)||$button['version_id']<=$plan['old_version_id']
        ||($button['state']??null)!=='requires_attention'||($button['reason']??null)!=='provider_read_failed'
        ||($button['reconcile_only']??null)!==false||($button['receipt']['write_attempts']??null)!==0)return null;
    return ['publication_id'=>$plan['publication_id'],'version_id'=>$button['version_id'],
        'photo'=>['telegram',substr($photo,9)],'button'=>$url];
}

/** Only a newer receipt for the exact publication may follow an old failed read. */
function delivery_historical_same_publication(array $binding,array $r):bool {
    $old=$binding['telegram']??null;
    return $old===null||(($r['publication_id']??null)===$old['publication_id']
        &&is_int($r['previous_version_id']??null)&&$r['previous_version_id']>=$old['version_id']
        &&($r['photo_signature']??null)==='telegram:'.$old['photo'][1]
        &&($r['price_link_url']??null)===$old['button']&&($r['button_url']??null)===$old['button']
        &&($r['price_link_verified']??null)===true&&($r['button_text']??null)==='✈️ Узнать стоимость тура'
        &&($r['logical_id']??null)===$binding['logical_id']&&($r['channel_id']??null)==='-1002262666616'
        &&($r['source_key']??null)==='tg_anytour_msk'&&($r['state']??null)==='sent');
}

/** A special hold by itself can never authorize removal. Require a later
 * completed Telegram-only operation with an actual parent readback mark.
 * Both negative generations and any restoration bind the same immutable
 * hold, completed child and confirmation. No synthetic prior is permitted. */
function delivery_historical_withdrawal_pin(array $state,int $tv,array $binding,int $epoch):?string {
    try{
        $mark=$state['telegram_confirmed'][$tv]??null;
        $at=monitor_hook_preflight_utc_time($mark['at']??null);
        $held=$state['tv'.$tv.'_hold']??$state['holds'][$tv]??null;
        if(!is_array($held)||!is_array($mark)||$at===null||$at>$epoch||$at<=$binding['at']
            ||!price_ready_pass_sha($mark['record_id']??null)||!is_numeric($mark['price']??null)||$mark['price']<=0
            ||monitor_price_time($mark['observed_at']??null)>$at)return null;
        $price=['tourvisor_hotel_id'=>$tv]+$mark;
        if(!delivery_distinct_observation($binding,$binding['at'],$price))return null;
        $complete=hook_journal(monitor_price_operation($price));
        if(!is_array($complete)||($complete['configs']??null)!==[]||isset($complete['feed_operation'])
            ||($complete['feed_binding']??null)!==$binding['feed_binding']
            ||!delivery_completed_current_telegram($binding['feed_binding'],$price,$complete)
            ||array_keys($complete['posts'])!==['telegram:'.$binding['key']]
            ||!delivery_historical_same_publication($binding,$complete['posts']['telegram:'.$binding['key']]['receipt']))return null;
        return tg279Hash([$held,$binding,$mark,$complete]);
    }catch(RuntimeException|TypeError|JsonException){return null;}
}

/** A pending removal fences the address. Only the exact verified blank
 * version can proceed to normal restoration preflight or receipt readback. */
function delivery_historical_restore_slot(array $state,int $tv,array $binding):?array {
    $slot=$state['telegram_withdrawal'][$tv]??null;$intent=$slot['intent']??null;
    if(!is_array($slot)||!price_ready_pass_sha($slot['confirmed']??null)||!price_ready_pass_sha($slot['evidence']??null)
        ||!is_int($slot['registered']??null)||$slot['registered']<1||($intent['kind']??null)!=='primary_withdraw_v1'
        ||($intent['tv']??null)!==$tv||!price_ready_pass_sha($intent['max_hold']??null)
        ||!is_int($intent['at']??null)||$intent['at']>time()
        ||$intent['max_hold']!==delivery_historical_withdrawal_pin($state,$tv,$binding,$intent['at']))return null;
    return $slot;
}

/** Only an active READY pass may consider a separate, newer Telegram observation.
 * The caller still enforces the distinct observation, empty/complete journal,
 * current live XML, original registry, preflight, and writer permit. */
function delivery_historical_telegram_scope(array $state,array $row,array $receipt,Closure $route,?string &$gate):?int {
    $tv=$row['tourvisor_hotel_id']??null;
    if(!in_array($tv,[630,1582,2591,66860,68661],true))return null;
    $gate='historical_max_scope_unverified';
    try{
        if(!defined('PRICE_SEPARATE_VERIFY')||PRICE_SEPARATE_VERIFY!==true
            ||isset($state['pending'])||isset($state['feed_batch'])||isset($state['xml_pending'])
            ||isset($state['telegram_pending'][$tv])||isset($state['telegram_verify'][$tv])
            ||isset($state['telegram_ads']['pending'][$tv])
            ||isset($state['telegram_ads']['held'][$tv])||isset($state['telegram_ads']['declined'][$tv])
            ||($receipt['kind']??null)!=='ready-generation-v2'
            ||!price_ready_pass_matches($state,$receipt,hash_file('sha256',__FILE__)))return null;
        $epoch=delivery_source_epoch($receipt);$deadline=$receipt['deadline']??null;
        if($epoch===null||$epoch>time()||!is_int($deadline)||$deadline>$epoch+900
            ||($receipt['admit_until']??null)!==$deadline-60||time()>=$receipt['admit_until'])return null;
        $binding=delivery_historical_binding($state,$tv);
        if($binding===null||$binding['at']>=$epoch||($row['key']??null)!==$binding['key']
            ||($row['hotel_id']??null)!==$tv||($row['logical_id']??null)!==$binding['logical_id']
            ||($row['posts']??null)!==$binding['feed_binding']['posts']
            ||($row['feed_binding']??null)!==$binding['feed_binding']||$route($row)!==$row
            ||(array_key_exists($tv,$state['telegram_withdrawal']??[])
                && delivery_historical_restore_slot($state,$tv,$binding)===null))return null;
        $gate=null;return $binding['at'];
    }catch(RuntimeException|TypeError|JsonException){return null;}
}

/** Separate verifier only. A complete new Telegram receipt permits readback,
 * never an editor retry, hold release or confirmation of a historical child. */
function delivery_historical_pending(array $state,int $tv,string $url):bool {
    if(!in_array($tv,[630,1582,2591,66860,68661],true))return false;
    try{
        $pending=$state['telegram_pending'][$tv]??null;
        $plan=$pending['plan']??[];$mark=$pending['mark']??[];
        $record=$mark['record_id']??null;
        if(!price_ready_pass_sha($record)||!price_ready_pass_sha($pending['manifest_hash']??null)
            ||!price_ready_pass_sha($pending['receipt_sha256']??null)
            ||($plan['url']??null)!==$url||($plan['mid']??null)!==basename($url)
            ||($pending['operation']??null)!=='commercial-monitor-price-h'.$tv.'-'.$record
            ||!price_ready_pass_sha($plan['old']??null)||!price_ready_pass_sha($plan['target']??null)
            ||!is_int($plan['version_id']??null)||$plan['version_id']<1
            ||($plan['photo'][0]??null)!=='telegram'||!is_string($plan['photo'][1]??null)||$plan['photo'][1]===''
            ||!is_string($plan['button']??null)||$plan['button']==='')return false;
        $binding=delivery_historical_binding($state,$tv);
        $intent=monitor_hook_preflight_utc_time($mark['at']??null);
        $price=['tourvisor_hotel_id'=>$tv]+$mark;
        if($binding===null||$binding['feed_binding']['posts']['telegram']!==$url
            ||$intent===null||$intent<=$binding['at']||$intent>time()||!is_int($pending['until']??null)||$intent>=$pending['until']
            ||!delivery_distinct_observation($binding,$binding['at'],$price))return false;
        if(array_key_exists($tv,$state['telegram_withdrawal']??[])||array_key_exists('withdrawal_pin',$pending)){
            $slot=delivery_historical_restore_slot($state,$tv,$binding);
            if($slot===null||($pending['withdrawal_pin']??null)!==tg279Hash($slot)
                ||$plan['version_id']!==$slot['registered']||$intent<$slot['intent']['at']
                ||!delivery_newer($state['telegram_confirmed'][$tv],$price))return false;
        }
        $child=hook_journal($pending['operation']);
        if(!is_array($child)||($child['manifest_hash']??null)!==$pending['manifest_hash']
            ||($child['feed_binding']??null)!==$binding['feed_binding']||($child['configs']??null)!==[]
            ||!delivery_completed_current_telegram($binding['feed_binding'],$price,$child)||count($child['posts'])!==1)return false;
        $r=$child['posts']['telegram:'.$binding['key']]['receipt']??[];
        $ticket=$state['telegram_verify'][$tv]??null;
        return delivery_historical_same_publication($binding,$r)
            &&($r['state']??null)==='sent'&&($r['logical_id']??null)===$binding['logical_id']
            &&($r['channel_id']??null)==='-1002262666616'&&($r['source_key']??null)==='tg_anytour_msk'
            &&($r['price_link_verified']??null)===true&&($r['price_link_url']??null)===$plan['button']
            &&($r['button_url']??null)===$plan['button']&&($r['button_text']??null)==='✈️ Узнать стоимость тура'
            &&($r['photo_signature']??null)==='telegram:'.$plan['photo'][1]
            &&is_string($r['text']??null)&&hash('sha256',$r['text'])===$plan['target']
            &&($r['text_sha256']??null)===$plan['target']&&($r['previous_version_id']??null)===$plan['version_id']
            &&($r['publication_id']??null)===($plan['publication_id']??null)
            &&($ticket===null||($ticket['pin']??null)===hash('sha256',json_encode([$pending,$child],JSON_THROW_ON_ERROR)));
    }catch(RuntimeException|TypeError|JsonException){return false;}
}

final class TelegramWithdrawal
{
    private const SLOT="\n\n💰 [Минимальная актуальная цена тура — подтвердить перед выпуском]\n[Город вылета · даты · ночи · состав туристов · номер · питание · время проверки]";
    private const CHANNEL='-1002262666616';
    private const LABEL='✈️ Узнать стоимость тура';
    private const ABSENT=['deferred'=>'no_fresh_observation'];
    // SHA-256 of {TVID: [row SHA-256, native URL]} in numeric order. Includes every field
    // of the immutable 1,000 + 43 primary rows, independent of FIFO rotation.
    private const ROSTER='8b22736a1188b998dacb01243071e0998a0bec463aefe327981ba666d1b7b65d';
    private const HISTORICAL=[630,1582,2591,66860,68661];

    private static function pins(?array $roster=null):array
    {
        static $pins=null;
        if($pins!==null)return $pins;
        // A bounded pass may still be restoring an earlier confirmed removal.
        if($roster===null)[$roster]=price_minima_roster(true);
        $verified=[];
        foreach($roster as $row){
            $id=$row['tourvisor_hotel_id']??null;
            tg279Need(is_int($id) && $id>0 && !isset($verified[$id]),'withdraw_scope');
            $verified[$id]=[tg279Hash($row),$row['posts']['telegram']];
        }
        ksort($verified,SORT_NUMERIC);
        tg279Need(count($verified)===1043 && tg279Hash($verified)===self::ROSTER,'withdraw_roster');
        return $pins=$verified;
    }

    /** A public route change never turns a copy into its original. Check
     * the two channel IDs against separate sealed rosters and the active renderer. */
    public static function restoredOriginal(int $tv,string $url):bool
    {
        if(!defined('PRICE_TG_ORIGINALS') || !isset(PRICE_TG_ORIGINALS[$tv])
            || isset(monitor_price_owner_excluded()[$tv]))return false;
        [$copy,$original]=PRICE_TG_ORIGINALS[$tv];
        $s=TelegramDeliveryRoutes::additional()[$tv]??null;
        return ($s['cid']??null)===6 && $s['tv']===$tv && $s['mid']===$copy
            && $s['url']==='https://t.me/anytour/'.$copy && TelegramDeliveryRoutes::all()[$tv]===$s['url']
            && $url==='https://t.me/any_toour/'.$original && (self::pins()[$tv][1]??null)===$url
            && TelegramDeliveryRoutes::adRoute($tv,$url);
    }

    private static function scope(array $roster):array
    {
        $byId=array_column($roster,null,'tourvisor_hotel_id');
        $pins=self::pins($roster);
        tg279Need(count($byId)===1043 && !array_diff_key($pins,$byId),'withdraw_scope');
        $active=array_diff_key($byId,monitor_price_owner_excluded(),array_flip(TelegramPriceRoster::CONFLICTS));
        $additional=TelegramDeliveryRoutes::additional();
        foreach(array_intersect_key($active,$additional) as $tv=>$row)
            if(!self::restoredOriginal($tv,$row['posts']['telegram']))unset($active[$tv]);
        return $active;
    }

    private static function route(array $row):array
    {
        $tv=$row['tourvisor_hotel_id']??null;
        $url=$row['posts']['telegram']??'';
        tg279Need(is_int($tv) && (self::pins()[$tv][0]??null)===tg279Hash($row)
            && preg_match('~^https://t[.]me/any_toour/([1-9][0-9]*)$~D',$url,$m)===1
            && $row['feed_binding']['destinations']['telegram']===$url
            && TelegramDeliveryRoutes::adRoute($tv,$url)
            && (!isset(TelegramDeliveryRoutes::additional()[$tv]) || self::restoredOriginal($tv,$url))
            && !isset(monitor_price_owner_excluded()[$tv]),'withdraw_route');
        return ['tv'=>$tv,'mid'=>(int)$m[1],'cid'=>10,'url'=>$url];
    }

    /** Match monitor_hook_draft's meal-line normalization. Both directions
     * additionally check the entire actual caption outside the price slot. */
    private static function template(array $row):string
    {
        $lines=explode("\n",$row['templates']['telegram']);
        foreach($lines as $i=>$line)if($i>=2&&preg_match('/all\s*inclusive|вс[её]\s+включено/iu',$line))unset($lines[$i]);
        return preg_replace('/\n{3,}/',"\n\n",implode("\n",$lines));
    }

    private static function emptyText(array $row):string
    {
        $text=str_replace(self::SLOT,'',self::template($row),$count);
        tg279Need($count===1 && trim($text)!=='' && tg279Units($text)<=1024
            && !preg_match('/Цена найдена мониторингом|💰|₽|Вылет из Москвы/u',$text),'withdraw_caption');
        return $text;
    }

    private static function available(int $tv,array $state):bool
    {
        if(($state['telegram_ads']['scope']??null)!==TelegramDeliveryRoutes::digest()
            || isset($state['pending'])||isset($state['feed_batch'])||isset($state['xml_pending']))return false;
        if(in_array($tv,self::HISTORICAL,true)){
            if(!is_array($state['telegram_confirmed'][$tv]??null)||delivery_historical_binding($state,$tv)===null)return false;
        }elseif(array_key_exists('tv'.$tv.'_hold',$state))return false;
        elseif(array_key_exists($tv,$state['holds']??[]) && !in_array($tv,[342,22940,37165],true)
            && (($state['holds'][$tv]['reason']??null)!=='unconfirmed_provider_attempt_unchanged'
                || !is_array($state['telegram_confirmed'][$tv]??null)))return false;
        foreach(['telegram_pending','telegram_verify'] as $name)
            if(array_key_exists($tv,$state[$name]??[]))return false;
        $ads=$state['telegram_ads'];
        foreach(['held','pending','confirmed','previous','declined'] as $name){
            if(!array_key_exists($tv,$ads[$name]??[]))continue;
            // A hold on another physical publication is not a receipt for
            // this one. Do not clear, replay or advance the copy's records.
            if(!self::restoredOriginal($tv,TelegramDeliveryRoutes::publicMap()[$tv]??''))return false;
            $copy=TelegramDeliveryRoutes::additional()[$tv];
            $record=$ads[$name][$tv];
            if($name==='held'){
                if(!is_string($record) || !preg_match('/^[a-z0-9_]{1,60}$/D',$record))return false;
                continue;
            }
            if(!is_array($record) || ($record['url']??null)!==$copy['url']
                || ($record['mid']??$copy['mid'])!==$copy['mid'])return false;
            if($name==='previous' && !array_key_exists('publication_id',$record)){
                // Legacy copy history is indexed by hotel and URL. It never
                // supplies proof for the original channel-10 publication.
                if(($record['hotel']??null)!==$tv || ($record['state']??null)!=='verified'
                    || ($record['platform']??null)!=='telegram' || !$copy['previous_price']
                    || ($record['next_hash']??null)!==$copy['text'])return false;
            }elseif(($record['tv']??null)!==$tv || ($record['publication_id']??null)!==$copy['publication'])return false;
        }
        return true;
    }

    /* Historical holds require a later completed Telegram-only journal and
     * confirmation. Other eligible holds must be the original MAX-only ones. */
    private static function holdPin(array $row,array $state,int $epoch,?array $price=null):?string
    {
        $tv=$row['tourvisor_hotel_id'];
        if(in_array($tv,self::HISTORICAL,true)){
            $binding=delivery_historical_binding($state,$tv);
            tg279Need($binding!==null && $binding['feed_binding']===$row['feed_binding']
                && ($price===null || (delivery_distinct_observation($binding,$binding['at'],$price)
                    && delivery_newer($state['telegram_confirmed'][$tv]??null,$price))),'withdraw_hold');
            $pin=delivery_historical_withdrawal_pin($state,$tv,$binding,$epoch);
            tg279Need($pin!==null,'withdraw_hold');
            return $pin;
        }
        if(!array_key_exists($tv,$state['holds']??[]))return null;
        $h=$state['holds'][$tv];$op=$h['operation']??null;
        tg279Need(($h['reason']??null)==='unconfirmed_provider_attempt_unchanged'
            && is_string($op) && preg_match('/^commercial-monitor-price-h'.$tv.'-[a-f0-9]{64}$/D',$op)===1
            && ($state['completed'][$tv]['operation']??null)!==$op,'withdraw_hold');
        $child=hook_journal($op);
        $at=$child===null?null:delivery_independent_original_proof($tv,$h,$child);
        tg279Need($at!==null && $at<$epoch && $child['feed_binding']===$row['feed_binding']
            && count($child['posts'])===1 && !isset($child['channel_delivery'])
            && ($price===null || delivery_distinct_observation($h,$at,$price)),'withdraw_hold');
        $post=array_values($child['posts'])[0];
        tg279Need($post['plan']['platform']==='max' && ($post['provider_write_attempts']??null)===1
            && !array_key_exists('receipt',$post) && in_array($post['state']??null,['edit_started','text_edit_returned'],true)
            && $post['edit_request_start_ms']<($at+1)*1000,'withdraw_hold');
        // The three previously admitted rows can predate parent marks. For
        // every other old MAX-only hold require a later, completed original.
        if(!in_array($tv,[342,22940,37165],true)){
            $pin=delivery_historical_withdrawal_pin($state,$tv,['operation'=>$op,'at'=>$at,
                'key'=>$row['key'],'feed_binding'=>$row['feed_binding']],$epoch);
            tg279Need($pin!==null,'withdraw_hold');
            return $pin;
        }
        return tg279Hash($h); // includes the verified digest of the complete child journal
    }

    /** No unpriced, missing or broken input is interchangeable with an explicit negative. */
    private static function feed(array $s,array $projection,?array $expected,int $now):array
    {
        [$snapshot,$tg,$all]=$projection;
        $id=$s['tv'];$items=array_column($snapshot['items'],null,'tourvisorHotelId');
        $item=$items[$id]??null;
        tg279Need(count($items)===1589 && count($snapshot['items'])===1589 && is_array($item)
            && ($item['state']??null)===($expected===null?'no_fresh_observation':'observed')
            && tg279Epoch($snapshot['generatedAt'])>=$now-120 && tg279Epoch($snapshot['generatedAt'])<=$now+60,'withdraw_xml');
        $offer=TelegramPricePreview::checkFeeds($s,$item,$tg[$id],$all[$id],$snapshot['revision'],$snapshot['generatedAt'],$now);
        if($expected!==null){
            $ready=price_vitrine_telegram_item($id,$expected,$item,$snapshot['generatedAt'],$now);
            tg279PlainRoom($ready['offers'][0]['roomType']);
            tg279Need($offer!==null && $expected['minimum']['record_id']===$offer['recordId'],'withdraw_offer');
        }else tg279Need($offer===null,'withdraw_not_empty');
        return $tg[$id];
    }

    /** Public rendering and registry must agree before the edit and again before completion. */
    private static function current(array $s,array $p,array $db,string $html,array $entities):array
    {
        $snap=$p['snapshot'];$mid=(string)$s['mid'];$raw=$snap['raw_body'];
        $url=ChannelPostButtonTransport::buttonUrl($p);
        $public=TelegramFastfillPublic::read($html,$mid,$url,self::LABEL);
        $media=hook_attempt_photo($snap);
        tg279Need($p['project_key']==='anytour' && $p['platform']==='telegram' && $p['state']==='sent'
            && $p['bot_key']==='anyru_bot' && $p['source_key']==='tg_anytour_msk' && (string)$p['channel_id']===self::CHANNEL
            && $p['external_message_id']===$mid && $snap['post_url']===$s['url'] && $snap['format']==='native'
            && $p['start_payload']===$db['start_payload'] && $url==='https://t.me/anyru_bot?start='.$p['start_payload']
            && (int)$db['publication_id']===(int)$p['publication_id'] && (int)$db['version_id']===(int)$p['version_id']
            && (int)$p['publication_id']!==(TelegramDeliveryRoutes::additional()[$s['tv']]['publication']??0)
            && $db['state']==='sent' && (string)$db['busy']==='0' && $db['platform']==='telegram'
            && (string)$db['channel_id']===self::CHANNEL && (int)$db['post_channel_id']===10
            && (string)$db['external_message_id']===$mid && (string)$db['channel_active']==='1'
            && (string)$db['config_version']==='2' && (string)$db['source_active']==='1' && (string)$db['channel_source']===(string)$db['source_id']
            && $db['source_key']==='tg_anytour_msk' && $db['button_text']===self::LABEL
            && $db['bot_url']==='https://t.me/anyru_bot' && $db['canonical_bot_username']==='anyru_bot'
            && $db['bot_key']==='anyru_bot' && empty($p['claim_token']) && empty($p['claimed_at'])
            && $snap===json_decode($db['snapshot_json'],true,64,JSON_THROW_ON_ERROR)
            && ($snap['metadata']['capability']??null)==='supported' && empty($snap['metadata']['media_group_id'])
            && ($media[0]??null)==='telegram' && !isset($raw['media_group_id']) && !isset($raw['forward_origin'])
            && empty($raw['has_media_spoiler']) && empty($raw['show_caption_above_media'])
            && $raw['message_id']===$s['mid'] && (string)$raw['chat']['id']===self::CHANNEL
            && $raw['chat']['type']==='channel' && $raw['chat']['username']==='any_toour'
            && in_array($media[1],array_column($raw['photo'],'file_unique_id'),true)
            && $snap['text']===$public['caption'] && $raw['caption']===$snap['text']
            && tg279Canonical($entities)===tg279Canonical($public['caption_entities'])
            && tg279Canonical($entities)===tg279Canonical($snap['markup']) && ($raw['caption_entities']??[])===$snap['markup']
            && ChannelPostIncomingAdapter::containsOnlyButton($snap,$url,self::LABEL)
            && tg279Canonical($snap['keyboard'][0])===[['text'=>self::LABEL,'url'=>$url]]
            && $raw['reply_markup']===['inline_keyboard'=>$snap['keyboard']],'withdraw_current');
        return [$public['photo'],$media[1]];
    }

    /** Rebuild the OLD offer using its historical generation and 24/36h policy only. */
    private static function prior(array $row,array $s,array $prior,?array $mark,int $at):array
    {
        $tv=$s['tv'];$snap=$prior['monitor_snapshot'];
        $min=monitor_price_observation($snap,$tv,monitor_price_time($snap['generatedAt']),false);
        $entry=$prior['posts']['telegram:'.$row['key']]??[];
        $r=$entry['receipt']??[];$tpl=$row['templates']['telegram'];
        $text=monitor_hook_draft($tpl,$min);
        $terms=TelegramPricePreview::terms($text,true);
        $blank=str_replace("\n\n".$terms,'',$text,$n);
        tg279Need($n===1 && $blank===self::emptyText($row)
            && monitor_price_time($min['observed_at'])+129600<=$at
            && ($prior['complete']??false)===true && !isset($prior['terminal'])
            && $prior['operation']===monitor_price_operation($min)
            && ($prior['feed_binding']===$row['feed_binding']
                || (self::restoredOriginal($tv,$s['url']) && monitor_hook_receipt_feed_binding_matches($prior['feed_binding'],$row)))
            && price_ready_pass_sha($prior['manifest_hash']??null) && ($entry['state']??null)==='confirmed'
            && ($r['platform']??null)==='telegram' && $r['logical_id']===$row['logical_id']
            && (!array_key_exists('provider_write_attempts',$entry)||$entry['provider_write_attempts']===1) && ($entry['plan']['platform']??null)==='telegram'
            && ($entry['plan']['publication_id']??null)===$r['publication_id']
            && ($entry['plan']['old_version_id']??null)===$r['previous_version_id']
            && ($entry['plan']['post_url']??null)===$s['url'] && ($entry['plan']['message_id']??null)===(string)$s['mid']
            && ($entry['plan']['text']??null)===$text && ($entry['plan']['photo_signature']??null)===$r['photo_signature']
            && ($entry['plan']['monitor_price']??null)===$min
            && $r['message_id']===(string)$s['mid'] && $r['post_url']===$s['url'] && $r['channel_id']===self::CHANNEL
            && $r['state']==='sent' && $r['body_photo_button_verified']===true && $r['existing_message_reused']===true
            && $r['source_key']==='tg_anytour_msk' && $r['monitor_price']===$min
            && $r['price_link_verified']===true && $r['price_link_url']===$r['button_url'] && $r['button_text']===self::LABEL
            && $r['text']===$text && $r['text_sha256']===hash('sha256',$text)
            && is_int($r['version_id']) && $r['version_id']>$r['previous_version_id'] && $r['previous_version_id']>0
            && is_int($r['publication_id']) && $r['publication_id']>0,'withdraw_history');
        // The composite journal predates telegram_confirmed for some posts.
        // Require the original successful Telegram response in either case.
        $reply=$entry['provider_response']??[];
        $message=$reply['data']['result']??null;
        $link=monitorEditorPriceLink($r['text'],'telegram',$r['button_url']);
        tg279Need(($reply['http']??null)===200 && ($reply['data']['ok']??null)===true
            && ($reply['transport_error']??false)===false && is_array($message)
            && ($message['message_id']??null)===$s['mid'] && (string)($message['chat']['id']??'')===self::CHANNEL
            && ($message['chat']['type']??null)==='channel' && ($message['chat']['username']??null)==='any_toour'
            && ($entry['plan']['price_link']['url']??null)===$r['button_url']
            && monitorEditorPriceLinkVerified('telegram',$message,$text,$link),'withdraw_original_reply');
        $original=ChannelPostIncomingAdapter::telegramSnapshot($message);
        tg279Need(is_array($original) && $original['post_url']===$s['url']
            && hook_attempt_photo($original)===['telegram',substr($r['photo_signature'],9)]
            && ChannelPostIncomingAdapter::containsOnlyButton($original,$r['button_url'],self::LABEL),'withdraw_original_message');
        if($mark!==null)foreach(['record_id','observed_at','price'] as $k)
            tg279Need(($mark[$k]??null)===$min[$k],'withdraw_confirmation');
        return $r;
    }

    private static function db(array $s):array
    {
        return TelegramDeliveryStore::records(ConversationDb::connection(),[$s['tv']=>$s])[$s['tv']][0];
    }

    private static function source(int $tv,array $receipt,array $expected,string $revision):void
    {
        $xml=HotelOfferFeed::snapshot(10,true);
        $items=array_column($xml['items'],null,'tourvisorHotelId');
        tg279Need(count($xml['items'])===1589 && count($items)===1589 && ($items[$tv]['tourvisorHotelId']??null)===$tv,
            'withdraw_live_route');
        if($expected===self::ABSENT){
            tg279Need(($items[$tv]['state']??null)==='no_fresh_observation' && ($items[$tv]['offers']??null)===[],
                'withdraw_live_unread');
        }else price_vitrine_telegram_item($tv,$expected,$items[$tv],$xml['generatedAt'],time());
        $fresh=price_vitrine_db_snapshot(v2_data_db(),[$tv],time());
        tg279Need($fresh['generation']===$receipt['generation'] && $fresh['source_epoch']===$receipt['source_epoch']
            && $xml['revision']===$revision,'withdraw_moved');
        if($expected===self::ABSENT)tg279Need(($fresh['entries'][$tv]??null)===self::ABSENT,'withdraw_moved');
        else price_vitrine_telegram_item($tv,$fresh['entries'][$tv]??null,$items[$tv],$xml['generatedAt'],time());
    }

    private static function plan(array $s,array $row,array $state,array $pair,array $registryRow,
        array $p,array $prior,string $html):array
    {
        $tv=$s['tv'];[$first,$last]=$pair;
        tg279Need($first['generation']!==$last['generation'] && $first['epoch']<$last['epoch']
            && $first['receipt']!==$last['receipt'] && $first['epoch']>0 && $last['epoch']<=time(),'withdraw_absence');
        $r=self::prior($row,$s,$prior,$state['telegram_confirmed'][$tv]??null,$first['epoch']);
        tg279Need(!array_key_exists($tv,$state['telegram_confirmed']??[]) || is_array($state['telegram_confirmed'][$tv]),
            'withdraw_confirmation');
        $link=monitorEditorPriceLink($r['text'],'telegram',$r['button_url']);
        [$photo,$media]=self::current($s,$p,$registryRow,$html,$link['telegram_entities']);
        $meta=$p['snapshot']['metadata'];
        tg279Need(monitor_hook_telegram_caption_allowed($p,$row,'telegram',$prior)
            && (int)$p['version_id']===$r['version_id'] && (int)$p['publication_id']===$r['publication_id']
            && $p['snapshot']['text']===$r['text'] && $r['photo_signature']==='telegram:'.$media
            && ChannelPostButtonTransport::buttonUrl($p)===$r['button_url']
            && ($meta['monitor_price_record_id']??null)===$r['monitor_price']['record_id']
            && ($meta['monitor_price_observed_at_relative']??null)===$r['monitor_price']['observed_at']
            && ($meta['monitor_price_basis']??null)==='scheduled_monitor_result','withdraw_history');
        $plan=$s+['kind'=>'primary_withdraw_v1','publication_id'=>$r['publication_id'],'version_id'=>$r['version_id'],
            'photo'=>$photo,'media'=>$media,'source_hash'=>tg279Source($s,$registryRow,$photo),
            'caption'=>self::emptyText($row),'caption_entities'=>[],'reply_markup'=>['inline_keyboard'=>$p['snapshot']['keyboard']],
            'previous'=>$r['monitor_price']['record_id'],'previous_hash'=>tg279Hash($prior),'before'=>$r['text_sha256'],
            'pair'=>$pair,'source_event_id'=>'withdraw-v1:'.$tv.':'.$r['version_id'].':'.$r['monitor_price']['record_id']];
        return $plan+['hash'=>tg279Hash($plan)];
    }

    /** The only network mutation. Both journal checkpoints precede any registration.
     * Exceptions after intent never release the post or start a second request. */
    private static function write(array $row,array $s,array $plan,array $db,ChannelPostRegistryService $registry,
        array &$state,$lock,array &$out,Closure $pace,int $deadline,array $receipt):void
    {
        $tv=$s['tv'];$intent=['kind'=>'primary_withdraw_v1','tv'=>$tv,'plan'=>$plan['hash'],
            'receipt'=>$receipt['receipt_sha256'],'at'=>time()];
        tg279Need(!array_key_exists($tv,$state['telegram_withdrawal']??[]) && self::available($tv,$state),
            'withdraw_attempted');
        if(isset($plan['pair'][1]['max_hold']))$intent['max_hold']=$plan['pair'][1]['max_hold'];
        $slot=&$state['telegram_withdrawal'][$tv];
        $slot=['intent'=>$intent];
        hook_append($lock,$state);
        try{
            TelegramDeliveryStore::assertCurrent($s,$db,$plan,self::db($s));
            tg279Need(self::holdPin($row,$state,$plan['pair'][0]['epoch'])===($intent['max_hold']??null),'withdraw_hold');
            self::source($tv,$receipt,self::ABSENT,$plan['pair'][1]['revision']);
            TelegramDeliveryStore::assertCurrent($s,$db,$plan,self::db($s));
            tg279Need(time()+55<$deadline,'withdraw_expired');
        }catch(RuntimeException|TypeError|JsonException $error){
            // No provider call began. Release only this just-created intent.
            unset($state['telegram_withdrawal'][$tv]);
            hook_append($lock,$state);
            if(str_ends_with($error->getMessage(),'_stop'))throw $error;
            $out['telegram_withdrawal']['deferred'][]=$tv;return;
        }
        try{
            $start=hrtime(true);
            try{
                $reply=price_editor_tg('editMessageCaption',['chat_id'=>self::CHANNEL,'message_id'=>$s['mid'],
                    'caption'=>$plan['caption'],'caption_entities'=>'[]','reply_markup'=>json_encode($plan['reply_markup'],JSON_THROW_ON_ERROR)]);
            }finally{$pace(true,$start);}
        }catch(Throwable){$reply=['http'=>0,'data'=>[],'transport_error'=>true];}
        [$slot['evidence']]=TelegramDeliveryStore::evidence($intent,[$plan,$reply]);
        hook_append($lock,$state);
        try{
            $message=TelegramDeliveryStore::checkedMessage($s,$plan,$reply);
            tg279Need($message['edit_date']>=$intent['at']-2 && $message['edit_date']<=$intent['at']+60,'withdraw_clock');
            TelegramDeliveryStore::assertCurrent($s,$db,$plan,self::db($s));
            $slot['registered']=TelegramDeliveryStore::register($registry,$s,$db,$plan,$reply,$intent['at']*1000);
            $out['telegram_withdrawal']['registered'][]=$tv;
            unset($state['telegram_negative'][$tv]);
        }catch(RuntimeException|TypeError|JsonException){
            $retry=$reply['data']['parameters']['retry_after']??60;
            $wait=is_int($retry)&&$retry>0?$retry:60;
            $state['telegram_retry_until']=$wait>=PHP_INT_MAX-time()?PHP_INT_MAX:time()+$wait+1;
            $out['telegram_withdrawal']['unresolved'][]=$tv;
        }
        hook_append($lock,$state);
    }

    /** Verify the durable reply against its source and current version. No provider write or registration. */
    private static function proof(array $row,array $s,array $slot,array $state,ChannelPostRegistryService $registry):array
    {
        $tv=$s['tv'];$intent=$slot['intent'];
        tg279Need(isset($slot['evidence']) && $intent['tv']===$tv
            && $intent['kind']==='primary_withdraw_v1','withdraw_pending');
        [$digest,[$plan,$response]]=TelegramDeliveryStore::evidence($intent);
        tg279Need($slot['evidence']===$digest && $plan['hash']===$intent['plan']
            && array_intersect_key($plan,$s)===$s && $plan['kind']==='primary_withdraw_v1'
            && $plan['caption']===self::emptyText($row) && $plan['caption_entities']===[]
            && $plan['pair'][1]['receipt']===$intent['receipt'] && $plan['pair'][1]['epoch']<=$intent['at']
            && ($plan['pair'][0]['max_hold']??null)===($intent['max_hold']??null)
            && ($plan['pair'][1]['max_hold']??null)===($intent['max_hold']??null)
            && self::holdPin($row,$state,$plan['pair'][0]['epoch'])===($intent['max_hold']??null)
            && $plan['pair'][0]['epoch']<$plan['pair'][1]['epoch']
            && $plan['pair'][0]['generation']!==$plan['pair'][1]['generation'],'withdraw_evidence');
        $message=TelegramDeliveryStore::checkedMessage($s,$plan,$response);
        $prior=hook_journal('commercial-monitor-price-h'.$tv.'-'.$plan['previous']);
        tg279Need(is_array($prior) && $plan['previous_hash']===tg279Hash($prior),'withdraw_journal');
        $r=self::prior($row,$s,$prior,$state['telegram_confirmed'][$tv]??null,$plan['pair'][0]['epoch']);
        $origin=hook_original_proofs($row,true)['telegram'];
        $db=self::db($s);
        $p=$registry->resolveToken('anytour','telegram','anyru_bot',$db['start_payload']);
        $snap=$p['snapshot'];$meta=$snap['metadata'];
        // Registration may have committed just before losing its checkpoint.
        // Accept an existing matching version only, never issue a second registration.
        if(!array_key_exists('registered',$slot) && !isset($slot['confirmed']))$slot['registered']=(int)$p['version_id'];
        tg279Need((int)$origin['publication_id']===$plan['publication_id'] && (string)$origin['message_id']===(string)$s['mid']
            && $r['publication_id']===$plan['publication_id'] && $r['version_id']===$plan['version_id']
            && $r['text_sha256']===$plan['before'] && $r['button_url']===ChannelPostButtonTransport::buttonUrl($p)
            && $r['photo_signature']==='telegram:'.$plan['media'] && $r['monitor_price']['record_id']===$plan['previous']
            && $plan['publication_id']===(int)$p['publication_id'] && $slot['registered']===(int)$p['version_id']
            && is_int($slot['registered']) && $slot['registered']>$plan['version_id']
            && ($meta['source_event_id']??null)===$plan['source_event_id']
            && $meta['observation_kind']==='authorized_admin_content_edit'
            && !array_key_exists('monitor_price_record_id',$meta) && !array_key_exists('monitor_price_basis',$meta)
            && !array_key_exists('monitor_price_observed_at_relative',$meta)
            && $message['edit_date']>=$intent['at']-2 && $message['edit_date']<=$intent['at']+60 && $message===$snap['raw_body']
            && $snap['text']===$plan['caption'],'withdraw_changed');
        [$photo,$media]=self::current($s,$p,$db,TelegramDeliveryStore::page($s),[]);
        tg279Need($photo===$plan['photo'] && $media===$plan['media'] && self::db($s)===$db,'withdraw_changed');
        return [$p,tg279Hash($db),$plan['pair'][1],$plan['previous']];
    }

    /** Called only in the locked READY writer. A withdrawn row never falls back to normal admission. */
    public static function restore(array $row,array $state,array $receipt,array $snapshot,array $price,
        ChannelPostRegistryService $registry,int $until):array
    {
        $s=self::route($row);$tv=$s['tv'];$slot=$state['telegram_withdrawal'][$tv];
        tg279Need(self::available($tv,$state) && isset($slot['confirmed']) && price_ready_pass_matches($state,$receipt,hash_file('sha256',__FILE__))
            && time()+75<$until && $receipt['receipt_sha256']!==$slot['intent']['receipt']
            && monitor_price_observation($snapshot,$tv,time())===$price,'withdraw_restore');
        [$p,$pin,$negative,$previous]=self::proof($row,$s,$slot,$state,$registry);
        // A new observation can arrive while Telegram is committing the removal.
        // Compare with the last empty source, not a later provider clock.
        $observed=monitor_price_time($price['observed_at']);
        tg279Need($slot['confirmed']===$pin && $receipt['generation']!==$negative['generation']
            && $receipt['source_epoch']>$negative['epoch'] && $price['record_id']!==$previous
            && $observed>=$negative['epoch'] && $observed<=time(),'withdraw_old_observation');
        $entry=['snapshot'=>$snapshot,'minimum'=>$price];
        $xml=self::feed($s,TelegramDelivery::read($until),$entry,time());
        $candidate=monitor_hook_draft($row['templates']['telegram'],$price);
        tg279Need($candidate===str_replace(self::SLOT,"\n\n".$xml['block'],self::template($row))
            && tg279Units($candidate)<=1024 && $p['snapshot']['text']===self::emptyText($row),'withdraw_terms');
        return [$p,$xml['revision']];
    }

    /** Last read between the ordinary permit and the ordinary child intent. */
    public static function beforeRestore(int $tv,array $state,array $receipt,array $snapshot,array $price,
        string $revision,array $row,int $until):string
    {
        $s=self::route($row);
        $slot=$state['telegram_withdrawal'][$tv];
        tg279Need(self::holdPin($row,$state,$receipt['source_epoch'],$price)===($slot['intent']['max_hold']??null),'withdraw_hold');
        self::source($tv,$receipt,['snapshot'=>$snapshot,'minimum'=>$price],$revision);
        tg279Need($tv===$s['tv'] && $slot['confirmed']===tg279Hash(self::db($s))
            && time()+65<min($until,monitor_price_time($price['offer']['expiresAt'])),'withdraw_moved');
        return tg279Hash($slot);
    }

    public static function run(array $roster,array $entries,array &$state,$lock,array &$out,array $receipt,
        Closure $permit,string $installed,Closure $pace,int $until):void
    {
        tg279Need(is_resource($lock) && price_ready_pass_matches($state,$receipt,hash_file('sha256',__FILE__))
            && count($entries)===1581 && count($roster)===1043 && $until<=$receipt['admit_until']
            && ($out['ready_plan_sha256']??null)===$receipt['record_marks_sha256']
            && ($out['vitrine_generation']??null)===$receipt['generation'],'withdraw_scope');
        $rows=self::scope($roster);
        // Verify outstanding operations before considering new removals. A
        // change to an unrelated row must not create another write attempt.
        $rows=array_intersect_key($rows,$state['telegram_withdrawal']??[])+$rows;
        if(!array_intersect_key($state['telegram_withdrawal']??[],$rows) && empty($state['telegram_negative'])
            && !array_filter(array_intersect_key($entries,$rows),static fn($entry)=>$entry===self::ABSENT))return;
        $registry=new ChannelPostRegistryService(ConversationDb::connection());
        $previous=$state['ready_cycle_previous']??null;
        $old=$state['telegram_negative']??[];$state['telegram_negative']=[];
        $projection=null;
        foreach($rows as $tv=>$row){
            if(!array_key_exists($tv,$state['telegram_withdrawal']??[]) && ($entries[$tv]??null)!==self::ABSENT)continue;
            if(time()+75>=$until || delivery_telegram_blocked($state,$out,time()))break;
            if(!self::available($tv,$state)){
                if(($entries[$tv]??null)===self::ABSENT)$out['telegram_withdrawal']['blocked'][]=$tv;
                continue;
            }
            $s=self::route($row);
            if(array_key_exists($tv,$state['telegram_withdrawal']??[])){
                $slot=$state['telegram_withdrawal'][$tv];
                if(isset($slot['confirmed']))continue;
                try{
                    [$verified,$pin]=self::proof($row,$s,$slot,$state,$registry);
                }catch(RuntimeException|TypeError|JsonException $error){
                    if(str_ends_with($error->getMessage(),'_stop'))throw $error;
                    $out['telegram_withdrawal']['pending'][$tv]=delivery_reason($error);continue;
                }
                $state['telegram_withdrawal'][$tv]['registered']=(int)$verified['version_id'];
                $state['telegram_withdrawal'][$tv]['confirmed']=$pin;
                hook_append($lock,$state);
                $out['telegram_withdrawal']['confirmed'][]=$tv;
                continue;
            }
            try{
                $hold=self::holdPin($row,$state,$receipt['source_epoch']);
                if($projection===null || tg279Epoch($projection[0]['generatedAt'])<time()-90)
                    $projection=TelegramDelivery::read($until);
                $xml=self::feed($s,$projection,null,time());
                $now=['generation'=>$receipt['generation'],'epoch'=>$receipt['source_epoch'],
                    'revision'=>$xml['revision'],'receipt'=>$receipt['receipt_sha256']];
                if($hold!==null)$now['max_hold']=$hold;
                $state['telegram_negative'][$tv]=$now;
                $before=$old[$tv]??null;
                if(!$before || ($before['max_hold']??null)!==$hold
                    || !in_array($previous['state']??null,['completed','partial'],true)
                    || $previous['id']!==price_ready_pass_slot($previous['receipt'])
                    || $before['receipt']!==$previous['receipt']['receipt_sha256']
                    || $before['generation']!==$previous['receipt']['generation']
                    || $before['epoch']!==$previous['receipt']['source_epoch']
                    || $before['generation']===$now['generation'] || $before['epoch']>=$now['epoch'])continue;
                $pace(false);
                $db=self::db($s);
                $prior=null;
                $p=hook_context($row,$registry,null,true,$prior)['telegram'];
                $identity=ChannelPostRuntime::identity('telegram');
                tg279Need(is_array($prior) && ($identity['project_key']??null)==='anytour'
                    && ($identity['bot_key']??null)==='anyru_bot' && ($identity['bot_url']??null)==='https://t.me/anyru_bot'
                    && $registry->resolveToken('anytour','telegram','anyru_bot',$db['start_payload'])===$p,
                    'withdraw_missing_prior');
                $plan=self::plan($s,$row,$state,[$before,$now],$db,$p,$prior,TelegramDeliveryStore::page($s));
                tg279Need(TelegramDeliveryStore::checkChannel($registry,$s,$db)===null,'withdraw_channel');
            }catch(RuntimeException|TypeError|JsonException $error){
                if($error->getMessage()==='hook_route_feed_unavailable_stop'){
                    $out['telegram_withdrawal']['feed_unavailable']=true;break;
                }
                if(str_ends_with($error->getMessage(),'_stop'))throw $error;
                $out['telegram_withdrawal']['skipped'][$tv]=delivery_reason($error);continue;
            }
            $approval=null;$deadline=min($until,$permit($approval));
            tg279Need(($approval['telegram_ads']??null)===true && ($approval['feed55_approved']??null)===true
                && hook_runtime()===$installed,'withdraw_permit');
            if(time()+65>=$deadline)break;
            self::write($row,$s,$plan,$db,$registry,$state,$lock,$out,$pace,$deadline,$receipt);
        }
        hook_append($lock,$state);
        $out['telegram_withdrawal']['watching']=count($state['telegram_negative']);
    }
}

// A recorded refusal is not an empty intent. Retain all three original child
// records verbatim and quarantine this operation in the parent, never confirm it.
function delivery_refused_429_plan(array $state,int $tv,string $url,string $raw,int $mtime,int $now,Closure $readOld):?array {
    if(!str_ends_with($raw,"\n")||substr_count($raw,"\n")!==3||isset($state['pending'])||isset($state['feed_batch'])||isset($state['xml_pending'])
        ||!is_int($state['telegram_retry_until']??0)||($state['telegram_retry_until']??0)>$now)return null;
    try{
        $p=$state['telegram_pending'][$tv]??null;$op=$p['operation']??null;$mark=$p['mark']??[];$plan=$p['plan']??[];
        if(!is_array($p)||array_keys($p)!==['operation','manifest_hash','receipt_sha256','plan','mark','until']
            ||!delivery_pending_operation_matches($tv,$p)||!is_int($p['until'])||$p['until']>=$now
            ||!preg_match('/^[a-f0-9]{64}$/D',$p['receipt_sha256'])||isset($state['tv'.$tv.'_hold'])
            ||array_key_exists($op,$state['telegram_quarantine']??[])||array_key_exists($op,$state['telegram_abandoned']??[]))return null;
        if(($state['holds'][$tv]['operation']??null)===$op||($state['completed'][$tv]['operation']??null)===$op
            ||($state['telegram_confirmed'][$tv]['record_id']??null)===$mark['record_id'])return null;
        foreach(['telegram_verify','telegram_withdrawal'] as $field)
            if(array_key_exists($tv,$state[$field]??[]))return null;
        [$first,$second,$third]=explode("\n",$raw);
        $base=monitor_hook_no_write_prefix($first."\n",$op)['state'];
        $intent=json_decode($second,true,64,JSON_THROW_ON_ERROR);
        $last=json_decode($third,true,64,JSON_THROW_ON_ERROR);
        if(array_keys($base)!==['operation','manifest_hash','configs','posts','monitor_snapshot','feed_binding']
            ||$base['manifest_hash']!==$p['manifest_hash']||($base['feed_binding']['posts']['telegram']??null)!==$url
            ||($plan['url']??null)!==$url||$url===''||!is_int($plan['publication_id']??null)||$plan['publication_id']<=0
            ||!is_int($plan['version_id']??null)||$plan['version_id']<=0||!preg_match('/^[a-f0-9]{64}$/D',$plan['old']??'')
            ||!preg_match('/^[a-f0-9]{64}$/D',$plan['target']??'')||$plan['old']===$plan['target']
            ||!is_string($plan['mid']??null)||!is_string($plan['button']??null)||!is_array($plan['photo']??null))return null;
        $s=$base['monitor_snapshot'];$price=monitor_price_observation($s,$tv,monitor_price_time($s['generatedAt']),false);
        if($price['record_id']!==$mark['record_id']||$price['observed_at']!==($mark['observed_at']??null)
            ||$price['price']!==($mark['price']??null))return null;
        if(!is_array($intent['posts']??null)||count($intent['posts'])!==1)return null;
        $key=array_key_first($intent['posts']);$post=$intent['posts'][$key];$edit=$post['plan']??[];
        $ms=$post['edit_request_start_ms']??null;
        if(!is_int($ms)||$ms<monitor_price_time($mark['at']??null)*1000||$ms>=$p['until']*1000||intdiv($ms,1000)>$mtime
            ||!is_string($edit['text']??null)||$key!=='telegram:'.($edit['key']??'')||($edit['platform']??null)!=='telegram'||($edit['update_text']??null)!==true
            ||($edit['monitor_price']??null)!==$price||($edit['post_url']??null)!==$url
            ||($edit['publication_id']??null)!==$plan['publication_id']||($edit['old_version_id']??null)!==$plan['version_id']
            ||($edit['message_id']??null)!==($plan['mid']??null)||($edit['photo_signature']??null)!==implode(':',$plan['photo'])
            ||($edit['price_link']['url']??null)!==$plan['button']||hash('sha256',$edit['text'])!==$plan['target'])return null;
        $expected=$base;
        $expected['posts'][$key]=['state'=>'edit_started','plan'=>$edit,'edit_request_start_ms'=>$ms,'provider_write_attempts'=>1];
        if($expected!==$intent)return null;
        $reply=$last['posts'][$key]['provider_response']??[];$data=$reply['data']??[];
        $delay=$data['parameters']['retry_after']??null;
        if(array_keys($reply)!==['http','data']||$reply['http']!==429||($data['ok']??null)!==false
            ||($data['error_code']??null)!==429||array_diff(array_keys($data),['ok','error_code','description','parameters'])
            ||!is_int($delay)||$delay<1||$data['parameters']!==['retry_after'=>$delay]||$now-$mtime<=$delay)return null;
        $expected['posts'][$key]['state']='provider_response_recorded';
        $expected['posts'][$key]['provider_response']=$reply;
        if($last!==$expected||jdRaw($base).jdRaw($intent).jdRaw($last)!==$raw)return null;
    }catch(Throwable){return null;}
    if($readOld($edit['token']??null)!==true)return null;
    $sha=hash('sha256',$raw);
    $state['telegram_quarantine'][$op]=['original'=>$p,'status'=>'telegram_refused_429','journal_sha256'=>$sha,
        'evidence'=>['old_public_and_registry'=>true,'http'=>429,'error_code'=>429,'retry_after'=>$delay,'journal_mtime'=>$mtime],
        'at'=>gmdate('c',$now)];
    unset($state['telegram_pending'][$tv]);
    return ['line'=>null,'next'=>$state,'child_sha256'=>$sha,'refused'=>true];
}

function delivery_refused_old_post(ChannelPostRegistryService $registry,array $pending,mixed $token,int $until):bool {
    $plan=$pending['plan'];$id=$plan['publication_id'];$record=$pending['mark']['record_id'];
    if(!is_string($token)||$token===''||time()+45>=$until)return false;
    $before=$registry->publication($id);
    if(($before['publication_id']??null)!==$id||($before['version_id']??null)!==$plan['version_id']
        ||($before['start_payload']??null)!==$token||($before['snapshot']['metadata']['monitor_price_record_id']??null)===$record)return false;
    $q=ConversationDb::connection()->prepare("SELECT COUNT(*) FROM post_versions WHERE publication_id=? AND (state IN ('claimed','write_started','unknown') OR claim_token IS NOT NULL OR claimed_at IS NOT NULL)");
    $clear=static fn()=>$q->execute([$id]) && (string)$q->fetchColumn()==='0';
    return $clear() && hook_attempt_post_readback($registry,'telegram',$plan,$record,null,$until)==='old'
        && $registry->publication($id)===$before && $clear() && time()<$until;
}
