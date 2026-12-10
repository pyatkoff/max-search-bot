<?php
declare(strict_types=1);

const APP = '/var/www/anytoour/data/www/app.anytoour.ru';
const OPS = '/var/www/anytoour/data/channel-post-operations';
const APP_HEAD = '75821d104973687ee9d830239cdc175ada7dda25';
const PRICE = 'e5c2024eee2dc5045526d7370e588b5087dd21acae00c6c774741ce3572656c9';
const PRICE_SLOT = 1796907600;
const FROM = 1796909160;
const UNTIL = 1796912280;
const OP = 'commercial-channel-hotel-feeds-20261210-continuation-tg12-v1';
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

function continuationPriceCheck(): void
{
    need(time() >= FROM && time() < UNTIL, 'outside_price_window');
    need(hash_file('sha256','/var/www/anytoour/data/www/anytoour.ru/data/monitor-price-hook.php')===PRICE,'installed_price_changed');
    $native = bytes('/var/www/anytoour/data/hotel-price-monitor/last-collection.json',262144);
    need(hash('sha256',$native)==='dfabd4c255d81bfca26db4d19d3a669058cb911a3b1d93540ffffe4ef830ae7b','price_terminal_changed');
    $receipt=json_decode($native,true,64,JSON_THROW_ON_ERROR);
    $started=strtotime((string)($receipt['started_at']??''));
    $ended=strtotime((string)($receipt['finished_at']??''));
    need(is_int($started) && $started>=PRICE_SLOT && $started<PRICE_SLOT+60 && $ended!==false && $ended >= $started && $ended <= time()
        && in_array([$receipt['state']??null,$receipt['exit']??null],[['collected',0],['partial',2]],true),'price_terminal_not_verified');
}

function step3Build(string $manifest,string $pictures,string $mode,?array $checkedPlan=null): void
{
    $phase='verify_input'; $renamed=[];$after=[];$before=[];$backups=[];$dest=[];$timer=null;$editor=null;
    try {
        appCheck();
        need(in_array($mode,['inspect','apply'],true),'wrong_mode');
        need(hash('sha256',$manifest)==='a46fd7e27429cf94a9e2d9bff75775dc40a523b99268205fcee6f989bb24921e','accepted_input_sha_changed');
        need(hash('sha256',$pictures)==='5ef77f121c4537fdf4ecd8a7c6f1c5978776b79a604b365caacf783bf2437311','cover_receipt_sha_changed');
        $input=json_decode($manifest,true,64,JSON_THROW_ON_ERROR);
        $cover=json_decode($pictures,true,32,JSON_THROW_ON_ERROR);
        need(($input['application_sha']??null)===APP_HEAD&&($cover['input_sha256']??null)===hash('sha256',$manifest)
            &&($cover['state']??null)==='staged_only'&&($cover['holds']??null)===[],'cover_receipt_scope_changed');
        $planned=array_filter($input['rows'],static fn(array $r):bool=>($r['state']??null)==='candidate_requires_fresh_route_feed_preimage'
            &&is_int($r['catalog_anytour_id']??null)&&$r['catalog_anytour_id']>0);
        $covers=array_column($cover['covers'],null,'offer_id');
        need(count($input['rows'])===17&&count($planned)===12&&count($cover['covers'])===12&&count($covers)===12,'accepted_scope_changed');

        $phase='public_preimage';
        require_once APP.'/services/PromotedHotelPriceWriter.php';
        $publicHashes=[];
        foreach (FEEDS as $feed) {
            $url='https://app.anytoour.ru/feed/hotel-posts-'.$feed.'.xml';
            $publicHashes[$feed]=hash('sha256',PromotedHotelPriceWriter::publicBytes($url,4000000));
        }

        $phase='mutex';
        $timer=acquire('/var/www/anytoour/data/hotel-price-monitor/timer.lock',LOCK_SH);
        $editor=acquire(OPS.'/monitor-price-after-collection-v1.jsonl',LOCK_EX);
        continuationPriceCheck();
        need(!file_exists(OPS.'/'.OP),'existing_operation_requires_readback');

        $phase='feed_preimage';
        foreach (FEEDS as $feed) {
            $dest[$feed]=APP.'/feed/hotel-posts-'.$feed.'.xml';
            need(realpath($dest[$feed])===$dest[$feed] && is_file($dest[$feed]) && !is_link($dest[$feed]),'feed_file_identity_changed');
            $before[$feed]=bytes($dest[$feed]);
            $localHash=hash('sha256',$before[$feed]);
            $index[$feed]=offerIndex($before[$feed]);
            if (!hash_equals($publicHashes[$feed],$localHash)) {
                fwrite(STDERR,json_encode(['feed'=>$feed,'local_sha256'=>$localHash,'public_sha256'=>$publicHashes[$feed],
                    'previous_sha256'=>$cover['feed_preimage_after'][$feed]['sha256'],'local_count'=>count($index[$feed])],JSON_THROW_ON_ERROR)."\n");
                throw new RuntimeException('public_preimage_changed');
            }
        }
        $baseline=array_map('count',$index);
        need($baseline['telegram']>=1302&&$baseline['max']>=1055&&$baseline['all']>=2357,'prior_feed_coverage_lower');
        step3Union($index,$baseline);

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
            $q=$pdo->prepare("SELECT pp.id,v.id AS version_id,v.state,v.snapshot_json, v.claim_token IS NOT NULL AS claimed
                FROM post_publications pp JOIN post_versions v ON v.id=pp.current_version_id AND v.publication_id=pp.id
                WHERE pp.post_channel_id=6 AND pp.external_message_id=?");
            $targets=[];
            $midSet=[];
            $added='';
            foreach ($planned as $r) {
                $mid=(string)$r['mid']; $tv=$r['tvid']; $id='tg_'.$tv;
                $url=$r['telegram_post_url'];
                need(is_int($tv)&&$tv>0&&preg_match('/\A[1-9][0-9]*\z/D',$mid)===1
                    &&$url==='https://t.me/anytour/'.$mid&&!isset($targets[$id])&&!isset($midSet[$mid]),'scope_binding_changed');
                need(!isset($index['all'][$id])&&!isset($index['all']['max_'.$tv]),'offer_already_present');
                $targets[$id]=$url; $midSet[$mid]=true;
                $q->execute([$mid]); $rows=$q->fetchAll(PDO::FETCH_ASSOC); $q->closeCursor();
                $p=$rows[0]??null;
                need(count($rows)===1&&($p['state']??null)==='sent'&&(int)$p['claimed']===0
                    &&(int)$p['id']===$r['publication_id']&&(int)$p['version_id']===$r['version_id'],'native_binding_changed');
                $snapshot=json_decode($p['snapshot_json'],true,64,JSON_THROW_ON_ERROR);
                need(($snapshot['post_url']??null)===$url,'native_post_url_changed');
                $ids=[];
                foreach (['hotel_catalog_id','tourvisor_hotel_id','tourvisor_id'] as $key) {
                    if ((int)($snapshot['metadata'][$key]??0)>0) $ids[(int)$snapshot['metadata'][$key]]=true;
                }
                need(array_keys($ids)===[$tv],'native_tvid_changed');
                $c=$covers[$id]??[];
                need(($c['mid']??0)===(int)$mid&&($c['tvid']??0)===$tv
                    &&($c['publication_id']??0)===$r['publication_id']&&($c['version_id']??0)===$r['version_id']
                    &&($c['catalog_anytour_id']??0)===$r['catalog_anytour_id']
                    &&($c['path']??null)==='.github/traffic-publish/continuation-1566-wave2-20261210/'.$id.'.png'
                    &&preg_match('/\A[a-f0-9]{64}\z/D',$c['sha256']??'')===1
                    &&is_string($c['name']??null)&&$c['name']!=='','cover_binding_changed');
                $coverUrl='https://raw.githubusercontent.com/pyatkoff/max-search-bot/67688be45d5da6a7d4ff6c940ed3ff0b1c0e3bc8/.github/traffic-publish/continuation-1566-wave2-20261210/'.$id.'.png';
                $added.=offerXml('telegram',$tv,['url'=>$url],$c,$coverUrl);
            }
        } finally { $pdo->exec('ROLLBACK'); }

        $phase='render';
        $after=['telegram'=>step3Render($before['telegram'],[],$index['telegram'],$added),
                'max'=>$before['max'],'all'=>step3Render($before['all'],[],$index['all'],$added)];
        $final=[];
        foreach ($after as $feed=>$xml) {
            need(strlen($xml)<=4000000,'feed_exceeds_read_contract');
            $final[$feed]=offerIndex($xml);
            need(array_intersect_key($final[$feed],$index[$feed])==$index[$feed],'existing_offer_changed');
        }
        $counts=['telegram'=>$baseline['telegram']+12,'max'=>$baseline['max'],'all'=>$baseline['all']+12];
        step3Union($final,$counts);
        $effective=step3Routes($after['telegram'],$targets);
        need(count($targets)===12&&array_intersect_key($effective,$targets)==$targets,'telegram_route_postimage_changed');
        $hashes=array_map(static fn(string $s):string=>hash('sha256',$s),$after);
        $receipt=['ok'=>true,'mode'=>$mode,'operation'=>OP,'counts'=>$counts,'sha256'=>$hashes,'routes'=>$targets,
            'preimage_sha256'=>$publicHashes,'baseline_counts'=>$baseline,
            'telegram_routes'=>12,'telegram_changed_existing'=>0,'new_offers'=>12,'posts_sent'=>0];
        if ($mode==='inspect') {
            echo json_encode($receipt+['xml_files_written'=>0],JSON_THROW_ON_ERROR),"\n";
            return;
        }

        need(($checkedPlan['preimage_sha256']??null)===$publicHashes
            &&($checkedPlan['sha256']??null)===$hashes,'checked_feed_plan_changed');
        $phase='stage';
        $dir=OPS.'/'.OP;
        need(!file_exists($dir)&&mkdir($dir,0700),'existing_operation_requires_readback');
        $changedFeeds=['telegram','all'];
        foreach ($changedFeeds as $feed) {
            $stages[$feed]=$dir.'/next-'.$feed.'.xml';$backups[$feed]=$dir.'/before-'.$feed.'.xml';
            appendText($stages[$feed],$after[$feed]);appendText($backups[$feed],$before[$feed]);
            $perms=fileperms($dest[$feed])&0777;
            need(chmod($stages[$feed],$perms)&&chmod($backups[$feed],$perms),'feed_staging_mode_failed');
            need(hash_file('sha256',$stages[$feed])===$hashes[$feed],'feed_stage_hash_changed');
        }
        appendText($dir.'/intent.json',json_encode($receipt,JSON_THROW_ON_ERROR)."\n");
        appCheck();
        continuationPriceCheck();
        $phase='commit';
        foreach (FEEDS as $feed) need(bytes($dest[$feed])===$before[$feed],'preimage_changed_before_rename');
        foreach ($changedFeeds as $feed) {
            need(rename($stages[$feed],$dest[$feed]),'feed_rename_failed');
            $renamed[]=$feed;
        }
        foreach (FEEDS as $feed) need(hash_file('sha256',$dest[$feed])===$hashes[$feed],'feed_disk_readback_failed');
        $line=json_encode($receipt+['xml_files_written'=>2],JSON_THROW_ON_ERROR)."\n";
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
        fwrite(STDERR,"continuation_stopped:$phase:$msg:".(!$renamed?'no_xml_write':($rollback?'rolled_back_check_public':'write_outcome_requires_reconciliation'))."\n");
        exit(1);
    } finally {
        if (is_resource($editor)) fclose($editor);
        if (is_resource($timer)) fclose($timer);
    }
}
