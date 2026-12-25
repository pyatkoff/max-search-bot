<?php
declare(strict_types=1);
require_once __DIR__.'/telegram-delivery-routes.php';

/** SQL and provider adapter for an existing, version-bound caption. No sender, create or upload path. */
final class TelegramDeliveryStore
{
    private const CHANNELS=[6=>['anytour','-1001845835645'],10=>['any_toour','-1002262666616']];
    private const ROOT='/var/www/anytoour/data/channel-post-operations';
    private const MAX_BYTES=262144;

    public static function records(PDO $db,array $scope):array
    {
        tg279Need(!$db->inTransaction() && $db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql','telegram_transaction');
        $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
        $db->beginTransaction();
        try{
            $result=self::registryRows($db,$scope);
            tg279Need(count($result)===count($scope),'telegram_missing_publication');
            foreach($result as $tv=>$rows)tg279Need(array_keys($rows)===[0]&&isset($scope[$tv]),'telegram_ambiguous');
            $db->commit();
            return $result;
        }finally{if($db->inTransaction())$db->rollBack();}
    }

    private static function registryRows(PDO $pdo, array $scope): array
    {
        tg279Need($pdo->inTransaction(),'telegram_transaction');
        $records = [];
        foreach (self::CHANNELS as $cid => [$channel,$provider]) {
            $mids = [];
            foreach ($scope as $row) if ($row['cid'] === $cid) $mids[(string)$row['mid']] = $row['tv'];
            if (!$mids)continue;
            $marks = implode(',', array_fill(0, count($mids), '?'));
            $sql = "SELECT pp.id AS publication_id, pp.post_channel_id, pp.external_message_id, pp.start_payload, pp.source_id,
               pc.config_version,pc.canonical_bot_username,pc.button_text,pc.channel_id,pc.platform,pc.source_id AS channel_source, pc.bot_key, pc.bot_url, pc.is_enabled AS channel_active,
               s.is_active AS source_active, s.source_key, v.id AS version_id, v.state, v.snapshot_json, v.receipt_json,
               EXISTS(SELECT 1 FROM post_versions h WHERE h.publication_id=pp.id AND
                  (h.state IN ('claimed','write_started','unknown') OR h.claim_token IS NOT NULL OR h.claimed_at IS NOT NULL)) AS busy
               FROM post_publications pp JOIN post_channels pc ON pc.id=pp.post_channel_id
               JOIN projects pr ON pr.id=pc.project_id JOIN conversation_sources s ON s.id=pc.source_id AND s.project_id=pc.project_id
               JOIN post_versions v ON v.id=pp.current_version_id AND v.publication_id=pp.id
               WHERE pr.project_key='anytour' AND pc.platform='telegram' AND pc.id=? AND pc.channel_id=?
               AND pp.external_message_id IN ($marks) LIMIT 600";
            $st = $pdo->prepare($sql);
            $st->execute([$cid, $provider, ...array_map('strval', array_keys($mids))]);
            $n=0;
            while ($p = $st->fetch(PDO::FETCH_ASSOC)) {
                tg279Need(++$n < 600 && isset($mids[$p['external_message_id']]),'telegram_registry_count');
                $records[$mids[$p['external_message_id']]][] = $p;
            }
            $st->closeCursor();
        }
        return $records;
    }

    /** Only aggregate entries by exact publication. This is not a measure of ad clicks.
     * Ordering is optional. Missing statistics can never make a route eligible. */
    public static function activity(PDO $db):array
    {
        $map=array_flip(array_diff_key(TelegramDeliveryRoutes::all(),array_flip(TelegramPriceRoster::CONFLICTS)));
        $statement=$db->prepare(<<<'SQL'
SELECT /*+ MAX_EXECUTION_TIME(2000) */ p.id AS publication_id,
       c.id AS post_channel_id,
       p.external_message_id,
       SUM(CASE WHEN e.created_at >= :since_24h THEN 1 ELSE 0 END) AS entries_24h,
       COUNT(*) AS entries_7d
FROM post_channels c
JOIN projects owner ON owner.id=c.project_id
JOIN conversation_sources s ON s.id=c.source_id AND s.project_id=c.project_id
JOIN post_publications p ON p.post_channel_id=c.id AND p.source_id=c.source_id
JOIN post_entries e ON e.publication_id=p.id
JOIN post_versions v ON v.id=e.version_id AND v.publication_id=p.id
WHERE owner.project_key='anytour'
  AND c.platform='telegram' AND c.bot_key='anyru_bot'
  AND c.canonical_bot_username='anyru_bot' AND s.source_key='tg_anytour_msk'
  AND ((c.id=6 AND c.channel_id='-1001845835645')
    OR (c.id=10 AND c.channel_id='-1002262666616'))
  AND e.availability_reason='' AND e.created_at>=:since_7d AND e.created_at<:as_of
GROUP BY p.id,c.id,p.external_message_id
ORDER BY entries_24h DESC,entries_7d DESC,p.id ASC LIMIT 5001
SQL);
        $now=time();
        $statement->execute(['since_24h'=>gmdate('Y-m-d H:i:s',$now-86400),
            'since_7d'=>gmdate('Y-m-d H:i:s',$now-604800),'as_of'=>gmdate('Y-m-d H:i:s',$now)]);
        $order=[];$n=0;
        while($r=$statement->fetch(PDO::FETCH_ASSOC)){
            if(++$n>5000)return [];
            $cid=(int)$r['post_channel_id'];
            $url='https://t.me/'.self::CHANNELS[$cid][0].'/'.$r['external_message_id'];
            if(!isset($map[$url]))continue;
            $tv=$map[$url];
            $spec=TelegramDeliveryRoutes::additional()[$tv]??null;
            if(isset($order[$tv])|| (isset($spec['publication']) && $spec['publication']!==(int)$r['publication_id']))return [];
            $order[$tv]=true;
        }
        $statement->closeCursor();
        return $order;
    }

    public static function page(array $s):string
    {
        [$name]=self::CHANNELS[$s['cid']];
        tg279Need(is_int($s['mid']) && $s['mid']>0 && $s['url']==='https://t.me/'.$name.'/'.$s['mid'],'telegram_public_route');
        hook_load_telegram_reader();
        return PromotedHotelPriceWriter::publicBytes('https://t.me/s/'.$name.'/'.$s['mid'],2600000);
    }

    /** Create an immutable evidence file only for a provider response that can be read back. */
    public static function evidence(array $intent,?array $write=null):array
    {
        $key=hash('sha256',json_encode($intent,JSON_THROW_ON_ERROR));
        $path=self::ROOT.'/price-telegram-'.$key.'.json';
        if($write!==null){
            $raw=json_encode($write,JSON_THROW_ON_ERROR);
            tg279Need(strlen($raw)<self::MAX_BYTES,'telegram_evidence_length');
            $fp=fopen($path,'xb');
            tg279Need(is_resource($fp),'telegram_file_exists');
            try{
                tg279Need(fwrite($fp,$raw)===strlen($raw)&&fflush($fp)&&fsync($fp),'telegram_durability');
            }finally{fclose($fp);}
        }
        clearstatcache(true,$path);
        tg279Need(realpath($path)===$path&&!is_link($path)&&is_file($path),'telegram_evidence_path');
        $stat=lstat($path);
        tg279Need(($stat['mode']&0777)===0600 && $stat['nlink']===1 && $stat['size']<self::MAX_BYTES,'telegram_evidence_file');
        $bytes=hook_read($path,self::MAX_BYTES);
        if($write!==null)tg279Need(hash_equals($raw,$bytes),'telegram_receipt_readback');
        return [hash('sha256',$bytes),json_decode($bytes,true,64,JSON_THROW_ON_ERROR)];
    }

    public static function checkChannel(ChannelPostRegistryService $registry,array $s,array $row):?array
    {
        $p=$registry->publication((int)$row['publication_id']);
        tg279Need(($p['state']??null)==='sent'&&$p['project_key']==='anytour'&&$p['platform']==='telegram'
            && $p['bot_key']==='anyru_bot' && (string)$p['channel_id']===self::CHANNELS[$s['cid']][1]
            && (string)$p['external_message_id']===(string)$s['mid'] && (int)$p['version_id']===(int)$row['version_id']
            && $p['start_payload']===$row['start_payload'] && $p['snapshot']['post_url']===$s['url'],'telegram_current');
        if($s['cid']!==6){
            tg279Need((new ChannelPostButtonTransport())->verifyChannel($p['channel'])['state']==='ready','telegram_rights');
            return null;
        }
        // The registry and the button still belong to anyru_bot. The saved
        // publisher has a separate credential, ACL and channel membership.
        tg279Need(method_exists(AnyTourPublisherBotConnection::class,'withPublisherPriceCaption')
            && ($s['url']??null)==='https://t.me/anytour/'.$s['mid']
            && (TelegramDeliveryRoutes::additional()[$s['tv']]??null)===$s && !isset($s['hold']),'telegram_publisher_unavailable');
        $connection=new AnyTourPublisherBotConnection();
        $db=ConversationDb::connection();
        tg279Need(!$db->inTransaction(),'telegram_transaction');
        $q=$db->prepare("SELECT DISTINCT m.id,m.login FROM managers m JOIN manager_projects mp ON mp.manager_id=m.id
            JOIN projects p ON p.id=mp.project_id WHERE m.login=? AND m.role='admin' AND m.is_active=1
            AND p.project_key='anytour' AND p.is_active=1 ORDER BY m.id LIMIT 2");
        $q->execute(['Manager']);
        $actors=$q->fetchAll(PDO::FETCH_ASSOC);
        $q->closeCursor();
        tg279Need(count($actors)===1 && $actors[0]['login']==='Manager' && (int)$actors[0]['id']===2,'telegram_publisher_acl');
        $actor=(int)$actors[0]['id'];
        $status=$connection->status($actor);
        tg279Need($status['configured']===true && $status['username']==='ANYTOURBOT_bot'
            && is_int($status['version']) && $status['version']>0,'telegram_publisher_unavailable');
        $binding=['username'=>$status['username'],'bot_id'=>$status['bot_id'],'credential_version'=>$status['version']];
        $channel=$p['channel'];
        $connection->withPublisher($actor,$status['version'],
            static function(array $publisher,callable $request)use($channel,$binding):array{
                self::publisherReady($channel,$binding,$publisher,$request);
                return [];
            });
        return compact('actor','binding','channel','s','row');
    }

    private static function publisherReady(array $channel,array $binding,array $publisher,callable $request):void
    {
        tg279Need($publisher===$binding,'telegram_publisher_changed');
        $proof=(new ChannelPostButtonTransport($request))->verifyPublisher($channel,$publisher);
        tg279Need(($proof['state']??null)==='ready'&&($proof['receipt']['write_attempts']??null)===0,'telegram_publisher_rights');
    }

    /** The planner hash covers caption metadata, but not every channel field or active claim.
     * Compare the entire SQL row before the request and again before recording its result. */
    public static function assertCurrent(array $s,array $row,array $plan,array $fresh):void
    {
        unset($row['public_html'],$row['generatedAt'],$row['now']);
        tg279Need($fresh===$row && $fresh['state']==='sent' && (string)$fresh['busy']==='0'
            && (string)$fresh['channel_active']==='1' && (string)$fresh['source_active']==='1'
            && (int)$fresh['publication_id']===$plan['publication_id'] && (int)$fresh['version_id']===$plan['version_id']
            && tg279Source($s,$fresh,$plan['photo'])===$plan['source_hash'],'telegram_changed');
    }

    /** Read only the old and current revisions of the existing publication. */
    public static function observed(PDO $db,array $s,array $row,array $plan,array $reply,int $at):int
    {
        tg279Need(!$db->inTransaction() && $s['cid']===6 && !isset($s['hold']),'telegram_existing_context');
        $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
        $db->beginTransaction();
        try{
            $current=self::registryRows($db,[$s['tv']=>$s]);
            tg279Need(($current[$s['tv']]??null)===[$row],'telegram_existing_moved');
            $st=$db->prepare("SELECT a.snapshot_json,a.receipt_json, a.version_number AS before_number,
                b.version_number AS after_number FROM post_versions a
                JOIN post_versions b ON b.publication_id=a.publication_id
                WHERE a.publication_id=? AND a.id=? AND b.id=? AND a.state='sent' AND b.state='sent' LIMIT 2");
            $st->execute([$plan['publication_id'],$plan['version_id'],$row['version_id']]);
            $past=$st->fetchAll(PDO::FETCH_ASSOC);$st->closeCursor();
            tg279Need(count($past)===1,'telegram_existing_ambiguous');
            return self::observedVersion($s,$row,$past[0],$plan,$reply,$at);
        }finally{if($db->inTransaction())$db->rollBack();}
    }

    /** A native update may win the race with registerPublication. It is never a license to send. */
    public static function observedVersion(array $s,array $row,array $past,array $plan,array $reply,int $at):int
    {
        $m=self::checkedMessage($s,$plan,$reply);
        $v=json_decode($row['snapshot_json'],true,64,JSON_THROW_ON_ERROR);
        $raw=$v['raw_body']??[];$meta=$v['metadata']??[];
        $before=array_replace($row,['version_id'=>$plan['version_id'],'snapshot_json'=>$past['snapshot_json'],
            'receipt_json'=>$past['receipt_json']]);
        tg279Need($s['cid']===6 && !isset($s['hold']) && $row['state']==='sent' && (string)$row['busy']==='0'
            && (string)$row['channel_active']==='1' && (string)$row['source_active']==='1'
            && $row['platform']==='telegram' && (int)$row['post_channel_id']===6
            && (string)$row['channel_id']===self::CHANNELS[6][1] && (int)$row['external_message_id']===$s['mid']
            && (int)$row['publication_id']===$plan['publication_id'] && (int)$row['version_id']>$plan['version_id']
            && (int)$past['before_number']>0 && (int)$past['after_number']===(int)$past['before_number']+1
            && tg279Source($s,$before,$plan['photo'])===$plan['source_hash']
            && $at>0 && intdiv($at,1000)<tg279Epoch($plan['expires_at'])
            && intdiv($at,1000)>=tg279Epoch($plan['observed_at'])
            && $m['edit_date']>=intdiv($at,1000)-2 && $m['edit_date']<=intdiv($at,1000)+60
            && ($v['text']??null)===$plan['caption'] && ($v['post_url']??null)===$s['url']
            && ($v['format']??null)==='native' && count($v['attachments']??[])===1
            && ($v['attachments'][0]['file_unique_id']??null)===$plan['media']
            && ($raw['edit_date']??null)===$m['edit_date'] && ($raw['caption']??null)===$plan['caption']
            && tg279Canonical($raw['caption_entities']??[])===tg279Canonical($plan['caption_entities'])
            && tg279Canonical($v['markup']??[])===tg279Canonical($plan['caption_entities'])
            && ($raw['reply_markup']['inline_keyboard']??null)===($v['keyboard']??null)
            && array_keys($v['keyboard']??[])===[0]
            && tg279Canonical($v['keyboard'][0])===tg279Canonical($plan['reply_markup']['inline_keyboard'][0])
            && ($v['keyboard'][0][0]['url']??null)==='https://t.me/anyru_bot?start='.$row['start_payload']
            && ($v['keyboard'][0][0]['text']??null)===$row['button_text']
            && ($raw['chat']['type']??null)==='channel' && ($raw['chat']['id']??null)===$m['chat']['id']
            && ($raw['chat']['username']??null)==='anytour' && ($raw['message_id']??null)===$s['mid']
            && empty($raw['media_group_id']) && empty($raw['has_media_spoiler']) && empty($raw['show_caption_above_media'])
            && in_array($plan['media'],array_column($raw['photo']??[],'file_unique_id'),true)
            && tg259NativeEvent($row,$meta),'telegram_existing_mismatch');
        return (int)$row['version_id'];
    }

    public static function edit(array $s,array $plan,int $deadline=0,?array $publisher=null):array
    {
        [, $channel]=self::CHANNELS[$s['cid']];
        $digest=$plan['hash']??null;
        unset($plan['hash']);
        tg279Need(tg279Hash($plan)===$digest && $plan['tv']===$s['tv']&&$s['mid']===$plan['mid'] && !isset($s['hold'])
            && (TelegramDeliveryRoutes::additional()[$plan['tv']]??null)===$s,'telegram_plan_identity');
        $body=array_intersect_key($plan,array_flip(['caption','caption_entities','reply_markup']));
        if($s['cid']===6){
            tg279Need(($publisher['s']??null)===$s && time()+55<min($deadline,tg279Epoch($plan['expires_at'])),
                'telegram_publisher_context');
            $exact=['chat_id'=>$channel,'message_id'=>$s['mid'],'caption'=>$plan['caption'],
                'caption_entities'=>$plan['caption_entities'],'reply_markup'=>$plan['reply_markup']];
            $binding=$publisher['binding'];
            return (new AnyTourPublisherBotConnection())->withPublisherPriceCaption(
                $publisher['actor'],$binding['credential_version'],$exact,
                static function(array $live,callable $request)use($publisher,$binding,$exact,$deadline,$s,$plan):array{
                    self::publisherReady($publisher['channel'],$binding,$live,$request);
                    $fresh=self::records(ConversationDb::connection(),[$s['tv']=>$s])[$s['tv']][0];
                    self::assertCurrent($s,$publisher['row'],$plan,$fresh);
                    tg279Need(time()+55<min($deadline,tg279Epoch($plan['expires_at'])),'telegram_expiring');
                    return $request('telegram','POST','editMessageCaption',[],$exact);
                });
        }
        foreach(['reply_markup','caption_entities']as $key)$body[$key]=json_encode($body[$key],JSON_THROW_ON_ERROR);
        return price_editor_tg('editMessageCaption',['chat_id'=>$channel,'message_id'=>$s['mid']]+$body);
    }

    public static function checkedMessage(array $s,array $plan,array $reply):array
    {
        [$name,$channel]=self::CHANNELS[$s['cid']];
        $m=$reply['data']['result']??null;
        $expected=$plan['hash'];unset($plan['hash']);
        tg279Need(tg279Hash($plan)===$expected && $plan['tv']===$s['tv'] && $s['mid']===$plan['mid']
            && ($reply['http']??0)===200 && ($reply['data']['ok']??null)===true
            && ($reply['transport_error']??false)===false && is_array($m)
            && ($m['chat']['type']??'')==='channel' && (string)($m['chat']['id']??'')===$channel
            && ($m['chat']['username']??null)===$name && ($m['message_id']??null)===$s['mid']
            && is_int($m['edit_date']??null) && $m['edit_date']>0 && empty($m['media_group_id'])
            && empty($m['has_media_spoiler']) && empty($m['show_caption_above_media'])
            && ($m['caption']??null)===$plan['caption'] && is_array($m['photo']??null)
            && in_array($plan['media'],array_column($m['photo'],'file_unique_id'),true)
            && tg279Canonical($m['caption_entities']??[])===tg279Canonical($plan['caption_entities'])
            && array_keys($m['reply_markup']??[])===['inline_keyboard']
            && array_keys($m['reply_markup']['inline_keyboard'])===[0]
            && tg279Canonical($m['reply_markup']['inline_keyboard'][0])===tg279Canonical($plan['reply_markup']['inline_keyboard'][0]),
            'telegram_response_unverified');
        if(isset($s['previous_price']))tg218NativePhoto($m,$plan['media']);
        return $m;
    }

    public static function register(ChannelPostRegistryService $registry,array $s,array $row,array $plan,array $reply,int $at):int
    {
        $message=self::checkedMessage($s,$plan,$reply);
        $snap=ChannelPostIncomingAdapter::telegramSnapshot($message);
        tg279Need(is_array($snap)&&$snap['text']===$plan['caption']&&$snap['post_url']===$s['url']
            && $snap['attachments'][0]['file_unique_id']===$plan['media']
            && ChannelPostIncomingAdapter::containsOnlyButton($snap,'https://t.me/anyru_bot?start='.$row['start_payload'],$row['button_text']),
            'telegram_native_snapshot');
        $old=json_decode($row['snapshot_json'],true,64,JSON_THROW_ON_ERROR);
        $meta=array_replace($old['metadata'],$snap['metadata']);
        unset($meta['source_sequence'],$meta['source_sequence_scope']);
        $meta['observation_kind']='authorized_admin_content_edit';
        $meta['source_revision_ms']=(string)($message['edit_date']*1000);
        if($s['cid']===6){
            if(($old['metadata']['source_sequence_scope']??null)==='telegram_update_id')$meta['hotel_catalog_id']??=$s['tv'];
            $meta['source_event_id']='promoted-price:'.$plan['publication_id'].':'.$at;
            $meta['promoted_price_observed_at']=gmdate(DATE_ATOM,intdiv(tg279Epoch($plan['observed_at']),60)*60);
        }else{
            $meta['source_event_id']=$plan['source_event_id'];
            $meta['monitor_price_record_id']=$plan['record_id'];
            $meta['monitor_price_basis']='scheduled_monitor_result';
            $meta['monitor_price_observed_at_relative']=$plan['observed_at'];
        }
        $snap['metadata']=$meta;
        $snap['content_hash']=ChannelPostIncomingAdapter::contentFingerprint($snap,'',$row['bot_url']);
        $saved=$registry->registerPublication('anytour','telegram',$row['bot_key'],(string)$row['channel_id'],(string)$s['mid'],$snap);
        tg279Need(is_array($saved) && (int)$saved['publication_id']===$plan['publication_id']
            && (int)$saved['version_id']>$plan['version_id'] && $saved['start_payload']===$row['start_payload']
            && $saved['snapshot']['text']===$plan['caption'],'telegram_registration');
        if($saved['state']!=='sent'){
            tg279Need($saved['state']==='pending' && $registry->confirmObservedButton($plan['publication_id'],(int)$saved['version_id'],[
                'verified'=>true,'button_verified'=>true,'content_preserved'=>true,'write_attempts'=>0,
            ]),'telegram_registration');
        }
        return (int)$saved['version_id'];
    }
}
