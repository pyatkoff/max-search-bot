<?php
declare(strict_types=1);

const APP = '/var/www/anytoour/data/www/app.anytoour.ru';
const OPS = '/var/www/anytoour/data/channel-post-operations';
const APP_HEAD = '6c43bb2e7074f44433a9fa2b31d9a0e58ced3f54';
const PRICE = '9d30a93c276578942748ff4975e0986f3f56f67de6e9670a956bd11648607f3e';
const FROM = 1796856600;
const UNTIL = 1796858400;
const OP = 'commercial-channel-hotel-feeds-20261210-step3-437-v1';
const FEEDS = ['telegram','max','all'];

ini_set('display_errors','0');
ini_set('log_errors','0');

function need(bool $ok, string $reason): void
{
    if (!$ok) throw new RuntimeException($reason);
}

function bytes(string $path, int $limit = 4000000): string
{
    $data = file_get_contents($path,false,null,0,$limit+1);
    need(is_string($data) && $data !== '' && strlen($data)<=$limit,'file_read_failed');
    return $data;
}

function acquire(string $path, int $mode)
{
    need(realpath($path)===$path && is_file($path) && !is_link($path),'expected_lock_file_missing');
    $f=fopen($path,'rb');
    need(is_resource($f) && flock($f,$mode | LOCK_NB),'price_or_content_busy');
    $onDisk=stat($path); $open=fstat($f);
    need($onDisk['dev']===$open['dev'] && $onDisk['ino']===$open['ino'],'lock_identity_changed');
    return $f;
}

function appCheck(): void
{
    need(getcwd()===APP && realpath(APP)===APP && PHP_SAPI==='cli','app_root_changed');
    $head=trim((string)shell_exec('GIT_OPTIONAL_LOCKS=0 git -c core.fsmonitor=false rev-parse HEAD'));
    $dirty=trim((string)shell_exec('GIT_OPTIONAL_LOCKS=0 git -c core.fsmonitor=false status --porcelain --untracked-files=no'));
    need($head===APP_HEAD && $dirty==='','app_checkout_changed');
}

function appendText(string $path, string $data): void
{
    $f=fopen($path,'xb');
    need(is_resource($f),'staged_file_create_failed');
    try {
        $done=0;
        while ($done<strlen($data)) {
            $count=fwrite($f,substr($data,$done));
            need(is_int($count) && $count>0,'staged_file_write_failed');
            $done+=$count;
        }
        need(fflush($f) && fsync($f),'staged_file_sync_failed');
    } finally { fclose($f); }
}

function offerIndex(string $xml): array
{
    need(!preg_match('/<!\s*(?:DOCTYPE|ENTITY)\b/i',$xml),'unsafe_xml');
    $dom=new DOMDocument();
    need(@$dom->loadXML($xml,LIBXML_NONET),'invalid_xml');
    $xp=new DOMXPath($dom);
    $nodes=$xp->query('/yml_catalog/shop/offers/offer');
    need($nodes!==false && $nodes->length===$dom->getElementsByTagName('offer')->length,'bad_offer_envelope');
    $rows=[];
    foreach ($nodes as $node) {
        $id=$node->getAttribute('id');
        $url=$xp->query('./url',$node);
        need(preg_match('/\A(?:tg|max)_[1-9][0-9]*\z/D',$id)===1 && !isset($rows[$id]) && $url->length===1,'duplicate_or_bad_offer');
        $rows[$id]=$url->item(0)->textContent;
    }
    return $rows;
}

function offerXml(string $platform, int $id, array $post, array $labels, string $cover): string
{
    $esc=static fn(string $s):string=>htmlspecialchars($s,ENT_XML1|ENT_QUOTES,'UTF-8');
    $key=($platform==='telegram'?'tg_':'max_').$id;
    $name=($platform==='telegram'?'Путевки в ':'Туры в ').$labels['name'];
    $description='Фото и особенности отеля. Узнайте стоимость тура.';
    return '      <offer id="'.$key.'">'."\n"
        .'        <url>'.$esc($post['url'])."</url>\n"
        ."        <categoryId>1</categoryId>\n"
        .'        <picture>'.$esc($cover)."</picture>\n"
        .'        <name>'.$esc($name)."</name>\n"
        .'        <description>'.$esc($description)."</description>\n"
        .'        <custom_label_0>'.$platform."</custom_label_0>\n"
        .($labels['destination']===''?'':'        <custom_label_1>'.$esc($labels['destination'])."</custom_label_1>\n")
        ."      </offer>\n";
}


function step3Union(array $index,array $counts): void
{
    need(array_map('count',$index)===$counts,'offer_count_changed');
    foreach ($index['telegram'] as $id=>$v) need(str_starts_with($id,'tg_'),'wrong_telegram_offer');
    foreach ($index['max'] as $id=>$v) need(str_starts_with($id,'max_'),'wrong_max_offer');
    need(($index['telegram']+$index['max'])==$index['all'],'combined_feed_parity_changed');
}

function step3Routes(string $xml,array $targets): array
{
    $original=anytourTelegramFeedOfferUrls($xml);
    $effective=anytourTelegramFeedDestinationPosts($original);
    foreach (['tg_118475','tg_3405'] as $id) {
        if (isset($targets[$id])) {
            $r=anytourTelegramFeedResolve($xml,$id,'anytourTelegramReadSharedRoute');
            $effective[$id]=$r['post_url']??null;
        }
    }
    return $effective;
}

function step3Render(string $xml,array $changes,array $input,string $new): string
{
    $found=[];
    $next=preg_replace_callback('~<offer(?=[\s>])[^>]*>[\s\S]*?</offer>~',static function(array $m)use($changes,$input,&$found):string{
        if (!preg_match('~\A<offer\s+id="(tg_[1-9][0-9]*)"(?=[\s>])~D',$m[0],$h)||!isset($changes[$h[1]])) return $m[0];
        $id=$h[1];
        $old='<url>'.$input[$id].'</url>';
        need(!isset($found[$id])&&substr_count($m[0],$old)===1,'existing_url_preimage_changed');
        $found[$id]=true;
        return str_replace($old,'<url>'.$changes[$id].'</url>',$m[0]);
    },$xml);
    need(is_string($next)&&count($found)===count($changes)&&substr_count($next,'</offers>')===1,'offer_xml_edit_count_changed');
    return str_replace('</offers>',$new.'</offers>',$next);
}

function step3Build(string $manifest,string $pictures,string $mode): void
{
    $phase='verify_input'; $renamed=[];$after=[];$before=[];$backups=[];$dest=[];$timer=null;$editor=null;$pdo=null;
    try {
        appCheck();
        need(in_array($mode,['inspect','apply'],true),'wrong_mode');
        need(hash('sha256',$manifest)==='f9f37d96d282e662c3d9f19f39ccc2502be5c7252236a5c418bd6d3d306dc453','approved_sha_changed');
        need(hash_file('sha256','/var/www/anytoour/data/www/anytoour.ru/data/monitor-price-hook.php')===PRICE,'installed_price_changed');
        $input=json_decode($manifest,true,64,JSON_THROW_ON_ERROR);
        $cover=json_decode($pictures,true,32,JSON_THROW_ON_ERROR);
        need(($cover['approved_sha256']??null)===hash('sha256',$manifest)&&($cover['mode']??null)==='no_price','cover_receipt_scope_changed');
        need(count($input['telegram_existing_offers'])===210&&count($input['telegram_new_offer_inputs'])===227
            && count($input['max2'])===218&&count($input['telegram_catalog_hold'])===63&&count($cover['covers'])===227,'approved_count_changed');
        $covers=array_column($cover['covers'],null,'offer_id');
        need(count($covers)===227,'duplicate_cover');
        $phase='mutex';
        $timer=acquire('/var/www/anytoour/data/hotel-price-monitor/timer.lock',LOCK_SH);
        $editor=acquire(OPS.'/monitor-price-after-collection-v1.jsonl',LOCK_EX);
        $phase='feed_preimage';
        foreach (FEEDS as $feed) {
            $dest[$feed]=APP.'/feed/hotel-posts-'.$feed.'.xml';
            need(realpath($dest[$feed])===$dest[$feed] && is_file($dest[$feed]) && !is_link($dest[$feed]),'feed_file_identity_changed');
            $before[$feed]=bytes($dest[$feed]);
            need(hash('sha256',$before[$feed])===$input['current_feeds'][$feed]['sha256'],'public_preimage_changed');
            $index[$feed]=offerIndex($before[$feed]);
        }
        step3Union($index,['telegram'=>1055,'max'=>1055,'all'=>2110]);
        $phase='bindings';
        ob_start();
        try {
            require APP.'/config.php';
            require_once APP.'/services/ChannelPostRuntime.php';
            require_once APP.'/hotel-posts-telegram-main19.php';
        } finally { ob_end_clean(); }
        $pdo=ConversationDb::connection();
        $pdo->exec('START TRANSACTION READ ONLY');
        try {
            $q=$pdo->prepare("SELECT pp.id,v.state,v.snapshot_json, v.claim_token IS NOT NULL AS claimed
                FROM post_publications pp JOIN post_versions v ON v.id=pp.current_version_id AND v.publication_id=pp.id
                WHERE pp.post_channel_id=6 AND pp.external_message_id=?");
            $targets=[];
            $midSet=[];
            $change=[];
            $added='';
            $planned=$input['telegram_existing_offers'];
            foreach ($input['telegram_new_offer_inputs'] as $r) $planned[]=$r;
            $existingTargets=array_column($input['telegram_existing_offers'],'target_url','offer_id');
            $previous=step3Routes($before['telegram'],$existingTargets);
            foreach ($planned as $r) {
                $mid=(string)$r['mid']; $tv=(int)$r['tvid']; $id=$r['offer_id'];
                $url=$r['target_url']??$r['post_url'];
                need($id==='tg_'.$tv && $url==='https://t.me/anytour/'.$mid&&!isset($targets[$id])&&!isset($midSet[$mid]),'scope_binding_changed');
                $targets[$id]=$url; $midSet[$mid]=true;
                $q->execute([$mid]); $rows=$q->fetchAll(PDO::FETCH_ASSOC);
                $p=$rows[0]??null;
                need(count($rows)===1&&($p['state']??null)==='sent'&&(int)$p['claimed']===0,'native_binding_changed');
                $snapshot=json_decode($p['snapshot_json'],true,64,JSON_THROW_ON_ERROR);
                need(($snapshot['post_url']??null)===$url,'native_post_url_changed');
                $ids=[];
                foreach (['hotel_catalog_id','tourvisor_hotel_id','tourvisor_id'] as $key) {
                    if ((int)($snapshot['metadata'][$key]??0)>0) $ids[(int)$snapshot['metadata'][$key]]=true;
                }
                need(array_keys($ids)===[$tv],'native_tvid_changed');
                if (isset($existingTargets[$id])) {
                    need(isset($index['telegram'][$id]),'old_offer_missing');
                    if (($previous[$id]??null)!==$url) $change[$id]=$url;
                } else {
                    need(!isset($index['all'][$id]),'new_offer_already_present');
                    $c=$covers[$id]??[];
                    $path='.github/traffic-publish/step3-437-20261210/'.$id.'.png';
                    need(($c['mid']??0)===(int)$mid&&($c['tvid']??0)===$tv&&($c['path']??null)===$path
                        &&preg_match('/\A[a-f0-9]{64}\z/D',$c['sha256']??'')===1
                        &&is_string($c['name']??null)&&$c['name']!=='','cover_binding_changed');
                    $added.=offerXml('telegram',$tv,['url'=>$url],$c,'https://raw.githubusercontent.com/pyatkoff/max-search-bot/6206d6ef28307495ede5393d7a07978404a907eb/'.$path);
                }
            }
        } finally { $pdo->exec('ROLLBACK'); }
        $phase='render';
        $after=['telegram'=>step3Render($before['telegram'],$change,$index['telegram'],$added),
                'max'=>$before['max'],'all'=>step3Render($before['all'],$change,$index['all'],$added)];
        $final=[];
        foreach ($after as $feed=>$xml) {
            need(strlen($xml)<=4000000,'feed_exceeds_read_contract');
            $final[$feed]=offerIndex($xml);
        }
        $counts=['telegram'=>1282,'max'=>1055,'all'=>2337];
        step3Union($final,$counts);
        $effective=step3Routes($after['telegram'],$targets);
        need(array_intersect_key($effective,$targets)==$targets&&count($targets)===437,'telegram_route_postimage_changed');
        $hashes=array_map(static fn(string $s):string=>hash('sha256',$s),$after);
        $receipt=['ok'=>true,'mode'=>$mode,'operation'=>OP,'counts'=>$counts,'sha256'=>$hashes,
            'telegram_routes'=>437,'telegram_changed_existing'=>count($change),'new_offers'=>227,'posts_sent'=>0];
        if ($mode==='inspect') {
            echo json_encode($receipt+['xml_files_written'=>0],JSON_THROW_ON_ERROR),"\n";
            return;
        }
        $phase='coordinated_max_admission';
        need($hashes['telegram']==='ea9f3a1e6a1ac5c025a12843e22a17f95b1d33d5b1d2b8193b86420c72ba632d' && $hashes['all']==='b4ee039c66279d293dfc393811f2c86a72edae000e74d2d46379f5d62b6523f1','exact_postimage_changed');
        echo json_encode(['state'=>'waiting_for_max','token'=>'step3-437-native-v1-a6adb7483c29472374d6','telegram'=>437,'max2'=>218,'xml_files_written'=>0],JSON_THROW_ON_ERROR),"\n";
        flush();
        $deadline=microtime(true)+420;
        $ready=false;
        while (microtime(true)<$deadline) {
            $ctx=stream_context_create(['http'=>['timeout'=>6,'follow_location'=>0,'header'=>"Cache-Control: no-cache\r\n"]]);
            $bytes=@file_get_contents('https://raw.githubusercontent.com/pyatkoff/max-search-bot/ops/1566-step3-437-native-publish-20261210/tools/direct_demand/operations/step3-437-max-commit-gate.json'.'?t='.(int)time(),false,$ctx,0,6001);
            if (is_string($bytes)&&strlen($bytes)<=6000) {
                try { $gate=json_decode($bytes,true,8,JSON_THROW_ON_ERROR); } catch (Throwable $e) { $gate=[]; }
                $ready=($gate['token']??null)==='step3-437-native-v1-a6adb7483c29472374d6' && ($gate['approved_sha256']??null)===hash('sha256',$manifest)
                    && ($gate['max2_committed']??null)===218 && is_int($gate['max2_run']??null)
                    && ($gate['max2_run']??0)>0;
                if ($ready) break;
            }
            sleep(4);
        }
        need($ready,'coordinated_max_receipt_unavailable');
        $phase='stage';
        $dir=OPS.'/'.OP;
        need(!file_exists($dir)&&mkdir($dir,0700),'existing_operation_requires_readback');
        foreach (FEEDS as $feed) {
            $stages[$feed]=$dir.'/next-'.$feed.'.xml';$backups[$feed]=$dir.'/before-'.$feed.'.xml';
            appendText($stages[$feed],$after[$feed]);appendText($backups[$feed],$before[$feed]);
            $perms=fileperms($dest[$feed])&0777;
            need(chmod($stages[$feed],$perms)&&chmod($backups[$feed],$perms),'feed_staging_mode_failed');
            need(hash_file('sha256',$stages[$feed])===$hashes[$feed],'feed_stage_hash_changed');
        }
        appendText($dir.'/intent.json',json_encode($receipt,JSON_THROW_ON_ERROR)."\n");
        appCheck();
        $phase='commit';
        foreach (FEEDS as $feed) {
            need(bytes($dest[$feed])===$before[$feed],'preimage_changed_before_rename');
            need(rename($stages[$feed],$dest[$feed]),'feed_rename_failed');
            $renamed[]=$feed;
        }
        foreach (FEEDS as $feed) need(hash_file('sha256',$dest[$feed])===$hashes[$feed],'feed_disk_readback_failed');
        $line=json_encode($receipt+['xml_files_written'=>3],JSON_THROW_ON_ERROR)."\n";
        $phase='receipt';
        appendText($dir.'/receipt.json',$line);
        echo $line;
    } catch (Throwable $e) {
        $rollback=true;
        foreach (array_reverse($renamed) as $feed) {
            if (is_file($backups[$feed])&&hash_file('sha256',$dest[$feed])===hash('sha256',$after[$feed])) {
                $rollback=rename($backups[$feed],$dest[$feed])&&hash_file('sha256',$dest[$feed])===hash('sha256',$before[$feed])&&$rollback;
            } else $rollback=false;
        }
        $msg=$e instanceof RuntimeException&&preg_match('/\A[a-z_]{1,80}\z/D',$e->getMessage())?$e->getMessage():get_class($e);
        fwrite(STDERR,"step3_stopped:$phase:$msg:".(!$renamed?'no_xml_write':($rollback?'rolled_back_check_public':'write_outcome_requires_reconciliation'))."\n");
        exit(1);
    } finally {
        if (is_resource($editor)) fclose($editor);
        if (is_resource($timer)) fclose($timer);
    }
}
