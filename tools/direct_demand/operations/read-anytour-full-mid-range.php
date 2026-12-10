<?php
declare(strict_types=1);

require getcwd().'/config.php';
require_once getcwd().'/tools/anytour_existing_post_batch.php';
require_once getcwd().'/services/AnyTourPublisherBotConnection.php';

const SCOPE_CHAT = '-1001845835645';
const FIRST_MID = 1;
const LAST_MID = 1834;

function savedValue(mixed $id): ?int
{
    return (is_int($id) || is_string($id)) && preg_match('/\A[1-9][0-9]{0,8}\z/D',(string)$id) ? (int)$id : null;
}

function readRights(PDO $pdo): array
{
    try {
        $publisher = new AnyTourPublisherBotConnection();
        $actor = AnyTour\ExistingPostBatch\publisherKeyboardActor($pdo, static fn(int $id):bool=>$publisher->mayConfigure($id));
        $status=$publisher->status($actor);
        return $publisher->withPublisher($actor,(int)$status['version'],static function(array $binding,callable $read):array {
            $result=static function(string $method,array $body) use($read):array {
                $reply=$read('telegram','POST',$method,[],$body);
                return ($reply['http']??null)===200 && ($reply['transport_error']??true)===false
                    && ($reply['data']['ok']??false)===true && is_array($reply['data']['result']??null) ? $reply['data']['result'] : [];
            };
            $me=$result('getMe',[]);
            $chat=$result('getChat',['chat_id'=>SCOPE_CHAT]);
            $member=$result('getChatMember',['chat_id'=>SCOPE_CHAT,'user_id'=>(string)$binding['bot_id']]);
            $verified=(string)($chat['id']??'')===SCOPE_CHAT && ($chat['type']??'')==='channel'
                && strtolower((string)($chat['username']??''))==='anytour'
                && ($me['is_bot']??null)===true && (string)($me['id']??'')===(string)$binding['bot_id']
                && (string)($member['user']['id']??'')===(string)$binding['bot_id'];
            return ['verified'=>$verified,'can_edit_messages'=>$verified && (($member['status']??'')==='creator'
                || (($member['status']??'')==='administrator' && ($member['can_edit_messages']??null)===true)),
                'most_recent_pin'=>$verified?savedValue($chat['pinned_message']['message_id']??null):null];
        },false);
    } catch (Throwable) {return ['verified'=>false,'can_edit_messages'=>false,'most_recent_pin'=>null];}
}

function journalIndex(): array
{
    $root='/var/www/anytoour/data/channel-post-operations';
    if (realpath($root)!==$root) throw new RuntimeException('journal_root_changed');
    $paths=array_merge(glob($root.'/anytour-issue1566-historical-tg-media-*-v1/receipt.jsonl')?:[],
        glob($root.'/anytour-issue1566-historical-tg-button-*-v2/receipt.jsonl')?:[],
        glob($root.'/anytour-issue1566-historical-tg-media-*-v1/publisher-media-*.jsonl')?:[]);
    if (count($paths)>5000) throw new RuntimeException('journal_scope_limit');
    $out=[];
    foreach ($paths as $path) {
        if (!preg_match('~/anytour-issue1566-historical-tg-(?:media|button)-([1-9][0-9]*)-v[12]/(?:receipt|publisher-media-[0-9]+)\.jsonl\z~D',$path,$m)) continue;
        $id=(int)$m[1];
        if ($id<FIRST_MID || $id>LAST_MID) continue;
        $z=$out[$id]??['files'=>0,'incomplete'=>0,'last_states'=>[],'accepted_ids'=>[]];
        $z['files']++;
        $isValid=!is_link($path)&&realpath($path)===$path&&is_file($path)&&filesize($path)<=8000000;
        $f=$isValid?fopen($path,'rb'):false;
        $last=null;$own=[];
        if (!$f || !flock($f,LOCK_SH | LOCK_NB)) {
            $isValid=false;
        } else {
            while (($line=fgets($f,3000001))!==false) {
                if (!str_ends_with($line,"\n")) { $isValid=false; break; }
                $e=json_decode($line,true);
                $last=$e['state']??null;
                if (!is_string($last)||!preg_match('/\A[a-z_]{1,100}\z/D',$last)) {$isValid=false;break;}
                $tv=savedValue($e['row']['hotel_id']??$e['row']['hotel']??$e['hotel_id']??null);
                if ($tv) $own[$tv]=true;
                if ($last==='accepted'&&($e['receipt']['public_readback_verified']??false)===true) $z['public_acceptance_seen']=true;
                if ($last==='native_and_registry_verified'&&($e['ok']??false)===true
                    &&($e['photo_caption_button_verified']??false)===true&&($e['hotel_id_verified']??false)===true) $z['legacy_acceptance_seen']=true;
            }
        }
        if (is_resource($f)) fclose($f);
        if (!$isValid) $z['incomplete']++;
        else {
            if ($last!==null) $z['last_states'][]=$last;
            if (count($own)===1 && in_array($last,['accepted','native_and_registry_verified'],true))
                $z['accepted_ids'][]=(int)array_key_first($own);
        }
        $out[$id]=$z;
    }
    return $out;
}

function audit(): void
{
    $app=trim((string)shell_exec('git rev-parse HEAD'));
    if (!preg_match('/\A[a-f0-9]{40}\z/D',$app)) throw new RuntimeException('app_not_identified');
    $db=ConversationDb::connection();
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql' || $db->inTransaction()) throw new RuntimeException('expected_native_database');
    $rights=readRights($db);
    $history=[];$current=[];$pins=[];$seen=0;
    $db->exec('START TRANSACTION READ ONLY');
    try {
        $channel=$db->query("SELECT pc.id,pc.config_version,pc.is_enabled FROM post_channels pc
          JOIN projects p ON p.id=pc.project_id WHERE pc.id=6 AND p.project_key='anytour'
          AND pc.platform='telegram' AND pc.bot_key='anyru_bot' AND pc.channel_id='-1001845835645'")->fetchAll(PDO::FETCH_ASSOC);
        if (count($channel)!==1) throw new RuntimeException('channel_identity_changed');
        $q=$db->query("SELECT pp.external_message_id,pp.id,pp.current_version_id,v.id AS version_id,v.state,
                v.write_attempts,v.claim_token IS NOT NULL AS claimed,v.snapshot_json
            FROM post_publications pp LEFT JOIN post_versions v ON v.publication_id=pp.id
            WHERE pp.post_channel_id=6 AND pp.external_message_id REGEXP '^[1-9][0-9]{0,3}$'
              AND CAST(pp.external_message_id AS UNSIGNED) BETWEEN 1 AND 1834
            ORDER BY pp.id,v.id LIMIT 40001");
        foreach ($q as $r) {
            if (++$seen>40000) throw new RuntimeException('historical_row_limit');
            $m=(int)$r['external_message_id'];
            $s=is_string($r['snapshot_json']??null)?json_decode($r['snapshot_json'],true,64,JSON_THROW_ON_ERROR):[];
            $raw=$s['raw_body']??[];
            $meta=$s['metadata']??[];
            $rawIdentity=(string)($raw['message_id']??'')===(string)$m && (string)($raw['chat']['id']??'')===SCOPE_CHAT;
            $service=$rawIdentity&&array_intersect(['pinned_message','new_chat_title','new_chat_photo','delete_chat_photo','channel_chat_created','migrate_to_chat_id','migrate_from_chat_id'],array_keys($raw))!==[];
            $pin=$rawIdentity&&(!isset($raw['pinned_message']['chat']['id'])||(string)$raw['pinned_message']['chat']['id']===SCOPE_CHAT)
                ?savedValue($raw['pinned_message']['message_id']??null):null;
            if ($pin!==null&&$pin<=LAST_MID) $pins[$pin][$m]=true;
            $h=$history[$m]??['versions'=>0,'native_identity_seen'=>false,'service_seen'=>false,'unresolved'=>0];
            $h['versions']+=(int)isset($r['version_id']);
            $h['native_identity_seen']=$h['native_identity_seen']||$rawIdentity;
            $h['service_seen']=$h['service_seen']||$service;
            $h['unresolved']+=(int)(in_array($r['state'],['claimed','write_started','unknown'],true)||$r['claimed']);
            $history[$m]=$h;
            if ($r['version_id']!==$r['current_version_id']) continue;
            $types=[];
            foreach ($s['attachments']??[] as $attachment) if (is_string($attachment['type']??null)) $types[]=$attachment['type'];
            $tvids=[];
            foreach (['hotel_catalog_id','tourvisor_hotel_id','tourvisor_id'] as $name) {
                $tv=savedValue($meta[$name]??null); if ($tv) $tvids[$tv]=true;
            }
            $current[$m]=['publication_id'=>(int)$r['id'],'version_id'=>isset($r['version_id'])?(int)$r['version_id']:null,
                'state'=>$r['state'],'raw_identity'=>$rawIdentity,'types'=>$types,
                'text_only'=>$rawIdentity&&isset($raw['text'])&&$types===[]&&!$service,
                'group'=>(string)($s['media_group_id']??$meta['media_group_id']??$raw['media_group_id']??'')!=='',
                'service'=>$service,'protected_content'=>$rawIdentity&&(!empty($raw['has_protected_content'])||!empty($raw['is_paid_post'])),
                'tvids'=>array_map('intval',array_keys($tvids)),
                'capability_reason'=>$meta['capability_reason']??null,'write_attempts'=>isset($r['write_attempts'])?(int)$r['write_attempts']:null];
        }
    } finally { $db->exec('ROLLBACK'); }
    $journals=journalIndex();
    if (trim((string)shell_exec('git rev-parse HEAD'))!==$app) throw new RuntimeException('app_changed_during_audit');
    $rows=[];
    for ($m=FIRST_MID;$m<=LAST_MID;$m++) {
        $rows[]=['mid'=>$m,'registry'=>$current[$m]??null,'historical'=>$history[$m]??null,
            'historical_pin_events'=>array_map('intval',array_keys($pins[$m]??[])),'latest_pin'=>($rights['most_recent_pin']??null)===$m,'journal'=>$journals[$m]??null];
    }
    echo json_encode(['application_sha'=>$app,'channel'=>$channel[0],'rights'=>$rights,'registry_version_rows'=>$seen,
        'provider_writes'=>0,'feed_writes'=>0,'route_writes'=>0,'rows'=>$rows],JSON_THROW_ON_ERROR)."\n";
}

audit();
