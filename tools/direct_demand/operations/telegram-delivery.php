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
        $proj=[];
        foreach(['telegram','all'] as $name){
            $file='hotel-posts-'.$name.'.xml';
            $proof=$proofs[$file];
            tg279Need(is_string($revision)&&$proof['telegram']===$revision && $proof['mode']==='both'
                && ($name!=='all'||$proof['max']===$snapshot['maxRevision']),'telegram_revision');
            $bytes=hook_read(getcwd().'/feed/'.$file,4000000);
            tg279Need(hash('sha256',$bytes)===$proof['template'],'telegram_template');
            $rendered=HotelOfferFeed::render($bytes,$file,$snapshot,time());
            $proj[$name]=TelegramDeliveryRoutes::projection($rendered,$revision);
            foreach($proj[$name]as $tv=>$entry){
                tg279Need(($feeds['public'][$file]['tg_'.$tv]??null)===$entry['url']
                    && ($feeds['local'][$file]['tg_'.$tv]??null)===$entry['url'],'telegram_route');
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
                unset($intent['evidence'],$intent['registered'],$intent['checked']);
                [$digest,$evidence]=TelegramDeliveryStore::evidence($intent);
                [$plan,$response]=$evidence;
                tg279Need($tag===$digest && $intent['tv']===$tv && $intent['url']===$s['url'] && !isset($s['hold'])
                    && $intent['plan']===$plan['hash'] && $plan['publication_id']===$intent['publication_id'],'telegram_child');
                if($version===null && self::invalidMessage($response))continue;
                TelegramDeliveryStore::checkedMessage($s,$plan,$response);
                $row=TelegramDeliveryStore::records(ConversationDb::connection(),[$tv=>$s])[$tv][0];
                if($s['cid']===6){
                    $meta=json_decode($row['snapshot_json'],true,64,JSON_THROW_ON_ERROR)['metadata']??[];
                    if(tg259NativeEvent($row,$meta)){
                        $observedId=TelegramDeliveryStore::observed(ConversationDb::connection(),$s,$row,$plan,$response,$intent['at']);
                        $version??=$observedId;
                        $row['observed_event']=$meta['source_event_id'];
                    }
                }
                tg279Need((int)$row['version_id']===$version,'telegram_verification_version');
                $row['public_html']=TelegramDeliveryStore::page($s);
                $row['request_at']=$intent['at'];
                $receipt=isset($s['previous_price'])?tg218Confirm($s,$plan,$response,$row)
                    :($s['cid']===10?tg279Confirm($s,$plan,$response,$row):tg259Confirm($s,$plan,$response,$row));
                if(isset($row['observed_event'])){
                    $again=TelegramDeliveryStore::records(ConversationDb::connection(),[$tv=>$s])[$tv][0];
                    unset($row['observed_event'],$row['public_html'],$row['request_at']);
                    tg279Need($again===$row,'telegram_existing_moved');
                    $out['telegram_ads']['observed_confirmed'][]=$tv;
                }
                $receipt['terms_sha256']=$intent['terms_sha256'];
                $receipt['amount']=$intent['amount'];
                $ads['confirmed'][$tv]=$receipt;
                unset($ads['pending'][$tv]);
                $out['telegram_ads']['confirmed'][]=$tv;
            }catch(Throwable $e){$out['telegram_ads']['unverified'][]=$tv;}
        }
        if($changed)hook_append($lock,$state);
        $out['telegram_ads']['pending']=count($ads['pending']);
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

    /** Fresh receipt, scope, URL and version are checked again after the pacing delay. */
    public static function run(array &$state,$lock,array &$out,Closure $permit,string $installed,
        array $receipt,Closure $pace,int $until,array $activity,array $maxOnly=[]):void
    {
        if(!defined('PRICE_TG_ADS_ENABLED')||!PRICE_TG_ADS_ENABLED)return;
        tg279Need(is_resource($lock) && ($state['telegram_ads']['scope']??null)===TelegramDeliveryRoutes::digest()
            && ($state['nightly_cycle']['state']??null)==='started'
            && ($state['nightly_cycle']['native_receipt_sha256']??null)===$receipt['receipt_sha256']
            && ($state['nightly_cycle']['verify_bundle']??null)===hash_file('sha256',__FILE__)
            && monitor_price_live_mode()==='both' && empty($state['xml_pending']),'telegram_execution_context');
        $ads=&$state['telegram_ads'];
        $scope=TelegramDeliveryRoutes::additional();
        $db=ConversationDb::connection();
        $registry=new ChannelPostRegistryService($db);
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
                $q=TelegramDeliveryRoutes::reconcile($snapshot,$telegram,$all,$ads,$state,time(),$maxOnly);
                $ads['waiting']=$q['waiting'];
                $deltas=[];
                foreach($q['fresh'] as $id=>$item){
                    $value=$ads['confirmed'][$id]['amount']??null;
                    if((is_float($value)||is_int($value)) && $value>0){
                        $change=abs($item['offers'][0]['price']-$value)/$value;
                        if($change>0)$deltas[$id]=$change;
                    }
                }
                $queues=self::queues($q['waiting'],$scope,$activity,$deltas);
                $out['telegram_ads']['revision']=$snapshot['revision'];
                foreach(['pending','held','done','empty']as $kind)$out['telegram_ads'][$kind]=count($q[$kind]);
                hook_append($lock,$state);
                $refresh=false;
            }
            // Serve the verified historical destinations before unproven messages can pause the channel.
            $originals=array_filter($queues[6],static fn($tv)=>isset($scope[$tv]['previous_price'])
                && TelegramDeliveryStore::originalEditor($scope[$tv]),ARRAY_FILTER_USE_KEY);
            $queues[6]=$originals+$queues[6];
            if($deniedCopy!==null && $rejections[6]<self::PAUSE_AFTER){
                $queues[6]=self::afterRefusal($queues[6],$scope,$ads['confirmed']+$ads['previous'],$deniedCopy);
            }
            $turn=self::nextTurn($queues,$seen,$rejections,$ads['next_channel']??10);
            if($turn===null)break;
            [$tv,$ads['next_channel']]=$turn;
            $s=$scope[$tv];$seen[$tv]=true;
            $pace(false);
            if(time()+75>=$until)break;
            try{
                $row=TelegramDeliveryStore::records($db,[$tv=>$s])[$tv][0];
                $publisher=TelegramDeliveryStore::checkChannel($registry,$s,$row);
                $row['public_html']=TelegramDeliveryStore::page($s);
                $row['generatedAt']=$snapshot['generatedAt'];$row['now']=time();
                $args=[$tv,$row,$q['fresh'][$tv],$telegram[$tv],$all[$tv],$snapshot['revision'],
                    $ads['baseline'],$ads['pending'],$ads['held'],$ads['confirmed']+$ads['previous']];
                $plan=isset($s['previous_price'])?TelegramPricePreview::copyPlan(...$args):TelegramPricePreview::plan(...$args);
                tg279Need(is_array($plan) && tg279Epoch($plan['expires_at'])>time()+65,'telegram_expiring');
                if(!empty($publisher['original']))TelegramDeliveryStore::originalCaption($s,$plan);
            }catch(RuntimeException|TypeError|JsonException $error){
                // Failed preflight cannot consume a provider turn. Revalidate next native receipt.
                $out['telegram_ads']['skipped'][]=$tv;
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
                $again=TelegramDeliveryStore::records($db,[$tv=>$s])[$tv][0];
                TelegramDeliveryStore::assertCurrent($s,$row,$plan,$again);
                if(array_key_exists($tv,$state['holds']??[])){
                    tg279Need(TelegramDeliveryRoutes::maxOnlyMatches($s,$state,$maxOnly[$tv]??[],
                        $plan+['price'=>$telegram[$tv]['price']]),'legacy_copy');
                }
            }catch(RuntimeException|TypeError|JsonException){
                $out['telegram_ads']['skipped'][]=$tv;
                continue;
            }
            // Do not catch a malformed or unreadable child journal as a per-row failure.
            if(isset($state['holds'][$tv])){
                $proof=$maxOnly[$tv];
                $child=hook_journal(monitor_price_operation($proof['minimum']));
                if(isset($proof['original_sha'])
                    ? ($child===null || TelegramDeliveryRoutes::originalProof($s,$state,$proof['origin'],$proof['minimum'],$child)!==$proof['original_sha'])
                    : $child!==null){
                    $out['telegram_ads']['skipped'][]=$tv;continue;
                }
            }
            if(time()+65>=$deadline||time()+65>=tg279Epoch($plan['expires_at']))break;
            $intent=['tv'=>$tv,'url'=>$s['url'],'publication_id'=>$plan['publication_id'],'plan'=>$plan['hash'],
                'terms_sha256'=>hash('sha256',$telegram[$tv]['block']),'amount'=>$telegram[$tv]['price'],'at'=>(int)floor(microtime(true)*1000),
                'receipt'=>$receipt['receipt_sha256']];
            $ads['waiting']=array_values(array_diff($ads['waiting'],[$tv]));
            if(isset($state['holds'][$tv]))$intent['max_only']=tg279Hash($maxOnly[$tv]);
            $ads['pending'][$tv]=$intent;
            hook_append($lock,$state);
            // From here on a lost response must remain fenced. Never retry a write.
            if(time()+55>=$deadline || time()+55>=tg279Epoch($plan['expires_at'])){
                // No provider call occurred. Persist the cancellation before allowing a future pass.
                unset($ads['pending'][$tv]);
                array_unshift($ads['waiting'],$tv);
                hook_append($lock,$state);
                break;
            }
            $started=hrtime(true);
            try{$reply=TelegramDeliveryStore::edit($s,$plan,$deadline,$publisher);}
            catch(TelegramOriginalPreflight $failure){
                // No caption request was started. Do not lose or reattempt this item in the same pass.
                unset($ads['pending'][$tv]);
                $ads['waiting'][]=$tv;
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
