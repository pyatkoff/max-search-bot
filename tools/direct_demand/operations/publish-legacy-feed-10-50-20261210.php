<?php
declare(strict_types=1);

const APP = '/var/www/anytoour/data/www/app.anytoour.ru';
const OPS = '/var/www/anytoour/data/channel-post-operations';
const APP_HEAD = '75821d104973687ee9d830239cdc175ada7dda25';
const PRICE = 'e5c2024eee2dc5045526d7370e588b5087dd21acae00c6c774741ce3572656c9';
const PRICE_SLOT = 1796913000;
const FROM = 1796915160;
const UNTIL = 1796918400;
const LEGACY_PILOT = 'commercial-channel-hotel-feeds-20261210-continuation-legacy-wave5-v1';
const LEGACY_TVIDS = [76112,76226,76458,76940,77595,78210,78317,78385,78929,78938,78964,79690,79974,79992,80048,80224,80620,80656,80856,80866,81420,81449,81503,81577,82135,82538,82676,100893,103280,103733,103745,104048,107941,108372,109335,109889,111404,111406,111488,112109,112266,113052,113096,113387,115905,116757,118906,118996,121821,122841];
const LEGACY_XML_DATE = '2026-12-10 18:07';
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

function window(): void
{
    need(time()>=FROM && time()<UNTIL,'outside_price_window');
}

function checkPrice(): void
{
    $path='/var/www/anytoour/data/www/anytoour.ru/data/monitor-price-hook.php';
    need(hash_file('sha256',$path)===PRICE,'installed_price_changed');
    $native=bytes('/var/www/anytoour/data/hotel-price-monitor/last-collection.json',262144);
    need(hash('sha256',$native)==='9897c6784468b08027d5466d50571c7616c7d07d505d340169cbff0b1ed480ac','price_terminal_changed');
    $receipt=json_decode($native,true,64,JSON_THROW_ON_ERROR);
    $started=strtotime((string)($receipt['started_at']??''));
    $ended=strtotime((string)($receipt['finished_at']??''));
    need(is_int($started) && $started>=PRICE_SLOT && $started<PRICE_SLOT+60 && $ended!==false && $ended >= $started && $ended <= time()
        && in_array([$receipt['state']??null,$receipt['exit']??null],[['collected',0],['partial',2]],true),
        'price_terminal_not_verified');
}

function getPublic(string $url, int $max = 4000000): string
{
    return PromotedHotelPriceWriter::publicBytes($url,$max);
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

function validateUnion(array $all, int $telegram, int $max): void
{
    need(count($all['telegram'])===$telegram && count($all['max'])===$max
        && count($all['all'])===$telegram+$max,'offer_count_changed');
    foreach ($all['telegram'] as $key=>$url) need(str_starts_with($key,'tg_'),'telegram_roster_changed');
    foreach ($all['max'] as $key=>$url) {
        need(str_starts_with($key,'max_') && isset($all['telegram']['tg_'.substr($key,4)]),'platform_roster_changed');
    }
    $merged=$all['telegram']+$all['max'];
    need(count($merged)===count($all['all']) && $merged==$all['all'],'combined_feed_parity_changed');
}

function displayText(mixed $value, int $limit): string
{
    if (!is_string($value)) return '';
    $value=trim((string)preg_replace('/\s+/u',' ',strip_tags($value)));
    if (!mb_check_encoding($value,'UTF-8') || preg_match('/[\x00-\x1f<>]/u',$value)) return '';
    $value=mb_substr($value,0,$limit);
    return trim($value);
}

function canonical(array $rows): array
{
    $idMap=array_column($rows,'anytour_id','tvid');
    $url='https://anytoour.ru/_preview/search3-local-candidate/data/hotel-details-read-v1.php?catalog=anytour';
    foreach (array_keys($idMap) as $tvid) $url.='&legacyHotelIds%5B%5D='.$tvid;
    $raw=getPublic($url);
    $j=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
    need(($j['ok']??false)===true && ($j['source']??null)==='anytour-canonical-catalog' && ($j['catalog']??null)==='anytour','catalog_identity_changed');
    $profiles=array_column($j['items']??[],null,'id');
    $links=[];
    foreach ($j['links']??[] as $l) $links[(int)$l['legacyHotelId']][(int)$l['anytourHotelId']]=true;
    $out=[];
    foreach ($idMap as $tvid=>$id) {
        if (array_keys($links[$tvid]??[])!==[$id] || !isset($profiles[$id])) continue;
        $profile=$profiles[$id];
        $name=displayText($profile['name']??null,46);
        $country=$profile['countryName']??$profile['country']??null;
        $country=is_array($country)?($country['name']??null):$country;
        $destination=displayText($country,25);
        if ($destination==='') $destination=displayText($profile['regionName']??null,25);
        if ($name==='' || $destination==='' || preg_match('/доминикан|dominican|punta cana/iu',(string)$country)) continue;
        $out[$tvid]=['name'=>$name,'destination'=>$destination];
    }
    return $out;
}

function priorAdsImages(array $picks): array
{
    $wanted=array_fill_keys(array_column($picks,'tvid'),true);
    $paths=glob(OPS.'/commercial-hotel-*/publication-summary.json')?:[];
    array_push($paths,...(glob(OPS.'/content100-*/publication-summary.json')?:[]));
    need(count($paths)<=1800,'photo_archive_scope_unbounded');
    $out=[];
    foreach ($paths as $path) {
        if (!is_file($path) || is_link($path) || realpath($path)!==$path || filesize($path)>4000000) continue;
        $j=json_decode((string)file_get_contents($path),true);
        foreach (($j['posts']??[]) as $p) {
            $id=(int)($p['hotel_id']??0);
            if (!isset($wanted[$id]) || ($p['state']??'')!=='sent' || ($p['body_photo_button_verified']??false)!==true) continue;
            $url=$p['photo_url']??null; $sha=$p['photo_sha256']??null;
            if (!is_string($url) || !preg_match('~\Ahttps://raw\.githubusercontent\.com/pyatkoff/max-search-bot/[a-f0-9]{40}/\.github/traffic-publish/[A-Za-z0-9/_\.-]+\.png\z~D',$url)
                || !is_string($sha) || !preg_match('/\A[a-f0-9]{64}\z/D',$sha)) continue;
            $mid=(string)($p['message_id']??'');
            $channel=(string)($p['channel_id']??'');
            $out[$id][$channel][$mid][$sha]=$url;
        }
    }
    return $out;
}

function photoId(array $s,string $key): string
{
    $images=array_values(array_filter($s['attachments']??[],static fn($r)=>is_array($r)&&($r['type']??'')==='image'));
    need(count($images)===1 && is_scalar($images[0][$key]??null),'one_photo_not_confirmed');
    return (string)$images[0][$key];
}

function nativePosts(PDO $pdo, ChannelPostRegistryService $registry, array $rows): array
{
    $query=$pdo->prepare('SELECT id FROM post_publications WHERE post_channel_id=? AND external_message_id=?');
    $result=[];
    foreach ($rows as $item) {
        $tvid=$item['tvid'];
        foreach (['telegram'=>[10,'-1002262666616'],'max'=>[9,'-80492244209683']] as $platform=>[$cid,$channel]) {
            $source=$item[$platform]; $mid=$source['mid']; $url=$source['url'];
            $isTg=$platform==='telegram';
            if ($isTg) {
                need(preg_match('/\A[1-9][0-9]*\z/D',$mid)===1 && $url==='https://t.me/any_toour/'.$mid,'telegram_destination_invalid');
            } else {
                need(preg_match('/\Amid\.[A-Za-z0-9_-]+\z/D',$mid)===1
                    && preg_match('~\Ahttps://max\.ru/(?:channel_anytour|c/-80492244209683)/[A-Za-z0-9_-]{1,100}\z~D',$url)===1,'max_destination_invalid');
            }
            $query->execute([$cid,$mid]); $ids=$query->fetchAll(PDO::FETCH_COLUMN); $query->closeCursor();
            need(count($ids)===1,'registry_publication_not_unique');
            $p=$registry->publication((int)$ids[0]);
            need(is_array($p) && $p['state']==='sent' && $p['platform']===$platform && $p['channel_id']===$channel
                && empty($p['claim_token']) && ($p['snapshot']['post_url']??null)===$url,'registry_publication_current_state_changed');
            $meta=$p['snapshot']['metadata']??[];
            foreach (['hotel_catalog_id','tourvisor_hotel_id','tourvisor_id'] as $key) {
                need(!isset($meta[$key]) || (int)$meta[$key]===$tvid,'registry_hotel_conflict');
            }
            if (preg_match('/\Acommercial-(?:main-)?hotel-([1-9][0-9]*)-v[1-9][0-9]*\z/',(string)($meta['logical_id']??''),$m)) {
                need((int)$m[1]===$tvid,'commercial_binding_conflict');
            }
            $button=ChannelPostButtonTransport::buttonUrl($p);
            $resolved=$registry->resolveToken('anytour',$platform,$p['bot_key'],$p['start_payload']);
            need($button!=='' && ($resolved['publication_id']??0)===$p['publication_id'] && ($resolved['version_id']??0)===$p['version_id'],'hotel_bot_context_changed');
            need(parse_url($button,PHP_URL_HOST)===($isTg?'t.me':'max.ru')
                && (!$isTg || strtolower((string)parse_url($button,PHP_URL_PATH))==='/anyru_bot'),'unexpected_hotel_bot');
            if ($isTg) {
                $html=getPublic('https://t.me/s/any_toour?before='.((int)$mid+1),1000000);
                $doc=new DOMDocument();
                need(@$doc->loadHTML('<?xml encoding="UTF-8">'.$html,LIBXML_NONET),'telegram_public_html_invalid');
                $xp=new DOMXPath($doc);
                $node=$xp->query('//*[@data-post="any_toour/'.$mid.'"]');
                need($node->length===1,'telegram_public_mid_unconfirmed');
                $images=$xp->query('.//*[contains(concat(" ",normalize-space(@class)," ")," tgme_widget_message_photo_wrap ")]',$node->item(0));
                $buttons=$xp->query('.//a[contains(concat(" ",normalize-space(@class)," ")," tgme_widget_message_inline_button ")]',$node->item(0));
                need($images->length===1 && $buttons->length===1 && $buttons->item(0)->getAttribute('href')===$button,'telegram_photo_or_button_changed');
                photoId($p['snapshot'],'file_unique_id');
            } else {
                $resp=ChannelPostApiTransport::buttonRequest('max','GET','/messages/'.$mid,[],null);
                $d=$resp['data']??[];
                need(!($resp['transport_error']??true) && ($resp['http']??null)===200 && ($d['body']['mid']??null)===$mid
                    && (string)($d['recipient']['chat_id']??'')===$channel,'max_public_mid_unconfirmed');
                $s=ChannelPostIncomingAdapter::maxSnapshot($d);
                need(is_array($s) && ChannelPostIncomingAdapter::containsOnlyButton($s,$button,(string)$p['channel']['button_text'])
                    && photoId($s,'photo_id')===photoId($p['snapshot'],'photo_id'),'max_photo_or_button_changed');
            }
            $result[$tvid][$platform]=['mid'=>$mid,'url'=>$url,'context_verified'=>true,'photo_verified'=>true];
        }
    }
    return $result;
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

function pilotMain(string $encoded,string $execution,?array $checkedPlan=null): void
{
    $phase='window';
    $pdo=null; $timer=null; $editor=null;
    $stages=[]; $backups=[]; $renamed=[];
    $mayHaveWritten=false;
    try {
        appCheck(); window();
        need(in_array($execution,['inspect','apply'],true),'wrong_execution_mode');
        $raw=base64_decode($encoded,true);
        need(is_string($raw)&&hash('sha256',$raw)==='a8e2062f3e948ccc2288b4c973da438ad867796a0afbe3fd13fef984f5a67ac4','pilot_manifest_changed');
        $input=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
        $operation=$input['operation']??'';
        $rows=$input['rows']??[];
        $ids=array_column($rows,'tvid');
        need($operation===LEGACY_PILOT&&$ids===LEGACY_TVIDS&&count($ids)>0&&count($ids)<=50,'operation_scope_changed');
        $count=count($ids);
        require_once APP.'/services/PromotedHotelPriceWriter.php';
        $publicHashes=[];
        foreach (FEEDS as $feed) {
            $publicHashes[$feed]=hash('sha256',getPublic('https://app.anytoour.ru/feed/hotel-posts-'.$feed.'.xml'));
        }

        $phase='mutex';
        $timer=acquire('/var/www/anytoour/data/hotel-price-monitor/timer.lock',LOCK_SH);
        $editor=acquire(OPS.'/monitor-price-after-collection-v1.jsonl',LOCK_EX);
        checkPrice();
        need(realpath(OPS)===OPS && !file_exists(OPS.'/'.$operation) && !is_link(OPS.'/'.$operation),'publication_attempt_exists_reconcile_first');

        $phase='read_preimages'; $before=[]; $index=[]; $dest=[];
        foreach (FEEDS as $feed) {
            $dest[$feed]=APP.'/feed/hotel-posts-'.$feed.'.xml';
            need(realpath($dest[$feed])===$dest[$feed] && is_file($dest[$feed]) && !is_link($dest[$feed]),'feed_file_identity_changed');
            $before[$feed]=bytes($dest[$feed]);
            need(hash_equals($publicHashes[$feed],hash('sha256',$before[$feed])),'public_preimage_changed');
            $index[$feed]=offerIndex($before[$feed]);
            foreach ($ids as $id) need(!isset($index[$feed]['tg_'.$id])&&!isset($index[$feed]['max_'.$id]),'offer_already_present');
        }
        $oldTelegram=count($index['telegram']); $oldMax=count($index['max']);
        need($oldTelegram>=1524&&$oldMax>=1265,'prior_feed_coverage_lower');
        validateUnion($index,$oldTelegram,$oldMax);

        $phase='canonical_and_media';
        ob_start();
        require APP.'/config.php';
        require_once APP.'/services/ChannelPostRuntime.php';
        require_once APP.'/services/ChannelPostButtonTransport.php';
        require_once APP.'/services/PromotedHotelPriceWriter.php';
        require_once APP.'/integrations/ChannelPostApiTransport.php';
        require_once APP.'/integrations/ChannelPostIncomingAdapter.php';
        ob_end_clean();
        $labels=[];
        foreach (array_chunk($rows,10) as $page) $labels+=canonical($page);
        $photoArchive=priorAdsImages($rows);

        $phase='native_posts';
        $pdo=ConversationDb::connection();
        $pdo->exec('SET SESSION TRANSACTION READ ONLY');
        $pdo->beginTransaction();
        $registry=new ChannelPostRegistryService($pdo);
        $verified=[];
        $held=[];
        $errorCode=static function(RuntimeException $e):string {
            $reason=$e->getMessage();
            return preg_match('/\A[a-z][a-z0-9_]{1,80}\z/D',$reason) ? $reason : 'source_readback_unconfirmed';
        };
        try {
            foreach ($rows as $item) {
                $id=$item['tvid'];
                if (!isset($labels[$id])) {
                    $held[$id]='catalog_identity_unconfirmed';
                    continue;
                }
                try {
                    $verified[$id]=nativePosts($pdo,$registry,[$item])[$id];
                } catch (RuntimeException $error) {
                    if ($error instanceof PDOException) throw $error;
                    $held[$id]=$errorCode($error);
                }
            }
        } finally { $pdo->rollBack(); }
        $offers=['telegram'=>'','max'=>'','all'=>''];
        $receiptRows=[];
        foreach ($rows as $item) {
            $id=$item['tvid'];
            if (isset($held[$id])) continue;
            try {
                $left=$photoArchive[$id]['-1002262666616'][$item['telegram']['mid']]??[];
                $right=$photoArchive[$id]['-80492244209683'][$item['max']['mid']]??[];
                $paired=array_intersect_key($left,$right);
                need(count($paired)===1,'paired_original_picture_unconfirmed');
                $h=array_key_first($paired); $url=$paired[$h];
                $image=getPublic($url,1800000);
                need(hash_equals($h,hash('sha256',$image)) && str_starts_with($image,"\x89PNG\r\n\x1a\n"),'original_picture_readback_failed');
                foreach (['telegram','max'] as $side) $offers[$side].=offerXml($side,$id,$verified[$id][$side],$labels[$id],$url);
                $receiptRows[]=['tvid'=>$id,'anytour_id'=>$item['anytour_id'],'name'=>$labels[$id]['name'],
                    'telegram'=>$verified[$id]['telegram'],'max'=>$verified[$id]['max'],'picture_sha256'=>$h];
            } catch (RuntimeException $error) {
                $held[$id]=$errorCode($error);
            }
        }
        $ids=array_column($receiptRows,'tvid');
        $count=count($ids);
        if ($count===0 && $execution==='inspect') {
            echo json_encode(['mode'=>$execution,'operation'=>$operation,'state'=>'hold','held'=>$held,
                'rows'=>[],'posts_sent'=>0,'supplier_searches'=>0,'xml_files_written'=>0],JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
            return;
        }
        need($count>0,'no_eligible_legacy_pairs');
        $offers['all']=$offers['telegram'].$offers['max'];

        $phase='stage';
        $after=[]; $indexAfter=[];
        $date=LEGACY_XML_DATE;
        foreach (FEEDS as $feed) {
            need(substr_count($before[$feed],'</offers>')===1,'offers_end_changed');
            $after[$feed]=str_replace('</offers>',$offers[$feed].'</offers>',$before[$feed]);
            $after[$feed]=preg_replace('/<yml_catalog date="[^"<>]+">/','<yml_catalog date="'.$date.'">',$after[$feed],1,$changed);
            need(is_string($after[$feed]) && $changed===1,'feed_date_changed');
            $indexAfter[$feed]=offerIndex($after[$feed]);
            foreach ($index[$feed] as $key=>$url) need(($indexAfter[$feed][$key]??null)===$url,'old_offer_changed');
        }
        validateUnion($indexAfter,$oldTelegram+$count,$oldMax+$count);
        window(); appCheck(); checkPrice();
        foreach (FEEDS as $feed) need(bytes($dest[$feed])===$before[$feed],'preimage_changed_under_lock');

        $hashes=array_map(static fn(string $s):string=>hash('sha256',$s),$after);
        $plan=['preimage_sha256'=>$publicHashes,'files_sha256'=>$hashes,'ids'=>$ids,'held'=>$held];
        if ($execution==='inspect') {
            echo json_encode($plan+['mode'=>$execution,'operation'=>$operation,'state'=>'ready','rows'=>$receiptRows,
                'old_telegram'=>$oldTelegram,'old_max'=>$oldMax,'posts_sent'=>0,'supplier_searches'=>0,'xml_files_written'=>0],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
            return;
        }
        need($plan===$checkedPlan,'checked_pilot_plan_changed');

        $dir=OPS.'/'.$operation;
        need(time()+180<UNTIL,'window_too_short_for_commit');
        need(realpath(OPS)===OPS && !file_exists($dir) && !is_link($dir) && mkdir($dir,0700),'publication_attempt_exists_reconcile_first');
        $dirStat=stat($dir); $feedStat=stat(APP.'/feed');
        need($dirStat['dev']===$feedStat['dev'],'staging_not_same_filesystem');
        foreach (FEEDS as $feed) {
            $stages[$feed]=$dir.'/next-'.$feed.'.xml';
            $backups[$feed]=$dir.'/before-'.$feed.'.xml';
            appendText($stages[$feed],$after[$feed]);
            appendText($backups[$feed],$before[$feed]);
            $mode=fileperms($dest[$feed])&0777;
            need(chmod($stages[$feed],$mode) && chmod($backups[$feed],$mode),'feed_staging_mode_failed');
            need(hash_file('sha256',$stages[$feed])===hash('sha256',$after[$feed]),'feed_stage_hash_changed');
        }
        $hashes=array_map(static fn(string $s):string=>hash('sha256',$s),$after);
        appendText($dir.'/intent.json',json_encode(['operation'=>$operation,'preimage'=>$publicHashes,'next'=>$hashes,'ids'=>$ids],JSON_THROW_ON_ERROR)."\n");
        window();
        $phase='commit';
        foreach (FEEDS as $feed) {
            need(bytes($dest[$feed])===$before[$feed],'preimage_changed_before_rename');
            need(rename($stages[$feed],$dest[$feed]),'feed_rename_failed');
            $renamed[]=$feed;
            $mayHaveWritten=true;
        }
        foreach (FEEDS as $feed) need(hash_file('sha256',$dest[$feed])===$hashes[$feed],'feed_disk_readback_failed');
        $receipt=['ok'=>true,'state'=>'three_xml_written','operation'=>$operation,'app'=>APP_HEAD,'price'=>PRICE,'finished_at'=>gmdate(DATE_ATOM),
            'files_sha256'=>$hashes,'old_unique'=>$oldTelegram,'unique'=>$oldTelegram+$count,'all_offers'=>$oldTelegram+$oldMax+2*$count,
            'rows'=>$receiptRows,'held'=>$held,'posts_sent'=>0,'supplier_searches'=>0,'xml_files_written'=>3];
        $line=json_encode($receipt,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
        $phase='terminal_receipt';
        appendText($dir.'/receipt.json',$line);
        echo $line;
    } catch (Throwable $e) {
        $rollback=true;
        foreach (array_reverse($renamed) as $feed) {
            if (is_file($backups[$feed]??'') && hash_file('sha256',$dest[$feed])===hash('sha256',$after[$feed])) {
                $rolled=rename($backups[$feed],$dest[$feed]);
                $rollback=$rollback && $rolled && hash_file('sha256',$dest[$feed])===hash('sha256',$before[$feed]);
            } else $rollback=false;
        }
        $msg=$e instanceof RuntimeException && !($e instanceof PDOException) && preg_match('/\A[a-z][a-z0-9_]{0,80}\z/D',$e->getMessage()) ? $e->getMessage():'unexpected_error';
        fwrite(STDERR,"pilot_stopped:$phase:$msg:".($mayHaveWritten?($rollback?'rolled_back_check_public':'write_outcome_requires_reconciliation'):'no_xml_write')."\n");
        exit(1);
    } finally {
        if ($pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
        if (is_resource($editor)) fclose($editor);
        if (is_resource($timer)) fclose($timer);
    }
}
