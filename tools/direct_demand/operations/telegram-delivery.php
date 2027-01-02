<?php
declare(strict_types=1);
require_once __DIR__.'/telegram-delivery-journal.php';
require_once __DIR__.'/telegram-delivery-store.php';

/** Runs only under the original collector lock and native approval. */
final class TelegramDelivery
{
    /** No new terminal state may have been appended yet. Bootstrap checks the exact old row. */
    public static function prepare($lock,array &$state):void
    {
        $scope=TelegramDeliveryRoutes::additional();
        $records=TelegramDeliveryStore::records(ConversationDb::connection(),$scope);
        $pins=TelegramDeliveryJournal::bootstrap($lock,$state,$records,true);
        $ads=$state['telegram_ads']??[];
        tg279Need(!$ads||($ads['scope']??null)===TelegramDeliveryRoutes::digest(),'telegram_scope_changed_stop');
        // Keep pending readbacks out of the permanent hold set, including after a crash.
        foreach($ads['pending']??[] as $tv=>$v){
            if(($pins['held'][$tv]??null)==='ads_pending')unset($pins['held'][$tv]);
        }
        $pins['previous']=array_diff_key($pins['previous'],$ads['confirmed']??[]);
        $state['telegram_ads']=$pins+$ads+['scope'=>TelegramDeliveryRoutes::digest(),
            'pending'=>[],'confirmed'=>[],'waiting'=>[]];
    }

    /** Recheck both public XMLs after a revision change. Never mix revisions in a batch. */
    public static function read(int $until):array
    {
        $proofs=$feeds=[];
        hook_route_feeds($feeds,$until,$proofs);
        $last=$proofs['hotel-posts-all.xml']??[];
        $snapshot=$last['snapshot']??[];
        $revision=$snapshot['revision']??null;
        $proj=[];$templates=defined('PRICE_TG_ORIGINALS')?TelegramDeliveryRoutes::all():null;
        foreach(['telegram','all'] as $name){
            $file='hotel-posts-'.$name.'.xml';
            $proof=$proofs[$file];
            tg279Need(is_string($revision)&&$proof['telegram']===$revision && $proof['mode']==='both'
                && ($name!=='all'||$proof['max']===$snapshot['maxRevision']),'telegram_revision');
            $bytes=hook_read(getcwd().'/feed/'.$file,4000000);
            tg279Need(hash('sha256',$bytes)===$proof['template'],'telegram_template');
            $priced=defined('PRICE_ADS_PRICED_ONLY')&&PRICE_ADS_PRICED_ONLY;
            $rendered=$priced?HotelOfferFeed::routeXml($bytes,$file,$snapshot,time())
                :HotelOfferFeed::render($bytes,$file,$snapshot,time());
            $proj[$name]=TelegramDeliveryRoutes::projection($rendered,$revision);
            foreach($proj[$name]as $tv=>$entry){
                // Only an explicit empty-price row in the complete projection can
                // authorize withdrawal. An absent public ID alone is never evidence.
                $id='tg_'.$tv;
                if($priced)tg279Need($entry['price']===null?!array_key_exists($id,$feeds['public'][$file])
                    :($feeds['public'][$file][$id]??null)===$entry['url'],'telegram_visibility');
                tg279Need(($feeds[$priced?'routes':'public'][$file][$id]??null)===$entry['url']
                    && ($feeds['local'][$file]['tg_'.$tv]??null)===($templates===null?$entry['url']:$templates[$tv]),'telegram_route');
            }
        }
        tg279Need($proj['telegram']===$proj['all'] && $proofs['hotel-posts-max.xml']['max']===$snapshot['maxRevision'],'telegram_xml');
        return [$snapshot,$proj['telegram'],$proj['all']];
    }

    /** Verify a previously saved provider response without an edit or a second registration. */
    public static function verify(array &$state,$lock,array &$out,int $until):void
    {
        if(empty($state['telegram_ads']['pending']))return;
        $ads=&$state['telegram_ads'];
        tg279Need($ads['scope']===TelegramDeliveryRoutes::digest(),'telegram_scope_changed_stop');
        $scope=TelegramDeliveryRoutes::additional();
        $pending=$ads['pending'];
        uasort($pending,static fn($a,$b)=>($a['checked']??0)<=>($b['checked']??0));
        $changed=false;
        foreach($pending as $tv=>$intent){
            if(time()+20>=$until)break;
            if(!isset($intent['evidence']) || (!isset($intent['registered']) && ($scope[$tv]['cid']??0)!==6))continue;
            $changed=true;
            $ads['pending'][$tv]['checked']=time();
            try{
                $s=$scope[$tv];
                $tag=$intent['evidence'];$version=$intent['registered']??null;
                $recovery=$intent['recovered_event']??null;
                unset($intent['evidence'],$intent['registered'],$intent['checked'],$intent['recovered_event']);
                [$digest,$evidence]=TelegramDeliveryStore::evidence($intent);
                [$plan,$response]=$evidence;
                tg279Need($tag===$digest && $intent['tv']===$tv && $intent['url']===$s['url'] && !isset($s['hold'])
                    && $intent['plan']===$plan['hash'] && $plan['publication_id']===$intent['publication_id'],'telegram_child');
                if($recovery!==null){
                    tg279Need(is_int($version) && is_string($recovery) && isset($ads['confirmed'][$tv]),'collision_pending');
                    $plan=TelegramDeliveryJournal::collisionPlan($s,$ads['confirmed'][$tv],$intent,$plan,$response);
                    tg279Need($plan['hash']===$recovery,'collision_event');
                }
                if($version===null && self::invalidMessage($response))continue;
                $lost=$s['cid']===6 && $version===null && !isset($intent['withdrawal']) && ($response['http']??null)===0
                    && TelegramDeliveryStore::lostReply($response);
                if(!$lost)TelegramDeliveryStore::checkedMessage($s,$plan,$response);
                $row=TelegramDeliveryStore::records(ConversationDb::connection(),[$tv=>$s])[$tv][0];
                if($lost && (int)$row['version_id']===$plan['version_id'] && isset($ads['confirmed'][$tv])
                    && !isset($ads['held'][$tv]) && TelegramDeliveryRoutes::adRoute($tv,$s['url'])){
                    $now=time();$previous=$ads['confirmed'][$tv];
                    $read=$row;$read['public_html']=TelegramDeliveryStore::page($s);
                    $mark=self::publicOutcome($s,$read,$previous,$intent,$plan,$digest,$now);
                    $read['public_html']=TelegramDeliveryStore::page($s);
                    tg279Need(self::publicOutcome($s,$read,$previous,$intent,$plan,$digest,$now)===$mark,'transport_readback');
                    TelegramDeliveryStore::assertCurrent($s,$row,$plan,TelegramDeliveryStore::records(ConversationDb::connection(),[$tv=>$s])[$tv][0]);
                    if(($ads['previous'][$tv]??null)===$previous)unset($ads['previous'][$tv]);
                    $ads['confirmed'][$tv]=$mark;
                    unset($ads['pending'][$tv]);
                    $out['telegram_ads']['confirmed'][]=$tv;
                    continue;
                }
                if($s['cid']===6){
                    $meta=json_decode($row['snapshot_json'],true,64,JSON_THROW_ON_ERROR)['metadata']??[];
                    if(tg259NativeEvent($row,$meta)){
                        $observedId=TelegramDeliveryStore::observed(ConversationDb::connection(),$s,$row,$plan,$response,$intent['at'],$lost);
                        $version??=$observedId;
                        $row['observed_event']=$meta['source_event_id'];
                    }
                }
                tg279Need((int)$row['version_id']===$version,'telegram_verification_version');
                $row['public_html']=TelegramDeliveryStore::page($s);
                $row['request_at']=$intent['at'];
                if(isset($intent['withdrawal'])){
                    $receipt=TelegramAdWithdrawal::confirm($s,$row,$plan,$response,$intent,$ads['confirmed'][$tv]);
                }else{
                    if(isset($intent['unknown_origin'])){
                        $history=$ads['unknown'][$tv]??null;
                        tg279Need($tv===42539 && $intent['unknown_origin']===self::UNKNOWN_42539_SHA256
                            && ($history['state']??null)==='historical_unknown_missing_evidence'
                            && tg279Hash($history['original'])===$intent['unknown_origin']
                            && $history['successor']===tg279Hash($intent),'ad_unknown_history');
                    }
                    if(isset($intent['replacement']))tg279Need(($ads['confirmed'][$tv]['state']??null)===
                            (isset($intent['decision_order'])&&$s['cid']===10?'confirmed':'verified')
                        && tg279Hash($ads['confirmed'][$tv])===$intent['replacement'],'ad_replacement_pin');
                    if(isset($intent['restore']))tg279Need(($ads['confirmed'][$tv]['state']??null)==='withdrawn'
                        && tg279Hash($ads['confirmed'][$tv])===$intent['restore'],'ad_restore_pin');
                    $receipt=$lost?self::confirmedByUpdate($s,$plan,$row,$intent)
                        :(isset($s['previous_price'])?tg218Confirm($s,$plan,$response,$row)
                            :($s['cid']===10?tg279Confirm($s,$plan,$response,$row):tg259Confirm($s,$plan,$response,$row)));
                    $receipt['terms_sha256']=$intent['terms_sha256'];
                    $receipt['amount']=$intent['amount'];
                    if($recovery!==null)$receipt['original_plan_hash']=$intent['plan'];
                    if($s['cid']===10)$receipt['verified_at']=time();
                    if(isset($intent['decision_order'])){
                        $d=$intent['decision_order'];
                        // READY receipt clocks are RFC3339 +00:00; offer clocks
                        // are canonical UTC Z. Do not mix the strict decoders.
                        $decisionAt=monitor_hook_preflight_utc_time($d['decision_at']??'');
                        tg279Need(is_int($decisionAt) && ($d['kind']??null)==='ready-verified-decision-order-v1'
                            && ($d['prior']??null)===($intent['replacement']??null) && ($d['receipt']??null)===$intent['receipt']
                            && is_int($d['prior_verified_at']??null) && $d['prior_verified_at']>=tg279Epoch($ads['confirmed'][$tv]['observed_at'])
                            && $d['prior_verified_at']<$decisionAt
                            && ($d['record']??null)===$plan['record_id'] && ($d['terms']??null)===$intent['terms_sha256']
                            && ($d['publication']??null)===$plan['publication_id'] && ($d['version']??null)===$plan['version_id']
                            && ($d['observed_at']??null)===$plan['observed_at'] && ($d['expires_at']??null)===$plan['expires_at']
                            && is_string($d['live_expires_at']??null) && tg279Epoch($d['live_expires_at'])<=tg279Epoch($plan['expires_at']),'ad_replacement_pin');
                        $receipt['decision_order']=$d;
                    }
                }
                if(isset($row['observed_event'])){
                    $again=TelegramDeliveryStore::records(ConversationDb::connection(),[$tv=>$s])[$tv][0];
                    unset($row['observed_event'],$row['public_html'],$row['request_at']);
                    tg279Need($again===$row,'telegram_existing_moved');
                    $out['telegram_ads']['observed_confirmed'][]=$tv;
                }
                if(isset($intent['withdrawal']))$out['telegram_ads']['withdrawn'][]=$tv;
                if(isset($intent['restore']))$out['telegram_ads']['restored'][]=$tv;
                // A cached copy of the exact replaced receipt is obsolete. Do
                // not discard a distinct legacy baseline or an unrelated pin.
                if(isset($intent['replacement'],$ads['previous'][$tv])
                    && $ads['previous'][$tv]===$ads['confirmed'][$tv])unset($ads['previous'][$tv]);
                $ads['confirmed'][$tv]=$receipt;
                // Expire only this cached ad status after its own successful readback.
                // The native hold and both original child journals are immutable.
                if(isset($intent['copy_hold'],$state['holds'][$tv])&&TelegramDeliveryRoutes::partialTarget($tv)
                    &&($ads['held'][$tv]??null)==='native_holds'&&$intent['copy_hold']===tg279Hash($state['holds'][$tv]))
                    unset($ads['held'][$tv]);
                unset($ads['pending'][$tv]);
                $out['telegram_ads']['confirmed'][]=$tv;
            }catch(Throwable $e){$out['telegram_ads']['unverified'][]=$tv;}
        }
        if($changed)hook_append($lock,$state);
        $out['telegram_ads']['pending']=count($ads['pending']);
    }

    /** No new DB version and no synthetic provider receipt. Revalidate the
     * previous native row and both complete public reads before closing. */
    private static function publicOutcome(array $s,array $row,array $previous,array $intent,array $plan,
        string $digest,int $now):array
    {
        $copy=isset($s['previous_price']);
        $hash=$plan['hash'];unset($plan['hash']);
        $parts=explode("\n\n💰 ",$plan['caption']);
        $amount=$intent['amount'];
        tg279Need($hash===tg279Hash($plan) && $hash===$intent['plan'] && $s['cid']===6
            && $intent['tv']===$s['tv'] && $intent['url']===$s['url'] && $plan['tv']===$s['tv'] && $plan['mid']===$s['mid']
            && $intent['publication_id']===$plan['publication_id'] && $plan['publication_id']===(int)$row['publication_id']
            && $plan['version_id']===(int)$row['version_id'] && is_int($intent['at']) && $intent['at']>$previous['at']
            && $now>=intdiv($intent['at'],1000)+300 && intdiv($intent['at'],1000)>=tg279Epoch($plan['observed_at'])
            && intdiv($intent['at'],1000)<tg279Epoch($plan['expires_at'])
            && $previous['state']==='verified' && $previous['next_hash']!==hash('sha256',$plan['caption'])
            && preg_match('/^[a-f0-9]{64}$/D',$digest)===1 && count($parts)===2
            && hash('sha256','💰 '.$parts[1])===$intent['terms_sha256']
            && (is_int($amount)||is_float($amount)) && $amount>0
            && str_starts_with($parts[1],'От '.rtrim(rtrim(number_format($amount,2,',',' '),'0'),',')." ₽ за двоих\n")
            && !array_intersect_key($intent,array_flip(['withdrawal','restore','registered','recovered_event','unknown_origin','copy_hold'])),
            'public_transport_plan');
        $prior=isset($previous['public_readback'])?tg259RegistryPrior($s,$row,$previous):$previous;
        $proof=['kind'=>'transport-public-v1','registry'=>$prior,'evidence'=>$digest,'checked'=>$now,
            'row'=>tg259Hash([$row['snapshot_json'],$row['receipt_json']])];
        $proof['seal']=tg259Hash([$digest,$proof['row'],$now,$prior,$hash,$plan['record_id'],$plan['observed_at'],
            hash('sha256',$plan['caption']),$intent['terms_sha256'],$amount,$intent['at']]);
        $mark=['public_readback'=>$proof,'plan_hash'=>$hash,'record_id'=>$plan['record_id'],'observed_at'=>$plan['observed_at'],
            'next_hash'=>hash('sha256',$plan['caption']),'terms_sha256'=>$intent['terms_sha256'],'at'=>$intent['at'],'amount'=>$amount]
            +array_intersect_key($prior,array_flip(['state','tv','mid','platform','url','publication_id','new_version','binding_sha256','source_hash']));
        $current=tgAnyTourCurrent($s,$row,$mark,$copy);
        foreach(['source_hash','binding_sha256','version_id','publication_id','media','photo','caption'] as $field)
            tg279Need($current[$field]===$plan[$field],'public_transport_identity');
        tg279Need($parts[0]===$current['base'] && $plan['reply_markup']===['inline_keyboard'=>[[$current['button']]]]
            && tg279Canonical($current['caption_entities']??[])===tg279Canonical($plan['caption_entities']),'public_transport_markup');
        return $mark;
    }

    /** Called only after observed() proves a consecutive, authenticated version
     * against the exact saved preimage. Never synthesize a Bot API receipt. */
    private static function confirmedByUpdate(array $s,array $plan,array $row,array $intent):array
    {
        $copy=isset($s['previous_price']);
        $v=json_decode($row['snapshot_json'],true,64,JSON_THROW_ON_ERROR);
        $meta=$v['metadata']??[];
        $parts=explode("\n\n💰 ",$plan['caption']);
        $amount=$intent['amount']??null;
        tg279Need($s['cid']===6 && tg259NativeEvent($row,$meta)
            && ($row['observed_event']??null)===$meta['source_event_id']
            && count($parts)===2 && $intent['terms_sha256']===hash('sha256','💰 '.$parts[1])
            && (is_int($amount)||is_float($amount)) && $amount>0
            && str_starts_with($parts[1],'От '.rtrim(rtrim(number_format($amount,2,',',' '),'0'),',')." ₽ за двоих\n")
            && $intent['at']===$row['request_at'] && $intent['plan']===$plan['hash']
            && $plan['version_id']<(int)$row['version_id'],'transport_confirmation');
        $r=['state'=>'verified','platform'=>'telegram','url'=>$s['url'],'tv'=>$s['tv'],'mid'=>$s['mid'],
            'publication_id'=>$plan['publication_id'],'version'=>$plan['version_id'],'new_version'=>(int)$row['version_id'],
            'at'=>$intent['at'],'plan_hash'=>$plan['hash'],'source_hash'=>tg279Source($s,$row,$plan['photo']),
            'binding_sha256'=>$plan['binding_sha256'],'record_id'=>$plan['record_id'],'observed_at'=>$plan['observed_at'],
            'next_hash'=>hash('sha256',$plan['caption']),'observed_event'=>$row['observed_event'],
            'observed_snapshot'=>tg259Hash([$row['snapshot_json'],$row['receipt_json']])];
        $after=tgAnyTourCurrent($s,$row,$r,$copy);
        tg279Need(tg279Canonical($after['caption_entities']??[])===tg279Canonical($plan['caption_entities'])
            && $after['caption']===$plan['caption'] && $after['media']===$plan['media']
            && $after['photo']===$plan['photo'],'transport_public');
        return $r;
    }

    /** Only sort existing turns. No caption or receipt is accepted here. */
    public static function urgency(array $prior, int|float $price, string $block, int $now):float
    {
        $value=$prior['amount']??null;
        $amount=(is_float($value)||is_int($value)) && $value>0;
        $delta=$amount?abs($price-$value):0;
        $observed=null;
        if(is_string($prior['observed_at']??null)){
            try{$observed=tg279Epoch($prior['observed_at']);}catch(RuntimeException|TypeError){}
        }
        if($observed!==null && $now-$observed>=129600){
            // Expirations in the same display minute share an age bucket.
            // Break ties by relative price difference, then by existing order.
            return 3+intdiv($now,60)-intdiv($observed,60)-2160+($delta>0?$delta/($value+$delta):0);
        }
        if($delta>0)return 2+$delta/($value+$delta);
        if($observed===null || $observed>$now || !isset($prior['terms_sha256']) || $block==='')return 0;
        // Put a change of dates, meal or room ahead of timestamp-only refreshes.
        $stamp=(new DateTimeImmutable('@'.$observed))->setTimezone(new DateTimeZone('Europe/Moscow'))->format('d.m.Y, H:i');
        $old=preg_replace('/Цена найдена мониторингом [0-9.]+, [0-9:]+ МСК/u',
            'Цена найдена мониторингом '.$stamp.' МСК',$block,1,$count);
        return $count===1 && is_string($old) && hash('sha256',$old)!==$prior['terms_sha256']?1:0;
    }

    /** One durable FIFO index for compatibility. Rebuild independent priorities per channel
     * only after reconciliation; neither priority input can add a destination. */
    public static function queues(array $waiting,array $scope,array $activity,array $deltas):array
    {
        $parts=[10=>[],6=>[]];
        foreach($waiting as $tv){
            $cid=$scope[$tv]['cid']??null;
            tg279Need(in_array($cid,[10,6],true) && !isset($parts[$cid][$tv]),'telegram_queue_channel');
            $parts[$cid][$tv]=true;
        }
        $parts[10]=TelegramDeliveryRoutes::order($parts[10],$activity,$deltas);
        $copies=array_filter($parts[6],static fn($tv)=>isset($scope[$tv]['previous_price']),ARRAY_FILTER_USE_KEY);
        $rest=TelegramDeliveryRoutes::order(array_diff_key($parts[6],$copies),$activity,$deltas);
        $copies=TelegramDeliveryRoutes::order($copies,$activity,$deltas);
        $parts[6]=[];
        while($copies || $rest){
            if($copies){$id=array_key_first($copies);$parts[6][$id]=true;unset($copies[$id]);}
            if($rest){$id=array_key_first($rest);$parts[6][$id]=true;unset($rest[$id]);}
        }
        return $parts;
    }

    /** Reorder eligible turns only. Retain the reserved first turn, then
     * service up to three expired offers per ordinary turn. A pending
     * withdrawal or recovery retains its position in the existing order. */
    public static function expiryTurns(array $queue,array $scores,array $protected):array
    {
        if(count($queue)<3)return $queue;
        $first=array_key_first($queue);
        $urgent=[];
        foreach($queue as $id=>$item){
            if($id!==$first && !array_key_exists($id,$protected) && ($scores[$id]??0)>=3)$urgent[$id]=$scores[$id];
        }
        if(!$urgent)return $queue;
        arsort($urgent,SORT_NUMERIC);
        $fixed=[$first=>true]+$protected;
        $ordinary=array_diff_key($queue,$fixed,$urgent);
        $result=[];$burst=0;
        foreach($queue as $id=>$item){
            if(array_key_exists($id,$fixed)){$result[$id]=$item;continue;}
            if(key($urgent)!==null && ($burst<3 || key($ordinary)===null)){
                $take=key($urgent);next($urgent);++$burst;
            }else{
                $take=key($ordinary);next($ordinary);$burst=0;
            }
            $result[$take]=$queue[$take];
        }
        return $result;
    }

    /** Keep the oldest turn first. One carried copy can free its original
     * as well, but cannot add a route, jump a pending intent or bypass a pause. */
    public static function pairedTurn(array $queue,array $carried,array $blocked,array $pending):array
    {
        if(count($queue)<3 || !$blocked)return $queue;
        $first=array_key_first($queue);
        foreach($carried as $id){
            if(!isset($queue[$id],$blocked[$id]) || isset($pending[$id]))continue;
            return [$first=>$queue[$first],$id=>$queue[$id]]+$queue;
        }
        return $queue;
    }

    /** Reorder only already eligible IDs after a definitive single-message rejection.
     * Keep proven destinations first. For unproven posts prefer newer messages,
     * retaining group rotation on ties. Message numbers never decide eligibility. */
    public static function afterRefusal(array $queue,array $scope,array $accepted,bool $copy):array
    {
        $other=$same=[];
        foreach(array_diff_key($queue,$accepted) as $tv=>$v){
            if(isset($scope[$tv]['previous_price'])===$copy)$same[$tv]=$v;
            else $other[$tv]=$v;
        }
        $unproven=$other+$same;
        uksort($unproven,static fn($a,$b)=>($scope[$b]['mid']??0)<=>($scope[$a]['mid']??0));
        return array_intersect_key($queue,$accepted)+$unproven;
    }

    private const PAUSE_AFTER = 2;

    /** Only the separately bound publisher is independent of the primary Telegram FIFO.
     * A pending intent stays durable. Stop this publisher for the rest of the pass. */
    private static function pausePublisher(array $s,?array $publisher,array &$rejections,array &$out,string $stage):bool
    {
        if($s['cid']!==6 || $publisher===null || !empty($publisher['original']))return false;
        $rejections[6]=self::PAUSE_AFTER;
        $out['telegram_ads']['paused_channels'][]=6;
        $out['telegram_ads'][$stage][]=$s['tv'];
        return true;
    }

    /** The cursor, seen rows and channel pauses span feed refreshes. */
    public static function nextTurn(array $queues,array $seen,array $rejections,int $next):?array
    {
        tg279Need(in_array($next,[10,6],true),'telegram_queue_cursor');
        foreach([$next,$next===10?6:10] as $cid){
            if($rejections[$cid]>=self::PAUSE_AFTER)continue;
            $tv=array_key_first(array_diff_key($queues[$cid],$seen));
            if($tv!==null)return [$tv,$cid===10?6:10];
        }
        return null;
    }

    public static function invalidMessage(array $reply):bool
    {
        return ($reply['http']??null)===400 && ($reply['transport_error']??null)===false
            && ($reply['data']['ok']??null)===false && ($reply['data']['error_code']??null)===400
            && ($reply['data']['description']??null)==='Bad Request: MESSAGE_ID_INVALID'
            && !array_key_exists('result',$reply['data']) && !array_key_exists('parameters',$reply['data']);
    }

    // Exact negatives from a different editor. No generic fallback or retry.
    // Keyed by hotel, value = message, publication and native receipt of the refusal.
    private const REFUSALS=[
        106=>[928,3734,'b4e9362515c801dad68b1f6fa8e585c9db8ffeb3679c1c47e171a095952b7d5c'],
        109=>[819,3794,'b4e9362515c801dad68b1f6fa8e585c9db8ffeb3679c1c47e171a095952b7d5c'],
        114=>[948,3750,'83e9c08ed8351c7a1fa48c6370fc2f72abda666487896ec543e8467999882e75'],
        125=>[852,3795,'83e9c08ed8351c7a1fa48c6370fc2f72abda666487896ec543e8467999882e75'],
        133=>[867,3796,'db54eb22f2e0cebfca1f62ae71b3af730c0ace42a9db0ae7edbf8d818d9e961f'],
        140=>[949,3751,'db54eb22f2e0cebfca1f62ae71b3af730c0ace42a9db0ae7edbf8d818d9e961f'],
        150=>[1034,3771,'d2d362c284bbab8c1258a99c2c679e3f69098b0496625d4379240b7fc8851047'],
        206=>[963,3753,'a706839de00a68ba8af97253f1147d1f8019af6bbae3b1ae74c60e4cd98c0710'],
        218=>[579,3673,'59a7e9f09fc03688626d17236e8831437dbd07c6ba750b373a01463a06952bee'],
        229=>[1136,4527,'da4fb8eec7fde4f72515808f8b5d7520a884632a0f35903ad1ad9b65dff4291c'],
        232=>[831,3872,'59a7e9f09fc03688626d17236e8831437dbd07c6ba750b373a01463a06952bee'],
        246=>[970,3755,'523e178953a23beaf9f5c4106f70c2a336b4cb7e51cef07464ccf96439e96cdf'],
        247=>[889,3797,'fd998122dcd28060c302d0b3bce8e7d1d8c4a736fc6e5f8bdfbe67b4683d0be6'],
        272=>[894,3798,'4fe2897a687af3722213a1cdd0e6b6824054359a3a0294916e485ed650e3243c'],
        325=>[208,3677,'d2d362c284bbab8c1258a99c2c679e3f69098b0496625d4379240b7fc8851047'],
        352=>[540,3681,'523e178953a23beaf9f5c4106f70c2a336b4cb7e51cef07464ccf96439e96cdf'],
        418=>[300,3678,'59a7e9f09fc03688626d17236e8831437dbd07c6ba750b373a01463a06952bee'],
        454=>[956,3784,'c14b26aa0a01d0a6536db42336085f04deade91dfe8b7e9906ba2d3455ab0038'],
        1074=>[232,3676,'523e178953a23beaf9f5c4106f70c2a336b4cb7e51cef07464ccf96439e96cdf'],
        1221=>[1078,3813,'c14b26aa0a01d0a6536db42336085f04deade91dfe8b7e9906ba2d3455ab0038'],
        1439=>[954,3688,'fd998122dcd28060c302d0b3bce8e7d1d8c4a736fc6e5f8bdfbe67b4683d0be6'],
        8892=>[1593,4557,'ad1ccee68c970dbaba4cb1ad48e9f8ff640d14d94aa42d26fd04ee133b77b212'],
        12112=>[1046,3685,'4fe2897a687af3722213a1cdd0e6b6824054359a3a0294916e485ed650e3243c'],
        28581=>[270,3679,'4fe2897a687af3722213a1cdd0e6b6824054359a3a0294916e485ed650e3243c'],
        91404=>[913,3689,'fd998122dcd28060c302d0b3bce8e7d1d8c4a736fc6e5f8bdfbe67b4683d0be6'],
        102203=>[1315,4646,'e9d467d62addae85cb91b9fc2477c65ebfa8eb16b586544616c9b480aedcca7f'],
        3405=>[1760,74,'4dbed91ed747be304f6a6cfd322023e4729f7a9aa76a1b1cfb220e7a0d700fb9'],
        118475=>[1780,447,'4dbed91ed747be304f6a6cfd322023e4729f7a9aa76a1b1cfb220e7a0d700fb9'],
    ];

    /** Read-only candidates. The original intent remains pending until a distinct,
     * fully admitted successor replaces it in the same journal append. */
    private static function priorRefusals(array $scope,array $ads,string $receipt):array
    {
        $prior=[];
        foreach(array_keys(array_intersect_key(self::REFUSALS,$ads['pending'])) as $tv){
            if(array_key_exists($tv,$ads['declined']??[]) || array_key_exists($tv,$ads['confirmed'])
                || array_key_exists($tv,$ads['held']))continue;
            $plan=self::rejectedPlan($tv,$scope[$tv]??null,$ads['pending'][$tv],$receipt);
            if($plan!==null)$prior[$tv]=$plan;
        }
        return $prior;
    }

    private static function rejectedPlan(int $tv,mixed $s,mixed $intent,string $receipt):?array
    {
        if(!isset(self::REFUSALS[$tv]))return null;
        [$mid,$pub,$origin]=self::REFUSALS[$tv];
        if(!is_array($s) || !is_array($intent) || $origin===$receipt || ($intent['receipt']??null)!==$origin
            || array_key_exists('registered',$intent) || !isset($intent['evidence']) || isset($s['hold']))return null;
        $digest=$intent['evidence'];
        unset($intent['evidence'],$intent['checked']);
        if(in_array($tv,[229,8892,102203],true)){
            // These three original step3 entries have no database IDs in the
            // signed roster. Keep the publication pin on the intent and both
            // plans. assertCurrent confirms it again on the current registry row.
            if((TelegramPriceRoster::all()[$tv]??null)!==$s || $s['group']!=='step3_227'
                || $s['publication']!==null || $s['version']!==null || array_key_exists('previous_price',$s))return null;
        }elseif(($s['publication']??null)!==$pub)return null;
        if(($s['cid']??0)!==6 || [$tv,$mid]!==[$s['tv'],$s['mid']]
            || ($intent['tv']??null)!==$tv || ($intent['publication_id']??null)!==$pub
            || ($intent['url']??null)!==$s['url'] || $s['url']!=='https://t.me/anytour/'.$mid
            || !is_int($intent['at']??null) || $intent['at']<=0
            || TelegramDeliveryStore::originalEditor($s)!==isset($s['previous_price']))return null;
        [$sha,$evidence]=TelegramDeliveryStore::evidence($intent);
        tg279Need($sha===$digest && is_array($evidence) && array_keys($evidence)===[0,1],'rejection_evidence');
        [$plan,$reply]=$evidence;
        if(!self::invalidMessage($reply))return null;
        $hash=$plan['hash']??null;
        unset($plan['hash']);
        tg279Need($hash===tg279Hash($plan) && $hash===($intent['plan']??null)
            && [$tv,$mid,$pub]===[$plan['tv'],$plan['mid'],$plan['publication_id']]
            && is_int($plan['version_id']) && $plan['version_id']>0
            && preg_match('/^[0-9a-f]{64}$/D',$plan['record_id'])===1
            && tg279Epoch($plan['observed_at'])<=intdiv($intent['at'],1000),'rejection_plan');
        // These two old failures were tied to unpriced editorial versions. Do not
        // admit a different historical delivery under the same batch receipt.
        $exact=[3405=>[14216,'20d523151948f14baa0b54ee9c8fb471d22f1ec981a583a9e7830785678f41da'],
            118475=>[14215,'57faeb16af51e94f9fc740beee0f95073394dbc4bf190a6d918c69841af93729']];
        if(isset($exact[$tv]))tg279Need([$plan['version_id'],$plan['record_id']]===$exact[$tv],'rejection_exact_old_plan');
        return $plan;
    }

    /** The only acceptable old refusal is an independently proven provider
     * negative superseded by a verified edit of this same publication. */
    public static function closedRefusal(array $s,array $state):bool
    {
        $tv=$s['tv'];$ads=$state['telegram_ads'];
        $prior=$ads['declined'][$tv]??null;$current=$ads['confirmed'][$tv]??null;
        $receipt=$state['ready_cycle']['receipt']??null;
        if(!is_array($prior) || !is_array($current) || !is_array($receipt)
            || ($receipt['kind']??null)!=='ready-generation-v2'
            || !price_ready_pass_matches($state,$receipt,hash_file('sha256',__FILE__))
            || !in_array($current['state']??null,['verified','withdrawn'],true)
            || ($current['platform']??null)!=='telegram' || ($current['url']??null)!==$s['url']
            || ($current['tv']??null)!==$tv || ($current['mid']??null)!==$s['mid']
            || !is_int($current['at']??null) || !is_int($current['version']??null)
            || !is_int($current['new_version']??null) || $current['new_version']<=$current['version']
            || !price_ready_pass_sha($current['record_id']??null) || !price_ready_pass_sha($current['plan_hash']??null)
            || !price_ready_pass_sha($current['binding_sha256']??null))return false;
        try{
            $old=self::rejectedPlan($tv,$s,$prior,$receipt['receipt_sha256']);
            return $old!==null && $old['publication_id']===($current['publication_id']??null)
                && $old['version_id']<=$current['version'] && $old['record_id']!==$current['record_id']
                && $prior['at']<$current['at'] && $prior['plan']!==$current['plan_hash']
                && ($old['binding_sha256']??null)===$current['binding_sha256']
                && tg279Epoch($current['observed_at'])>intdiv($prior['at'],1000)
                && tg279Epoch($current['observed_at'])<=intdiv($current['at'],1000)
                && ($current['state']==='verified' || ($current['closed_refusal']??null)===tg279Hash($prior));
        }catch(Throwable){return false;}
    }

    private static function successor(array $old,array $next,int $attempt):void
    {
        foreach(['tv','mid','publication_id','version_id','source_hash','binding_sha256','media','photo','reply_markup','caption_entities'] as $field)
            tg279Need(isset($old[$field]) && $old[$field]===$next[$field],'rejection_changed');
        tg279Need($old['record_id']!==$next['record_id'] && $old['caption']!==$next['caption']
            && tg279Epoch($next['observed_at'])>max(intdiv($attempt,1000),tg279Epoch($old['observed_at'])),'rejection_not_new');
    }

    // Exactly one reviewed intent. Never infer a refusal or a successful edit
    // from a timeout, the age of an offer, or a missing provider response.
    private const UNKNOWN_42539_SHA256='fa7a4d05bd7c92421d5a89eb5b77f90915f09aeaf927906e959b81a148895b63';
    private static function unresolved42539(array $state,array $receipt):?array
    {
        $ads=$state['telegram_ads'];$p=$ads['pending'][42539]??null;
        if(!is_array($p) || tg279Hash($p)!==self::UNKNOWN_42539_SHA256
            || array_keys($p)!==['tv','url','publication_id','plan','terms_sha256','amount','at','receipt']
            || $p['tv']!==42539 || $p['url']!=='https://t.me/anytour/1518' || $p['publication_id']!==4801
            || !is_int($p['at']) || $p['at']<=0 || intdiv($p['at'],1000)>=time()-86400
            || !price_ready_pass_sha($p['plan']) || !price_ready_pass_sha($p['receipt'])
            || !price_ready_pass_sha($p['terms_sha256']) || !(is_int($p['amount']) || is_float($p['amount']))
            || $p['amount']<=0 || $p['receipt']===$receipt['receipt_sha256']
            || ($receipt['kind']??null)!=='ready-generation-v2'
            || !price_ready_pass_matches($state,$receipt,hash_file('sha256',__FILE__))
            || !is_int($receipt['source_epoch']) || $receipt['source_epoch']<=intdiv($p['at'],1000)
            || $receipt['source_epoch']>time() || $receipt['admit_until']<=time()
            || isset($state['pending']) || isset($state['feed_batch']) || isset($state['xml_pending'])
            || array_key_exists('tv42539_hold',$state) || !TelegramDeliveryRoutes::adRoute(42539,$p['url']))return null;
        foreach(['held','previous','confirmed','declined','unknown'] as $name)
            if(array_key_exists(42539,$ads[$name]??[]))return null;
        foreach(['holds','telegram_pending','telegram_verify','telegram_withdrawal','telegram_confirmed','completed'] as $name)
            if(array_key_exists(42539,$state[$name]??[]))return null;
        return TelegramDeliveryStore::missing42539($p)?$p:null;
    }

    /** A later export can legitimately change the age of the same observation.
     * Compare both READY reads with the exact public offer at its own export time. */
    public static function recheckOffer(int $tv,array $receipt,array $expected,array $item,string $generated):void
    {
        $live=price_vitrine_db_snapshot(v2_data_db(),[$tv],time());
        tg279Need($live['generation']===$receipt['generation'] && $live['source_epoch']===$receipt['source_epoch'],
            'ad_ready_moved');
        $now=time();
        price_vitrine_telegram_item($tv,$expected,$item,$generated,$now);
        price_vitrine_telegram_item($tv,$live['entries'][$tv]??null,$item,$generated,$now);
    }

    /** Existing writer only. Reconcile a saved positive response without
     * touching Telegram. Missing proof or an ambiguous version stays pending.
     * The independent verifier still owns the terminal receipt. */
    private static function reconcileCollisions(array &$state,$lock,array &$out,array $scope,
        ChannelPostRegistryService $registry,Closure $permit,string $installed,int $until):void
    {
        $ads=&$state['telegram_ads'];
        foreach($ads['pending'] as $tv=>$intent){
            if(time()+75>=$until)return;
            $s=$scope[$tv]??null;
            if(($s['cid']??null)!==10 || isset($s['hold']) || isset($intent['registered'])
                || !isset($intent['evidence'],$intent['decision_order'],$ads['confirmed'][$tv])
                || isset($ads['held'][$tv]) || isset($ads['declined'][$tv]) || isset($ads['unknown'][$tv])
                || isset($state['holds'][$tv]) || isset($state['telegram_pending'][$tv])
                || isset($state['telegram_verify'][$tv]) || isset($state['telegram_withdrawal'][$tv])
                || isset($state['tv'.$tv.'_hold']) || isset(monitor_price_owner_excluded()[$tv])
                || !TelegramDeliveryRoutes::adRoute($tv,$s['url']))continue;
            $prior=$ads['confirmed'][$tv];$db=ConversationDb::connection();
            try{
                $tag=$intent['evidence'];unset($intent['evidence'],$intent['checked']);
                [$digest,[$legacy,$reply]]=TelegramDeliveryStore::evidence($intent);
                tg279Need($tag===$digest,'collision_evidence');
                $plan=TelegramDeliveryJournal::collisionPlan($s,$prior,$intent,$legacy,$reply);
                $html=TelegramDeliveryStore::page($s);
                $row=TelegramDeliveryStore::records($db,[$tv=>$s])[$tv][0];
                $status=TelegramDeliveryJournal::collisionState($db,$s,$row,$prior,$plan,$reply,$html);
            }catch(RuntimeException|TypeError|JsonException){
                $out['telegram_ads']['unverified'][]=$tv;continue;
            }
            $admission=null;
            $deadline=min($until,$permit($admission));
            tg279Need(($admission['telegram_ads']??false)===true && hook_runtime()===$installed,'telegram_approval');
            if(time()+30>=$deadline)return;
            try{
                if($status==='unregistered'){
                    TelegramDeliveryStore::assertCurrent($s,$row,$plan,TelegramDeliveryStore::records($db,[$tv=>$s])[$tv][0]);
                    $version=TelegramDeliveryStore::register($registry,$s,$row,$plan,$reply,$intent['at']);
                }else{
                    $version=(int)$row['version_id'];
                    if($status==='interrupted')TelegramDeliveryStore::finishCollision($db,$registry,$s,$row,$prior,$plan,$reply,$html);
                }
                $fresh=TelegramDeliveryStore::records($db,[$tv=>$s])[$tv][0];
                tg279Need((int)$fresh['version_id']===$version &&
                    TelegramDeliveryJournal::collisionState($db,$s,$fresh,$prior,$plan,$reply,$html)==='registered','collision_readback');
            }catch(RuntimeException|TypeError|JsonException){
                $out['telegram_ads']['unverified'][]=$tv;continue;
            }
            $ads['pending'][$tv]['registered']=$version;
            $ads['pending'][$tv]['recovered_event']=$plan['hash'];
            hook_append($lock,$state);
            $out['telegram_ads']['registered'][]=$tv;
        }
    }

    /** Read-only admission. A timeout is neither a rejection nor a successful edit.
     * Keep the original intent until two public reads and both registry checks pass. */
    private static function transportPlans(array $scope,array $state,string $receipt,int $now):array
    {
        $ads=$state['telegram_ads'];$plans=[];
        foreach($ads['pending'] as $tv=>$intent){
            $s=$scope[$tv]??null;
            if(($s['cid']??null)!==6 || isset($s['hold']) || !is_array($intent)
                || ($intent['tv']??null)!==$tv || ($intent['url']??null)!==$s['url']
                || !isset($intent['evidence'],$intent['checked'],$intent['receipt'],$intent['plan'],$intent['publication_id'],$intent['terms_sha256']) || !is_int($intent['at']??null)
                || !is_int($intent['checked']) || $intent['checked']> $now || $intent['checked']<intdiv($intent['at'],1000)
                || $intent['at']<=0 || $intent['at']>($now-300)*1000 || $intent['receipt']===$receipt
                || array_intersect_key($intent,array_flip(['withdrawal','restore','registered','recovered_event','copy_hold','max_hold','unknown_origin']))
                || isset($state['holds'][$tv]) || isset($state['telegram_pending'][$tv]) || isset($state['telegram_verify'][$tv])
                || isset($state['telegram_withdrawal'][$tv]) || isset($ads['held'][$tv]) || isset($ads['unknown'][$tv])
                || ($ads['confirmed'][$tv]['state']??null)!=='verified')continue;
            try{
                $key=$intent;unset($key['checked'],$key['evidence']);
                [$digest,[$plan,$response]]=TelegramDeliveryStore::evidence($key);
                if($digest!==$intent['evidence'] || !is_array($plan) || !is_array($response)
                    || !TelegramDeliveryStore::lostReply($response))continue;
                $hash=$plan['hash']??null;unset($plan['hash']);
                if($hash!==$intent['plan'] || tg279Hash($plan)!==$hash || ($plan['tv']??null)!==$tv || ($plan['mid']??null)!==$s['mid']
                    || ($plan['publication_id']??null)!==$intent['publication_id'])continue;
                $plans[$tv]=['plan'=>$plan,'original'=>$intent];
            }catch(RuntimeException|TypeError|JsonException){continue;}
        }
        return $plans;
    }

    private static function transportTarget(array $lost,array $plan,array $prior,array $current,?array $archive):void
    {
        $old=$lost['plan'];$intent=$lost['original'];
        foreach(['tv','mid','publication_id','version_id','source_hash','binding_sha256','media','photo','reply_markup','caption_entities']as $k)
            tg279Need(isset($old[$k])&&$plan[$k]===$old[$k],'ad_transport_identity');
        foreach(['publication_id','version_id','source_hash','binding_sha256','media','photo']as $k)
            tg279Need($current[$k]===$old[$k],'ad_transport_registry');
        $prefix=$current['base']."\n\n";
        tg279Need($current['caption']!==$old['caption'] && $current['caption']!==$plan['caption']
            && str_starts_with($old['caption'],$prefix) && str_starts_with($plan['caption'],$prefix)
            && hash('sha256',substr($old['caption'],strlen($prefix)))===$intent['terms_sha256']
            && hash('sha256',substr($current['caption'],strlen($prefix)))===$prior['terms_sha256']
            && str_starts_with($current['caption'],$prefix)
            && $plan['reply_markup']===['inline_keyboard'=>[[$current['button']]]]
            && ($archive['next_record']??null)!==$plan['record_id'],'ad_transport_changed');
    }

    /** Fresh receipt, scope, URL and version are checked again after the pacing delay. */
    public static function run(array &$state,$lock,array &$out,Closure $permit,string $installed,
        array $receipt,Closure $pace,int $until,array $activity,array $maxOnly=[],?array $pinnedReady=null):void
    {
        if(!defined('PRICE_TG_ADS_ENABLED')||!PRICE_TG_ADS_ENABLED)return;
        $readyMode=($receipt['kind']??null)==='ready-generation-v2';
        $context=$readyMode
            ? $pinnedReady!==null&&price_ready_pass_matches($state,$receipt,hash_file('sha256',__FILE__))
                &&($out['ready_plan_sha256']??null)===($receipt['record_marks_sha256']??null)
                &&($out['vitrine_generation']??null)===($receipt['generation']??null)
            : $pinnedReady===null&&($state['nightly_cycle']['state']??null)==='started'
                && ($state['nightly_cycle']['native_receipt_sha256']??null)===$receipt['receipt_sha256']
                && ($state['nightly_cycle']['verify_bundle']??null)===hash_file('sha256',__FILE__);
        tg279Need(is_resource($lock) && ($state['telegram_ads']['scope']??null)===TelegramDeliveryRoutes::digest()
            &&$context&&monitor_price_live_mode()==='both' && empty($state['xml_pending']),'telegram_execution_context');
        foreach([$readyMode?'ready_plan_sha256':'minima_sha256','vitrine_generation'] as $field){
            tg279Need(is_string($out[$field]??null)&&preg_match('/^[a-f0-9]{64}$/D',$out[$field])===1,'missing_ready_proof');
        }
        $ads=&$state['telegram_ads'];
        $scope=TelegramDeliveryRoutes::additional();
        $db=ConversationDb::connection();
        $registry=new ChannelPostRegistryService($db);
        if($readyMode && !empty($ads['pending']) && ($out['scanned_pairs']??0)===1043
            && empty($out['bounded_pass_stopped']) && empty($out['channel_delivery']['xml_waiting_ids']))
            self::reconcileCollisions($state,$lock,$out,$scope,$registry,$permit,$installed,$until);
        $prior=self::priorRefusals($scope,$ads,$receipt['receipt_sha256']);
        // A preflight stop rotates its address to the tail. Preserve the first
        // outstanding FIFO turn across receipts even when historical addresses
        // would otherwise jump back to the front every time.
        $carried=$ads['waiting']??[];
        $before=$ads['negative']??[];
        $checkExpiry=$readyMode && ($out['scanned_pairs']??0)===1043 && empty($out['bounded_pass_stopped'])
            && empty($out['channel_delivery']['xml_waiting_ids']) && count($scope)===756;
        $lost=$checkExpiry?self::transportPlans($scope,$state,$receipt['receipt_sha256'],time()):[];
        $seen=[];$refresh=true;$rejections=[10=>0,6=>0];$deniedCopy=null;
        while(time()+75<$until&&!delivery_telegram_blocked($state,$out,time())){
            if($refresh || time()-tg279Epoch($snapshot['generatedAt'])>85){
                try{[$snapshot,$telegram,$all]=self::read($until);}
                catch(RuntimeException $failure){
                    // An unavailable public XML may defer this queue. Never mask a changed route or pin.
                    if(!in_array($failure->getMessage(),['hook_route_feed_unavailable_stop','hook_route_deadline'],true))throw $failure;
                    $out['telegram_ads']['feed_unavailable']=true;
                    break;
                }
                $view=$ads;
                $unknown=$readyMode?self::unresolved42539($state,$receipt):null;
                $candidates=$prior+$lost;
                if($unknown!==null)$candidates[42539]=$unknown;
                $view['pending']=array_diff_key($ads['pending'],$candidates);
                // Only this ephemeral queue view can see through a native-only hold.
                foreach($maxOnly as $id=>$p)if(isset($p['copy_binding'])&&($view['held'][$id]??null)==='native_holds'
                    &&TelegramDeliveryRoutes::maxOnlyMatches($scope[$id],$state,$p,$p['minimum']))unset($view['held'][$id]);
                $q=TelegramDeliveryRoutes::reconcile($snapshot,$telegram,$all,$view,$state,time(),$maxOnly,$prior,$readyMode);
                if($readyMode){
                    // Disabled routes and redirects to originals have no ad copy to edit.
                    $active=0;$public=TelegramDeliveryRoutes::publicMap();
                    foreach($q['held'] as $id)if($scope[$id]['url']===($public[$id]??null))++$active;
                    $out['telegram_ads']['active_held']=$active;
                }
                $ads['waiting']=array_values(array_diff($q['waiting'],array_keys($candidates)));
                // Only a new edit can depend on the ready head. An already
                // recorded response is reconciled independently. Never drop a
                // waiting ID from the saved FIFO if its export is behind.
                try{
                    $ready=$readyMode?['generation'=>$receipt['generation'],'entries'=>$pinnedReady]
                        :price_vitrine_db_snapshot(v2_data_db(),array_keys($scope),time());
                }catch(RuntimeException|JsonException|TypeError){
                    $out['telegram_ads']['ready_unavailable']=true;
                    break;
                }
                // These stats describe the last read. A new read can observe a
                // newer complete generation while the primary cursor is pinned.
                $out['telegram_ads']['last_ready_generation']=$ready['generation'];
                $out['telegram_ads']['last_ready_deferred']=[];
                foreach($q['fresh'] as $id=>$item){
                    try{
                        $q['fresh'][$id]=price_vitrine_telegram_item($id,$ready['entries'][$id]??null,
                            $item,$snapshot['generatedAt'],time());
                    }catch(RuntimeException|TypeError){
                        $out['telegram_ads']['last_ready_deferred'][]=$id;
                        unset($q['fresh'][$id]);
                    }
                }
                $q['waiting']=array_values(array_intersect($q['waiting'],array_keys($q['fresh'])));
                unset($ready);
                $withdrawals=[];
                if($checkExpiry){
                    $watch=[];
                    $withdrawals=TelegramAdWithdrawal::watch($state,$receipt,$pinnedReady,$q['empty'],$snapshot,$before,$watch);
                    $ads['negative']=$watch;
                    $out['telegram_ads']['watching']=count($watch);
                    $q['waiting']=array_merge(array_keys($withdrawals),$q['waiting']);
                }
                $deltas=[];$rankAt=time();
                foreach($q['fresh'] as $id=>$item){
                    $score=self::urgency($ads['confirmed'][$id]??$ads['previous'][$id]??[],
                        $item['offers'][0]['price'],$telegram[$id]['block']??'',$rankAt);
                    if($score>0)$deltas[$id]=$score;
                }
                $queues=self::queues($q['waiting'],$scope,$activity,$deltas);
                // Reserve one previously queued turn before the historical
                // editor preference. Never add an address to the eligible set.
                $originals=array_filter($queues[6],static fn($tv)=>isset($scope[$tv]['previous_price'])
                    && TelegramDeliveryStore::originalEditor($scope[$tv]),ARRAY_FILTER_USE_KEY);
                $queues[6]=$originals+$queues[6];
                foreach($carried as $id){
                    if(isset($queues[6][$id]) && !isset($prior[$id])){
                        $queues[6]=[$id=>true]+$queues[6];
                        break;
                    }
                }
                if($readyMode){
                    $protected=$withdrawals+$candidates+$ads['pending'];
                    foreach([6,10] as $channel){
                        $queues[$channel]=self::expiryTurns($queues[$channel],$deltas,$protected);
                    }
                }
                if($readyMode && $carried){
                    $blocked=array_intersect_key($maxOnly,array_flip($state['telegram_waiting_ids']??[]));
                    $queues[6]=self::pairedTurn($queues[6],$carried,$blocked,$ads['pending']);
                }
                if($readyMode && $q['clocks']){
                    foreach([6,10] as $channel){
                        $queues[$channel]=TelegramDeliveryRoutes::clockTurns(
                            array_diff_key($queues[$channel],$seen),$q['clocks'],$protected+$lost+$prior);
                    }
                }
                $out['telegram_ads']['revision']=$snapshot['revision'];
                foreach(['pending','held','done','empty','unchanged','unread']as $kind)$out['telegram_ads'][$kind]=count($q[$kind]);
                hook_append($lock,$state);
                $refresh=false;
            }
            if($deniedCopy!==null && $rejections[6]<self::PAUSE_AFTER){
                $queues[6]=self::afterRefusal($queues[6],$scope,$ads['confirmed']+$ads['previous'],$deniedCopy);
            }
            $turn=self::nextTurn($queues,$seen,$rejections,$ads['next_channel']??10);
            if($turn===null)break;
            [$tv,$ads['next_channel']]=$turn;
            $s=$scope[$tv];$seen[$tv]=true;
            if($s['cid']===6)$carried=[];
            if(time()+75>=$until)break;
            $independent=isset($maxOnly[$tv]['copy_binding']);
            $withdraw=isset($withdrawals[$tv]);
            $restore=($ads['confirmed'][$tv]['state']??null)==='withdrawn';
            $resume=isset($lost[$tv]);
            $recover=$tv===42539 && $unknown!==null;
            $tie=null;$readyOrder=null;$readyOrderLiveExpiry=null;
            // Persist the FIFO cursor before checking the exact locked tail.
            // A failed append must stop the writer, never just skip this row.
            if($independent)hook_append($lock,$state);
            try{
                $stage='registry';
                $row=TelegramDeliveryStore::records($db,[$tv=>$s])[$tv][0];
                $stage='editor';
                $publisher=TelegramDeliveryStore::checkChannel($registry,$s,$row);
                // Overlap only read-only registry and channel checks with the previous
                // edit's cooldown. Public caption, current offer, permit, version and
                // durable intent are all checked after the full spacing interval.
                $stage='pacing';
                $pace(false);
                if(time()+75>=$until)break;
                $stage='read';
                $row['public_html']=TelegramDeliveryStore::page($s);
                $row['generatedAt']=$snapshot['generatedAt'];$row['now']=time();
                $previous=$ads['confirmed']+$ads['previous'];
                if($independent){
                    $stage='copy_history';
                    $own=TelegramPriceHistory::partialCopyPrior($lock,$state,$s,$maxOnly[$tv],$maxOnly[$tv]['minimum'],$row);
                    if($own!==null)$previous[$tv]=$own;
                }
                $stage='terms';
                if($withdraw)$plan=TelegramAdWithdrawal::plan($s,$row,$state,$withdrawals[$tv],$receipt);
                else{
                    $args=[$tv,$row,$q['fresh'][$tv],$telegram[$tv],$all[$tv],$snapshot['revision'],
                        $ads['baseline'],array_diff_key($ads['pending'],$candidates),$independent?$view['held']:$ads['held'],$previous];
                    $last=$ads['confirmed'][$tv]??null;
                    // Current READY authority may select a different eligible tour
                    // with an equal/earlier observation. Only a terminal verified
                    // prior, not an unresolved/held/withdrawn operation, qualifies.
                    $readyOrder=null;
                    // Preserve the reviewed same-second path and its existing
                    // two-feed/public preflight contract for the two scoped routes.
                    $scopedTie=$readyMode && in_array($tv,[1429,28581],true)
                        && ($last['state']??null)==='verified'
                        && ($last['observed_at']??null)===($pinnedReady[$tv]['minimum']['observed_at']??null);
                    if(!$scopedTie && $readyMode && !$recover && !$withdraw && !$restore
                        && is_array($last) && $previous[$tv]===$last
                        && !isset($prior[$tv]) && ($resume || !isset($ads['pending'][$tv])) && !isset($ads['held'][$tv])
                        && isset($pinnedReady[$tv]['minimum'])
                        && (!isset($state['holds'][$tv]) || ((!$independent || $own===$last)
                            && TelegramDeliveryRoutes::maxOnlyMatches($s,$state,$maxOnly[$tv],$pinnedReady[$tv]['minimum'])))
                        && !isset($state['telegram_withdrawal'][$tv])
                        && in_array($last['state']??null,['verified','confirmed'],true)
                        && is_string($last['observed_at']??null)
                        && tg279Epoch($last['observed_at'])>=tg279Epoch($pinnedReady[$tv]['minimum']['observed_at'])
                        && ($last['record_id']??null)!==$pinnedReady[$tv]['minimum']['record_id']){
                        $item=$q['fresh'][$tv];
                        price_vitrine_telegram_item($tv,$pinnedReady[$tv],$item,$snapshot['generatedAt'],time());
                        $selected=TelegramPricePreview::checkFeeds($s,$item,$telegram[$tv],$all[$tv],$snapshot['revision'],$snapshot['generatedAt'],time());
                        tg279Need(is_array($selected)&&($snapshot['readyGeneration']??null)===$receipt['generation']
                            && price_ready_pass_matches($state,$receipt,hash_file('sha256',__FILE__)),'ad_replacement');
                        $selectedPrice=tg279Price($tv,$selected,$snapshot['generatedAt'],time());
                        tg279Need($selectedPrice['record_id']===$pinnedReady[$tv]['minimum']['record_id'],'ad_replacement_record');
                        $priorAt=tg279ReadyPriorAt($s,$row,$last);
                        tg279Need(is_int($priorAt),'ad_replacement_time');
                        $readyOrder=['receipt'=>$receipt,'revision'=>$snapshot['revision'],'prior'=>tg279Hash($last),'prior_verified_at'=>$priorAt,
                            'record'=>$selectedPrice['record_id'],'terms'=>hash('sha256',$selectedPrice['block']),
                            'date'=>$selectedPrice['observed_at'],'expiry'=>$selectedPrice['expires_at'],
                            'url'=>$s['url'],'publication'=>(int)$row['publication_id'],'version'=>(int)$row['version_id'],
                            'row'=>tg279Hash([$row['snapshot_json'],$row['receipt_json']])];
                        $args[1]['ready_decision_order']=$readyOrder;
                        $tie=['prior'=>$readyOrder['prior'],'record'=>$readyOrder['record'],'epoch'=>$receipt['source_epoch']];
                    }
                    if($scopedTie){
                        tg279Need(!isset($prior[$tv]) && (!array_key_exists($tv,$state['holds']??[])
                                || TelegramDeliveryRoutes::maxOnlyMatches($s,$state,$maxOnly[$tv]??[],$pinnedReady[$tv]['minimum']))
                            && !isset($state['telegram_withdrawal'][$tv]) && $previous[$tv]===$last
                            && price_ready_pass_sha($last['terms_sha256']??null)
                            && ($snapshot['readyGeneration']??null)===$receipt['generation']
                            && ($last['record_id']??null)!==$pinnedReady[$tv]['minimum']['record_id'],'ad_replacement');
                        $tie=['prior'=>tg279Hash($last),'record'=>$pinnedReady[$tv]['minimum']['record_id'],
                            'epoch'=>$receipt['source_epoch']];
                        $args[1]['ready_same_second']=$tie;
                    }
                    $plan=isset($s['previous_price'])?TelegramPricePreview::copyPlan(...$args):TelegramPricePreview::plan(...$args);
                }
                $stage='expiring';
                tg279Need(is_array($plan) && tg279Epoch($plan['expires_at'])>time()+65,'telegram_expiring');
                if($resume)tg279Need(!$withdraw&&!$restore&&!$recover&&!$independent&&$previous[$tv]===$last
                    && $ads['pending'][$tv]===$lost[$tv]['original'],'ad_transport_state');
                $stage='new_observation';
                if(isset($prior[$tv]))self::successor($prior[$tv],$plan,$ads['pending'][$tv]['at']);
                if($recover){
                    $at=tg279Epoch($plan['observed_at']);
                    tg279Need(!$withdraw && !$restore && !$independent && !isset($prior[$tv])
                        && $s['cid']===6 && $s['mid']===1518 && $s['group']==='wave1_20' && $s['url']===$unknown['url']
                        && $plan['publication_id']===4801 && $plan['version_id']===26606
                        && $plan['record_id']===$pinnedReady[$tv]['minimum']['record_id']
                        && ($snapshot['readyGeneration']??null)===$receipt['generation']
                        && $at>intdiv($unknown['at'],1000) && $at<=$receipt['source_epoch']
                        && $plan['hash']!==$unknown['plan'] && hash('sha256',$telegram[$tv]['block'])!==$unknown['terms_sha256']
                        && (float)$telegram[$tv]['price']!==(float)$unknown['amount'],'ad_unknown_successor');
                }
                $stage='original_caption';
                if(!empty($publisher['original']))TelegramDeliveryStore::originalCaption($s,$plan);
            }catch(RuntimeException|TypeError|JsonException $error){
                if($stage==='pacing')throw $error;
                $out['telegram_ads']['skipped_stage'][$tv]=$stage;
                // Failed preflight cannot consume a provider turn. Revalidate next native receipt.
                $out['telegram_ads']['skipped'][]=$tv;
                if(isset($prior[$tv])||$withdraw||$recover)continue;
                $ads['waiting']=array_values(array_diff($ads['waiting'],[$tv]));
                $ads['waiting'][]=$tv;
                continue;
            }
            try{$latest=HotelOfferFeed::snapshot(10,true);}
            catch(RuntimeException|JsonException){
                $out['telegram_ads']['source_unavailable']=true;
                break;
            }
            if($latest['revision']!==$snapshot['revision']){
                $refresh=true;
                unset($seen[$tv]);
                continue;
            }
            $admission=null;
            $deadline=min($until,$permit($admission));
            tg279Need(($admission['telegram_ads']??false)===true && hook_runtime()===$installed,'telegram_approval');
            try{
                if($tie!==null || $recover || $resume){
                    [$check,$tg,$both]=self::read($deadline);
                    $items=array_column($check['items'],null,'tourvisorHotelId');
                    tg279Need(count($check['items'])===1589 && count($items)===1589 && isset($items[$tv])
                        && price_ready_pass_matches($state,$receipt,hash_file('sha256',__FILE__))
                        && ($latest['readyGeneration']??null)===$receipt['generation']
                        && ($check['readyGeneration']??null)===$receipt['generation']
                        && $check['revision']===$snapshot['revision'] && ($tg[$tv]??null)===$telegram[$tv]
                        && ($both[$tv]??null)===$all[$tv] && ($recover || ($resume && $tie===null) || ($tie['prior']===tg279Hash($ads['confirmed'][$tv])
                            && $tie['record']===$plan['record_id'])),'ad_replacement_moved');
                    $item=$items[$tv];
                    $offer=TelegramPricePreview::checkFeeds($s,$item,$tg[$tv],$both[$tv],$check['revision'],$check['generatedAt'],time());
                    tg279Need(($offer['recordId']??null)===$plan['record_id'],'ad_replacement_record');
                    self::recheckOffer($tv,$receipt,$pinnedReady[$tv],$item,$check['generatedAt']);
                    if($resume){
                        $read=$row;$read['public_html']=TelegramDeliveryStore::page($s);
                        $cur=tgAnyTourCurrent($s,$read,$last,isset($s['previous_price']));
                        self::transportTarget($lost[$tv],$plan,$last,$cur,$ads['transport_archive'][$tv]??null);
                    }
                    if($readyOrder!==null){
                        tg279Need($readyOrder['receipt']===$receipt && $readyOrder['revision']===$check['revision']
                            && ($resume || !isset($ads['pending'][$tv])) && !isset($ads['held'][$tv])
                            && (!isset($state['holds'][$tv]) || ((!$independent || $own===$last)
                                && TelegramDeliveryRoutes::maxOnlyMatches($s,$state,$maxOnly[$tv],$pinnedReady[$tv]['minimum'])))
                            && $ads['confirmed'][$tv]===$last && $readyOrder['prior']===tg279Hash($last),'ad_replacement_moved');
                        $same=$row;$same['public_html']=TelegramDeliveryStore::page($s);$same['generatedAt']=$check['generatedAt'];
                        $same['now']=time();$same['ready_decision_order']=$readyOrder;
                        $reprice=tg279Price($tv,$offer,$check['generatedAt'],time());
                        // A projection may shorten expiry; do not renew or alter the pinned plan.
                        tg279Need($reprice['record_id']===$readyOrder['record'] && hash('sha256',$reprice['block'])===$readyOrder['terms']
                            && $reprice['observed_at']===$readyOrder['date'] && tg279Epoch($reprice['expires_at'])<=tg279Epoch($readyOrder['expiry']),'ad_replacement_moved');
                        $same['ready_decision_order']['expiry']=$reprice['expires_at'];
                        $readyOrderLiveExpiry=$reprice['expires_at'];$deadline=min($deadline,$receipt['deadline'],tg279Epoch($readyOrderLiveExpiry));
                        $current=$s['cid']===10?tg279Current($s,$same,$last):tgAnyTourCurrent($s,$same,$last,isset($s['previous_price']));
                        tg279Need(tg279ReadyOrder($s,$same,$reprice,$last,$current) && $plan['caption']===$current['base']."

".$reprice['block']
                            && $plan['version_id']===$current['version_id'],'ad_replacement_moved');
                    }
                    if($recover){
                        // The registry and public caption must still be the exact
                        // original, including the sole button and the pinned photo.
                        $read=$row;$read['public_html']=TelegramDeliveryStore::page($s);
                        $cur=tg259Current($s,$read);
                        tg279Need(hash('sha256',$cur['caption'])===$s['text'] && $cur['caption']===$cur['base']
                            && hash('sha256',$cur['button']['url'])===$s['button']
                            && hash('sha256',$cur['photo'])===$s['photo']
                            && $plan['source_hash']===$cur['source_hash'] && $plan['binding_sha256']===$cur['binding_sha256']
                            && $plan['caption']===$cur['caption']."\n\n".$tg[$tv]['block'],'ad_unknown_original');
                    }
                }
                if($withdraw || $restore){
                    tg279Need($readyMode && !$independent && !isset($prior[$tv]),'ad_expiry_scope');
                    TelegramAdWithdrawal::source($s,$state,$receipt,$latest,$pinnedReady[$tv],$telegram[$tv],$all[$tv],$withdraw);
                }
                $again=TelegramDeliveryStore::records($db,[$tv=>$s])[$tv][0];
                TelegramDeliveryStore::assertCurrent($s,$row,$plan,$again);
                if($independent)tg279Need(TelegramPriceHistory::partialCopyPrior($lock,$state,$s,$maxOnly[$tv],
                    $plan+['price'=>$telegram[$tv]['price']],$again)===$own,'copy_prior_changed');
                if($withdraw && array_key_exists($tv,$state['holds']??[])){
                    tg279Need(($plan['max_hold']??null)===tg279Hash($state['holds'][$tv])
                        && TelegramDeliveryRoutes::blankAllowed($s,$state),'ad_withdraw_max_hold');
                }elseif(array_key_exists($tv,$state['holds']??[])){
                    tg279Need(TelegramDeliveryRoutes::maxOnlyMatches($s,$state,$maxOnly[$tv]??[],
                        $plan+['price'=>$telegram[$tv]['price']]),'legacy_copy');
                }
            }catch(RuntimeException|TypeError|JsonException){
                $out['telegram_ads']['skipped_stage'][$tv]='registry_changed';
                $out['telegram_ads']['skipped'][]=$tv;
                continue;
            }
            // Do not catch a malformed or unreadable child journal as a per-row failure.
            if(!$withdraw && isset($state['holds'][$tv])){
                $proof=$maxOnly[$tv];
                $child=hook_journal(delivery_current_original_operation($state,$proof['minimum']));
                if(isset($proof['original_sha'])
                    ? ($child===null || TelegramDeliveryRoutes::originalProof($s,$state,$proof['origin'],$proof['minimum'],$child)!==$proof['original_sha'])
                    : $child!==null){
                    $out['telegram_ads']['skipped_stage'][$tv]='original_proof';
                    $out['telegram_ads']['skipped'][]=$tv;continue;
                }
            }
            if(time()+65>=$deadline)break;
            if(time()+65>=tg279Epoch($plan['expires_at'])){
                // Seen only in this pass. Its turn stays in the durable queue.
                $out['telegram_ads']['skipped_stage'][$tv]='expiring';
                $out['telegram_ads']['skipped'][]=$tv;
                continue;
            }
            $intent=['tv'=>$tv,'url'=>$s['url'],'publication_id'=>$plan['publication_id'],'plan'=>$plan['hash'],
                'terms_sha256'=>hash('sha256',$telegram[$tv]['block']),'amount'=>$telegram[$tv]['price'],'at'=>(int)floor(microtime(true)*1000),
                'receipt'=>$receipt['receipt_sha256']];
            if($withdraw)$intent['withdrawal']=tg279Hash($ads['confirmed'][$tv]);
            if($restore)$intent['restore']=tg279Hash($ads['confirmed'][$tv]);
            if($tie!==null)$intent['replacement']=$tie['prior'];
            if($readyOrder!==null)$intent['decision_order']=['kind'=>'ready-verified-decision-order-v1',
                'prior'=>$readyOrder['prior'],'record'=>$readyOrder['record'],'terms'=>$readyOrder['terms'],
                'receipt'=>$receipt['receipt_sha256'],'generation'=>$receipt['generation'],'revision'=>$readyOrder['revision'],
                'decision_at'=>$receipt['started_at'],'prior_verified_at'=>$readyOrder['prior_verified_at'],
                'publication'=>$plan['publication_id'],'version'=>$plan['version_id'],
                'observed_at'=>$plan['observed_at'],'expires_at'=>$plan['expires_at'],'live_expires_at'=>$readyOrderLiveExpiry];
            if($recover){
                if(self::unresolved42539($state,$receipt)!==$unknown)continue;
                $intent['unknown_origin']=self::UNKNOWN_42539_SHA256;
                // One append archives the unresolved intent and fences the
                // new offer. Even a lost second response cannot enter again.
                $ads['unknown'][$tv]=['state'=>'historical_unknown_missing_evidence','original'=>$unknown,
                    'successor'=>tg279Hash($intent),'record_id'=>$plan['record_id'],'observed_at'=>$plan['observed_at']];
            }
            $ads['waiting']=array_values(array_diff($ads['waiting'],[$tv]));
            if($withdraw && isset($plan['max_hold']))$intent['max_hold']=$plan['max_hold'];
            elseif(isset($state['holds'][$tv]))$intent['max_only']=tg279Hash($maxOnly[$tv]);
            if($independent)$intent['copy_hold']=$maxOnly[$tv]['hold_hash'];
            $replace=isset($prior[$tv]);
            if($replace){
                $ads['declined'][$tv]=$ads['pending'][$tv];
                unset($prior[$tv]);
                $out['telegram_ads']['new_observation_after_refusal'][]=$tv;
            }
            if($resume){
                $archive=$ads['transport_archive'][$tv]??null;
                $ads['transport_archive'][$tv]=['original'=>$lost[$tv]['original'],'next_record'=>$plan['record_id'],
                    'successor'=>tg279Hash($intent),'at'=>$intent['at']];
                unset($lost[$tv]);
            }
            $ads['pending'][$tv]=$intent;
            hook_append($lock,$state);
            // From here on a lost response must remain fenced. Never retry a write.
            if(time()+55>=$deadline || time()+55>=tg279Epoch($plan['expires_at'])){
                // No provider call occurred. Persist the cancellation before allowing a future pass.
                if($resume){
                    $ads['pending'][$tv]=$ads['transport_archive'][$tv]['original'];
                    if($archive===null)unset($ads['transport_archive'][$tv]);
                    else $ads['transport_archive'][$tv]=$archive;
                }elseif($recover){
                    $ads['pending'][$tv]=$unknown;
                }elseif($replace){
                    $ads['pending'][$tv]=$ads['declined'][$tv];
                    unset($ads['declined'][$tv]);
                    array_pop($out['telegram_ads']['new_observation_after_refusal']);
                }else{
                    unset($ads['pending'][$tv]);
                    if(!$withdraw)array_unshift($ads['waiting'],$tv);
                }
                hook_append($lock,$state);
                if(time()+55>=$deadline)break;
                $out['telegram_ads']['skipped_stage'][$tv]='expiring';
                $out['telegram_ads']['skipped'][]=$tv;
                continue;
            }
            $started=hrtime(true);
            try{$reply=TelegramDeliveryStore::edit($s,$plan,$deadline,$publisher);}
            catch(TelegramOriginalPreflight $failure){
                // No caption request was started. Do not lose or reattempt this item in the same pass.
                if($resume){
                    $ads['pending'][$tv]=$ads['transport_archive'][$tv]['original'];
                    if($archive===null)unset($ads['transport_archive'][$tv]);
                    else $ads['transport_archive'][$tv]=$archive;
                }elseif($recover){
                    $ads['pending'][$tv]=$unknown;
                }elseif($replace){
                    $ads['pending'][$tv]=$ads['declined'][$tv];
                    unset($ads['declined'][$tv]);
                    array_pop($out['telegram_ads']['new_observation_after_refusal']);
                }else{
                    unset($ads['pending'][$tv]);
                    if(!$withdraw)$ads['waiting'][]=$tv;
                }
                $out['telegram_ads']['skipped_stage'][$tv]='original_preflight';
                $out['telegram_ads']['skipped'][]=$tv;
                hook_append($lock,$state);
                break;
            }
            catch(RuntimeException|JsonException|TypeError $failure){
                if($failure->getMessage()==='tg279_telegram_plan_identity')throw $failure;
                $out['telegram_ads']['unresolved'][]=$tv;
                if(self::pausePublisher($s,$publisher,$rejections,$out,'edit_unverified'))continue;
                $state['telegram_retry_until']=max($state['telegram_retry_until']??0,time()+61);
                hook_append($lock,$state);
                break;
            }finally{$pace(true,$started);}
            [$digest]=TelegramDeliveryStore::evidence($intent,[$plan,$reply]);
            $ads['pending'][$tv]['evidence']=$digest;
            if(($reply['http']??null)===429||($reply['data']['error_code']??null)===429){
                $retry=$reply['data']['parameters']['retry_after']??null;
                $seconds=is_int($retry)&&$retry>0?$retry:60;
                $state['telegram_retry_until']=$seconds>=PHP_INT_MAX-time()?PHP_INT_MAX:time()+$seconds+1;
                $out['channel_delivery']['telegram']['rate_limited']=true;
                hook_append($lock,$state);
                break;
            }
            hook_append($lock,$state);
            // A proven negative reply is not a registration. Keep its saved intent and
            // evidence fenced against replay, including after a crash or a fresh receipt.
            if(self::invalidMessage($reply)){
                $out['telegram_ads']['unresolved'][]=$tv;
                $out['telegram_ads']['invalid_message'][]=$tv;
                if($s['cid']===6)$deniedCopy=isset($s['previous_price']);
                if(++$rejections[$s['cid']]===self::PAUSE_AFTER)$out['telegram_ads']['paused_channels'][]=$s['cid'];
                continue;
            }
            // A concurrent claim or registry change must leave this intent pending.
            try{
                TelegramDeliveryStore::assertCurrent($s,$row,$plan,TelegramDeliveryStore::records($db,[$tv=>$s])[$tv][0]);
                $ads['pending'][$tv]['registered']=TelegramDeliveryStore::register($registry,$s,$row,$plan,$reply,$intent['at']);
            }catch(RuntimeException|TypeError|JsonException){
                if($s['cid']===6 && ($reply['http']??null)===200 && isset($reply['data']['result'])){
                    try{
                        $fresh=TelegramDeliveryStore::records($db,[$tv=>$s])[$tv][0];
                        $observedId=TelegramDeliveryStore::observed($db,$s,$fresh,$plan,$reply,$intent['at']);
                    }catch(RuntimeException|TypeError|JsonException){$observedId=null;}
                    if($observedId!==null){
                        $ads['pending'][$tv]['registered']=$observedId;
                        $out['telegram_ads']['registered'][]=$tv;
                        $out['telegram_ads']['already_observed'][]=$tv;
                        hook_append($lock,$state);
                        $rejections[6]=0;
                        continue;
                    }
                }
                $out['telegram_ads']['unresolved'][]=$tv;
                if(self::pausePublisher($s,$publisher,$rejections,$out,'registration_unverified'))continue;
                if(($reply['http']??0)!==400 || !empty($reply['transport_error'])){
                    $state['telegram_retry_until']=max($state['telegram_retry_until']??0,time()+61);
                    hook_append($lock,$state);
                }
                break;
            }
            $out['telegram_ads']['registered'][]=$tv;
            hook_append($lock,$state);
            // Only a durable registration by this publisher breaks its refusal streak.
            if($s['cid']===6)$rejections[6]=0;
        }
        $out['telegram_ads']['waiting']=count($ads['waiting']);
        $out['telegram_ads']['waiting_by_channel']=[10=>0,6=>0];
        foreach($ads['waiting'] as $tv)++$out['telegram_ads']['waiting_by_channel'][$scope[$tv]['cid']];
        $out['telegram_ads']['pending']=count($ads['pending']);
    }
}

/** Lifetime of an already verified ad caption. Both directions use the same
 * pending intent, immutable response and registry checks as a priced edit. */
final class TelegramAdWithdrawal
{
    private const ABSENT=['deferred'=>'no_fresh_observation'];

    /** Rebuild from the preceding pass, never from another refresh in this pass.
     * A missing, unread, unverified or young observation breaks the sequence. */
    public static function watch(array $state,array $receipt,array $pinned,array $empty,array $snapshot,
        array $previous,array &$watch):array
    {
        $watch=[];$eligible=[];
        if(($snapshot['readyGeneration']??null)!==$receipt['generation']
            || count($pinned)!==1581 || count($snapshot['items']??[])!==1589
            || !price_ready_pass_matches($state,$receipt,hash_file('sha256',__FILE__)))return [];
        $items=array_column($snapshot['items'],null,'tourvisorHotelId');
        if(count($items)!==1589)return [];
        $scope=TelegramDeliveryRoutes::additional();
        $last=$state['ready_cycle_previous']??[];
        foreach($empty as $tv){
            $s=$scope[$tv];$prior=$state['telegram_ads']['confirmed'][$tv]??null;
            if(($pinned[$tv]??null)!==self::ABSENT || ($items[$tv]['state']??null)!=='no_fresh_observation'
                || ($items[$tv]['offers']??null)!==[] || !TelegramDeliveryRoutes::blankAllowed($s,$state)
                || ($prior['state']??null)!==($s['cid']===6?'verified':'confirmed')
                || ($prior['tv']??null)!==$tv || ($prior['mid']??null)!==$s['mid']
                || !price_ready_pass_sha($prior['record_id']??null) || !price_ready_pass_sha($prior['terms_sha256']??null)
                || !price_ready_pass_sha($prior['plan_hash']??null) || !price_ready_pass_sha($prior['source_hash']??null)
                || !is_string($prior['observed_at']??null) || !isset($prior['amount']))continue;
            try{$at=tg279Epoch($prior['observed_at']);}catch(RuntimeException){continue;}
            if($at+129600>$receipt['source_epoch'])continue;
            $mark=['generation'=>$receipt['generation'],'epoch'=>$receipt['source_epoch'],
                'receipt'=>$receipt['receipt_sha256'],'revision'=>$snapshot['revision'],'prior'=>tg279Hash($prior)];
            if(isset($state['holds'][$tv]))$mark['max_hold']=tg279Hash($state['holds'][$tv]);
            $watch[$tv]=$mark;
            $before=$previous[$tv]??null;
            if(!is_array($before) || !in_array($last['state']??null,['partial','completed'],true)
                || ($before['max_hold']??null)!==($mark['max_hold']??null)
                || !price_ready_pass_sha($before['revision']??null) || ($before['prior']??null)!==$mark['prior']
                || ($before['receipt']??null)!==($last['receipt']['receipt_sha256']??null)
                || ($before['generation']??null)!==($last['receipt']['generation']??null)
                || ($before['epoch']??null)!==($last['receipt']['source_epoch']??null)
                || !is_int($before['epoch']??null) || $before['epoch']<$at+129600
                || $before['epoch']>=$mark['epoch'] || $before['generation']===$mark['generation']
                || $before['receipt']===$mark['receipt'])continue;
            $eligible[$tv]=[$before,$mark];
        }
        return $eligible;
    }

    /** The caller already compared both public XMLs to their pinned templates.
     * Immediately before persisting intent, recheck both the public and DB heads. */
    public static function source(array $s,array $state,array $receipt,array $latest,array $expected,
        array $telegram,array $all,bool $withdraw):void
    {
        $id=$s['tv'];$items=array_column($latest['items'],null,'tourvisorHotelId');
        tg279Need(TelegramDeliveryRoutes::blankAllowed($s,$state) && count($items)===1589
            && count($latest['items'])===1589 && isset($items[$id])
            && price_ready_pass_matches($state,$receipt,hash_file('sha256',__FILE__))
            && ($latest['readyGeneration']??null)===$receipt['generation']
            && abs(time()-tg279Epoch($latest['generatedAt']))<=120,'ad_expiry_source');
        $item=$items[$id];
        $o=TelegramPricePreview::checkFeeds($s,$item,$telegram,$all,$latest['revision'],$latest['generatedAt'],time());
        if(!$withdraw){
            tg279Need($o!==null && $state['telegram_ads']['confirmed'][$id]['state']==='withdrawn','ad_restore_source');
            TelegramDelivery::recheckOffer($id,$receipt,$expected,$item,$latest['generatedAt']);
            return;
        }
        tg279Need($expected===self::ABSENT && $o===null
            && ($item['state']??null)==='no_fresh_observation','ad_expiry_unread');
        $live=price_vitrine_db_snapshot(v2_data_db(),[$id],time());
        tg279Need($live['generation']===$receipt['generation'] && $live['source_epoch']===$receipt['source_epoch']
            && ($live['entries'][$id]??null)===$expected,'ad_expiry_moved');
    }

    private static function current(array $s,array $row,array $r):array
    {
        $current=$s['cid']===10?tg279Current($s,$row,$r):tgAnyTourCurrent($s,$row,$r,isset($s['previous_price']));
        $button=$current['button']??['text'=>$row['button_text'],'url'=>$current['url']];
        tg279Need(hash('sha256',$current['base'])===($s['base']??$s['text'])
            && hash('sha256',$button['url'])===$s['button'] && hash('sha256',$current['photo'])===$s['photo']
            && $button['text']===($s['cid']===10?'✈️ Узнать стоимость тура':'✈️ Рассчитать на мои даты')
            && tg279Units($current['base'])<=1024 && trim($current['base'])!==''
            && !preg_match('/Цена найдена мониторингом|💰|₽|Вылет из Москвы/u',$current['base']),'ad_expiry_pin');
        return $current+['button'=>$button];
    }

    public static function plan(array $s,array $row,array $state,array $pair,array $receipt):array
    {
        $tv=$s['tv'];$prior=$state['telegram_ads']['confirmed'][$tv];[$a,$b]=$pair;
        $hold=isset($state['holds'][$tv])?tg279Hash($state['holds'][$tv]):null;
        tg279Need(TelegramDeliveryRoutes::blankAllowed($s,$state)
            && ($a['max_hold']??null)===$hold && ($b['max_hold']??null)===$hold
            && ($prior['state']??null)===($s['cid']===6?'verified':'confirmed')
            && $a['prior']===$b['prior'] && $a['prior']===tg279Hash($prior)
            && $a['generation']!==$b['generation'] && $a['receipt']!==$b['receipt']
            && $a['epoch']<$b['epoch'] && tg279Epoch($prior['observed_at'])+129600<=$a['epoch']
            && $b['epoch']===$receipt['source_epoch'] && $b['generation']===$receipt['generation']
            && $b['receipt']===$receipt['receipt_sha256'] && $receipt['admit_until']>time()+65,'ad_expiry_pair');
        $cur=self::current($s,$row,$prior);
        $terms=substr($cur['caption'],strlen($cur['base'])+2);
        $amount=$prior['amount'];
        tg279Need((is_int($amount)||is_float($amount)) && $amount>0 && $amount<1000000000
            && hash('sha256',$terms)===$prior['terms_sha256']
            && $cur['caption']===$cur['base']."\n\n".$terms
            && str_starts_with($terms,'💰 От '.rtrim(rtrim(number_format($amount,2,',',' '),'0'),',')." ₽ за двоих\n")
            && substr_count($terms,"\n")===5,'ad_expiry_terms');
        $out=['kind'=>'additional_withdraw_v1','tv'=>$tv,'mid'=>$s['mid'],'publication_id'=>(int)$row['publication_id'],
            'version_id'=>$cur['version_id'],'source_hash'=>$cur['source_hash'],'media'=>$cur['media'],'photo'=>$cur['photo'],
            'caption'=>$cur['base'],'caption_entities'=>$cur['heading']??$cur['caption_entities']??[],
            'reply_markup'=>['inline_keyboard'=>[[$cur['button']]]],'before'=>hash('sha256',$cur['caption']),
            'previous'=>$prior['record_id'],'previous_proof'=>$a['prior'],'pair'=>$pair,
            'observed_at'=>$prior['observed_at'],'expires_at'=>gmdate('Y-m-d\TH:i:s\Z',$receipt['admit_until']),
            'source_event_id'=>'withdraw-ad-v1:'.$tv.':'.$cur['version_id'].':'.$prior['record_id']];
        if($hold!==null)$out['max_hold']=$hold;
        if($s['cid']===6){
            $out['binding_sha256']=$cur['binding_sha256'];
            if(isset($state['telegram_ads']['declined'][$tv]))
                $out['closed_refusal']=tg279Hash($state['telegram_ads']['declined'][$tv]);
            TelegramDeliveryStore::allowedCaption($s,$out);
        }
        $out['hash']=tg279Hash($out);
        return $out;
    }

    /** Never synthesize a fresh confirmation for a removed record. */
    public static function confirm(array $s,array $row,array $plan,array $reply,array $intent,array $prior):array
    {
        $m=TelegramDeliveryStore::checkedMessage($s,$plan,$reply);
        $at=$intent['at'];$version=(int)$row['version_id'];$hash=$plan['hash'];
        tg279Need($intent['withdrawal']===tg279Hash($prior) && $intent['withdrawal']===$plan['previous_proof']
            && ($intent['max_hold']??null)===($plan['max_hold']??null)
            && $intent['plan']===$hash && $plan['kind']==='additional_withdraw_v1'
            && $intent['receipt']===$plan['pair'][1]['receipt'] && $plan['previous']===$prior['record_id']
            && $plan['observed_at']===$prior['observed_at'] && $plan['version_id']<$version
            && $plan['publication_id']===(int)$row['publication_id'] && $at===$row['request_at']
            && $m['edit_date']>=intdiv($at,1000)-2 && $m['edit_date']<=intdiv($at,1000)+60
            && intdiv($at,1000)<tg279Epoch($plan['expires_at']),'ad_withdraw_response');
        $r=['state'=>'withdrawn','platform'=>'telegram','url'=>$s['url'],'tv'=>$s['tv'],'mid'=>$s['mid'],
            'publication_id'=>$plan['publication_id'],'version'=>$plan['version_id'],'new_version'=>$version,'at'=>$at,
            'plan_hash'=>$hash,'source_hash'=>tg279Source($s,$row,$plan['photo']),
            'blank_snapshot'=>tg279Hash([$row['snapshot_json'],$row['receipt_json']]),
            'previous_proof'=>$intent['withdrawal'],'pair_hash'=>tg279Hash($plan['pair']),
            'record_id'=>$plan['previous'],'observed_at'=>$plan['observed_at'],'next_hash'=>hash('sha256',$plan['caption'])];
        if($s['cid']===6)$r['binding_sha256']=$plan['binding_sha256'];
        if(isset($plan['closed_refusal']))$r['closed_refusal']=$plan['closed_refusal'];
        if(isset($plan['max_hold']))$r['max_hold']=$plan['max_hold'];
        if(isset($row['observed_event'])){
            $r['observed_event']=$row['observed_event'];$r['observed_snapshot']=$r['blank_snapshot'];
        }
        if(isset($s['previous_price']))tg218Provider($m,$row,$plan['media']);
        $after=self::current($s,$row,$r);
        tg279Need($after['caption']===$plan['caption'] && $after['media']===$plan['media'] && $after['photo']===$plan['photo']
            && tg279Canonical($after['heading']??$after['caption_entities']??[])===tg279Canonical($plan['caption_entities']),
            'ad_withdraw_changed');
        return $r;
    }
}
