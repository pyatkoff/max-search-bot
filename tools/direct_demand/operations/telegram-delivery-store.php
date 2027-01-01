<?php
declare(strict_types=1);
require_once __DIR__.'/telegram-delivery-routes.php';

// Only raised *before* entering the edit transport. A lost edit reply never takes this path.
final class TelegramOriginalPreflight extends RuntimeException {}

/** SQL and provider adapter for an existing, version-bound caption. No sender, create or upload path. */
final class TelegramDeliveryStore
{
    private const CHANNELS=[6=>['anytour','-1001845835645'],10=>['any_toour','-1002262666616']];
    private const ROOT='/var/www/anytoour/data/channel-post-operations';
    private const MAX_BYTES=262144;


    // Prior approved anyru_bot edits, keyed by TVID => [channel message, registry publication].
    // These are a subset of the pinned copy roster, never a new address or a fallback.
    private const ORIGINAL_EDITOR=[
        139=>[905,3725],174=>[1792,3575],195=>[952,3752],231=>[969,3754],237=>[1021,3916],
        240=>[501,3683],262=>[1080,3904],266=>[1003,3757],280=>[292,3875],287=>[964,3799],
        288=>[1128,3772],293=>[249,3713],302=>[972,3800],358=>[328,3701],371=>[1037,3758],
        393=>[1083,3702],408=>[997,3710],416=>[1051,3759],435=>[906,3726],441=>[1001,3801],
        456=>[476,3876],465=>[1052,3760],466=>[925,3736],483=>[603,3773],497=>[1057,3761],
        513=>[908,3727],599=>[995,3802],632=>[955,3803],706=>[355,3804],713=>[731,3774],
        768=>[516,3775],932=>[1059,3762],948=>[1087,3763],954=>[1055,3805],955=>[1095,3806],
        961=>[971,3897],964=>[1110,3764],975=>[1131,3765],996=>[1063,3768],1013=>[920,3766],
        1014=>[1604,3823],1015=>[1526,3920],1026=>[676,3922],1032=>[1069,3807],1033=>[698,3888],
        1035=>[610,3785],1055=>[1090,3808],1067=>[1066,3809],1096=>[743,3885],1100=>[1072,3810],
        1105=>[1018,3786],1142=>[1081,3811],1143=>[738,3889],1149=>[890,3887],1151=>[1102,3812],
        1196=>[860,3891],1246=>[885,3892],1257=>[865,3886],1258=>[418,3893],1260=>[288,3703],
        1273=>[1098,3687],1334=>[664,3814],1336=>[1032,3815],1354=>[453,3894],1362=>[950,3909],
        1402=>[1085,3830],1420=>[769,3890],1421=>[1076,3816],1429=>[1125,3817],1433=>[1314,3898],
        1451=>[702,3787],1456=>[919,3895],1494=>[647,4159],1569=>[674,3884],1649=>[882,3919],
        1702=>[953,3910],1716=>[1250,3921],1959=>[526,3831],1960=>[578,3788],1963=>[587,3901],
        1972=>[316,3715],2470=>[914,3728],2490=>[912,3877],2588=>[346,3716],2651=>[605,3925],
        2673=>[1534,3926],3415=>[755,3789],4060=>[916,3820],4091=>[1092,3769],4270=>[911,3790],
        8020=>[839,3821],8094=>[567,3870],12111=>[23,3623],12119=>[1039,3905],13872=>[842,3873],
        13873=>[774,3874],14140=>[909,3829],17595=>[862,3700],21475=>[445,3900],24909=>[372,3717],
        26044=>[1528,3906],28326=>[967,3896],28448=>[1434,3917],28460=>[1570,3778],28512=>[1461,3927],
        32322=>[1603,3822],32575=>[596,3902],37668=>[402,3630],42647=>[957,3878],43689=>[884,3723],
        47025=>[901,3724],51238=>[431,3791],54605=>[892,3779],55828=>[1121,3923],56092=>[915,3729],
        57028=>[626,3719],59114=>[917,3730],63191=>[918,3731],63833=>[1093,3924],64895=>[993,3601],
        64914=>[938,3780],65877=>[646,3720],66150=>[1736,3907],70030=>[982,3686],73055=>[927,3690],
        74503=>[474,3633],75100=>[1380,3770],77914=>[924,3733],78905=>[1510,3899],79071=>[846,3792],
        82106=>[983,3781],82606=>[48,3625],85417=>[737,3793],88750=>[926,3918],107938=>[783,3782],
        108146=>[937,3908],112914=>[876,3903],
        // Individually verified earlier anyru_bot publications. A different publisher
        // rejected an earlier request. Only a distinct observation may supersede it.
        106=>[928,3734],109=>[819,3794],114=>[948,3750],125=>[852,3795],
        133=>[867,3796],140=>[949,3751],150=>[1034,3771],206=>[963,3753],
        218=>[579,3673],232=>[831,3872],246=>[970,3755],247=>[889,3797],
        272=>[894,3798],325=>[208,3677],352=>[540,3681],418=>[300,3678],
        454=>[956,3784],1074=>[232,3676],1221=>[1078,3813],1439=>[954,3688],
        12112=>[1046,3685],28581=>[270,3679],91404=>[913,3689],
        // Existing APP caption pins and exact previous editorial versions; no new grant.
        3405=>[1760,74],118475=>[1780,447],
    ];

    public static function originalEditor(array $s):bool
    {
        $pin=self::ORIGINAL_EDITOR[$s['tv']]??null;
        if($pin===null)return false;
        tg279Need($s['cid']===6 && !isset($s['hold']) && [$s['mid'],$s['publication']]===$pin
            && (TelegramCopyRoster::all()[$s['tv']]??null)===$s,'original_binding');
        return true;
    }

    public static function originalCaption(array $s,array $plan):array
    {
        tg279Need(self::originalEditor($s) && $plan['publication_id']===$s['publication'],'original_caption');
        return self::allowedCaption($s,$plan);
    }

    public static function allowedCaption(array $s,array $plan):array
    {
        $body=['chat_id'=>self::CHANNELS[6][1],'message_id'=>$s['mid'],'caption'=>$plan['caption'],
            'caption_entities'=>$plan['caption_entities'],'reply_markup'=>$plan['reply_markup']];
        tg279Need($s['cid']===6 && class_exists(TelegramPriceCaption::class)
            && TelegramPriceCaption::allows($body),'original_caption');
        return $body;
    }

    private static function originalReady(array $channel):void
    {
        tg279Need(($channel['platform']??null)==='telegram' && ($channel['bot_key']??null)==='anyru_bot'
            && ($channel['canonical_bot_username']??null)==='anyru_bot' && ($channel['bot_url']??null)==='https://t.me/anyru_bot'
            && (string)($channel['channel_id']??'')===self::CHANNELS[6][1],'original_channel');
        $matched=false;
        $read=static function(string $platform,string $method,string $path,array $query,?array $body)use(&$matched):array{
            tg279Need($platform==='telegram' && $method==='POST' && $query===[]
                && in_array($path,['getMe','getChatMember','getChat'],true)
                && ($path==='getMe' || (string)($body['chat_id']??'')===self::CHANNELS[6][1]),'original_read');
            $result=ChannelPostApiTransport::buttonRequest($platform,$method,$path,$query,$body);
            if($path==='getChat')$matched=strtolower((string)($result['data']['result']['username']??''))===self::CHANNELS[6][0];
            return $result;
        };
        $proof=(new ChannelPostButtonTransport($read))->verifyChannel($channel);
        tg279Need($matched && ($proof['state']??null)==='ready' && ($proof['receipt']['write_attempts']??null)===0,'original_rights');
    }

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
        $map=array_flip(array_diff_key(TelegramDeliveryRoutes::publicMap(),array_flip(TelegramPriceRoster::CONFLICTS)));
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
            if(isset($order[$tv])|| (isset($spec['publication']) && $spec['url']===$url && $spec['publication']!==(int)$r['publication_id']))return [];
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

    /** A missing response does not imply a failed edit. Reject even a dangling
     * symlink, a historic revision or an inaccessible parent directory. */
    public static function missing42539(array $intent):bool
    {
        $revision=self::ROOT.'/promoted-hotel-price-revisions-v1';
        clearstatcache(true);
        foreach([self::ROOT,$revision] as $dir){
            if(realpath($dir)!==$dir || !is_dir($dir) || !is_readable($dir) || !is_executable($dir))return false;
        }
        foreach([self::ROOT.'/price-telegram-'.tg279Hash($intent).'.json',$revision.'/4801.json'] as $path){
            if(is_link($path) || file_exists($path))return false;
        }
        return true;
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
        if(self::originalEditor($s)){
            tg279Need((int)$row['publication_id']===$s['publication'] && class_exists(TelegramPriceCaption::class)
                && method_exists(ChannelPostApiTransport::class,'captionRequest'),'original_unavailable');
            self::originalReady($p['channel']);
            return ['original'=>true,'channel'=>$p['channel'],'s'=>$s,'row'=>$row];
        }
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

    /** Only an empty HTTP-0 transport failure. A negative, partial or malformed
     * provider answer must never be treated as a lost reply. */
    public static function lostReply(array $response):bool
    {
        return ($response['http']??null)===0 && ($response['transport_error']??null)===true
            && in_array($response['data']??null,[null,[]],true)
            && !array_diff_key($response,array_flip(['http','transport_error','data']));
    }

    /** Read only the old and current revisions of the existing publication. */
    public static function observed(PDO $db,array $s,array $row,array $plan,array $reply,int $at,bool $lost=false):int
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
            return self::observedVersion($s,$row,$past[0],$plan,$reply,$at,$lost);
        }finally{if($db->inTransaction())$db->rollBack();}
    }

    /** A native update may win the race with registerPublication. It is never a license to send. */
    public static function observedVersion(array $s,array $row,array $past,array $plan,array $reply,int $at,bool $lost=false):int
    {
        $v=json_decode($row['snapshot_json'],true,64,JSON_THROW_ON_ERROR);
        $raw=$v['raw_body']??[];$meta=$v['metadata']??[];
        if($lost){
            tg279Need(self::lostReply($reply) && $s['cid']===6 && tg259NativeEvent($row,$meta)
                && ($raw['chat']['id']??null)===-1001845835645,'transport_event');
            $m=self::checkedContent($s,$plan,$raw);
        }else $m=self::checkedMessage($s,$plan,$reply);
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
            tg279Need(($publisher['s']??null)===$s && (!empty($publisher['original']) || time()+55<min($deadline,tg279Epoch($plan['expires_at']))),
                'telegram_publisher_context');
            $exact=['chat_id'=>$channel,'message_id'=>$s['mid'],'caption'=>$plan['caption'],
                'caption_entities'=>$plan['caption_entities'],'reply_markup'=>$plan['reply_markup']];
            $original=self::originalEditor($s);
            tg279Need(($publisher['original']??false)===$original,'original_editor_changed');
            if($original){
                try{
                    tg279Need(time()+55<min($deadline,tg279Epoch($plan['expires_at'])),'telegram_expiring');
                    tg279Need(self::originalCaption($s,$plan)===$exact,'original_caption');
                    self::originalReady($publisher['channel']);
                    $fresh=self::records(ConversationDb::connection(),[$s['tv']=>$s])[$s['tv']][0];
                    self::assertCurrent($s,$publisher['row'],$plan,$fresh);
                    tg279Need(time()+55<min($deadline,tg279Epoch($plan['expires_at'])),'telegram_expiring');
                }catch(RuntimeException|JsonException|TypeError $failure){
                    throw new TelegramOriginalPreflight('original_preflight',0,$failure);
                }
                return ChannelPostApiTransport::captionRequest('telegram',$channel,(string)$s['mid'],
                    array_intersect_key($exact,array_flip(['caption','caption_entities','reply_markup'])));
            }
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
        $m=$reply['data']['result']??null;
        tg279Need(($reply['http']??0)===200 && ($reply['data']['ok']??null)===true
            && ($reply['transport_error']??false)===false && is_array($m),'telegram_response_unverified');
        return self::checkedContent($s,$plan,$m);
    }

    private static function checkedContent(array $s,array $plan,array $m):array
    {
        [$name,$channel]=self::CHANNELS[$s['cid']];
        $expected=$plan['hash'];unset($plan['hash']);
        tg279Need(tg279Hash($plan)===$expected && $plan['tv']===$s['tv'] && $s['mid']===$plan['mid']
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

    /** registerPublication and confirmObservedButton are separate commits.
     * Resume only the exact, still unclaimed successor under a row lock.
     * Never confirm a claimed, ambiguous, or externally retried operation. */
    public static function finishCollision(PDO $db,ChannelPostRegistryService $registry,array $s,array $row,array $prior,
        array $plan,array $reply,string $html):void
    {
        tg279Need(!$db->inTransaction() && $s['cid']===10 && $row['state']==='pending','collision_pending');
        $db->beginTransaction();
        try{
            $lock=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
            $q=$db->prepare("SELECT pp.id FROM post_publications pp JOIN post_versions v
                ON v.publication_id=pp.id AND v.id=pp.current_version_id
                WHERE pp.id=? AND v.id=? AND v.state='pending' AND v.attempt_count=0 AND v.write_attempts=0
                AND v.claim_token IS NULL AND v.claimed_at IS NULL AND v.error_reason=''".$lock);
            $q->execute([$s['publication'],(int)$row['version_id']]);
            $valid=(int)$q->fetchColumn()===$s['publication'];$q->closeCursor();
            tg279Need($valid && self::registryRows($db,[$s['tv']=>$s])===[$s['tv']=>[$row]]
                && TelegramDeliveryJournal::collisionState($db,$s,$row,$prior,$plan,$reply,$html)==='interrupted',
                'collision_claim');
            tg279Need($registry->confirmObservedButton($s['publication'],(int)$row['version_id'],[
                'verified'=>true,'button_verified'=>true,'content_preserved'=>true,'write_attempts'=>0,
            ]),'collision_confirmation');
            $after=self::registryRows($db,[$s['tv']=>$s])[$s['tv']][0];
            tg279Need(TelegramDeliveryJournal::collisionState($db,$s,$after,$prior,$plan,$reply,$html)==='registered',
                'collision_verification');
            $db->commit();
        }finally{if($db->inTransaction())$db->rollBack();}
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
        if(($plan['kind']??null)==='additional_withdraw_v1'){
            tg279Need((TelegramDeliveryRoutes::additional()[$s['tv']]??null)===$s && !isset($s['hold'])
                && TelegramDeliveryRoutes::adRoute($s['tv'],$s['url']) && !isset($plan['record_id'])
                && ($s['cid']===6 || ($old['metadata']['monitor_price_record_id']??null)===$plan['previous'])
                && $plan['before']===hash('sha256',$old['text'])
                && str_starts_with($old['text'],$plan['caption']."\n\n💰 ")
                && hash('sha256',$plan['caption'])===($s['base']??$s['text'])
                && $plan['source_event_id']==='withdraw-ad-v1:'.$s['tv'].':'.$plan['version_id'].':'.$plan['previous'],
                'ad_withdraw_registration');
            if($s['cid']===6 && ($old['metadata']['source_sequence_scope']??null)==='telegram_update_id')
                $meta['hotel_catalog_id']??=$s['tv'];
            unset($meta['monitor_price_record_id'],$meta['monitor_price_basis'],$meta['monitor_price_observed_at_relative'],
                $meta['promoted_price_observed_at'],$meta['price_checked_epoch_utc'],$meta['price_quote_response_sha256']);
            $meta['source_event_id']=$plan['source_event_id'];
        }elseif($s['cid']===6){
            if(($old['metadata']['source_sequence_scope']??null)==='telegram_update_id')$meta['hotel_catalog_id']??=$s['tv'];
            $meta['source_event_id']='promoted-price:'.$plan['publication_id'].':'.$at;
            $meta['promoted_price_observed_at']=gmdate(DATE_ATOM,intdiv(tg279Epoch($plan['observed_at']),60)*60);
        }elseif(($plan['kind']??null)==='primary_withdraw_v1'){
            tg279Need($s['cid']===10 && (!isset(TelegramDeliveryRoutes::additional()[$s['tv']])
                || TelegramWithdrawal::restoredOriginal($s['tv'],$s['url']))
                && TelegramDeliveryRoutes::adRoute($s['tv'],$s['url'])
                && $plan['caption_entities']===[] && !isset($plan['record_id'])
                && $plan['previous']===($old['metadata']['monitor_price_record_id']??null)
                && $plan['before']===hash('sha256',$old['text'])
                && $plan['source_event_id']==='withdraw-v1:'.$s['tv'].':'.$plan['version_id'].':'.$plan['previous'],
                'withdraw_registration');
            unset($meta['monitor_price_record_id'],$meta['monitor_price_basis'],$meta['monitor_price_observed_at_relative'],
                $meta['price_checked_epoch_utc'],$meta['price_quote_response_sha256'],$meta['source_revision_ms']);
            $meta['source_event_id']=$plan['source_event_id'];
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
