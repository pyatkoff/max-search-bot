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
            $rendered=HotelOfferFeed::render($bytes,$file,$snapshot,time());
            $proj[$name]=TelegramDeliveryRoutes::projection($rendered,$revision);
            foreach($proj[$name]as $tv=>$entry){
                tg279Need(($feeds['public'][$file]['tg_'.$tv]??null)===$entry['url']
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
    ];

    /** Read-only candidates. The original intent remains pending until a distinct,
     * fully admitted successor replaces it in the same journal append. */
    private static function priorRefusals(array $scope,array $ads,string $receipt):array
    {
        $prior=[];
        foreach(array_intersect_key(self::REFUSALS,$ads['pending']) as $tv=>[$mid,$pub,$origin]){
            $intent=$ads['pending'][$tv];
            $s=$scope[$tv]??null;
            if(!is_array($s) || !is_array($intent) || $origin===$receipt || ($intent['receipt']??null)!==$origin
                || array_key_exists('registered',$intent) || !isset($intent['evidence'])
                || array_key_exists($tv,$ads['declined']??[]) || array_key_exists($tv,$ads['confirmed'])
                || array_key_exists($tv,$ads['held']) || isset($s['hold']))continue;
            $digest=$intent['evidence'];
            unset($intent['evidence'],$intent['checked']);
            if(in_array($tv,[229,8892,102203],true)){
                // These three original step3 entries have no database IDs in the
                // signed roster. Keep the publication pin on the intent and both
                // plans. assertCurrent confirms it again on the current registry row.
                if((TelegramPriceRoster::all()[$tv]??null)!==$s || $s['group']!=='step3_227'
                    || $s['publication']!==null || $s['version']!==null || array_key_exists('previous_price',$s))continue;
            }elseif(($s['publication']??null)!==$pub)continue;
            if(($s['cid']??0)!==6 || [$tv,$mid]!==[$s['tv'],$s['mid']]
                || ($intent['tv']??null)!==$tv || ($intent['publication_id']??null)!==$pub
                || ($intent['url']??null)!==$s['url'] || $s['url']!=='https://t.me/anytour/'.$mid
                || !is_int($intent['at']??null) || $intent['at']<=0
                || TelegramDeliveryStore::originalEditor($s)!==isset($s['previous_price']))continue;
            [$sha,$evidence]=TelegramDeliveryStore::evidence($intent);
            tg279Need($sha===$digest && is_array($evidence) && array_keys($evidence)===[0,1],'rejection_evidence');
            [$plan,$reply]=$evidence;
            if(!self::invalidMessage($reply))continue;
            $hash=$plan['hash']??null;
            unset($plan['hash']);
            tg279Need($hash===tg279Hash($plan) && $hash===($intent['plan']??null)
                && [$tv,$mid,$pub]===[$plan['tv'],$plan['mid'],$plan['publication_id']]
                && is_int($plan['version_id']) && $plan['version_id']>0
                && preg_match('/^[0-9a-f]{64}$/D',$plan['record_id'])===1
                && tg279Epoch($plan['observed_at'])<=intdiv($intent['at'],1000),'rejection_plan');
            $prior[$tv]=$plan;
        }
        return $prior;
    }

    private static function successor(array $old,array $next,int $attempt):void
    {
        foreach(['tv','mid','publication_id','version_id','source_hash','binding_sha256','media','photo','reply_markup','caption_entities'] as $field)
            tg279Need(isset($old[$field]) && $old[$field]===$next[$field],'rejection_changed');
        tg279Need($old['record_id']!==$next['record_id'] && $old['caption']!==$next['caption']
            && tg279Epoch($next['observed_at'])>max(intdiv($attempt,1000),tg279Epoch($old['observed_at'])),'rejection_not_new');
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
        $prior=self::priorRefusals($scope,$ads,$receipt['receipt_sha256']);
        // A preflight stop rotates its address to the tail. Preserve the first
        // outstanding FIFO turn across receipts even when historical addresses
        // would otherwise jump back to the front every time.
        $carried=$ads['waiting']??[];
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
                $view['pending']=array_diff_key($ads['pending'],$prior);
                // Only this ephemeral queue view can see through a native-only hold.
                foreach($maxOnly as $id=>$p)if(isset($p['copy_binding'])&&($view['held'][$id]??null)==='native_holds'
                    &&TelegramDeliveryRoutes::maxOnlyMatches($scope[$id],$state,$p,$p['minimum']))unset($view['held'][$id]);
                $q=TelegramDeliveryRoutes::reconcile($snapshot,$telegram,$all,$view,$state,time(),$maxOnly,$prior);
                $ads['waiting']=array_values(array_diff($q['waiting'],array_keys($prior)));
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
                $deltas=[];
                foreach($q['fresh'] as $id=>$item){
                    $value=$ads['confirmed'][$id]['amount']??null;
                    if((is_float($value)||is_int($value)) && $value>0){
                        $change=abs($item['offers'][0]['price']-$value)/$value;
                        if($change>0)$deltas[$id]=$change;
                    }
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
            $pace(false);
            if(time()+75>=$until)break;
            $independent=isset($maxOnly[$tv]['copy_binding']);
            // Persist the FIFO cursor before checking the exact locked tail.
            // A failed append must stop the writer, never just skip this row.
            if($independent)hook_append($lock,$state);
            try{
                $stage='registry';
                $row=TelegramDeliveryStore::records($db,[$tv=>$s])[$tv][0];
                $stage='editor';
                $publisher=TelegramDeliveryStore::checkChannel($registry,$s,$row);
                $stage='read';
                $row['public_html']=TelegramDeliveryStore::page($s);
                $row['generatedAt']=$snapshot['generatedAt'];$row['now']=time();
                $previous=$ads['confirmed']+$ads['previous'];
                if($independent){
                    $stage='copy_history';
                    $own=TelegramPriceHistory::partialCopyPrior($lock,$state,$s,$maxOnly[$tv],$maxOnly[$tv]['minimum'],$row);
                    if($own!==null)$previous[$tv]=$own;
                }
                $args=[$tv,$row,$q['fresh'][$tv],$telegram[$tv],$all[$tv],$snapshot['revision'],
                    $ads['baseline'],array_diff_key($ads['pending'],$prior),$independent?$view['held']:$ads['held'],$previous];
                $stage='terms';
                $plan=isset($s['previous_price'])?TelegramPricePreview::copyPlan(...$args):TelegramPricePreview::plan(...$args);
                $stage='expiring';
                tg279Need(is_array($plan) && tg279Epoch($plan['expires_at'])>time()+65,'telegram_expiring');
                $stage='new_observation';
                if(isset($prior[$tv]))self::successor($prior[$tv],$plan,$ads['pending'][$tv]['at']);
                $stage='original_caption';
                if(!empty($publisher['original']))TelegramDeliveryStore::originalCaption($s,$plan);
            }catch(RuntimeException|TypeError|JsonException $error){
                $out['telegram_ads']['skipped_stage'][$tv]=$stage;
                // Failed preflight cannot consume a provider turn. Revalidate next native receipt.
                $out['telegram_ads']['skipped'][]=$tv;
                if(isset($prior[$tv]))continue;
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
                if($independent)tg279Need(TelegramPriceHistory::partialCopyPrior($lock,$state,$s,$maxOnly[$tv],
                    $plan+['price'=>$telegram[$tv]['price']],$again)===$own,'copy_prior_changed');
                if(array_key_exists($tv,$state['holds']??[])){
                    tg279Need(TelegramDeliveryRoutes::maxOnlyMatches($s,$state,$maxOnly[$tv]??[],
                        $plan+['price'=>$telegram[$tv]['price']]),'legacy_copy');
                }
            }catch(RuntimeException|TypeError|JsonException){
                $out['telegram_ads']['skipped_stage'][$tv]='registry_changed';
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
            $ads['waiting']=array_values(array_diff($ads['waiting'],[$tv]));
            if(isset($state['holds'][$tv]))$intent['max_only']=tg279Hash($maxOnly[$tv]);
            if($independent)$intent['copy_hold']=$maxOnly[$tv]['hold_hash'];
            $replace=isset($prior[$tv]);
            if($replace){
                $ads['declined'][$tv]=$ads['pending'][$tv];
                unset($prior[$tv]);
                $out['telegram_ads']['new_observation_after_refusal'][]=$tv;
            }
            $ads['pending'][$tv]=$intent;
            hook_append($lock,$state);
            // From here on a lost response must remain fenced. Never retry a write.
            if(time()+55>=$deadline || time()+55>=tg279Epoch($plan['expires_at'])){
                // No provider call occurred. Persist the cancellation before allowing a future pass.
                if($replace){
                    $ads['pending'][$tv]=$ads['declined'][$tv];
                    unset($ads['declined'][$tv]);
                    array_pop($out['telegram_ads']['new_observation_after_refusal']);
                }else{
                    unset($ads['pending'][$tv]);
                    array_unshift($ads['waiting'],$tv);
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
                if($replace){
                    $ads['pending'][$tv]=$ads['declined'][$tv];
                    unset($ads['declined'][$tv]);
                    array_pop($out['telegram_ads']['new_observation_after_refusal']);
                }else{
                    unset($ads['pending'][$tv]);
                    $ads['waiting'][]=$tv;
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
