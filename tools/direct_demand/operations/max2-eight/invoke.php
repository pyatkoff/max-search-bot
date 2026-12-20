<?php
declare(strict_types=1);

const APP = '/var/www/anytoour/data/www/app.anytoour.ru';
const OPS = '/var/www/anytoour/data/channel-post-operations';

const FEEDS=['telegram','max','all'];
const MAX2_WRITE=['max','all'];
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
    $output=[];$status=1;
    exec('GIT_OPTIONAL_LOCKS=0 git -c core.fsmonitor=false rev-parse HEAD',$output,$status);
    need($status===0 && count($output)===1,'app_check_failed');
    $head=$output[0];
    $dirty=[];
    exec('GIT_OPTIONAL_LOCKS=0 git -c core.fsmonitor=false status --porcelain --untracked-files=no',$dirty,$status);
    need($status===0,'app_check_failed');
    need($head===APP_HEAD && $dirty===[],'app_checkout_changed');
}

function window(): void
{
    need(time()>=FROM && time()<UNTIL,'outside_price_window');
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

function max2Hashes(array $xml):array
{
    return array_map(static fn(string $s):string=>hash('sha256',$s),$xml);
}

function max2Files():array
{
    $files=[];
    foreach (FEEDS as $feed) {
        $path=APP.'/feed/hotel-posts-'.$feed.'.xml';
        need(realpath($path)===$path && is_file($path) && !is_link($path) && stat($path)['nlink']===1,'feed_file_identity_changed');
        $files[$feed]=$path;
    }
    return $files;
}

function max2CheckPublic(array $hashes):void
{
    foreach (FEEDS as $feed) {
        $url='https://app.anytoour.ru/feed/hotel-posts-'.$feed.'.xml';
        need(hash('sha256',getPublic($url))===$hashes[$feed],'public_bytes_changed');
    }
}

/**
 * monitor-price-delivery.php retains full XML hashes until the public readback
 * succeeds. An idle flock alone cannot prove that the previous write closed.
 * Read only the final complete state from the existing locked stream. No state
 * or identifiers from that journal are included in the XML operation report.
 */
function max2PriceIdle($stream):void
{
    $path=OPS.'/monitor-price-after-collection-v1.jsonl';
    clearstatcache(true,$path);
    $named=lstat($path);$opened=fstat($stream);
    need(is_array($named) && is_array($opened) && !is_link($path) && $named['ino']===$opened['ino'] &&
         $named['dev']===$opened['dev'] && $named['size']===$opened['size'] && $opened['size']>0,'price_journal_changed');
    $size=$opened['size'];
    for ($limit=65536;;$limit*=2) {
        $at=max(0,$size-$limit);
        need(fseek($stream,$at)===0,'price_journal_unreadable');
        $tail=stream_get_contents($stream,$size-$at);
        need(is_string($tail) && strlen($tail)===$size-$at && str_ends_with($tail,"\n"),'price_journal_incomplete');
        $tail=substr($tail,0,-1);
        $pos=strrpos($tail,"\n");
        if ($pos!==false || $at===0) break;
        need($limit<16777216,'price_journal_state_too_large');
    }
    try {
        $last=json_decode($pos===false?$tail:substr($tail,$pos+1),true,64,JSON_THROW_ON_ERROR);
    } catch (Throwable $e) { throw new RuntimeException('price_journal_invalid'); }
    need(is_array($last) && array_key_exists('pending',$last) && is_array($last['completed']??null),'price_journal_invalid');
    need(!isset($last['xml_pending']) && !isset($last['feed_batch']) && !isset($last['pending']),'price_readback_pending');
    need(($last['nightly_cycle']['state']??null)!=='started','price_pass_unfinished');
}

function max2Price():array
{
    $hook='/var/www/anytoour/data/www/anytoour.ru/data/monitor-price-hook.php';
    need(realpath($hook)===$hook && !is_link($hook) && hash_file('sha256',$hook)===PRICE,'installed_price_changed');
    $path='/var/www/anytoour/data/hotel-price-monitor/last-collection.json';
    need(realpath($path)===$path && !is_link($path),'price_terminal_missing');
    $native=bytes($path,262144);
    $receipt=json_decode($native,true,64,JSON_THROW_ON_ERROR);
    $started=strtotime((string)($receipt['started_at']??''));
    $ended=strtotime((string)($receipt['finished_at']??''));
    need(is_int($started) && is_int($ended) && $ended>=$started && $ended<=time() &&
        in_array([$receipt['state']??null,$receipt['exit']??null],[['collected',0],['partial',2]],true),'price_terminal_not_verified');
    return ['collection_started_at'=>$started,'collection_finished_at'=>$ended,'collection_sha256'=>hash('sha256',$native)];
}


const XML_IDS=['max_228','max_516','max_877','max_1554','max_1654','max_2077','max_3726','max_3737'];
const XML_STAGE='catalog8_only';
const START8='https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_hotel1_';
const PHOTO_ROOT='https://tour-max.ru/new/max2/';

function orderedBindings(array $xml):array
{
    $result=[];
    foreach (FEEDS as $feed) {
        $items=[];
        foreach (offerIndex($xml[$feed]) as $id=>$url) $items[]=[$id,$url];
        $result[$feed]=hash('sha256',json_encode($items,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
    }
    return $result;
}

function xmlTransform(array $before,string $manifest,bool $undo=false):array
{
    need(hash('sha256',$manifest)===XML_SCOPE,'manifest_changed');
    $data=json_decode($manifest,true,16,JSON_THROW_ON_ERROR);
    need($data['schema']===1 && $data['stage']===XML_STAGE && $data['ids']===XML_IDS &&
        count($data['blocks'])===8 && count($data['rows'])===8 && count($data['assets'])===28,'scope_changed');
    $from=$undo?'after_routes':'before_routes';
    $to=$undo?'before_routes':'after_routes';
    validateUnion(array_map('offerIndex',$before),1589,$undo?1330:1322);
    need(orderedBindings($before)==$data[$from],'input_bindings_changed');
    $after=$before;
    foreach (MAX2_WRITE as $feed) {
        $xml=$before[$feed];
        // The last two insertions are adjacent. Restore positions from right to left.
        foreach ($undo?XML_IDS:array_reverse(XML_IDS) as $id) {
            $row=$data['rows'][$id];
            $block=base64_decode($data['blocks'][$id],true);
            $anchor='      <offer id="'.$data['anchors'][$id].'">';
            $prefix='      <offer id="'.$id.'">';
            need($id==='max_'.$row['tvid'] && $id===$row['offer_id'] && $row['url']===START8.$row['tvid'] &&
                 str_starts_with($row['picture'],PHOTO_ROOT.'assets/hotel8/'.$row['tvid'].'-1-') &&
                 is_string($block) && str_starts_with($block,$prefix."\n") && str_ends_with($block,"</offer>\n") &&
                 substr_count($block,'<url><![CDATA['.$row['url'].']]></url>')===1 &&
                 substr_count($block,'<picture>'.$row['picture'].'</picture>')===1 &&
                 !preg_match('/<(?:price|currencyId)\b|_ctx1_|post1_|channel_anytour/',$block),'catalog_block_changed');
            need(substr_count($xml,$anchor)===1 && substr_count($xml,$prefix)===($undo?1:0),'target_collision');
            $pair=$block.$anchor;
            $xml=str_replace($undo?$pair:$anchor,$undo?$anchor:$pair,$xml,$n);
            need($n===1,'unexpected_block_or_position');
        }
        need(strlen($xml)<4000000 && substr_count($xml,'<price>')===substr_count($before[$feed],'<price>') &&
             substr_count($xml,'<currencyId>')===substr_count($before[$feed],'<currencyId>'),'feed_size_or_price_changed');
        $after[$feed]=$xml;
    }
    validateUnion(array_map('offerIndex',$after),1589,$undo?1322:1330);
    need(orderedBindings($after)==$data[$to] && $before['telegram']===$after['telegram'],'unexpected_output');
    return $after;
}

function xmlReceipt(string $operation):array
{
    need(preg_match('/\Acommercial-channel-hotel-feeds-[0-9]{8}-max2-(?:267|eight)-[a-z0-9-]{1,35}\z/D',$operation)===1,'bad_predecessor');
    $dir=OPS.'/'.$operation;
    need(realpath($dir)===$dir && is_dir($dir) && (fileperms($dir)&0077)===0,'unsafe_receipt_location');
    $result=[];
    foreach (['intent','receipt'] as $label) {
        $file=$dir.'/'.$label.'.json';
        need(realpath($file)===$file && is_file($file) && !is_link($file) && stat($file)['nlink']===1,'receipt_missing');
        $result[$label]=json_decode(bytes($file,65536),true,32,JSON_THROW_ON_ERROR);
    }
    $plan=$result['intent'];
    need($plan['operation']===$operation && $plan['rollback']===false &&
         $result['receipt']===($plan+['verified'=>true]),'unconfirmed_predecessor');
    foreach (MAX2_WRITE as $feed) {
        $file=$dir.'/before-'.$feed.'.xml';
        need(realpath($file)===$file && is_file($file) && !is_link($file) && stat($file)['nlink']===1 &&
             hash('sha256',bytes($file))===$plan['preimage_sha256'][$feed],'predecessor_backup_changed');
    }
    return $plan;
}

function xmlLock($handle,string $path):void
{
    clearstatcache(true,$path);
    $named=lstat($path);$opened=fstat($handle);
    need($opened && $named && realpath($path)===$path && !is_link($path) && is_file($path) &&
        $named['nlink']===1 && $named['dev']===$opened['dev'] && $named['ino']===$opened['ino'],'lock_identity_changed');
}

function xmlIdentity(string $path):array
{
    clearstatcache(true,$path);
    $s=lstat($path);
    need(is_array($s) && $s['nlink']===1 && is_file($path) && !is_link($path) && realpath($path)===$path,'file_identity_changed');
    return array_intersect_key($s,array_flip(['dev','ino','size','mode','uid','gid','mtime','ctime']));
}

function xmlProof(array $proof,string $operation,bool $undo):void
{
    need($proof['historical_app']==='cc20d2df1f76cf69480613285c956c1b29c4c7ea' && APP_HEAD==='46542027be217685756f377e35002f9360304125' &&
        preg_match('/^[a-f0-9]{64}$/D',$proof['current_sha256'])===1 && preg_match('/^[a-f0-9]{40}$/D',$proof['current_ledger'])===1,
        'successor_mismatch');
    $expected=[
        'services/Max2HotelCatalog.php'=>'c6c679fa457c69af476ed602f9edd79739ab51b61624643da7ceb96b928f4ca6',
        'services/Max2HotelCatalogStart.php'=>'4cf97721b59b8dd37ae26c68d944e1990f28c12b2a8bd43c3385c9b089cb944e',
        'services/Max2CommonCatalogEvidenceV2.php'=>'142a9fdfc23918b571df0193f475674eb4f679e00fa94efd8c2a8563486f20e6',
        'handlers/MaxUpdateHandler.php'=>'4be75aaa51400a72910dc4dfd4c02baab059b8834d6aa455b46d92552566c075',
        'migrations/119_max2_catalog_entries.sql'=>'499e46d5e50583206b64e4cdd5c446d597e9b71f2e405faa6d4e5f08a0c82ab2',
        'services/Max2ValueLookupProtocolV2.php'=>'0a66a43386a2ae6e830fe086c471d84f083b97e7b40dee8b212a8e5a0e17b53f',
        'services/Max2ValueLookupRepositoryV2.php'=>'a09b53e6835eca10398e9d27d1ec219af09ab3e39805a0683519ad372413f708',
        'resources/max2-common-v2/catalog-reader-admission.json'=>'930ea93a6b71eefa5be8ed8dbac9399954f32a8c9611413111b8cf54e0e77b63',
        'resources/max2-common-v2/supplement-v267.json'=>'5afa5de04fd24e4cbef59e5b4eba687e38f6da5465c6bd88f1fb9f4bd3b0db1e',
        'migrations/120_manager_ghost_history.sql'=>'8cffb4885546a3a1dd113c368cb81c55e09b70e723582d2cb28c6f49293d824c',
    ];
    foreach($expected as $name=>$digest){
        $file=APP.'/'.$name;
        need(realpath($file)===$file && !is_link($file) && is_file($file) && hash_file('sha256',$file)===$digest,'protected_successor_file_changed');
    }
    need(AUTHORIZED===true && hash('sha256',json_encode($proof,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR))===PROOF_SHA,'independent_admission_missing');
    need($proof['mode']===($undo?'withdraw8':'restore8') && $proof['operation']===$operation &&
        $proof['app']===APP_HEAD && $proof['price']===PRICE && $proof['scope']===XML_SCOPE &&
        $proof['static_files']===28 && $proof['browser_cases']===128 && $proof['isolated_paid']===64 &&
        $proof['isolated_organic']===8 && $proof['isolated_rechecks']===64 && $proof['lookup_verified']===true &&
        $proof['sends']===0 && $proof['live_clicks']===0 && $proof['checked_at']<=time() &&
        $proof['checked_at']+900>=UNTIL && time()<UNTIL,'fresh_evidence_required');
}

function xmlPublish(string $manifest,array $gate,string $operation,string $mode,?array $approved):void
{
    $phase='verify';$timer=null;$editor=null;
    try {
        ini_set('display_errors','0');umask(0077);
        need(AUTHORIZED===true,'unconfirmed_release');
        need(in_array($mode,['inspect','apply','inspect_rollback','rollback'],true),'unexpected_mode');
        $undo=$mode==='inspect_rollback'||$mode==='rollback';$readOnly=str_starts_with($mode,'inspect');
        need(preg_match('/\Acommercial-channel-hotel-feeds-[0-9]{8}-max2-eight-[a-z0-9-]{1,35}\z/D',$operation)===1 &&
             str_ends_with($operation,'-undo')===$undo,'unexpected_operation');
        need(hash('sha256',$manifest)===XML_SCOPE,'manifest_changed');
        $data=json_decode($manifest,true,16,JSON_THROW_ON_ERROR);
        appCheck();window();xmlProof($gate,$operation,$undo);
        $class=APP.'/services/PromotedHotelPriceWriter.php';
        need(realpath($class)===$class && !is_link($class) && hash_file('sha256',$class)===PRICE_WRITER,'writer_changed');
        require_once $class;
        $phase='mutex';
        $clock='/var/www/anytoour/data/hotel-price-monitor/timer.lock';
        $journal=OPS.'/monitor-price-after-collection-v1.jsonl';
        $timer=acquire($clock,LOCK_SH);
        $editor=acquire($journal,LOCK_EX);
        xmlLock($timer,$clock);xmlLock($editor,$journal);max2PriceIdle($editor);
        $price=max2Price();
        need(realpath(OPS)===OPS && !is_link(OPS) && !file_exists(OPS.'/'.$operation) && !is_link(OPS.'/'.$operation),'publication_attempt_exists_reconcile_first');
        need(xmlReceipt($data['prior']['operation'])==$data['prior'],'prior_quarantine_changed');
        if ($undo) {
            $forward=xmlReceipt(substr($operation,0,-5));
            need($forward['stage']===XML_STAGE && $forward['scope']===XML_SCOPE && $forward==$gate['original'],'wrong_original_operation');
        }
        $phase='preimages';$dest=max2Files();$identity=array_map('xmlIdentity',$dest);
        $before=array_map('bytes',$dest);
        $from=max2Hashes($before);
        need($from==$gate['before'] && $identity===array_map('xmlIdentity',$dest),'new_pricing_or_parallel_work');
        max2CheckPublic($from);
        $phase='render';
        $after=xmlTransform($before,$manifest,$undo);
        need(xmlTransform($after,$manifest,!$undo)===$before && max2Hashes($after)==$gate['after'],'unexpected_plan');
        $plan=['operation'=>$operation,'stage'=>XML_STAGE,'rollback'=>$undo,'app'=>APP_HEAD,'price'=>PRICE,'terminal'=>$price,
            'target_count'=>8,'ids'=>XML_IDS,'after_counts'=>array_map(static fn(string $s):int=>count(offerIndex($s)),$after),
            'scope'=>XML_SCOPE,'evidence'=>PROOF_SHA,'preimage_sha256'=>$from,'files_sha256'=>max2Hashes($after)];
        $guard=static function(array $installed=[],array $after=[])use($price,$dest,$before,$timer,$editor,$gate,$operation,$undo,$identity,$clock,$journal):void {
            window();appCheck();xmlLock($timer,$clock);xmlLock($editor,$journal);max2PriceIdle($editor);
            need(max2Price()===$price,'price_terminal_changed');
            foreach ($installed as $key=>$observed) {
                $identity[$key]=$observed;
                $before[$key]=$after[$key];
            }
            need(max2Files()===$dest && array_map('xmlIdentity',$dest)===$identity &&
                 array_map('bytes',$dest)===$before,'preimage_changed_under_lock');
            xmlProof($gate,$operation,$undo);
        };
        $guard();
        if (!$readOnly) {
            $phase='commit';
            need($approved===$plan && time()+180<UNTIL,'changed_or_expired_inspection');
            max2Commit($dest,$before,$after,OPS.'/'.$operation,$plan,$guard,'max2CheckPublic');
        }
        echo json_encode(['ok'=>true,'state'=>$readOnly?'ready':'verified','mode'=>$mode,'plan'=>$plan,
            'posts_sent'=>0,'supplier_searches'=>0,'telegram_writes'=>0,'xml_files_written'=>$readOnly?0:2],
            JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
    } catch (Throwable $e) {
        $msg=$e instanceof RuntimeException && preg_match('/\A[a-z][a-z0-9_]{0,80}\z/D',$e->getMessage()) ? $e->getMessage():'unexpected_error';
        echo json_encode(['ok'=>false,'phase'=>$phase,'reason'=>$msg],JSON_THROW_ON_ERROR)."\n";
        exit(1);
    } finally {if (is_resource($editor)) fclose($editor);if (is_resource($timer)) fclose($timer);}
}

function xmlStable(string $path,array $identity):bool
{
    try {return xmlIdentity($path)===$identity;} catch (Throwable $e) {return false;}
}

function max2Commit(array $dest,array $before,array $after,string $dir,array $plan, callable $guard, callable $readback):void
{
    $installed=[];$backups=[];$stages=[];$safe=[];
    try {
        $guard();
        need(!file_exists($dir) && !is_link($dir) && mkdir($dir,0700),'publication_attempt_exists_reconcile_first');
        need(realpath($dir)===$dir && (fileperms($dir)&0077)===0 &&
             stat($dir)['dev']===stat(dirname($dest['max']))['dev'],'staging_not_same_filesystem');
        foreach (MAX2_WRITE as $feed) {
            $stages[$feed]=$dir.'/next-'.$feed.'.xml';
            $backups[$feed]=$dir.'/before-'.$feed.'.xml';
            appendText($stages[$feed],$after[$feed]);
            appendText($backups[$feed],$before[$feed]);
            $mode=fileperms($dest[$feed])&0777;
            need(chmod($stages[$feed],$mode) && chmod($backups[$feed],$mode),'feed_staging_mode_failed');
            $safe[$feed]=xmlIdentity($backups[$feed]);
            $staged[$feed]=xmlIdentity($stages[$feed]);
            $origin=xmlIdentity($dest[$feed]);
            foreach (['mode','uid','gid'] as $k) {
                need($origin[$k]===$staged[$feed][$k] && $origin[$k]===$safe[$feed][$k],'feed_owner_or_permissions_changed');
            }
            need(bytes($stages[$feed])===$after[$feed] && bytes($backups[$feed])===$before[$feed],'feed_stage_hash_changed');
        }
        appendText($dir.'/intent.json',json_encode($plan,JSON_THROW_ON_ERROR)."\n");
        foreach (MAX2_WRITE as $feed) {
            $guard($installed,$after);
            need(xmlStable($stages[$feed],$staged[$feed]) && xmlStable($backups[$feed],$safe[$feed]) &&
                 bytes($stages[$feed])===$after[$feed] && bytes($backups[$feed])===$before[$feed] &&
                 bytes($dest[$feed])===$before[$feed],'preimage_changed_before_rename');
            need(rename($stages[$feed],$dest[$feed]),'feed_rename_failed');
            $installed[$feed]=$staged[$feed];
            $new=xmlIdentity($dest[$feed]);
            need($new['ino']===$installed[$feed]['ino'] && $new['dev']===$installed[$feed]['dev'],'unexpected_public_file');
            $installed[$feed]=$new;
        }
        $guard($installed,$after);
        need(array_map('bytes',$dest)===$after,'feed_disk_readback_failed');
        $readback($plan['files_sha256']);
        $guard($installed,$after);
        need(array_map('bytes',$dest)===$after,'feed_post_readback_changed');
        appendText($dir.'/receipt.json',json_encode($plan+['verified'=>true],JSON_THROW_ON_ERROR)."\n");
    } catch (Throwable $e) {
        if (!$installed) throw $e;
        // A possibly committed receipt is never silently inverted.
        if (file_exists($dir.'/receipt.json') || is_link($dir.'/receipt.json')) {
            throw new RuntimeException('receipt_outcome_requires_reconciliation',0,$e);
        }
        $rollback=true;
        foreach (array_reverse(array_keys($installed)) as $feed) {
            if (xmlStable($backups[$feed],$safe[$feed]) && xmlStable($dest[$feed],$installed[$feed]) &&
                hash_file('sha256',$backups[$feed])===hash('sha256',$before[$feed]) &&
                hash_file('sha256',$dest[$feed])===hash('sha256',$after[$feed])) {
                $rolled=rename($backups[$feed],$dest[$feed]);
                $rollback=$rollback && $rolled && hash_file('sha256',$dest[$feed])===hash('sha256',$before[$feed]);
            } else $rollback=false;
        }
        throw new RuntimeException($rollback?'rolled_back_check_public':'write_outcome_requires_reconciliation',0,$e);
    }
}

const XML_SCOPE='fee538adb0365309374ee98e6fd2f8f3139e8d3f8bf4949e23c745ef59929fc3';
const PRICE='d5e489e8878e8c04630bc8be0d8c27c1f5b75d553f82b98f98452cdd79923564';
const PRICE_WRITER='569eef9195381dcbdbad3355db64922696687ead650d4cb1b0e96028c12c0e80';
const AUTHORIZED=true;
const APP_HEAD='46542027be217685756f377e35002f9360304125';
const FROM=1797802608;
const UNTIL=1797803090;
const PROOF_SHA='440f8041c71dbcedd7adbb44f9eef2d3503411c0eeb0db0ca2957aa8ab209e02';
xmlPublish(base64_decode('eyJhZnRlcl9yb3V0ZXMiOnsiYWxsIjoiMTA5MDIzNGM5YWJhM2Q5OTlkODBmNzEzNTlmNjdiNWYxYzZlNzM4YzJmYmY5OTA0N2NjNjdiYmEyY2U4M2FlNCIsIm1heCI6ImU1ZGEwZDMyN2NkYTVkMDhlMzkzYTAyNGVhZGMyYTI3NmQ3NzM2NmQ2ZGM0Y2IyOGZkM2Q4NmZjMGIzZTMzMzYiLCJ0ZWxlZ3JhbSI6ImY3NTg3ZTA5MDgwNmNkZjA5ZGVhNjhkNTJlODRiODkyMGIzZjIxNjcwY2YzOTEwOWExZWMwNDk5ZTA3NWEyOTQifSwiYW5jaG9ycyI6eyJtYXhfMTU1NCI6Im1heF8xNjE1IiwibWF4XzE2NTQiOiJtYXhfMTY3OSIsIm1heF8yMDc3IjoibWF4XzIxMzkiLCJtYXhfMjI4IjoibWF4XzIzNCIsIm1heF8zNzI2IjoibWF4XzM3MzciLCJtYXhfMzczNyI6Im1heF80MDQwIiwibWF4XzUxNiI6Im1heF81MzciLCJtYXhfODc3IjoibWF4XzEwMDAifSwiYXNzZXRzIjp7ImFzc2V0cy9hcHAuanMiOnsiYnl0ZXMiOjE5NDI1Niwic2hhMjU2IjoiZmE2Y2UwMWNmYTIxOTQ5YWYzMDA5MDdhNmM5ZDQ4N2MzODg5NzdjM2YxYmQzN2Q3ZTlkZmQ5MDBmZDEwODNlMiJ9LCJhc3NldHMvYnVuZGxlLmpzIjp7ImJ5dGVzIjoxOTk3NjIsInNoYTI1NiI6IjdhMDc1YjI4NjVhNTQ2ZjhiZDk4ZTBmNTJmMTU4YzViNzIyZGFmOTMzOTMyMjEwZjgyODZmNmJhMWEwODVjMTQifSwiYXNzZXRzL2hvdGVsOC0wZmE0ODYyNzg2NmYuanNvbiI6eyJieXRlcyI6ODcxOCwic2hhMjU2IjoiMGZhNDg2Mjc4NjZmNTg2ZmViNWEzNmQ3MWUzOTZlNjVhNzJkNmQ1ZjgyM2FjNDI1NmFjMjUyN2IxMDVkMjQzMyJ9LCJhc3NldHMvaG90ZWw4LWNsaWVudC1iMzRiMWNiYjBmNmEuanMiOnsiYnl0ZXMiOjEzMTQ5LCJzaGEyNTYiOiJiMzRiMWNiYjBmNmEzNTZlMWU4NmQyNjZhZTQwMTNiZjA4ZDIyZGQ5ZjU1ZmQ2NmZhYzJkZjIwNjMxYTlhYzQ5In0sImFzc2V0cy9ob3RlbDgvMTU1NC0xLWE1ODM3Y2Q5NTU0NC5qcGciOnsiYnl0ZXMiOjYwNDkyLCJzaGEyNTYiOiJhNTgzN2NkOTU1NDRlYWJhN2YxMmJhMjE5ZjAyODI2M2IyNmQxOTM4YTBlYjZlNzBjMTZkYWJkMDU4ZjlhYjhhIn0sImFzc2V0cy9ob3RlbDgvMTU1NC0yLTM2MzUxNDgwN2RiMy5qcGciOnsiYnl0ZXMiOjc5NDY5LCJzaGEyNTYiOiIzNjM1MTQ4MDdkYjMzOTMwMzdjN2JlODYyODY1YzU3NDQ4MTg0M2MxNjVlNTEwMzliZDQ5Y2YxOWQzZjM4NTRiIn0sImFzc2V0cy9ob3RlbDgvMTU1NC0zLWIyZTlhYmI1Y2Y1Ni5qcGciOnsiYnl0ZXMiOjY2MTkyLCJzaGEyNTYiOiJiMmU5YWJiNWNmNTY4NDdiMjQzYmFkNGUzMWVmMGUyYTc5ZTg5MGJjYzQwMzIwZDQyZTAxZGYwNGEyNmYyNzk0In0sImFzc2V0cy9ob3RlbDgvMTY1NC0xLTA4YWI1NTU3YWE4Zi5qcGciOnsiYnl0ZXMiOjIxOTI4NSwic2hhMjU2IjoiMDhhYjU1NTdhYThmMjNhMGIzMTIyNzE4ZmVlMjc2MjdhZGI0OTVhNzllODRmMWUyMTEzNjJkZmFjODNhZGFlNiJ9LCJhc3NldHMvaG90ZWw4LzE2NTQtMi1iYjRkNmZhM2ZjNzcuanBnIjp7ImJ5dGVzIjoyMTY5MzksInNoYTI1NiI6ImJiNGQ2ZmEzZmM3Nzg3ZjRkYTIyOWM4MDkxYmIzMjUxMmZhNmZhOWM1OGJhNmExYjVkNjAyMDlmOWY1MjZlN2IifSwiYXNzZXRzL2hvdGVsOC8xNjU0LTMtNGZmMGE3ODNhNGI5LmpwZyI6eyJieXRlcyI6MTMxNDM1LCJzaGEyNTYiOiI0ZmYwYTc4M2E0YjlhNTQ1M2MzODcxN2M3NjlhZTRmMzU1N2UxMGRkNjAyM2I5ZmUxMmEwOGQ4YjA4ZTJhODc2In0sImFzc2V0cy9ob3RlbDgvMjA3Ny0xLThhMzAzOWZhNjFjYS5qcGciOnsiYnl0ZXMiOjEyOTY5Nywic2hhMjU2IjoiOGEzMDM5ZmE2MWNhOTI4MTNkMDI0Zjc0ODAzYmI4MTNiM2Y1ODM5YWEzODdjOGY5N2YyYWJiNjE2OGRlOGIxNyJ9LCJhc3NldHMvaG90ZWw4LzIwNzctMi02MDkyYzU0MjMyZjEuanBnIjp7ImJ5dGVzIjoyMjUzNzksInNoYTI1NiI6IjYwOTJjNTQyMzJmMTNjOTRiNzcyOGJlYmUwNWY0YjcyODdlOTk3NTgzZDhkZGQ0ZTQxZmY2MzEyMzk4OWIzMWYifSwiYXNzZXRzL2hvdGVsOC8yMDc3LTMtM2Y0NWQ4YWUxN2RhLmpwZyI6eyJieXRlcyI6MTEzNDgxLCJzaGEyNTYiOiIzZjQ1ZDhhZTE3ZGFkZDVmODIxMjQ4M2UxOTQ2Mjk2NzYwMTZjNDdmNWMzYmM2MTg5NDVlMzkzOTg2ZmI5NGVlIn0sImFzc2V0cy9ob3RlbDgvMjI4LTEtYWI5M2E0YWM1YjJmLmpwZyI6eyJieXRlcyI6MzA5NDExLCJzaGEyNTYiOiJhYjkzYTRhYzViMmZlNjFmMGIyYTE4ZmU0YmFlODMwNWFiYWY3MmVmOTYxNTFjZDk4MGUxMzg5OGQ2NjFiMTQwIn0sImFzc2V0cy9ob3RlbDgvMjI4LTItOTEwNTkxY2NhMzNkLmpwZyI6eyJieXRlcyI6MjI1ODM2LCJzaGEyNTYiOiI5MTA1OTFjY2EzM2RmOGFlOGU2MWJlZTBlYmVlMzEwYmI2MDE5NjAyNjU5NWRhYjFkMjFjZDhlNGYyNzhiNWQ0In0sImFzc2V0cy9ob3RlbDgvMjI4LTMtYjA4YzFjMGE4ODVlLmpwZyI6eyJieXRlcyI6MTg5NTg4LCJzaGEyNTYiOiJiMDhjMWMwYTg4NWU1Njg4OWEzYjA5NmJmZjllYTgyMmVlMWMwNjU0M2Y5MmE4ZmIwY2UwYjAyOWRlNzY0MWVmIn0sImFzc2V0cy9ob3RlbDgvMzcyNi0xLWMyNjE4NGFhNmYzZC5qcGciOnsiYnl0ZXMiOjk3NTM2LCJzaGEyNTYiOiJjMjYxODRhYTZmM2Q5MDY5NTVhMTcyMDJlMTUxYTI2ZjY2MTlhYmEzYjY5N2NjZWE4MTM0OWJkZTJmNTgzMTE4In0sImFzc2V0cy9ob3RlbDgvMzcyNi0yLTlhNGUyYzk0MjVjNy5qcGciOnsiYnl0ZXMiOjY3MDAzLCJzaGEyNTYiOiI5YTRlMmM5NDI1YzcyYmYwMDlkYzdhZGIxYmRlZDA0MGYyYzljM2Q5MjlhMjZlODc1MDczMjViMTI2YjgyMDFjIn0sImFzc2V0cy9ob3RlbDgvMzcyNi0zLTYwOThjMThiNzc5OS5qcGciOnsiYnl0ZXMiOjU4MjU2LCJzaGEyNTYiOiI2MDk4YzE4Yjc3OTk0MDM2MWQ1ZjgxNjMzYjc5OWY0ZTdmODJlYWNmODI3ZWIwYTkzNDJiOTM0YzQyMWJlZTg2In0sImFzc2V0cy9ob3RlbDgvMzczNy0xLTZjMWMyOWQ1OTkyYy5qcGciOnsiYnl0ZXMiOjgyMzExLCJzaGEyNTYiOiI2YzFjMjlkNTk5MmMyMTQyYzZkNWQ3ZmM1NzcyMGZlYTk0N2U1MmIyNzk0NjNhZDk4ZDIyM2Q5NmFmODIzNmNjIn0sImFzc2V0cy9ob3RlbDgvMzczNy0yLWRhOWU0MGY4Zjk4MC5qcGciOnsiYnl0ZXMiOjEwMjcwMCwic2hhMjU2IjoiZGE5ZTQwZjhmOTgwMDBhOWZlN2RlMDdhMTJkMWYyOTEwYmM2ODRhN2UzYzc5OWU4MWJjMTg4MGE1MDE2MTE3YSJ9LCJhc3NldHMvaG90ZWw4LzM3MzctMy1kZTQyODNhMjg3MDkuanBnIjp7ImJ5dGVzIjo2ODIxMiwic2hhMjU2IjoiZGU0MjgzYTI4NzA5MGM0MWMzZTQ0OThmZDRjYTg5NmFmZTNhNmM4MzdhNzYxNzIyZWJhMGJmMzM0Y2ZhZjY0ZiJ9LCJhc3NldHMvaG90ZWw4LzUxNi0xLTNhMmEzNzUwYzA1MC5qcGciOnsiYnl0ZXMiOjE1MDU2Nywic2hhMjU2IjoiM2EyYTM3NTBjMDUwZjlmMTM4MTFiMTNkOTI0ZTNiOGRlMjEzODdkNjNjNTQwOWIwZjk1MDNiZmIxNTA1YTcwMiJ9LCJhc3NldHMvaG90ZWw4LzUxNi0yLWEzZjVmNWZkNjE2ZC5qcGciOnsiYnl0ZXMiOjE2NDQ3OCwic2hhMjU2IjoiYTNmNWY1ZmQ2MTZkMTk4YzAyMTlhMTAxNDU2NjVlNzlkYjA2ZGM1Mzc5ZjcxYzA1YzRlZDQwYmZkOWMyNGQ3OSJ9LCJhc3NldHMvaG90ZWw4LzUxNi0zLWU4NTRhZWQ2N2JlNy5qcGciOnsiYnl0ZXMiOjE2OTUyMSwic2hhMjU2IjoiZTg1NGFlZDY3YmU3NjhkNjkzMWNhNjdkNTIzODkwYjYzYjVjNzUzMDg2YTc2ZTlhOTRmMWNkNDA2OTM0NmRhMiJ9LCJhc3NldHMvaG90ZWw4Lzg3Ny0xLTFjOWMwMjNlNTNlMS5qcGciOnsiYnl0ZXMiOjM4NjA3OCwic2hhMjU2IjoiMWM5YzAyM2U1M2UxNjE0YmVhNmE5NzMxZGI0NDVmNzdlODE5MjFjYjVlNzQ1YmZjNjlmZmM5OTE2OWNjZTdiMiJ9LCJhc3NldHMvaG90ZWw4Lzg3Ny0yLTI0YjIyNzgyNzAzNy5qcGciOnsiYnl0ZXMiOjMyMjA1Nywic2hhMjU2IjoiMjRiMjI3ODI3MDM3NzJjZTNjYjg1ZjUwNjg5OGQ2OGE3NDZkZDkyM2RiZDMzYjNlNDgwNTk1MWQ0ZGEzODg3ZiJ9LCJhc3NldHMvaG90ZWw4Lzg3Ny0zLTYwMjk0NWM0MDQ2Zi5qcGciOnsiYnl0ZXMiOjI0ODA5MCwic2hhMjU2IjoiNjAyOTQ1YzQwNDZmOGViYzkxODc0ZTM4YTFjNTJkYTQ5ZmZiMWMyYzM2Y2MxNmFjNDNlZTQ0ZDE0ZjQ4MTVkMCJ9fSwiYmVmb3JlX3JvdXRlcyI6eyJhbGwiOiIyMjUwMjNjNWYyZTA3NzhmYjM3ZWIxYTU5MGIzZGVjYTkyNmMyZGIwNmJmZWIyMTU1Yjg4MzhmYTFmNTI0OWNhIiwibWF4IjoiMWVhOTI2N2QxOWY5MDQ5NTYzNDY5NWRmYmZhZjExZGQwZDgxMjIxNmY4NmMwYWRhOTJkMjFjY2RkMWY2ODY5NyIsInRlbGVncmFtIjoiZjc1ODdlMDkwODA2Y2RmMDlkZWE2OGQ1MmU4NGI4OTIwYjNmMjE2NzBjZjM5MTA5YTFlYzA0OTllMDc1YTI5NCJ9LCJibG9ja3MiOnsibWF4XzE1NTQiOiJJQ0FnSUNBZ1BHOW1abVZ5SUdsa1BTSnRZWGhmTVRVMU5DSStDaUFnSUNBZ0lDQWdQSFZ5YkQ0OElWdERSRUZVUVZ0b2RIUndjem92TDIxaGVDNXlkUzlwWkRrM01EUXdORGczT0RGZk1sOWliM1EvYzNSaGNuUmhjSEE5ZTNsamJHbGtmVjl5WldkcGIyNWZlM0psWjJsdmJsOXBaSDFmWTJGdGNHRnBaMjVmZTJOaGJYQmhhV2R1WDJsa2ZWOW9iM1JsYkRGZk1UVTFORjFkUGp3dmRYSnNQZ29nSUNBZ0lDQWdJRHhqWVhSbFoyOXllVWxrUGpFOEwyTmhkR1ZuYjNKNVNXUStDaUFnSUNBZ0lDQWdQSEJwWTNSMWNtVSthSFIwY0hNNkx5OTBiM1Z5TFcxaGVDNXlkUzl1WlhjdmJXRjRNaTloYzNObGRITXZhRzkwWld3NEx6RTFOVFF0TVMxaE5UZ3pOMk5rT1RVMU5EUXVhbkJuUEM5d2FXTjBkWEpsUGdvZ0lDQWdJQ0FnSUR4dVlXMWxQdENpMFlQUmdOR0xJTkN5SUZSb1pTQk5ZWEp0WVhKaElFRnVkR0ZzZVdFOEwyNWhiV1UrQ2lBZ0lDQWdJQ0FnUEdSbGMyTnlhWEIwYVc5dVB0Q2swTDdSZ3RDK0lOQzRJTkMrMFlIUXZ0Q3gwTFhRdmRDOTBMN1JnZEdDMExnZzBMN1JndEMxMEx2Ump5NGcwS1BRdDlDOTBMRFF1ZEdDMExVZzBZSFJndEMrMExqUXZOQyswWUhSZ3RHTUlOR0MwWVBSZ05Dd0xqd3ZaR1Z6WTNKcGNIUnBiMjQrQ2lBZ0lDQWdJQ0FnUEdOMWMzUnZiVjlzWVdKbGJGOHdQbTFoZUR3dlkzVnpkRzl0WDJ4aFltVnNYekErQ2lBZ0lDQWdJQ0FnUEdOMWMzUnZiVjlzWVdKbGJGOHhQdENpMFlQUmdOR0cwTGpSanp3dlkzVnpkRzl0WDJ4aFltVnNYekUrQ2lBZ0lDQWdJRHd2YjJabVpYSStDZz09IiwibWF4XzE2NTQiOiJJQ0FnSUNBZ1BHOW1abVZ5SUdsa1BTSnRZWGhmTVRZMU5DSStDaUFnSUNBZ0lDQWdQSFZ5YkQ0OElWdERSRUZVUVZ0b2RIUndjem92TDIxaGVDNXlkUzlwWkRrM01EUXdORGczT0RGZk1sOWliM1EvYzNSaGNuUmhjSEE5ZTNsamJHbGtmVjl5WldkcGIyNWZlM0psWjJsdmJsOXBaSDFmWTJGdGNHRnBaMjVmZTJOaGJYQmhhV2R1WDJsa2ZWOW9iM1JsYkRGZk1UWTFORjFkUGp3dmRYSnNQZ29nSUNBZ0lDQWdJRHhqWVhSbFoyOXllVWxrUGpFOEwyTmhkR1ZuYjNKNVNXUStDaUFnSUNBZ0lDQWdQSEJwWTNSMWNtVSthSFIwY0hNNkx5OTBiM1Z5TFcxaGVDNXlkUzl1WlhjdmJXRjRNaTloYzNObGRITXZhRzkwWld3NEx6RTJOVFF0TVMwd09HRmlOVFUxTjJGaE9HWXVhbkJuUEM5d2FXTjBkWEpsUGdvZ0lDQWdJQ0FnSUR4dVlXMWxQdENpMFlQUmdOR0xJTkN5SUVKaGFXRWdRbTlrY25WdFBDOXVZVzFsUGdvZ0lDQWdJQ0FnSUR4a1pYTmpjbWx3ZEdsdmJqN1FwTkMrMFlMUXZpRFF1Q0RRdnRHQjBMN1FzZEMxMEwzUXZkQyswWUhSZ3RDNElOQyswWUxRdGRDNzBZOHVJTkNqMExmUXZkQ3cwTG5SZ3RDMUlOR0IwWUxRdnRDNDBMelF2dEdCMFlMUmpDRFJndEdEMFlEUXNDNDhMMlJsYzJOeWFYQjBhVzl1UGdvZ0lDQWdJQ0FnSUR4amRYTjBiMjFmYkdGaVpXeGZNRDV0WVhnOEwyTjFjM1J2YlY5c1lXSmxiRjh3UGdvZ0lDQWdJQ0FnSUR4amRYTjBiMjFmYkdGaVpXeGZNVDdRb3RHRDBZRFJodEM0MFk4OEwyTjFjM1J2YlY5c1lXSmxiRjh4UGdvZ0lDQWdJQ0E4TDI5bVptVnlQZ289IiwibWF4XzIwNzciOiJJQ0FnSUNBZ1BHOW1abVZ5SUdsa1BTSnRZWGhmTWpBM055SStDaUFnSUNBZ0lDQWdQSFZ5YkQ0OElWdERSRUZVUVZ0b2RIUndjem92TDIxaGVDNXlkUzlwWkRrM01EUXdORGczT0RGZk1sOWliM1EvYzNSaGNuUmhjSEE5ZTNsamJHbGtmVjl5WldkcGIyNWZlM0psWjJsdmJsOXBaSDFmWTJGdGNHRnBaMjVmZTJOaGJYQmhhV2R1WDJsa2ZWOW9iM1JsYkRGZk1qQTNOMTFkUGp3dmRYSnNQZ29nSUNBZ0lDQWdJRHhqWVhSbFoyOXllVWxrUGpFOEwyTmhkR1ZuYjNKNVNXUStDaUFnSUNBZ0lDQWdQSEJwWTNSMWNtVSthSFIwY0hNNkx5OTBiM1Z5TFcxaGVDNXlkUzl1WlhjdmJXRjRNaTloYzNObGRITXZhRzkwWld3NEx6SXdOemN0TVMwNFlUTXdNemxtWVRZeFkyRXVhbkJuUEM5d2FXTjBkWEpsUGdvZ0lDQWdJQ0FnSUR4dVlXMWxQdENpMFlQUmdOR0xJTkN5SUZSb1pTQlhaWE4wYVc0Z1UybHlZWGtnUW1GNUlGSmxjMjl5ZENBbVlXMXdPeUJUY0dFOEwyNWhiV1UrQ2lBZ0lDQWdJQ0FnUEdSbGMyTnlhWEIwYVc5dVB0Q2swTDdSZ3RDK0lOQzRJTkMrMFlIUXZ0Q3gwTFhRdmRDOTBMN1JnZEdDMExnZzBMN1JndEMxMEx2Ump5NGcwS1BRdDlDOTBMRFF1ZEdDMExVZzBZSFJndEMrMExqUXZOQyswWUhSZ3RHTUlOR0MwWVBSZ05Dd0xqd3ZaR1Z6WTNKcGNIUnBiMjQrQ2lBZ0lDQWdJQ0FnUEdOMWMzUnZiVjlzWVdKbGJGOHdQbTFoZUR3dlkzVnpkRzl0WDJ4aFltVnNYekErQ2lBZ0lDQWdJQ0FnUEdOMWMzUnZiVjlzWVdKbGJGOHhQdENpMExEUXVOQzcwTERRdmRDMFBDOWpkWE4wYjIxZmJHRmlaV3hmTVQ0S0lDQWdJQ0FnUEM5dlptWmxjajRLIiwibWF4XzIyOCI6IklDQWdJQ0FnUEc5bVptVnlJR2xrUFNKdFlYaGZNakk0SWo0S0lDQWdJQ0FnSUNBOGRYSnNQandoVzBORVFWUkJXMmgwZEhCek9pOHZiV0Y0TG5KMUwybGtPVGN3TkRBME9EYzRNVjh5WDJKdmREOXpkR0Z5ZEdGd2NEMTdlV05zYVdSOVgzSmxaMmx2Ymw5N2NtVm5hVzl1WDJsa2ZWOWpZVzF3WVdsbmJsOTdZMkZ0Y0dGcFoyNWZhV1I5WDJodmRHVnNNVjh5TWpoZFhUNDhMM1Z5YkQ0S0lDQWdJQ0FnSUNBOFkyRjBaV2R2Y25sSlpENHhQQzlqWVhSbFoyOXllVWxrUGdvZ0lDQWdJQ0FnSUR4d2FXTjBkWEpsUG1oMGRIQnpPaTh2ZEc5MWNpMXRZWGd1Y25VdmJtVjNMMjFoZURJdllYTnpaWFJ6TDJodmRHVnNPQzh5TWpndE1TMWhZamt6WVRSaFl6VmlNbVl1YW5CblBDOXdhV04wZFhKbFBnb2dJQ0FnSUNBZ0lEeHVZVzFsUHRDaTBZUFJnTkdMSU5DeUlFTmhjbWx1WVNCQ1pXRmphQ0JTWlhOdmNuUThMMjVoYldVK0NpQWdJQ0FnSUNBZ1BHUmxjMk55YVhCMGFXOXVQdENrMEw3Umd0QytJTkM0SU5DKzBZSFF2dEN4MExYUXZkQzkwTDdSZ2RHQzBMZ2cwTDdSZ3RDMTBMdlJqeTRnMEtQUXQ5QzkwTERRdWRHQzBMVWcwWUhSZ3RDKzBMalF2TkMrMFlIUmd0R01JTkdDMFlQUmdOQ3dMand2WkdWelkzSnBjSFJwYjI0K0NpQWdJQ0FnSUNBZ1BHTjFjM1J2YlY5c1lXSmxiRjh3UG0xaGVEd3ZZM1Z6ZEc5dFgyeGhZbVZzWHpBK0NpQWdJQ0FnSUNBZ1BHTjFjM1J2YlY5c1lXSmxiRjh4UHRDWTBMM1F0TkM0MFk4OEwyTjFjM1J2YlY5c1lXSmxiRjh4UGdvZ0lDQWdJQ0E4TDI5bVptVnlQZ289IiwibWF4XzM3MjYiOiJJQ0FnSUNBZ1BHOW1abVZ5SUdsa1BTSnRZWGhmTXpjeU5pSStDaUFnSUNBZ0lDQWdQSFZ5YkQ0OElWdERSRUZVUVZ0b2RIUndjem92TDIxaGVDNXlkUzlwWkRrM01EUXdORGczT0RGZk1sOWliM1EvYzNSaGNuUmhjSEE5ZTNsamJHbGtmVjl5WldkcGIyNWZlM0psWjJsdmJsOXBaSDFmWTJGdGNHRnBaMjVmZTJOaGJYQmhhV2R1WDJsa2ZWOW9iM1JsYkRGZk16Y3lObDFkUGp3dmRYSnNQZ29nSUNBZ0lDQWdJRHhqWVhSbFoyOXllVWxrUGpFOEwyTmhkR1ZuYjNKNVNXUStDaUFnSUNBZ0lDQWdQSEJwWTNSMWNtVSthSFIwY0hNNkx5OTBiM1Z5TFcxaGVDNXlkUzl1WlhjdmJXRjRNaTloYzNObGRITXZhRzkwWld3NEx6TTNNall0TVMxak1qWXhPRFJoWVRabU0yUXVhbkJuUEM5d2FXTjBkWEpsUGdvZ0lDQWdJQ0FnSUR4dVlXMWxQdENpMFlQUmdOR0xJTkN5SUVWMmNtbHdhV1JwY3lCSWIzUmxiRHd2Ym1GdFpUNEtJQ0FnSUNBZ0lDQThaR1Z6WTNKcGNIUnBiMjQrMEtUUXZ0R0MwTDRnMExnZzBMN1JnZEMrMExIUXRkQzkwTDNRdnRHQjBZTFF1Q0RRdnRHQzBMWFF1OUdQTGlEUW85QzMwTDNRc05DNTBZTFF0U0RSZ2RHQzBMN1F1TkM4MEw3UmdkR0MwWXdnMFlMUmc5R0EwTEF1UEM5a1pYTmpjbWx3ZEdsdmJqNEtJQ0FnSUNBZ0lDQThZM1Z6ZEc5dFgyeGhZbVZzWHpBK2JXRjRQQzlqZFhOMGIyMWZiR0ZpWld4Zk1ENEtJQ0FnSUNBZ0lDQThZM1Z6ZEc5dFgyeGhZbVZzWHpFKzBKUFJnTkMxMFliUXVOR1BQQzlqZFhOMGIyMWZiR0ZpWld4Zk1UNEtJQ0FnSUNBZ1BDOXZabVpsY2o0SyIsIm1heF8zNzM3IjoiSUNBZ0lDQWdQRzltWm1WeUlHbGtQU0p0WVhoZk16Y3pOeUkrQ2lBZ0lDQWdJQ0FnUEhWeWJENDhJVnREUkVGVVFWdG9kSFJ3Y3pvdkwyMWhlQzV5ZFM5cFpEazNNRFF3TkRnM09ERmZNbDlpYjNRL2MzUmhjblJoY0hBOWUzbGpiR2xrZlY5eVpXZHBiMjVmZTNKbFoybHZibDlwWkgxZlkyRnRjR0ZwWjI1ZmUyTmhiWEJoYVdkdVgybGtmVjlvYjNSbGJERmZNemN6TjExZFBqd3ZkWEpzUGdvZ0lDQWdJQ0FnSUR4allYUmxaMjl5ZVVsa1BqRThMMk5oZEdWbmIzSjVTV1ErQ2lBZ0lDQWdJQ0FnUEhCcFkzUjFjbVUrYUhSMGNITTZMeTkwYjNWeUxXMWhlQzV5ZFM5dVpYY3ZiV0Y0TWk5aGMzTmxkSE12YUc5MFpXdzRMek0zTXpjdE1TMDJZekZqTWpsa05UazVNbU11YW5CblBDOXdhV04wZFhKbFBnb2dJQ0FnSUNBZ0lEeHVZVzFsUHRDaTBZUFJnTkdMSU5DeUlFOXNaV0VnUjJGeVpHVnVQQzl1WVcxbFBnb2dJQ0FnSUNBZ0lEeGtaWE5qY21sd2RHbHZiajdRcE5DKzBZTFF2aURRdUNEUXZ0R0IwTDdRc2RDMTBMM1F2ZEMrMFlIUmd0QzRJTkMrMFlMUXRkQzcwWTh1SU5DajBMZlF2ZEN3MExuUmd0QzFJTkdCMFlMUXZ0QzQwTHpRdnRHQjBZTFJqQ0RSZ3RHRDBZRFFzQzQ4TDJSbGMyTnlhWEIwYVc5dVBnb2dJQ0FnSUNBZ0lEeGpkWE4wYjIxZmJHRmlaV3hmTUQ1dFlYZzhMMk4xYzNSdmJWOXNZV0psYkY4d1Bnb2dJQ0FnSUNBZ0lEeGpkWE4wYjIxZmJHRmlaV3hmTVQ3UWs5R0EwTFhSaHRDNDBZODhMMk4xYzNSdmJWOXNZV0psYkY4eFBnb2dJQ0FnSUNBOEwyOW1abVZ5UGdvPSIsIm1heF81MTYiOiJJQ0FnSUNBZ1BHOW1abVZ5SUdsa1BTSnRZWGhmTlRFMklqNEtJQ0FnSUNBZ0lDQThkWEpzUGp3aFcwTkVRVlJCVzJoMGRIQnpPaTh2YldGNExuSjFMMmxrT1Rjd05EQTBPRGM0TVY4eVgySnZkRDl6ZEdGeWRHRndjRDE3ZVdOc2FXUjlYM0psWjJsdmJsOTdjbVZuYVc5dVgybGtmVjlqWVcxd1lXbG5ibDk3WTJGdGNHRnBaMjVmYVdSOVgyaHZkR1ZzTVY4MU1UWmRYVDQ4TDNWeWJENEtJQ0FnSUNBZ0lDQThZMkYwWldkdmNubEpaRDR4UEM5allYUmxaMjl5ZVVsa1Bnb2dJQ0FnSUNBZ0lEeHdhV04wZFhKbFBtaDBkSEJ6T2k4dmRHOTFjaTF0WVhndWNuVXZibVYzTDIxaGVESXZZWE56WlhSekwyaHZkR1ZzT0M4MU1UWXRNUzB6WVRKaE16YzFNR013TlRBdWFuQm5QQzl3YVdOMGRYSmxQZ29nSUNBZ0lDQWdJRHh1WVcxbFB0Q2kwWVBSZ05HTElOQ3lJRlZ1YVNCVGFHRnliU0JCY1hWaElGQmhjbXM4TDI1aGJXVStDaUFnSUNBZ0lDQWdQR1JsYzJOeWFYQjBhVzl1UHRDazBMN1JndEMrSU5DNElOQyswWUhRdnRDeDBMWFF2ZEM5MEw3UmdkR0MwTGdnMEw3Umd0QzEwTHZSank0ZzBLUFF0OUM5MExEUXVkR0MwTFVnMFlIUmd0QyswTGpRdk5DKzBZSFJndEdNSU5HQzBZUFJnTkN3TGp3dlpHVnpZM0pwY0hScGIyNCtDaUFnSUNBZ0lDQWdQR04xYzNSdmJWOXNZV0psYkY4d1BtMWhlRHd2WTNWemRHOXRYMnhoWW1Wc1h6QStDaUFnSUNBZ0lDQWdQR04xYzNSdmJWOXNZV0psYkY4eFB0Q1YwTFBRdU5DLzBMWFJnand2WTNWemRHOXRYMnhoWW1Wc1h6RStDaUFnSUNBZ0lEd3ZiMlptWlhJK0NnPT0iLCJtYXhfODc3IjoiSUNBZ0lDQWdQRzltWm1WeUlHbGtQU0p0WVhoZk9EYzNJajRLSUNBZ0lDQWdJQ0E4ZFhKc1Bqd2hXME5FUVZSQlcyaDBkSEJ6T2k4dmJXRjRMbkoxTDJsa09UY3dOREEwT0RjNE1WOHlYMkp2ZEQ5emRHRnlkR0Z3Y0QxN2VXTnNhV1I5WDNKbFoybHZibDk3Y21WbmFXOXVYMmxrZlY5allXMXdZV2xuYmw5N1kyRnRjR0ZwWjI1ZmFXUjlYMmh2ZEdWc01WODROemRkWFQ0OEwzVnliRDRLSUNBZ0lDQWdJQ0E4WTJGMFpXZHZjbmxKWkQ0eFBDOWpZWFJsWjI5eWVVbGtQZ29nSUNBZ0lDQWdJRHh3YVdOMGRYSmxQbWgwZEhCek9pOHZkRzkxY2kxdFlYZ3VjblV2Ym1WM0wyMWhlREl2WVhOelpYUnpMMmh2ZEdWc09DODROemN0TVMweFl6bGpNREl6WlRVelpURXVhbkJuUEM5d2FXTjBkWEpsUGdvZ0lDQWdJQ0FnSUR4dVlXMWxQdENpMFlQUmdOR0xJTkN5SUVobGNtbDBZV2RsSUZacGJHeGhaMlVnVW1WemIzSjBJQ1poYlhBN0lGTndZVHd2Ym1GdFpUNEtJQ0FnSUNBZ0lDQThaR1Z6WTNKcGNIUnBiMjQrMEtUUXZ0R0MwTDRnMExnZzBMN1JnZEMrMExIUXRkQzkwTDNRdnRHQjBZTFF1Q0RRdnRHQzBMWFF1OUdQTGlEUW85QzMwTDNRc05DNTBZTFF0U0RSZ2RHQzBMN1F1TkM4MEw3UmdkR0MwWXdnMFlMUmc5R0EwTEF1UEM5a1pYTmpjbWx3ZEdsdmJqNEtJQ0FnSUNBZ0lDQThZM1Z6ZEc5dFgyeGhZbVZzWHpBK2JXRjRQQzlqZFhOMGIyMWZiR0ZpWld4Zk1ENEtJQ0FnSUNBZ0lDQThZM1Z6ZEc5dFgyeGhZbVZzWHpFKzBKalF2ZEMwMExqUmp6d3ZZM1Z6ZEc5dFgyeGhZbVZzWHpFK0NpQWdJQ0FnSUR3dmIyWm1aWEkrQ2c9PSJ9LCJjYXJkX3BpbiI6IjBmYTQ4NjI3ODY2ZjU4NmZlYjVhMzZkNzFlMzk2ZTY1YTcyZDZkNWY4MjNhYzQyNTZhYzI1MjdiMTA1ZDI0MzMiLCJpZHMiOlsibWF4XzIyOCIsIm1heF81MTYiLCJtYXhfODc3IiwibWF4XzE1NTQiLCJtYXhfMTY1NCIsIm1heF8yMDc3IiwibWF4XzM3MjYiLCJtYXhfMzczNyJdLCJwcmlvciI6eyJhZnRlcl9jb3VudHMiOnsiYWxsIjoyOTExLCJtYXgiOjEzMjIsInRlbGVncmFtIjoxNTg5fSwiYXBwIjoiYjVlZDM0ZDFhYjQ3NTljYjNmM2JjMWRhNjY1OGExYjQxZWUxNTZlMSIsImV2aWRlbmNlIjoiNDY0Y2QwNzI1ZjNhMmZmZTM2YzQ4OTY5ZDBhN2ZjMjU5ZDdjZGRiNzBhYjUwOTVkZWFkODg3MDY5MjVhYTZlYSIsImZpbGVzX3NoYTI1NiI6eyJhbGwiOiI0ZTlmZTBmYTFhYjliZmYxYjU5YmU1MTgzMjhlZTNiNjY4MDk4OTA4ZDdjOWJmOWZiYzcxNGVlYjhmZGEwNmZlIiwibWF4IjoiODlkYzM1ZTczZjMxNjMwYmI2NTQ1OTMzMzJmYTBlODA3YmRjNmRkOGNlMzU1MmFiODAyYWE2ZTk0MDU1ZGE2MiIsInRlbGVncmFtIjoiYWI5MzNlYTRlMDIyZDlkMTI0MzFmNDAwNTNhZjYwYzFhMjU4ODZlNjE5ZGJhZGU4ZmYxZGZmNzU3ODM1OTQ4MSJ9LCJob2xkX2lkcyI6WyJtYXhfMjI4IiwibWF4XzUxNiIsIm1heF84NzciLCJtYXhfMTU1NCIsIm1heF8xNjU0IiwibWF4XzIwNzciLCJtYXhfMzcyNiIsIm1heF8zNzM3Il0sIm9wZXJhdGlvbiI6ImNvbW1lcmNpYWwtY2hhbm5lbC1ob3RlbC1mZWVkcy0yMDI2MTIyMC1tYXgyLTI2Ny0xOTMwMjctNTA2Njk3OTMyNzEiLCJwcmVpbWFnZV9zaGEyNTYiOnsiYWxsIjoiOTc3YjhmMDhhOGQxNmE2ZmY4ODg1NGYzYTRjNWI5ZDFlNjhjYzkxYjgwZGZkMDk3OGVlYWNjZjY3MDg4Y2VmMyIsIm1heCI6IjczNjAxNjc1ZDU3MzJmMWVmNWY4NDAxMWRhMGFiYjIxZGVhZGViMTQxODQ2NGYyOGZhZGM0NTI1M2JhNDZhYzkiLCJ0ZWxlZ3JhbSI6ImFiOTMzZWE0ZTAyMmQ5ZDEyNDMxZjQwMDUzYWY2MGMxYTI1ODg2ZTYxOWRiYWRlOGZmMWRmZjc1NzgzNTk0ODEifSwicHJpY2UiOiJkNWU0ODllODg3OGU4YzA0NjMwYmM4YmUwZDhjMjdjMWY1Yjc1ZDU1M2Y4MmI5OGY5ODQ1MmNkZDc5OTIzNTY0Iiwicm9sbGJhY2siOmZhbHNlLCJzY29wZSI6ImRhNjhjYThjNzRjNTA1ODE0OGU0OTc4OGMyZGFlZjQ5ZDljYWNiZDJkYmNiMDZjOTI4YjgxNjEwY2ZjZGUwNGEiLCJzdGFnZSI6InBvc3RzMjY3X2hvbGQ4IiwidGFyZ2V0X2NvdW50IjoyNjcsInRlcm1pbmFsIjp7ImNvbGxlY3Rpb25fZmluaXNoZWRfYXQiOjE3OTc3OTQ1MjUsImNvbGxlY3Rpb25fc2hhMjU2IjoiMzY1NzIyODkwODI5M2YzNGI4NDQ2NGE0NDgzYzhiNjRiYjYxZjk5YWU0ZmY0ZDg5ZGIyNDExODJiY2NlZWIwYiIsImNvbGxlY3Rpb25fc3RhcnRlZF9hdCI6MTc5Nzc5MzIwMX19LCJyb3dzIjp7Im1heF8xNTU0Ijp7ImFueXRvdXJfaWQiOjc0MCwiY291bnRyeSI6ItCi0YPRgNGG0LjRjyIsIm9mZmVyX2lkIjoibWF4XzE1NTQiLCJwaWN0dXJlIjoiaHR0cHM6Ly90b3VyLW1heC5ydS9uZXcvbWF4Mi9hc3NldHMvaG90ZWw4LzE1NTQtMS1hNTgzN2NkOTU1NDQuanBnIiwidGl0bGUiOiJUaGUgTWFybWFyYSBBbnRhbHlhIiwidHZpZCI6MTU1NCwidXJsIjoiaHR0cHM6Ly9tYXgucnUvaWQ5NzA0MDQ4NzgxXzJfYm90P3N0YXJ0YXBwPXt5Y2xpZH1fcmVnaW9uX3tyZWdpb25faWR9X2NhbXBhaWduX3tjYW1wYWlnbl9pZH1faG90ZWwxXzE1NTQifSwibWF4XzE2NTQiOnsiYW55dG91cl9pZCI6NDExMywiY291bnRyeSI6ItCi0YPRgNGG0LjRjyIsIm9mZmVyX2lkIjoibWF4XzE2NTQiLCJwaWN0dXJlIjoiaHR0cHM6Ly90b3VyLW1heC5ydS9uZXcvbWF4Mi9hc3NldHMvaG90ZWw4LzE2NTQtMS0wOGFiNTU1N2FhOGYuanBnIiwidGl0bGUiOiJCYWlhIEJvZHJ1bSIsInR2aWQiOjE2NTQsInVybCI6Imh0dHBzOi8vbWF4LnJ1L2lkOTcwNDA0ODc4MV8yX2JvdD9zdGFydGFwcD17eWNsaWR9X3JlZ2lvbl97cmVnaW9uX2lkfV9jYW1wYWlnbl97Y2FtcGFpZ25faWR9X2hvdGVsMV8xNjU0In0sIm1heF8yMDc3Ijp7ImFueXRvdXJfaWQiOjQ0OTEsImNvdW50cnkiOiLQotCw0LjQu9Cw0L3QtCIsIm9mZmVyX2lkIjoibWF4XzIwNzciLCJwaWN0dXJlIjoiaHR0cHM6Ly90b3VyLW1heC5ydS9uZXcvbWF4Mi9hc3NldHMvaG90ZWw4LzIwNzctMS04YTMwMzlmYTYxY2EuanBnIiwidGl0bGUiOiJUaGUgV2VzdGluIFNpcmF5IEJheSBSZXNvcnQgJiBTcGEiLCJ0dmlkIjoyMDc3LCJ1cmwiOiJodHRwczovL21heC5ydS9pZDk3MDQwNDg3ODFfMl9ib3Q/c3RhcnRhcHA9e3ljbGlkfV9yZWdpb25fe3JlZ2lvbl9pZH1fY2FtcGFpZ25fe2NhbXBhaWduX2lkfV9ob3RlbDFfMjA3NyJ9LCJtYXhfMjI4Ijp7ImFueXRvdXJfaWQiOjY5LCJjb3VudHJ5Ijoi0JjQvdC00LjRjyIsIm9mZmVyX2lkIjoibWF4XzIyOCIsInBpY3R1cmUiOiJodHRwczovL3RvdXItbWF4LnJ1L25ldy9tYXgyL2Fzc2V0cy9ob3RlbDgvMjI4LTEtYWI5M2E0YWM1YjJmLmpwZyIsInRpdGxlIjoiQ2FyaW5hIEJlYWNoIFJlc29ydCIsInR2aWQiOjIyOCwidXJsIjoiaHR0cHM6Ly9tYXgucnUvaWQ5NzA0MDQ4NzgxXzJfYm90P3N0YXJ0YXBwPXt5Y2xpZH1fcmVnaW9uX3tyZWdpb25faWR9X2NhbXBhaWduX3tjYW1wYWlnbl9pZH1faG90ZWwxXzIyOCJ9LCJtYXhfMzcyNiI6eyJhbnl0b3VyX2lkIjo3ODU0LCJjb3VudHJ5Ijoi0JPRgNC10YbQuNGPIiwib2ZmZXJfaWQiOiJtYXhfMzcyNiIsInBpY3R1cmUiOiJodHRwczovL3RvdXItbWF4LnJ1L25ldy9tYXgyL2Fzc2V0cy9ob3RlbDgvMzcyNi0xLWMyNjE4NGFhNmYzZC5qcGciLCJ0aXRsZSI6IkV2cmlwaWRpcyBIb3RlbCIsInR2aWQiOjM3MjYsInVybCI6Imh0dHBzOi8vbWF4LnJ1L2lkOTcwNDA0ODc4MV8yX2JvdD9zdGFydGFwcD17eWNsaWR9X3JlZ2lvbl97cmVnaW9uX2lkfV9jYW1wYWlnbl97Y2FtcGFpZ25faWR9X2hvdGVsMV8zNzI2In0sIm1heF8zNzM3Ijp7ImFueXRvdXJfaWQiOjc4NTcsImNvdW50cnkiOiLQk9GA0LXRhtC40Y8iLCJvZmZlcl9pZCI6Im1heF8zNzM3IiwicGljdHVyZSI6Imh0dHBzOi8vdG91ci1tYXgucnUvbmV3L21heDIvYXNzZXRzL2hvdGVsOC8zNzM3LTEtNmMxYzI5ZDU5OTJjLmpwZyIsInRpdGxlIjoiT2xlYSBHYXJkZW4iLCJ0dmlkIjozNzM3LCJ1cmwiOiJodHRwczovL21heC5ydS9pZDk3MDQwNDg3ODFfMl9ib3Q/c3RhcnRhcHA9e3ljbGlkfV9yZWdpb25fe3JlZ2lvbl9pZH1fY2FtcGFpZ25fe2NhbXBhaWduX2lkfV9ob3RlbDFfMzczNyJ9LCJtYXhfNTE2Ijp7ImFueXRvdXJfaWQiOjIzOCwiY291bnRyeSI6ItCV0LPQuNC/0LXRgiIsIm9mZmVyX2lkIjoibWF4XzUxNiIsInBpY3R1cmUiOiJodHRwczovL3RvdXItbWF4LnJ1L25ldy9tYXgyL2Fzc2V0cy9ob3RlbDgvNTE2LTEtM2EyYTM3NTBjMDUwLmpwZyIsInRpdGxlIjoiVW5pIFNoYXJtIEFxdWEgUGFyayIsInR2aWQiOjUxNiwidXJsIjoiaHR0cHM6Ly9tYXgucnUvaWQ5NzA0MDQ4NzgxXzJfYm90P3N0YXJ0YXBwPXt5Y2xpZH1fcmVnaW9uX3tyZWdpb25faWR9X2NhbXBhaWduX3tjYW1wYWlnbl9pZH1faG90ZWwxXzUxNiJ9LCJtYXhfODc3Ijp7ImFueXRvdXJfaWQiOjM5MCwiY291bnRyeSI6ItCY0L3QtNC40Y8iLCJvZmZlcl9pZCI6Im1heF84NzciLCJwaWN0dXJlIjoiaHR0cHM6Ly90b3VyLW1heC5ydS9uZXcvbWF4Mi9hc3NldHMvaG90ZWw4Lzg3Ny0xLTFjOWMwMjNlNTNlMS5qcGciLCJ0aXRsZSI6Ikhlcml0YWdlIFZpbGxhZ2UgUmVzb3J0ICYgU3BhIiwidHZpZCI6ODc3LCJ1cmwiOiJodHRwczovL21heC5ydS9pZDk3MDQwNDg3ODFfMl9ib3Q/c3RhcnRhcHA9e3ljbGlkfV9yZWdpb25fe3JlZ2lvbl9pZH1fY2FtcGFpZ25fe2NhbXBhaWduX2lkfV9ob3RlbDFfODc3In19LCJyb3dzX3BpbiI6ImI2M2QzMjhkOTBhNzdjODhhYmU3NTQ5NDk0MWI2MzFiMTAxZjEyMDk1NjcwNmFlMmNlYjdiOGI5NjIwNzgyZDIiLCJzY2hlbWEiOjEsInN0YWdlIjoiY2F0YWxvZzhfb25seSJ9Cg==',true),json_decode(base64_decode('eyJhZnRlciI6eyJhbGwiOiJmNjNiMzkwYWE5NDdlMDY1ODY4NmU4YjNlOTBhZDVlZmU4YzA4NTI4MzhjYTE1ODdiMTUzZDkyZTQ2ZjFjM2M3IiwibWF4IjoiNTNkOWZkODg1N2FlNDY0MDZhMDA0ZDc0ZDgwYmRiZWFkYjU3NzA3MTAwOTQ3MGM4YWY1NmU5MDg0YmVjZmZhMyIsInRlbGVncmFtIjoiOWIyOGMzNTQ1YmE2Mjg2MjkyOGE2ZTZlYjNkZThiMGVhMWE3NTk4MmJjZGFiNGI3OTBkY2Y3MDIzYjI2YmM1MSJ9LCJhcHAiOiI0NjU0MjAyN2JlMjE3Njg1NzU2ZjM3N2UzNTAwMmY5MzYwMzA0MTI1IiwiYXR0ZXN0YXRpb25zIjp7ImFwcCI6IjM4OGE2NGJlZjM5NGMyYWNhMDhkM2U2NGNlNGZkYzJkNmM0YmJmMzFhYzY5ZWEyOThkZjlmMmM2MTg3MDVmYmIiLCJhdXRob3JpdHkiOiI3MDQ1NzBlMThhZDI4ODc4NjhlYTQ3YzA0YjRhNWM2ZWYwNDM0ZTc5NjI0ZThhM2JlZGFkNjRmYjQ5ZGIzZDIxIiwiYmFja2VuZCI6ImY5MTQ4MzNlZjllM2Y3OTk3NzcwODg3YjhmMTk1NTRlZTZhNGJkOTRmMzZlZmNiZTE0ZjYxNTc0ZDY3Njc1MWUiLCJicm93c2VyIjoiM2NhOWE4NWJlZDMwMDdkNTY2MTFjMzgxYjFhZDUxMzM3NjA4MzRiYjA4ZWZmMjAyN2M3YmZhODgwNGViOWY5YSIsImNsaWVudCI6IjM0YTNhM2UxMWI2MjhmNmI4NWE1MjQxM2ExODMwYTEyYjBjMDMyMDkwNzZjNWIwMTdiMzg5MmVmZDZkNDNhZDAiLCJsb29rdXAiOiJmMTM1MjI4MjFmODBiODNjMTQ3NGZmOWVhZDU0ZDEwMjIzNzg4NTk3MDE3YTJhZTM1NzZlOWFjODU1ZTZjNTU4IiwicHVibGljIjoiNTM2MzFkYjZmYjM0ZjA4OTY5ZTY1MjdiMWJmM2Y5MTQwNTM2Y2M3NzI1YzQzYjFmZTNjOGVjNGY2MGY1YjMzZSIsInJlcXVlc3QiOiIzMjg0ZjNkYTFkZTMxNDYzODQwYWJmNmU4YzliMzg1NzA2ZWYyNmM5YjJlOGMzZDZlNjY2ODE0YTBiYWY4ZTNmIiwidHJhY2tlciI6ImIzMGEyNDg3YTg5ODBmMGY1NDNkMzJmMDUwZGE3MGQyYTAzZjc3MTFhZTMxYmE4OWExMWM2MWMxZmI3NjY5NDgifSwiYmVmb3JlIjp7ImFsbCI6Ijg4ZTk2YWJlNDc5NWY1MWJiZDU1MDNhYjQyNWY1NGM5MzkyOWNkYzBhYTA3OTkwN2RkYmIzNjdiZGI5YWE1N2QiLCJtYXgiOiI4YjZiZGQ1ZDVjMzExMzkzZGJmMWY1YzhiZGE2MDViNWFiNzZiMDRmODA1N2ExMTU5M2ZmYzI5YmU5YTI5OTQ4IiwidGVsZWdyYW0iOiI5YjI4YzM1NDViYTYyODYyOTI4YTZlNmViM2RlOGIwZWExYTc1OTgyYmNkYWI0Yjc5MGRjZjcwMjNiMjZiYzUxIn0sImJyb3dzZXJfY2FzZXMiOjEyOCwiY2hlY2tlZF9hdCI6MTc5NzgwMjYzOCwiY3VycmVudF9sZWRnZXIiOiIzM2U3YWE4NDdiYmVhNjIyMTk0NDZhNjQ4N2JjOGYzOGFiMjA0YzhlIiwiY3VycmVudF9zaGEyNTYiOiI1NDhiMzE5MGM5ZmJmNDg3YWM2MDhmNzFjNDk0NjUyZTM2NmM4ZDA2MDMwNDZlMTE4NmEwNTQ4MmVkNWM2MWI5IiwiaGlzdG9yaWNhbF9hcHAiOiJjYzIwZDJkZjFmNzZjZjY5NDgwNjEzMjg1Yzk1NmMxYjI5YzRjN2VhIiwiaXNvbGF0ZWRfb3JnYW5pYyI6OCwiaXNvbGF0ZWRfcGFpZCI6NjQsImlzb2xhdGVkX3JlY2hlY2tzIjo2NCwibGl2ZV9jbGlja3MiOjAsImxvb2t1cF92ZXJpZmllZCI6dHJ1ZSwibW9kZSI6InJlc3RvcmU4Iiwib3BlcmF0aW9uIjoiY29tbWVyY2lhbC1jaGFubmVsLWhvdGVsLWZlZWRzLTIwMjYxMjIwLW1heDItZWlnaHQtMjEzODE4LTUwNjgxNjc4MjYxIiwib3JpZ2luYWwiOm51bGwsInByaWNlIjoiZDVlNDg5ZTg4NzhlOGMwNDYzMGJjOGJlMGQ4YzI3YzFmNWI3NWQ1NTNmODJiOThmOTg0NTJjZGQ3OTkyMzU2NCIsInNjaGVtYSI6ImNhdGFsb2c4LXhtbC12ZXJpZmllZC12MSIsInNjb3BlIjoiZmVlNTM4YWRiMDM2NTMwOTM3NGVlOThlNmZkMmY4ZjMxMzllOGQzZjhiZjQ5NDllMjNjNzQ1ZWY1OTkyOWZjMyIsInNlbmRzIjowLCJzdGF0aWNfZmlsZXMiOjI4fQ==',true),true,32,JSON_THROW_ON_ERROR),'commercial-channel-hotel-feeds-20261220-max2-eight-213818-50681678261','apply',json_decode(base64_decode('eyJvcGVyYXRpb24iOiJjb21tZXJjaWFsLWNoYW5uZWwtaG90ZWwtZmVlZHMtMjAyNjEyMjAtbWF4Mi1laWdodC0yMTM4MTgtNTA2ODE2NzgyNjEiLCJzdGFnZSI6ImNhdGFsb2c4X29ubHkiLCJyb2xsYmFjayI6ZmFsc2UsImFwcCI6IjQ2NTQyMDI3YmUyMTc2ODU3NTZmMzc3ZTM1MDAyZjkzNjAzMDQxMjUiLCJwcmljZSI6ImQ1ZTQ4OWU4ODc4ZThjMDQ2MzBiYzhiZTBkOGMyN2MxZjViNzVkNTUzZjgyYjk4Zjk4NDUyY2RkNzk5MjM1NjQiLCJ0ZXJtaW5hbCI6eyJjb2xsZWN0aW9uX3N0YXJ0ZWRfYXQiOjE3OTc4MDA0MDUsImNvbGxlY3Rpb25fZmluaXNoZWRfYXQiOjE3OTc4MDE3MjgsImNvbGxlY3Rpb25fc2hhMjU2IjoiOTUxNzBhYmQwMjQyYjI1NzFkMjU4MTJlMjllZTZkOWViNWQ3ZThlZDJmYzdlNjRkZjYwODg4ODU1NzVlZjQxZCJ9LCJ0YXJnZXRfY291bnQiOjgsImlkcyI6WyJtYXhfMjI4IiwibWF4XzUxNiIsIm1heF84NzciLCJtYXhfMTU1NCIsIm1heF8xNjU0IiwibWF4XzIwNzciLCJtYXhfMzcyNiIsIm1heF8zNzM3Il0sImFmdGVyX2NvdW50cyI6eyJ0ZWxlZ3JhbSI6MTU4OSwibWF4IjoxMzMwLCJhbGwiOjI5MTl9LCJzY29wZSI6ImZlZTUzOGFkYjAzNjUzMDkzNzRlZTk4ZTZmZDJmOGYzMTM5ZThkM2Y4YmY0OTQ5ZTIzYzc0NWVmNTk5MjlmYzMiLCJldmlkZW5jZSI6IjQ0MGY4MDQxYzcxZGJjZWRkN2FkYmI0NGY5ZWVmMmQzNTAzNDExYzBlZWIwZGIwY2EyOTU3YWE4YWIyMDllMDIiLCJwcmVpbWFnZV9zaGEyNTYiOnsidGVsZWdyYW0iOiI5YjI4YzM1NDViYTYyODYyOTI4YTZlNmViM2RlOGIwZWExYTc1OTgyYmNkYWI0Yjc5MGRjZjcwMjNiMjZiYzUxIiwibWF4IjoiOGI2YmRkNWQ1YzMxMTM5M2RiZjFmNWM4YmRhNjA1YjVhYjc2YjA0ZjgwNTdhMTE1OTNmZmMyOWJlOWEyOTk0OCIsImFsbCI6Ijg4ZTk2YWJlNDc5NWY1MWJiZDU1MDNhYjQyNWY1NGM5MzkyOWNkYzBhYTA3OTkwN2RkYmIzNjdiZGI5YWE1N2QifSwiZmlsZXNfc2hhMjU2Ijp7InRlbGVncmFtIjoiOWIyOGMzNTQ1YmE2Mjg2MjkyOGE2ZTZlYjNkZThiMGVhMWE3NTk4MmJjZGFiNGI3OTBkY2Y3MDIzYjI2YmM1MSIsIm1heCI6IjUzZDlmZDg4NTdhZTQ2NDA2YTAwNGQ3NGQ4MGJkYmVhZGI1NzcwNzEwMDk0NzBjOGFmNTZlOTA4NGJlY2ZmYTMiLCJhbGwiOiJmNjNiMzkwYWE5NDdlMDY1ODY4NmU4YjNlOTBhZDVlZmU4YzA4NTI4MzhjYTE1ODdiMTUzZDkyZTQ2ZjFjM2M3In19',true),true,32,JSON_THROW_ON_ERROR));
