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

function writeNew(string $path,string $body): void
{
    $file=fopen($path,'xb');
    requireSafe(is_resource($file),'journal_or_stage_unavailable');
    try {
        requireSafe(fwrite($file,$body)===strlen($body) && fflush($file) && fsync($file),'short_stage_write');
    } finally {fclose($file);}
}

function applyFeedPair(string $raw, string $expectedManifest): void
{
    $timer=$editor=null; $journal=null; $renamed=[]; $dest=[];
    try {
        requireSafe(PHP_SAPI==='cli' && getcwd()===APP && realpath(APP)===APP,'wrong_app_directory');
        requireSafe(hash_equals($expectedManifest,hash('sha256',$raw)),'wrong_manifest_digest');
        $plan=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
        requireSafe(count($plan['rows']??[])===180 && ($plan['operation']??null)==='tg-step21-feed-repoint-180-20261210','wrong_manifest_scope');
        $head=static fn():string=>trim((string)shell_exec('GIT_OPTIONAL_LOCKS=0 git -c core.fsmonitor=false rev-parse HEAD'));
        requireSafe($head()===$plan['app'],'app_changed');
        requireSafe(trim((string)shell_exec('GIT_OPTIONAL_LOCKS=0 git -c core.fsmonitor=false status --porcelain --untracked-files=no'))==='','dirty_app');
        $timer=lockExact('/var/www/anytoour/data/hotel-price-monitor/timer.lock',LOCK_SH);
        $editor=lockExact(DIR.'/monitor-price-after-collection-v1.jsonl',LOCK_EX);
        require APP.'/config.php';
        require_once APP.'/services/ConversationDb.php';
        $db=ConversationDb::connection();
        requireSafe($db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql' && !$db->inTransaction(),'wrong_registry');
        foreach (['telegram','all','max'] as $name) {
            $before[$name]=readXml($name);
            requireSafe(hash('sha256',$before[$name])===$plan['pre'][$name],'feed_preimage_changed');
            $feed[$name]=index($before[$name]);
        }
        $urls=static fn(array $v):array=>array_map(static fn(array $r):string=>$r['url'],$v);
        requireSafe(count($feed['telegram'])===1589 && count($feed['all'])===2919
            && ($urls($feed['telegram'])+$urls($feed['max']))==$urls($feed['all']),'live_feed_destination_parity_changed');

        $db->exec('START TRANSACTION READ ONLY');
        try {
            $check=$db->prepare("SELECT pp.external_message_id, v.snapshot_json, v.state FROM post_publications pp
              JOIN post_versions v ON v.id=pp.current_version_id AND v.publication_id=pp.id
              JOIN post_channels c ON c.id=pp.post_channel_id
              JOIN projects p ON p.id=c.project_id
              WHERE pp.id=? AND pp.current_version_id=? AND c.id=6 AND c.platform='telegram'
              AND c.channel_id='-1001845835645' AND c.bot_key='anyru_bot' AND p.project_key='anytour'");
            $ids=[]; $destinations=[];
            foreach ($plan['rows'] as $r) {
                foreach (['tvid','catalog_id','mid','publication_id','version_id'] as $k)
                    requireSafe(is_int($r[$k]??null) && $r[$k]>0,'invalid_target');
                $key='tg_'.$r['tvid']; $url='https://t.me/anytour/'.$r['mid'];
                requireSafe(!isset($ids[$key]) && !isset($destinations[$url])
                    && isset($feed['telegram'][$key],$feed['all'][$key])
                    && is_string($r['old_url']) && preg_match('~\Ahttps://t\.me/[A-Za-z0-9_]+/[1-9][0-9]*\z~D',$r['old_url'])===1
                    && $r['old_url']!==$url && $feed['telegram'][$key]===['url'=>$r['old_url'],'catalog'=>[]]
                    && $feed['all'][$key]===['url'=>$r['old_url'],'catalog'=>[]],'target_preimage_changed');
                $destinations[$url]=true;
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
                $ids[$key]=['catalog'=>(string)$r['catalog_id'],'url'=>$url,'old_url'=>$r['old_url']];
            }
            foreach (['telegram','all'] as $name) {
                $done=[];
                $next[$name]=preg_replace_callback('~<offer id="(tg_[1-9][0-9]*)">[\s\S]*?      </offer>~',
                    static function(array $m)use($ids,&$done):string {
                        $key=$m[1];
                        if (!isset($ids[$key])) return $m[0];
                        requireSafe(!isset($done[$key]),'duplicate_target_block');
                        $done[$key]=true;
                        $row=$ids[$key];
                        $old='<url>'.$row['old_url'].'</url>';
                        requireSafe(substr_count($m[0],$old)===1,'unexpected_url_serialization');
                        return str_replace($old,'<url>'.$row['url'].'</url>',substr($m[0],0,-strlen('      </offer>')))
                            .'        <param name="Catalog ID">'.$row['catalog']."</param>\n      </offer>";
                    },$before[$name]);
                requireSafe(count($done)===180 && is_string($next[$name])
                    && hash('sha256',$next[$name])===$plan['post'][$name],'unexpected_feed_postimage');
                $newIndex[$name]=index($next[$name]);
                requireSafe(array_keys($newIndex[$name])===array_keys($feed[$name]),'offer_set_changed');
                foreach ($ids as $key=>$row) requireSafe(
                    $newIndex[$name][$key]===['url'=>$row['url'],'catalog'=>[$row['catalog']]],'target_render_invalid');
            }
            requireSafe(($urls($newIndex['telegram'])+$urls($feed['max']))==$urls($newIndex['all']),'url_parity_failed');
            $journal=DIR.'/'.$plan['operation'];
            requireSafe(realpath(DIR)===DIR && !file_exists($journal) && !is_link($journal)
                && mkdir($journal,0700),'operation_already_exists_or_cannot_create');
            requireSafe(stat($journal)['dev']===stat(APP.'/feed')['dev'],'staging_not_same_filesystem');
            foreach (['telegram','all'] as $name) {
                $dest[$name]=APP.'/feed/hotel-posts-'.$name.'.xml';
                foreach (['before'=>$before[$name],'next'=>$next[$name]] as $kind=>$body) {
                    $path=$journal.'/'.$kind.'-'.$name.'.xml';
                    writeNew($path,$body);
                    requireSafe(fileowner($path)===fileowner($dest[$name]) && filegroup($path)===filegroup($dest[$name])
                        && chmod($path,fileperms($dest[$name])&0777) && hash_file('sha256',$path)===hash('sha256',$body),
                        'staging_integrity_failed');
                }
            }
            writeNew($journal.'/intent.json',json_encode([
                'operation'=>$plan['operation'],'before'=>$plan['pre'],'after'=>$plan['post'],'targets'=>array_keys($ids),
            ],JSON_THROW_ON_ERROR)."\n");
            requireSafe($head()===$plan['app'],'app_changed_before_write');
            foreach ($before as $name=>$rawFeed) requireSafe(readXml($name)===$rawFeed,'feed_changed_before_write');
            foreach (['telegram','all'] as $name) {
                requireSafe(rename($journal.'/next-'.$name.'.xml',$dest[$name]),'feed_rename_failed');
                $renamed[]=$name;
            }
            foreach ($plan['post'] as $name=>$sha) requireSafe(hash('sha256',readXml($name))===$sha,'disk_readback_failed');
            $receipt=['status'=>'committed','before'=>['telegram'=>count($feed['telegram']),'all'=>count($feed['all'])],
                'after'=>['telegram'=>count($newIndex['telegram']),'all'=>count($newIndex['all'])],'updated_rows'=>count($ids),
                'files_written'=>['hotel-posts-telegram.xml','hotel-posts-all.xml'],'hashes'=>$plan['post'],
                'provider_writes'=>0,'route_writes'=>0,'price_writes'=>0];
            $terminal=json_encode($receipt,JSON_THROW_ON_ERROR)."\n";
            writeNew($journal.'/receipt.json',$terminal);
        } finally {$db->exec('ROLLBACK');}
        echo $terminal;
    } catch (Throwable $e) {
        $restored=true;
        if ($journal!==null && !is_file($journal.'/receipt.json')) {
            foreach (array_reverse($renamed) as $name) {
                $same=hash_file('sha256',$dest[$name])===$plan['post'][$name];
                $ok=$same && rename($journal.'/before-'.$name.'.xml',$dest[$name])
                    && hash_file('sha256',$dest[$name])===$plan['pre'][$name];
                $restored=$ok && $restored;
            }
        } elseif ($renamed!==[]) {
            $restored=false;
        }
        echo json_encode(['status'=>$renamed===[]?'held_before_rename':($restored?'restored_verify':'reconcile_required'),
            'reason'=>$e instanceof RuntimeException && preg_match('/\A[a-z_]{1,120}\z/D',$e->getMessage())
                ? $e->getMessage():'unexpected_runtime_error'],JSON_THROW_ON_ERROR)."\n";
        exit(2);
    } finally {
        if (is_resource($editor)) fclose($editor);
        if (is_resource($timer)) fclose($timer);
    }
}
