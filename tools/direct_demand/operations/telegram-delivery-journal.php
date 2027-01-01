<?php
declare(strict_types=1);
require_once __DIR__.'/telegram-price-history.php';
require_once __DIR__.'/telegram-price-preview.php';

/**
 * Read the last terminal PRICE state under its existing native writer lock.
 * No receipts, pins or edits are persisted here. The caller must still check
 * the public post, full source hash, XML, offer, rights and window at edit time.
 */
final class TelegramDeliveryJournal
{
    // A previous observation is not the authority for a live lock. Only these
    // statuses are re-evaluated, and the original lock and journal are read again.
    private const TEMPORARY=['native_telegram_pending','native_telegram_verify',
        'native_holds','registry_unavailable','ads_pending'];

    private static function digest(mixed $v):bool
    {
        return is_string($v) && preg_match('/\A[0-9a-f]{64}\z/D',$v)===1;
    }

    private static function registry(array $s,array $row,string $requiredState='sent'):bool
    {
        $pub=$row['publication_id']??null;
        $version=$row['version_id']??null;
        return in_array($row['busy']??null,[0,'0'],true) && ($row['state']??null)===$requiredState
            && !isset($row['claim_token']) && !isset($row['claimed_at'])
            && ($row['platform']??null)==='telegram'
            && (string)($row['post_channel_id']??'')===(string)$s['cid']
            && (string)($row['channel_id']??'')===($s['cid']===6?'-1001845835645':'-1002262666616')
            && (string)($row['external_message_id']??'')===(string)$s['mid']
            && in_array($row['channel_active']??null,[1,'1'],true)
            && in_array($row['source_active']??null,[1,'1'],true)
            && (int)$pub>0 && (string)(int)$pub===(string)$pub
            && (int)$version>0 && (string)(int)$version===(string)$version
            && (!isset($s['publication']) || $s['publication']===(int)$pub);
    }

    /** Only confirmations produced by the appropriate post editor can replace
     * an initial pin. Source hash and markup get a second check in *Current(). */
    private static function confirmed(array $s,array $row,array $r):bool
    {
        if(isset($r['public_readback']))$r=tg259RegistryPrior($s,$row,$r);
        $tv=$s['tv']; $pub=(int)$row['publication_id']; $ver=(int)$row['version_id'];
        if(($r['tv']??null)!==$tv || ($r['mid']??null)!==$s['mid'] || ($r['publication_id']??null)!==$pub
            || $ver<=($s['version']??0) || !self::digest($r['source_hash']??null) || !self::digest($r['plan_hash']??null)
            || !self::digest($r['record_id']??null) || !is_string($r['observed_at']??null)
            || tg279Epoch($r['observed_at'])>time()+60)return false;
        $snap=json_decode($row['snapshot_json'],true,64,JSON_THROW_ON_ERROR);
        $meta=$snap['metadata']??null;
        $observed=$s['cid']===6 && is_array($meta) && tg259ObservedPrior($row,$meta,$r);
        if(($snap['post_url']??null)!==$s['url'] || (!$observed && ($meta['observation_kind']??null)!=='authorized_admin_content_edit')
            || !is_string($snap['text']??null))return false;
        if(($r['state']??null)==='withdrawn')return tgAdBlank($s,$row,$r);
        $parts=explode("\n\n💰 ",$snap['text']);
        if(count($parts)!==2 || hash('sha256',$parts[0])!==($s['base']??$s['text'])
            || (array_key_exists('terms_sha256',$r) && $r['terms_sha256']!==hash('sha256','💰 '.$parts[1])))return false;
        if($s['cid']===10)return ($r['state']??null)==='confirmed' && ($r['version_id']??null)===$ver
            && ($meta['monitor_price_basis']??null)==='scheduled_monitor_result'
            && ($meta['monitor_price_record_id']??null)===$r['record_id']
            && ($meta['monitor_price_observed_at_relative']??null)===$r['observed_at']
            && tg279ReceiptEvent($s,$r,$meta);
        return ($r['state']??null)==='verified' && ($r['platform']??null)==='telegram'
            && ($r['url']??null)===$s['url'] && ($r['new_version']??null)===$ver
            && is_int($r['version']??null) && $r['version']>0 && $r['version']<$ver
            && is_int($r['at']??null) && $r['at']>0 && intdiv($r['at'],1000)<=time()
            && self::digest($r['binding_sha256']??null) && ($r['next_hash']??null)===hash('sha256',$snap['text'])
            && ($observed || ($meta['source_event_id']??null)==='promoted-price:'.$pub.':'.$r['at']);
    }

    /** Telegram's native update can omit the internal HOTEL field. Reuse only
     * an already verified webhook for the exact current row in this route view.
     * The caller still checks the transferred URL, channel and both XMLs. */
    public static function observedRoute(int $tv,array $post,array $ads,array $row):array
    {
        $s=TelegramCopyRoster::all()[$tv]??null;
        $r=$ads['confirmed'][$tv]??null;
        if(isset($r['public_readback']) && is_array($s))$r=tg259RegistryPrior($s,$row,$r);
        $meta=$post['snapshot']['metadata']??null;
        if(!is_array($meta) || array_key_exists('hotel_catalog_id',$meta)
            || !is_array($r) || !isset($r['observed_event']) || !is_array($s)
            || $s['group']!=='moved' || isset($s['hold']) || ($ads['scope']??null)!==TelegramDeliveryRoutes::digest()
            || array_key_exists($tv,$ads['pending']??[]) || array_key_exists($tv,$ads['held']??[])
            || !TelegramDeliveryRoutes::adRoute($tv,$s['url']) || !self::registry($s,$row)
            || ($post['publication_id']??null)!==$s['publication'] || ($post['version_id']??null)!==(int)$row['version_id']
            || ($post['source_id']??null)!==(int)$row['source_id'] || ($post['source_key']??null)!==$row['source_key']
            || ($post['start_payload']??null)!==$row['start_payload']
            || $post['snapshot']!==json_decode($row['snapshot_json'],true,64)
            || !is_array($post['receipt']??null) || $post['receipt']!==json_decode($row['receipt_json'],true,32)
            || !tg259ObservedPrior($row,$meta,$r) || !self::confirmed($s,$row,$r))return $post;
        $post['snapshot']['metadata']['hotel_catalog_id']=$tv;
        return $post;
    }

    /** The caller may retain the original legacy map or cache the most recent
     * verified result. An older cached result can only precede a newer receipt
     * at the very same publication, never prove the new version on its own. */
    private static function superseded(array $s,array $prior,array $next):bool
    {
        foreach(['tv','mid','publication_id'] as $name)
            if(($prior[$name]??null)!==$next[$name])return false;
        if(!self::digest($prior['record_id']??null) || $prior['record_id']===$next['record_id']
            || !self::digest($prior['source_hash']??null) || !self::digest($prior['plan_hash']??null)
            || !is_string($prior['observed_at']??null)
            || (tg279Epoch($prior['observed_at'])>=tg279Epoch($next['observed_at'])
                && !self::decisionSuperseded($s,$prior,$next)))return false;
        if($s['cid']===10)return ($prior['state']??null)==='confirmed'
            && is_int($prior['version_id']??null) && $prior['version_id']>$s['version']
            && $prior['version_id']<$next['version_id'];
        return ($prior['state']??null)==='verified' && ($prior['platform']??null)==='telegram'
            && ($prior['url']??null)===$s['url'] && ($prior['new_version']??null)===$next['version']
            && is_int($prior['at']??null) && $prior['at']>0 && $prior['at']<$next['at']
            && self::digest($prior['next_hash']??null) && self::digest($prior['binding_sha256']??null)
            && $prior['binding_sha256']===$next['binding_sha256'];
    }

    /** Only an original verified successor may supersede its exact cached
     * prior without increasing observation time. No fallback for legacy/unknown. */
    private static function decisionSuperseded(array $s,array $prior,array $next):bool
    {
        try{
            $d=$next['decision_order']??null;
            $priorVersion=$prior[$s['cid']===6?'new_version':'version_id']??null;
            $at=$d['prior_verified_at']??null;
            $priorClock=$s['cid']===6?(is_int($prior['at']??null)?intdiv($prior['at'],1000):null):($prior['verified_at']??null);
            // Older CID10 receipts have no journal clock. The exact prior
            // provider edit timestamp was checked before the durable intent.
            $clockMatches=$s['cid']===10&&$priorClock===null
                || (is_int($priorClock)&&is_int($at)&&$at>=$priorClock);
            $start=is_array($d)?strtotime($d['decision_at']??''):false;
            return is_array($d)&&($d['kind']??null)==='ready-verified-decision-order-v1'
                && ($prior['state']??null)===($s['cid']===6?'verified':'confirmed')
                && ($d['prior']??null)===tg279Hash($prior)
                && ($d['record']??null)===$next['record_id'] && ($d['terms']??null)===($next['terms_sha256']??null)
                && self::digest($d['receipt']??null)&&self::digest($d['generation']??null)&&self::digest($d['revision']??null)
                && is_int($priorVersion)&&($d['publication']??null)===$next['publication_id']&&($d['version']??null)===$priorVersion
                && $clockMatches&&is_int($at)&&$at>=tg279Epoch($prior['observed_at'])
                &&is_int($start)&&gmdate('c',$start)===$d['decision_at']&&$start>$at
                && ($d['observed_at']??null)===$next['observed_at']
                && tg279Epoch($d['live_expires_at'])<=tg279Epoch($d['expires_at'])
                && tg279Epoch($d['live_expires_at'])>$start;
        }catch(Throwable $e){return false;}
    }

    /** Read-only. A Telegram edit succeeded, but its old event key identified
     * an earlier version of this very caption. Never resubmit the edit or
     * replace its evidence. Only the internal event key may change. */
    public static function collisionPlan(array $s,array $prior,array $intent,array $plan,array $reply):array
    {
        $tv=$s['tv'];$mid=$s['mid'];$pub=$s['publication'];$from=$plan['version_id']??null;
        $m=TelegramDeliveryStore::checkedMessage($s,$plan,$reply);
        $d=$intent['decision_order']??null;
        $at=intdiv($intent['at'],1000);
        tg279Need($s['cid']===10 && $s['group']==='fastfill279' && !isset($s['hold'])
            && !array_diff(array_keys($intent),['tv','url','publication_id','plan','terms_sha256','amount','at','receipt','replacement','decision_order'])
            && $intent['tv']===$tv && $intent['url']===$s['url'] && $intent['publication_id']===$pub
            && $intent['plan']===$plan['hash'] && $pub===$plan['publication_id'] && is_int($from)
            && ($prior['state']??null)==='confirmed' && $prior['version_id']===$from
            && $prior['record_id']!==$plan['record_id'] && !isset($plan['kind']) && self::digest($plan['record_id'])
            && $plan['source_event_id']===tg279Event($tv,$plan['record_id'],$mid)
            && is_array($d) && $intent['replacement']===tg279Hash($prior)
            && ($d['receipt']??null)===$intent['receipt'] && ($d['expires_at']??null)===$plan['expires_at']
            && self::decisionSuperseded($s,$prior,$plan+['decision_order'=>$d,'terms_sha256'=>$intent['terms_sha256']])
            && strtotime($d['decision_at'])<=$at && $at<tg279Epoch($d['live_expires_at'])
            && $m['edit_date']>=$at-5 && $m['edit_date']<=$at+120,'collision_context');
        $parts=explode("\n\n💰 ",$plan['caption']);
        tg279Need(count($parts)===2 && hash('sha256','💰 '.$parts[1])===$intent['terms_sha256']
            && hash('sha256',$parts[0])===(TG279_CURRENT_TEXT[$tv]??$s['text']),'collision_caption');
        unset($plan['hash']);
        $plan['source_event_id']=tg279TransitionEvent($tv,$plan['record_id'],$mid,$pub,$from);
        $plan['hash']=tg279Hash($plan);
        return $plan;
    }

    /** Compare the historical A, superseded B, verified Telegram response,
     * public A and the registry. A restarted writer may only recognize the
     * exact immediate successor. A different version stays pending. */
    public static function collisionState(PDO $db,array $s,array $row,array $prior,array $plan,array $reply,string $html):string
    {
        $from=$plan['version_id'];$pub=$s['publication'];$id=(int)$row['version_id'];
        $legacy=tg279Event($s['tv'],$plan['record_id'],$s['mid']);
        $interrupted=$id>$from && ($row['state']??null)==='pending';
        tg279Need(self::registry($s,$row,$interrupted?'pending':'sent') && $row['bot_key']==='anyru_bot' && $row['source_key']==='tg_anytour_msk'
            && $row['bot_url']==='https://t.me/anyru_bot' && (int)$row['config_version']===2
            && $plan['source_event_id']===tg279TransitionEvent($s['tv'],$plan['record_id'],$s['mid'],$pub,$from),'collision_registry');
        $p=TelegramFastfillPublic::read($html,(string)$s['mid'],'https://t.me/anyru_bot?start='.$row['start_payload'],$row['button_text']);
        tg279Need($p['caption']===$plan['caption'] && $p['photo']===$plan['photo']
            && tg279Canonical($p['caption_entities'])===tg279Canonical($plan['caption_entities']),'collision_public');
        $q=$db->prepare("SELECT a.id AS old_id,a.snapshot_json AS original,b.snapshot_json AS before_body,b.receipt_json AS before_receipt,
            b.version_number AS before_number,v.version_number AS current_number,n.version_id AS typed_id,pp.observed_revision_ms AS clock_ms
            FROM post_publications pp JOIN post_observations o ON o.publication_id=pp.id AND o.source_event_key=?
            JOIN post_versions a ON a.publication_id=pp.id AND a.id=o.version_id AND a.state='sent'
            JOIN post_versions b ON b.publication_id=pp.id AND b.id=? AND b.state='sent'
            JOIN post_versions v ON v.publication_id=pp.id AND v.id=pp.current_version_id AND v.state=?
            LEFT JOIN post_observations n ON n.publication_id=pp.id AND n.source_event_key=?
            WHERE pp.id=? AND v.id=? AND pp.post_channel_id=10 AND pp.external_message_id=? LIMIT 2");
        $q->execute([hash('sha256',$legacy),$from,$row['state'],hash('sha256',$plan['source_event_id']),$pub,$id,(string)$s['mid']]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);$q->closeCursor();
        tg279Need(count($rows)===1 && (int)$rows[0]['old_id']<$from && $from<=$id,'collision_history');
        $h=$rows[0];$old=json_decode($h['original'],true,64,JSON_THROW_ON_ERROR);
        $before=array_replace($row,['version_id'=>$from,'snapshot_json'=>$h['before_body'],'receipt_json'=>$h['before_receipt']]);
        $stamp=$reply['data']['result']['edit_date']*1000;
        tg279Need(($old['metadata']['source_event_id']??null)===$legacy && $old['text']===$p['caption']
            && $old['post_url']===$s['url'] && ($old['attachments'][0]['file_unique_id']??null)===$plan['media']
            && $old['keyboard']===$plan['reply_markup']['inline_keyboard']
            && tg279Canonical($old['markup'])===tg279Canonical($plan['caption_entities'])
            && self::confirmed($s,$before,$prior) && $prior['source_hash']===$plan['source_hash']
            && $plan['source_hash']===tg279Source($s,$before,$p['photo']),'collision_binding');
        if($id===$from){
            tg279Need($plan['source_hash']===tg279Source($s,$row,$p['photo']),'collision_binding');
            tg279Need($h['typed_id']===null && (int)$h['clock_ms']<$stamp,'collision_clock');
            return 'unregistered';
        }
        tg279Need((int)$h['current_number']===(int)$h['before_number']+1 && (int)$h['typed_id']===$id
            && (int)$h['clock_ms']===$stamp,'collision_successor');
        if($interrupted){
            $m=TelegramDeliveryStore::checkedMessage($s,$plan,$reply);
            $snap=json_decode($row['snapshot_json'],true,64,JSON_THROW_ON_ERROR);
            tg279Need(($snap['metadata']['source_event_id']??null)===$plan['source_event_id']
                && ($snap['metadata']['monitor_price_record_id']??null)===$plan['record_id']
                && $snap['post_url']===$s['url'] && $snap['text']===$p['caption']
                && $snap['keyboard']===$m['reply_markup']['inline_keyboard']
                && $snap['attachments'][0]['file_unique_id']===$plan['media']
                && tg279Canonical($snap['markup'])===tg279Canonical($plan['caption_entities']),'collision_pending');
            return 'interrupted';
        }
        tg279Confirm($s,$plan,$reply,$row+['public_html'=>$html]);
        return 'registered';
    }

    public static function bootstrap($lock,array $state,array $records,bool $copyJournals=false):array
    {
        $main=TelegramPriceRoster::all();
        $copies=TelegramCopyRoster::all();
        $scope=$main+$copies;
        tg279Need(count($scope)===756 && count($records)===count($scope)
            && !array_diff_key($scope,$records),'delivery_scope');
        $seen=[];
        foreach($records as $rows){
            tg279Need(is_array($rows) && array_keys($rows)===[0] && is_array($rows[0]),'delivery_ambiguous');
            $pub=(int)($rows[0]['publication_id']??0);
            tg279Need($pub>0 && !isset($seen[$pub]),'delivery_publication');
            $seen[$pub]=true;
        }
        TelegramPriceHistory::openWriter($lock,$state);
        try {
            $first=!array_key_exists('telegram_ads',$state);
            $ads=$first?[]:$state['telegram_ads'];
            if($first){
                $baseline=TelegramPricePreview::baseline(array_intersect_key($records,$main))
                    +TelegramPricePreview::copyBaseline(array_intersect_key($records,$copies));
            }else{
                tg279Need(is_array($ads) && is_array($ads['baseline']??null)
                    && is_array($ads['previous']??null) && is_array($ads['held']??null),'delivery_state');
                $baseline=$ads['baseline'];
                TelegramPricePreview::verifyPins($baseline);
                foreach(['held','previous','pending','confirmed'] as $name){
                    if(!array_key_exists($name,$ads))continue;
                    tg279Need(is_array($ads[$name]) && !array_diff_key($ads[$name],$scope),'delivery_map');
                }
            }
            $previous=$held=[];
            foreach($scope as $tv=>$s){
                $row=$records[$tv][0];
                if(isset($s['hold'])){$held[$tv]='roster_'.$s['hold'];continue;}
                $recheck=in_array($ads['held'][$tv]??null,self::TEMPORARY,true);
                if(!$recheck && array_key_exists($tv,$ads['held']??[])){
                    $why=$ads['held'][$tv];
                    $held[$tv]=is_string($why)&&preg_match('/\A[a-z0-9_]{1,60}\z/D',$why)?$why:'ads_held';
                    continue;
                }
                if(array_key_exists($tv,$ads['pending']??[])){$held[$tv]='ads_pending';continue;}
                if(!self::registry($s,$row)){$held[$tv]='registry_unavailable';continue;}
                try {
                    $saved=$ads['previous'][$tv]??null;
                    if(array_key_exists($tv,$ads['confirmed']??[])){
                        $r=$ads['confirmed'][$tv];
                        if(!is_array($r) || !self::confirmed($s,$row,$r)){
                            $held[$tv]='ads_receipt_mismatch';continue;
                        }
                        $past=TelegramPriceHistory::afterConfirmed($s,(int)$row['publication_id'],(int)$row['version_id'],$copyJournals);
                        if($past['status']==='held'){$held[$tv]=$past['reason'];continue;}
                        if(array_key_exists($tv,$ads['previous']??[])
                            && (!is_array($saved) || ($saved!==$r && $saved!==$past['prior']
                                && !self::superseded($s,$saved,$r)))){
                            $held[$tv]='ads_prior_changed';continue;
                        }
                        $previous[$tv]=$r;
                        continue;
                    }
                    $key=TelegramPricePreview::historyKey($s,$row,$baseline);
                    $history=TelegramPriceHistory::read($key,$copyJournals);
                    if($history['status']==='held'){$held[$tv]=$history['reason'];continue;}
                    $initial=$first || ($recheck && !array_key_exists($tv,$ads['previous']));
                    if(!$initial && ($saved!==$history['prior']
                        || array_key_exists($tv,$ads['previous'])!==($history['prior']!==null))){
                        $held[$tv]='ads_prior_changed';continue;
                    }
                    if($history['status']==='verified')$previous[$tv]=$history['prior'];
                    else tg279Need($history['status']==='clear','delivery_history');
                }catch(Throwable){
                    $held[$tv]='registry_changed';
                }
            }
            // Preserving an existing proof across a pause prevents re-baselining.
            foreach($held as $tv=>$reason){
                if(in_array($reason,self::TEMPORARY,true) && array_key_exists($tv,$ads['previous']??[]))
                    $previous[$tv]=$ads['previous'][$tv];
            }
            return compact('baseline','held','previous');
        } finally {
            tgHistoryFinish();
        }
    }
}
