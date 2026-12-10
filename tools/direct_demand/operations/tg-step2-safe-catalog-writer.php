<?php
declare(strict_types=1);

const APP = '/var/www/anytoour/data/www/app.anytoour.ru';
const DIR = '/var/www/anytoour/data/channel-post-operations';

function requireSafe(bool $ok, string $reason): void
{
    if (!$ok) throw new RuntimeException($reason);
}

function lockExact(string $path, int $mode)
{
    requireSafe(realpath($path)===$path && is_file($path) && !is_link($path),'missing_expected_lock');
    $f=fopen($path,'rb');
    requireSafe(is_resource($f),'cannot_open_expected_lock');
    $deadline=hrtime(true)+45_000_000_000;
    while (!flock($f,$mode | LOCK_NB)) {
        requireSafe(hrtime(true)<$deadline,'price_or_content_mutex_busy');
        usleep(250000);
    }
    $disk=stat($path); $open=fstat($f);
    requireSafe($disk['dev']===$open['dev'] && $disk['ino']===$open['ino'],'changed_lock_file');
    return $f;
}

function readXml(string $name): string
{
    $path=APP.'/feed/hotel-posts-'.$name.'.xml';
    requireSafe(realpath($path)===$path && !is_link($path),'feed_file_identity_changed');
    $content=file_get_contents($path,false,null,0,4000001);
    requireSafe(is_string($content) && $content!=='' && strlen($content)<=4000000,'feed_unavailable');
    return $content;
}

function index(string $xml): array
{
    requireSafe(!preg_match('/<!\s*(?:DOCTYPE|ENTITY)\b/i',$xml),'unsafe_xml');
    $doc=new DOMDocument();
    requireSafe(@$doc->loadXML($xml,LIBXML_NONET) && $doc->documentElement?->tagName==='yml_catalog','invalid_xml');
    $index=[];
    foreach ($doc->getElementsByTagName('offer') as $e) {
        $key=$e->getAttribute('id');
        requireSafe(!isset($index[$key]) && preg_match('/\A(?:tg|max)_[1-9][0-9]*\z/D',$key)===1,'duplicate_or_invalid_offer_id');
        $url=$e->getElementsByTagName('url');
        requireSafe($url->length===1 && trim($url->item(0)->textContent)!=='','bad_destination');
        $catalog=[];
        foreach ($e->childNodes as $field) if ($field instanceof DOMElement) {
            requireSafe(trim($field->textContent)!=='','empty_offer_field');
            if ($field->tagName==='param' && $field->getAttribute('name')==='Catalog ID') $catalog[]=$field->textContent;
        }
        $index[$key]=['url'=>$url->item(0)->textContent,'catalog'=>$catalog];
    }
    return $index;
}

function applyCatalogMetadata(string $raw, string $expectedManifest): void
{
    $timer=$editor=null; $temp=null; $renamed=false;
    try {
        requireSafe(PHP_SAPI==='cli' && getcwd()===APP && realpath(APP)===APP,'wrong_app_directory');
        requireSafe(hash_equals($expectedManifest,hash('sha256',$raw)),'wrong_manifest_digest');
        $plan=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
        requireSafe(count($plan['rows']??[])===297 && ($plan['offer_count']??null)===1589,'wrong_manifest_scope');
        $head=static fn():string=>trim((string)shell_exec('GIT_OPTIONAL_LOCKS=0 git -c core.fsmonitor=false rev-parse HEAD'));
        requireSafe($head()===$plan['app'],'app_changed');
        requireSafe(trim((string)shell_exec('GIT_OPTIONAL_LOCKS=0 git -c core.fsmonitor=false status --porcelain --untracked-files=no'))==='','dirty_app');
        $timer=lockExact('/var/www/anytoour/data/hotel-price-monitor/timer.lock',LOCK_SH);
        $editor=lockExact(DIR.'/monitor-price-after-collection-v1.jsonl',LOCK_EX);
        require APP.'/config.php';
        require_once APP.'/services/ConversationDb.php';
        $db=ConversationDb::connection();
        requireSafe($db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql' && !$db->inTransaction(),'wrong_registry');
        $before=readXml('telegram');
        requireSafe(hash('sha256',$before)===$plan['pre_sha'],'telegram_preimage_changed');
        $other=['max'=>readXml('max'),'all'=>readXml('all')];
        $tg=index($before);$max=index($other['max']);$all=index($other['all']);
        $urls=static fn(array $v):array=>array_map(static fn(array $r):string=>$r['url'],$v);
        requireSafe(count($tg)===$plan['offer_count'] && ($urls($tg)+$urls($max))==$urls($all),'live_feed_destination_parity_changed');

        $db->exec('START TRANSACTION READ ONLY');
        try {
            $check=$db->prepare("SELECT pp.external_message_id, v.snapshot_json, v.state FROM post_publications pp
              JOIN post_versions v ON v.id=pp.current_version_id AND v.publication_id=pp.id
              JOIN post_channels c ON c.id=pp.post_channel_id
              JOIN projects p ON p.id=c.project_id
              WHERE pp.id=? AND pp.current_version_id=? AND c.id=6 AND c.platform='telegram'
              AND c.channel_id='-1001845835645' AND c.bot_key='anyru_bot' AND p.project_key='anytour'");
            $ids=[];
            foreach ($plan['rows'] as $r) {
                foreach (['tvid','catalog_id','mid','publication_id','version_id'] as $k)
                    requireSafe(is_int($r[$k]??null) && $r[$k]>0,'invalid_target');
                $key='tg_'.$r['tvid']; $url='https://t.me/anytour/'.$r['mid'];
                requireSafe(!isset($ids[$key]) && isset($tg[$key],$all[$key])
                    && $tg[$key]['url']===$url && $all[$key]['url']===$url && $tg[$key]['catalog']===[],'target_preimage_changed');
                $check->execute([$r['publication_id'],$r['version_id']]);
                $records=$check->fetchAll(PDO::FETCH_ASSOC);
                $check->closeCursor();
                requireSafe(count($records)===1 && (string)$records[0]['external_message_id']===(string)$r['mid']
                    && $records[0]['state']==='sent','registry_version_changed');
                $snapshot=json_decode($records[0]['snapshot_json'],true,64,JSON_THROW_ON_ERROR);
                $native=$snapshot['raw_body']??[];
                $nativeHotels=[];
                foreach (['hotel_catalog_id','tourvisor_hotel_id','tourvisor_id'] as $field) {
                    $v=$snapshot['metadata'][$field]??null;
                    if ((is_int($v)||is_string($v)) && preg_match('/\A[1-9][0-9]*\z/D',(string)$v)) $nativeHotels[(int)$v]=true;
                }
                requireSafe(array_keys($nativeHotels)===[$r['tvid']]
                    && (string)($native['chat']['id']??'')==='-1001845835645'
                    && (string)($native['message_id']??'')===(string)$r['mid'],'registry_identity_changed');
                $ids[$key]=(string)$r['catalog_id'];
            }
            $changed=[];
            $out=preg_replace_callback('~<offer id="(tg_[1-9][0-9]*)">[\s\S]*?      </offer>~',
                static function(array $m)use($ids,&$changed):string {
                    if (!isset($ids[$m[1]])) return $m[0];
                    requireSafe(!isset($changed[$m[1]]),'duplicate_target_block');
                    $changed[$m[1]]=true;
                    return substr($m[0],0,-strlen('      </offer>')).'        <param name="Catalog ID">'
                        .$ids[$m[1]]."</param>\n      </offer>";
                },$before);
            requireSafe(is_string($out) && count($changed)===297 && hash('sha256',$out)===$plan['post_sha'],'candidate_sha_changed');
            $after=index($out);
            requireSafe($urls($after)===$urls($tg),'telegram_destinations_changed');
            foreach ($ids as $key=>$id) requireSafe($after[$key]['catalog']===[$id],'catalog_readback_failed');
            $target=APP.'/feed/hotel-posts-telegram.xml';
            $temp=tempnam(dirname($target),'.tg-step2-');
            requireSafe(is_string($temp) && dirname($temp)===dirname($target) && fileowner($temp)===fileowner($target)
                && filegroup($temp)===filegroup($target),'staging_metadata_changed');
            $f=fopen($temp,'wb'); requireSafe(is_resource($f),'cannot_open_tempfile');
            try {
                requireSafe(fwrite($f,$out)===strlen($out) && fflush($f) && fsync($f),'tempfile_write_failed');
            } finally {fclose($f);}
            requireSafe(chmod($temp,fileperms($target)&0777) && hash_file('sha256',$temp)===$plan['post_sha'],
                'staging_hash_changed');
            requireSafe($head()===$plan['app'] && readXml('telegram')===$before && readXml('max')===$other['max']
                && readXml('all')===$other['all'],'live_state_changed_before_publish');
            requireSafe(rename($temp,$target),'atomic_rename_failed');
            $temp=null; $renamed=true;
            requireSafe(readXml('telegram')===$out && readXml('max')===$other['max'] && readXml('all')===$other['all'],
                'readback_after_publish_needs_reconciliation');
        } finally {$db->exec('ROLLBACK');}
        echo json_encode(['status'=>'committed','before'=>count($tg),'after'=>count($after),'catalog_rows'=>count($ids),
            'files_written'=>['hotel-posts-telegram.xml'],'post_sha256'=>$plan['post_sha'],'provider_writes'=>0,'route_writes'=>0,
            'max_sha256'=>hash('sha256',$other['max']),'all_sha256'=>hash('sha256',$other['all'])],JSON_THROW_ON_ERROR)."\n";
    } catch (Throwable $e) {
        echo json_encode(['status'=>$renamed?'reconcile_after_rename':'held_before_rename',
            'reason'=>$e instanceof RuntimeException && preg_match('/\A[a-z_]{1,120}\z/D',$e->getMessage()) ? $e->getMessage():'unexpected_runtime_error'],JSON_THROW_ON_ERROR)."\n";
        exit(2);
    } finally {
        if (is_string($temp) && is_file($temp)) unlink($temp);
        if (is_resource($editor)) fclose($editor);
        if (is_resource($timer)) fclose($timer);
    }
}
