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
function max2PriceIdle($stream,array $ids):array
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
    // Keep every protected or ambiguous outcome on the original byte sequence.
    // These are not new publications and never clear state in the PRICE journal.
    $hold=[];
    foreach($ids as $id=>$rule){
        $tv=(int)substr($id,4);
        need($tv>0&&$id==='max_'.$tv,'bad_max_identifier');
        if($tv===1589)$hold[$id]='map_review';
        elseif(in_array($tv,[630,1582,66860,68661],true))$hold[$id]='prior_recovery';
        elseif(isset($last['holds'][$tv])||isset($last['tv'.$tv.'_hold']))$hold[$id]='held';
        elseif(isset($last['telegram_pending'][$tv]))$hold[$id]='pending';
    }
    return $hold;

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


/** MAX XML only. A digest pair per eligible offer binds the reviewed render.
 * No contact, price lookup, channel update, or journal mutation is permitted.
 */
function expiredBlock(string $block,array $target,int $asOf):string
{
    [$why,$from,$to]=$target;
    need(strlen($block)<32768&&hash('sha256',$block)===$from,'different_source_block');
    $fields='~        <price>[1-9][0-9]{0,8}(?:\.[0-9]{1,2})?</price>\n        <currencyId>RUB</currencyId>\n~D';
    $text='~\n\n💰 От [0-9 ,]+ ₽ за двоих\n✈️ Вылет из Москвы (\d{2}\.\d{2}\.\d{4}) · (?:[5-9]|1[0-4]) ночей'
        .'\n👥 2 взрослых\n🛏 [^\r\n<]+\n🍽 [^\r\n<]+\nЦена найдена мониторингом (\d{2}\.\d{2}\.\d{4}, \d{2}:\d{2}) МСК\.'
        .' Стоимость и наличие могут измениться\.(?=\n\n)~u';
    need(preg_match($text,$block,$m)===1,'unexpected_price_layout');
    $tz=new DateTimeZone('Europe/Moscow');
    $go=DateTimeImmutable::createFromFormat('!d.m.Y',$m[1],$tz);
    $seen=DateTimeImmutable::createFromFormat('!d.m.Y, H:i',$m[2],$tz);
    need($go&&$go->format('d.m.Y')===$m[1]&&$seen&&$seen->format('d.m.Y, H:i')===$m[2]
        &&$seen<$go&&$seen->getTimestamp()<=$asOf&&$asOf<=time(),'bad_observation');
    need($go->getTimestamp()<=$asOf ? $why==='departed_or_today' :
        ($why==='older_36h'&&$asOf-$seen->getTimestamp()>=129659),'still_current');
    $clean=preg_replace($fields,'',$block,-1,$n);
    need(is_string($clean)&&$n===1,'unexpected_amount');
    $clean=str_replace($m[0],'',$clean,$count);
    need($count===1&&hash('sha256',$clean)===$to&&!preg_match('/<price>|currencyId|💰|Цена найдена мониторингом|₽/u',$clean),'unreviewed_result');
    return $clean;
}

function expiryTransform(array $before,array $m,array $hold):array
{
    $routes=array_map('offerIndex',$before);
    validateUnion($routes,1589,1330);
    $out=$before;$byId=[];
    foreach(MAX2_WRITE as $feed){
        $n=preg_match_all('~<offer id="(max_[1-9][0-9]*)">.*?</offer>~s',$before[$feed],$matches,PREG_SET_ORDER);
        need($n===1330,'max_count_changed');
        foreach($matches as $row){
            need(!isset($byId[$feed][$row[1]]),'duplicate_max_block');
            $byId[$feed][$row[1]]=$row[0];
        }
    }
    need($byId['max']==$byId['all'],'max_all_mismatch');
    $diff=[];
    foreach($m['candidates']as $id=>$rule){
        need(isset($byId['max'][$id]),'target_absent');
        $in=$byId['max'][$id];
        $outBlock=expiredBlock($in,$rule,$m['stamp']);
        if(!isset($hold[$id]))$diff[$in]=$outBlock;
    }
    need(count($diff)+count($hold)===count($m['candidates']),'target_count_changed');
    foreach(MAX2_WRITE as $feed){
        $next=strtr($before[$feed],$diff);
        need(substr_count($next,'<price>')+count($diff)===substr_count($before[$feed],'<price>')
            &&substr_count($next,'<currencyId>')+count($diff)===substr_count($before[$feed],'<currencyId>')
            &&strtr($next,array_flip($diff))===$before[$feed],'reverse_failed');
        $out[$feed]=$next;
    }
    need(array_map('offerIndex',$out)===$routes&&$out['telegram']===$before['telegram'],'links_changed');
    return $out;
}

function expiryProof(array $proof):void{
    window();
    need(hash('sha256',json_encode($proof,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR))===PROOF_SHA
        &&$proof['app']===APP_HEAD&&$proof['price']===PRICE&&$proof['from']===FROM&&$proof['until']===UNTIL
        &&FROM<=time()&&time()<UNTIL&&UNTIL-FROM<=940&&intdiv(FROM+30,900)===intdiv(UNTIL,900)
        &&UNTIL%900<=890&&preg_match('/\Acommercial-channel-hotel-feeds-[0-9]{8}-max2-expiry-[0-9a-f]{16}\z/D',$proof['operation'])===1,
        'proof_invalid');
    foreach($proof['pins']as $name=>$sha){
        $file=APP.'/'.$name;
        need(realpath($file)===$file&&!is_link($file)&&is_file($file)&&hash_file('sha256',$file)===$sha,'protected_source_changed');
    }
}
function expiryRun(array $m,array $gate,?array $approved):void
{
    $phase='admission';$timer=$editor=null;
    try{
        $readOnly=MODE==='inspect';
        need($readOnly===($approved===null)&&($readOnly||MODE==='apply'),'unexpected_mode');
        appCheck();expiryProof($gate);
        need(hash('sha256',json_encode($m,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR))===XML_SCOPE
            &&$m['schema']===1&&$m['stamp']<=time()&&time()-$m['stamp']<=900
            &&count($m['candidates'])>0&&count($m['candidates'])<=150,'plan_changed');
        $class=APP.'/services/PromotedHotelPriceWriter.php';
        need(realpath($class)===$class&&!is_link($class)&&hash_file('sha256',$class)===PRICE_WRITER,'writer_changed');
        require_once $class;
        $phase='mutex';
        $clock='/var/www/anytoour/data/hotel-price-monitor/timer.lock';
        $journal=OPS.'/monitor-price-after-collection-v1.jsonl';
        $timer=acquire($clock,LOCK_SH);$editor=acquire($journal,LOCK_EX);
        xmlLock($timer,$clock);xmlLock($editor,$journal);
        $hold=max2PriceIdle($editor,$m['candidates']);$price=max2Price();
        $dir=OPS.'/'.$gate['operation'];
        need(realpath(OPS)===OPS&&!is_link(OPS)&&!file_exists($dir)&&!is_link($dir),'reconcile_attempt_first');
        need(xmlReceipt($gate['prior']['operation'])==$gate['prior'],'prior_changed');
        $phase='preimages';$dest=max2Files();$identity=array_map('xmlIdentity',$dest);
        $before=array_map('bytes',$dest);
        need(max2Hashes($before)==$m['before']&&$identity===array_map('xmlIdentity',$dest),'inputs_changed');
        max2CheckPublic($m['before']);
        $phase='render';
        $after=expiryTransform($before,$m,$hold);
        $plan=['operation'=>$gate['operation'],'stage'=>'expire_max_price','rollback'=>false,'app'=>APP_HEAD,
            'price'=>PRICE,'terminal'=>$price,'scope'=>XML_SCOPE,'evidence'=>PROOF_SHA,'held'=>$hold,
            'target_count'=>count($m['candidates'])-count($hold),'preimage_sha256'=>max2Hashes($before),
            'files_sha256'=>max2Hashes($after),'after_counts'=>array_map(static fn(string $s):int=>count(offerIndex($s)),$after)];
        $guard=static function(array $installed=[],array $after=[])use($price,$dest,$before,$timer,$editor,$gate,$identity,$clock,$journal,$hold,$m):void {
            expiryProof($gate);appCheck();xmlLock($timer,$clock);xmlLock($editor,$journal);
            need(max2PriceIdle($editor,$m['candidates'])===$hold&&max2Price()===$price,'price_state_changed');
            foreach($installed as $key=>$observed){$identity[$key]=$observed;$before[$key]=$after[$key];}
            need(max2Files()===$dest&&array_map('xmlIdentity',$dest)===$identity&&array_map('bytes',$dest)===$before,'guard_failed');
        };
        $guard();
        if(!$readOnly){
            $phase='commit';
            need($approved===$plan&&$plan['target_count']>0&&time()+180<UNTIL,'inspection_changed_or_too_late');
            max2Commit($dest,$before,$after,$dir,$plan,$guard,'max2CheckPublic');
        }
        echo json_encode(['ok'=>true,'state'=>$readOnly?'ready':'verified','mode'=>MODE,'plan'=>$plan,
            'posts_sent'=>0,'supplier_searches'=>0,'telegram_writes'=>0,'xml_files_written'=>$readOnly?0:2],
            JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
    }catch(Throwable $e){
        $msg=$e instanceof RuntimeException&&preg_match('/\A[a-z][a-z0-9_]{0,80}\z/D',$e->getMessage())?$e->getMessage():'unexpected_error';
        echo json_encode(['ok'=>false,'phase'=>$phase,'reason'=>$msg],JSON_THROW_ON_ERROR)."\n";exit(1);
    }finally{if(is_resource($editor))fclose($editor);if(is_resource($timer))fclose($timer);}
}

const APP_HEAD='c2e5d32ebb7c099b2cb77e7a40903ac1560c2472';
const PRICE='7a5d6b34efe6f8a2ba12ccc6bfb472dcb5acdd742aa08922578f5af4ca8b372e';
const PRICE_WRITER='569eef9195381dcbdbad3355db64922696687ead650d4cb1b0e96028c12c0e80';
const FROM=1797875105;
const UNTIL=1797875990;
const PROOF_SHA='d4fe33fd3c00bbad4340e704f73334d3872feaa5a4aaae22f68642a8327f6c25';
const XML_SCOPE='189da2a6b17cb4af761c4de3b8856e775cd1af0026b009497f57642bb8c8f07a';
const MODE='apply';
expiryRun(json_decode(base64_decode('eyJzY2hlbWEiOjEsInN0YW1wIjoxNzk3ODc1MTM1LCJiZWZvcmUiOnsidGVsZWdyYW0iOiI1ODE3OWU5NjA0MDBlMzQwMDk5NTE5ZmU5YTkxNzVlNWIwNzg4MzY1NDFiMjk5NDc4ZWI0ODRjYzRmMjRlMmQ4IiwibWF4IjoiOTA5NzkxOTc5MGI5ZTYyMTBmOTEwOGYxZGZjZDg1Y2MwYTEyMTZkZThiYTAwODFmMTkzNmE0ZDY4YzYyMTU0MCIsImFsbCI6IjI5NTZlM2JmYjA4MzM5MTliN2VhYjY5YzEzMjQ3MDIzMjJlY2ZjZjM1YmYyMWRmZTFmZDczMzk1OWJkNTBlNzQifSwiYWZ0ZXIiOnsidGVsZWdyYW0iOiI1ODE3OWU5NjA0MDBlMzQwMDk5NTE5ZmU5YTkxNzVlNWIwNzg4MzY1NDFiMjk5NDc4ZWI0ODRjYzRmMjRlMmQ4IiwibWF4IjoiMDljZWYyYzc5MzRmZGYwOTY4MjljMjYxM2ZlMDMxMzIxMWM1N2Q0NzM1ZGVhMTEzYjQ5NWI1YTM0OWM2NmQ2NiIsImFsbCI6IjYxNmY0ODJlMzAyMGM1NGQ5MjY1NDVjYTgwMDZjN2Q0Yjg1NDU4OTQ2NTE4Nzk4OWUxMzQyOWE0ZTNmYWI0MTAifSwiY2FuZGlkYXRlcyI6eyJtYXhfMTE4MzYiOlsib2xkZXJfMzZoIiwiZjViOGNhN2RkMzQ4YzBlNjU3NjViMzA2ZWRmYzgzMzgxOTFkODZiNGU4OWY3NWEyMWI2NGM5ZjBjYzZkNjIwZSIsImY3NDk3YmViNzA0OTMwOGZmMDQ1ODFlODc1N2RhMmE0ZTQ5ODdhMTI0ZDVkNjQyM2I2ZGFjN2M2NjUzYTk2NDAiXSwibWF4XzExODcxMyI6WyJvbGRlcl8zNmgiLCI5YzFjNDhhN2ZhYTQ1YWI2OTA2N2Y1MzA4NDg5OWM4ZGE4NDg4YjRkMWJlOWY0OGQ5NTlkZWNkZGVhNDNlYTc5IiwiOTI0YzZjODk3MjNjM2VmNzZhOTQxZDVmYTA5NDk1NDdiYjFlMjBhNzVmNjZiOTEwMTQyYmQ0YmVmZjAyY2NiZCJdLCJtYXhfMTIxMTEiOlsib2xkZXJfMzZoIiwiZDgyNmM2MWIwYTA0N2IyYzBhNzhmYmEyNWU0NTIwMmYzODJjZmUzMzU2YzcxZGZiZjIwMjc2N2I3ZmYxOWYxMCIsImJlYzU2YjQwMjhiZDliOTEwODUzNzE1YjZiYjRmMzBmOGU4Nzk4ZDE3Yzg3ODBhOTIzZTI1OGJiNmEzOWQyNDYiXSwibWF4XzEyMTcwIjpbIm9sZGVyXzM2aCIsImQ5ZWQ5MDVlM2I5MjdjNDI5YmNkODUyYTY4OGMyNjE1ODEwYjhkMDAyNGYyZGQxNTU3NGI2Y2ZlMzI2YjZiZDEiLCI3ZmZjMDNiZWU0NzRjMzA1ZWVlYTgwYjMzODk3N2E1MDcyN2I0MTZlNjdhMmI5ZmE2ZDUxMzVmMTczZjk2MDNhIl0sIm1heF8xNDEzMCI6WyJkZXBhcnRlZF9vcl90b2RheSIsImJmNGFhMmI2MjYxMzhmNzU0NTE4YjBiNDY1MjYyODU0YTAxZDZiZWQ0ZDZkNjQxZDcwYWVhYjUwMWM5NjMzNDciLCIxMTk2OGQ3YTIxODU4NDU0ZmUzNDk2ZDdlYWVhYTNkYTAyZDBjOTYxYTVlNWM5N2EwNjZhM2U1N2U4MDg2M2UwIl0sIm1heF8xNDIxIjpbIm9sZGVyXzM2aCIsIjFkNTJhNjdjOWVjMjcwZTBkN2YzZDlhZjE3NzgwOTQ5NTlhZmFhMjUwNDVlYzZlZGY3Zjk2YWNmMmFlNTRiODUiLCIyMjVhNjA2YThiNjI5Yzc3YTYzOWMzOWM2NGI2ZTdiYjU2ZDc2ODZmNmY5YjFmNzc1ZTlmMWY4YzdlZDdlMjkzIl0sIm1heF8xNDc0IjpbImRlcGFydGVkX29yX3RvZGF5IiwiYjhjNWQ0MTdiZjFhYzJjNzJkNDVlMTY3ZGEwMmExMDcwYjQxMjM4ZjkzMTgyZmNhNmZmMTI0NWQ0M2Y5NzE5MSIsIjRjY2RmZTA2MzQzMDU3MTNmMWJjM2EwMzkwNmIzZmM2ZWZkZDIwYjY5MGI0MGI5NzA1N2M5OTJhYjU4Mjg4Y2IiXSwibWF4XzE1ODIiOlsiZGVwYXJ0ZWRfb3JfdG9kYXkiLCIzNmExMWY2NDRhNGFjZjQ3ODA2ZjAwYmQyMWNlZmQ4OTU5Yzk3Y2Q5YjBkYzUxNDBjMTYxMTNjOTEyYjcwM2U2IiwiNGE3NWEzMTVkNDU5NzJjYTgwZDZlY2ZhYzEzOGMwMDRjYWZkNWMwNGI4ZjNmODdjMmRjZDI0NGRmNTRlMzM1YiJdLCJtYXhfMTU4OSI6WyJvbGRlcl8zNmgiLCI5YTMwNjJjM2EyNDEwYWM2NDk1NWIzMmUwZTZiMjFlN2IxZjg4YzcyNGM0NDk2Y2M2YzRiMGFiMzFmZDEzYzljIiwiOGUwMDIwODcyNjdiMDk0ZWUxYjIwNTAxMDBkMTkyYzQ3M2ZhZDczMmExODBlOTVhNjdkZWY4NTQwMTllNWRjNCJdLCJtYXhfMTcxMiI6WyJvbGRlcl8zNmgiLCJhN2VhZjRhNjgwZGMxMmVkMmI1N2U3NDg2Y2QxMTY4NTU1ZDVmMGRmMjQ5YmI3YWY1ZDcyM2VlYWZhNDE4ZDg5IiwiMWU4Y2VkZmJiZGIwYmI0YWJkNmU4MmQxOTVkYTRkNjJiZjM2ZWI2ZWVmYTczYjc1N2FmYzM5NWQxODg5N2NkZCJdLCJtYXhfMTc0IjpbIm9sZGVyXzM2aCIsImMxOGVhYmE2N2VjNzEwODk0MjMzODhkYTM4NTVjOTJhZWYwZGY4ZTJlNmJkYjk3NTliNjkyOTdlY2EyYzMzN2YiLCJkNjQ4OTRjMWQ4ZDNiMDc1NTY3NGY0MDAwZDViYmVkYThjNmFhZmI2ZDYzYjQwMDMxZDhkNTQ4YThlZjZjMGZmIl0sIm1heF8xOTYyIjpbImRlcGFydGVkX29yX3RvZGF5IiwiZTg2NDdmOTgyNDZmMWY3ZjdkNWZhODlmNDUyZDg2OGMxNWY0OGUwYjgzMmFkMjAxNWNjZThjNmM5NzBiMTczYiIsImNhYTliY2IxODZkZTU0NGEzMzdiOTRjMzRjNjFhNDA0NTYzN2I2ZDJiMTdlNGY1Yzc1OThjZmU1NDYxNmYyMDYiXSwibWF4XzIxNDc2IjpbIm9sZGVyXzM2aCIsIjY5YjE3YWEzMmM3MDc1OWI5N2M3OGUxNzczMWI5NTk4NTljMmEwOTYwZTFmZTc5NjNkY2EyZWNmZDQyNDQwNGQiLCJjZGY3ZmE4NWM4ZjUyYjYwMGYzYjU0ZDQ2YjA2ODgzMmYyNDY1NmMxMzIxNTM5MzdjNWJhMzIwNDJjMjk3YWZlIl0sIm1heF8yMjgzNiI6WyJkZXBhcnRlZF9vcl90b2RheSIsIjA4OGNjNzU1MWIzY2YwNDY5OTBlOTVjMzhmODEzZjUwZjE5ZjEyZTMzZTk4YjE5MGNlMzRiMzVkMjYyM2QyODUiLCJjOWU2MTFkMTA3MDk4MmFhYzUyOTI3MmYxNGQ5NTljNDU0Njg4ZGU2ZjgwOTM2NTAzMWI0YTIzMTVjOTFjNTA5Il0sIm1heF8yMjk0MCI6WyJvbGRlcl8zNmgiLCI2NmRlZDkzODkxODQyODRiNTk4NmQyZWU5YmEzNjNjNjRhOTc3ZDY5MTc2N2VhNGI5MTBkNmEwM2RiZGI2NzM1IiwiOTAwNGZmNWUyNDg2MjZkMGFhMWVhZTYwNTBlMDZjZGQyY2EyNGM0OTg1MWExYjI3MGY5OWM0NTk2MDMwNzYxZiJdLCJtYXhfMjQwIjpbIm9sZGVyXzM2aCIsImI0ODJmNzE1MzFhMDBlNjVlNTdlYjU5MGJjY2UyZmIyYzY0Mjg5NWQ3YjMyYmFjOGRkYTNiNTY1ZjJlNWMxNjgiLCJhOTYzZTBhNDUxOTZhYjA4YzdmNzI1MWQ0ZDhhZGZjNWY5YzJmODdmZTFkOWNiODM3YjRjN2M0YWFhOTQ5YjE5Il0sIm1heF8yNDM2IjpbImRlcGFydGVkX29yX3RvZGF5IiwiMmFkOGVhNGY0M2M1ZDI2YzQ5Nzk5ZmVlZmQxYjAwNDJiMzQ1MDc2MTU1MjIyYjg2NDVhYzliZmY5MzgzZjIwYyIsIjBlNDY1ZWE3N2U0MTFkODEyMzA5ODI3N2ViNDRiMzE3NTA2N2NjMDA0NTFiZmY0NmMwYWYyNzEyODc1YTkwN2IiXSwibWF4XzI0NTgiOlsib2xkZXJfMzZoIiwiNDkwODBjYjYxZDc2ZGVlZTFjZGM1MTg2ZWRlZmQ0Mjk1N2E2ZTBjY2M4MjdjMmNhZjRlMjVhZWU3MTZkYmJmNCIsImE2ODdiMWY1ZDVjM2Y1ZDU4M2QwYTA2ZGUzODY3NmQ2YTI3YTg4NjY1Zjk2N2ZjYjA2MzVhMzgwNGQ5Y2M3OWMiXSwibWF4XzI1OTEiOlsiZGVwYXJ0ZWRfb3JfdG9kYXkiLCJiMGVmYzE4M2YwMDZhMzEyMjc3YzJlOGZkMjBmZTRjZDE4MWI5ZmMzYzYwZmYwNGExMTQxNDVmYWMxMjc4ZTg2IiwiNjE3YzYwOGEzMzg0YTk3ZGQyNjlmZWIzMmMxOGU5MGY1NGY4M2MxYjE3ZDEyYWFiMjc0NTVhMzZmOGIwOGYyNSJdLCJtYXhfMjY1IjpbIm9sZGVyXzM2aCIsImE2ZjQ0YmU5NzJkZmRjMmExOGU2NDU2NTM3ZDY5ZTlkYTY1NjkzMjgxYTEwZTMyZmY1NzVlODU2MWI3YzU0ZjkiLCJkYzM0ZjRjOGJkYTk4YzI3NDk1M2RjMGUyZmIwY2I5Njc3NTdkMzBkNzg1NWFiN2E3OTFmNjVhMWEwY2Y1MjBmIl0sIm1heF8yNzY0MiI6WyJkZXBhcnRlZF9vcl90b2RheSIsIjc4MjRjMzEzZDU5MDk5MDBhN2MzMzA0MTRhOTMwMWQ3OGRkN2IzOTAyNmRmYzQ4NTE1MGFhY2IwNDhmYjkzNGQiLCI3MDE2YzA1MmM4ZjJlMjg0YmEyMmZjNDQ3ZWI4YzcxN2E4NDZmMzE2NjVlZjM4NTVmMTgxOTcxMTJjZDZiMjYyIl0sIm1heF8yODMyNiI6WyJvbGRlcl8zNmgiLCI2MjRmYWVhZDI2YmM2ZDc5MGFmNDE5YTFiMDg1YmZkMGU1ZjYyMDFlOWY1YTc1ZGRkNWM5NmQxMmUzNmFjZmI2IiwiNTExYTE0NzUyZmVmMzMxNjkxMDJlYTJlYjdhODBkZGRmYTQwYTBhMWJiZjI3NjI1ZjM4YWQ2MWMxOGNkMTNhYSJdLCJtYXhfMjgzMjciOlsib2xkZXJfMzZoIiwiYmQyNTE2ODk3Y2RmNmY3ZDEwNjkyOTE1MjRjMzUwMzA1OTc5YzM2NTExN2VkN2JlYjUzNDg0ZDg0ZmQ1YjlhOSIsImI0Y2JiN2U2YzFjN2QyODI5YjE2MGI5YzRjYzdlNGIzNmYzNTZjYjFlMTdhOTBhZDM1ZWNiZDViODVhN2ZmYjQiXSwibWF4XzI4NjY4IjpbIm9sZGVyXzM2aCIsImU3Y2YyNGNiMDM1YjlhZjAyMmI4YWU4YTQzNTFkOTBjNDM1ZGU4NGRhMzZmOWU4ODQ0NTZkODhmYzczMzBiZGQiLCI5MTM5ZmNlNmM4YTQwNDBjNjNlMDMwZDE3NmI0OGE0Y2I2NTEwZjRmZjc5OWM3YWY5YTZiZGFmNDAwNDc2ZDUwIl0sIm1heF8yOTQ4IjpbImRlcGFydGVkX29yX3RvZGF5IiwiMDRmZDQ1NmRjYWQyZDg4NjljZGJjNjA1ZWEzMmY0N2E5MmY5MDkyYmM4ZDhkYjIyYTBlYThkOTJkNDg0YzA3MCIsIjIzYTY2MDk2ZWRhZWUzOGRhZTQ5Y2NmNGQ4YmYyOThmZGFkOGE4NmRmOTJjYzY4NjgwMGQ2MTdmYmViODJkM2EiXSwibWF4XzI5ODQiOlsiZGVwYXJ0ZWRfb3JfdG9kYXkiLCI1NmZmNzQ4NTdhMjA1MjRmNWVkNjI0NzZlODQ5ODEwODE1ZjUxNmIzNmZmZTU1YTdkODhlYWEyYjRlYjhjZTI4IiwiZTFkMjgwMjg3OGI0ZDliMTRlOWE5YTUyNGU2NDUwZGIyZWRhMThiMzc2Y2U1YWJiZGFiNjdjZTM2OTI5OTc2ZSJdLCJtYXhfMzQyIjpbImRlcGFydGVkX29yX3RvZGF5IiwiNjJmMTJhYzNlYjM1YWE1ZGMyMWVkM2QzZDVmZjA5N2VhOWIyNzEwZTIyYTllMWU0OWNhNWU4YjgyMWQ4N2ZjNyIsIjA5MTdlYTAwNDRhYTU5NmFhMTlmNjZmNDg2YzZmMjQ5ZTQwMzM3MmE5ZTg0YmYzZWVmYjQ0ZmY3MDQ5NGU1MjIiXSwibWF4XzM3MTY1IjpbImRlcGFydGVkX29yX3RvZGF5IiwiYTlkMTE2YTgxNGUyMDhkOTIxMmQxNWJmNjU5ZWNmOWFiYWRhMjhkMzIyMmQ5NmVlMzI3Y2QxN2Q3OThmMzAxYiIsIjQ4NWFmYjliMmUyNWZjM2FiY2EzOTZlNjYwZTQ5MmIwOWNjYTZlOTM5YmJmYTRhNDQ3Yjc5YTY5MWNhNWQ3NTMiXSwibWF4XzM3NjY4IjpbIm9sZGVyXzM2aCIsIjlmN2QyNjFiNjc5MTg1NWVhMmY1NzA5YTllMmQ3OWY0MTFlZjYzYjk4ODVlZThkNTIyNzZkMzA4MGJiMzA1ZDIiLCI4ZmYzNWFkZTA3NWM0NzE1OTI0NWZiZjY0ZWM1ZTcwZTQxNDllMjYwOGU2NmVkNGVlOTBhNTZmMTc5ZjFmZWUxIl0sIm1heF8zODYiOlsib2xkZXJfMzZoIiwiYTk5YWRkMjE5NWVhYTEyMzViMjZmNjIzNzYyNjU3NTkzMWRmNzUzOTU5ZDUyM2ZkNzhiZmFjZjAyZGUyNjMyZiIsIjBmNjk2ZTNmYjNkYmZjY2E3YTQwN2ZjYjczN2VlNzMyYmEyZjZlNWFmYjgzZDJmMTFmZmZhMWMwOGI4NzVmYWYiXSwibWF4XzQxODQiOlsib2xkZXJfMzZoIiwiNzU0NmY2NGE4MjBjYzRiNTUyNDJiZjY3YmJjZGU3MDllODU3NTBlYWFlN2RmM2QxMTM0MDE4MDJmMzQ4N2MyZCIsImIzOWM4MWQzYjQ3MDQ2MmNiMjMwNDA0YzY1YWQ1NTg5NmE5NmIwODI5YTFiODhjMDRlZTI5NGRiM2I0ZWZmMWQiXSwibWF4XzQyMzUiOlsiZGVwYXJ0ZWRfb3JfdG9kYXkiLCI0NmQzMDg3N2QyMGNhMWEyMjcwNzhjNzFlZjYzNjhlNWE5ZGViZTIyZDZhZGUxMTE4ZDcwNmY3YWU3NmRiMTM3IiwiNjMyYmJjY2VmMmRkYWE4N2RlYjA0MmU1NWQwY2U3M2M3MWIzYTU1MGEyYzJkOWY2ZGVkMTg0OGRmYzQ0YjU5OSJdLCJtYXhfNDI1MDkiOlsiZGVwYXJ0ZWRfb3JfdG9kYXkiLCIzZDJlOWFmODQ1MjI3ZjZmZGRmZGQ2NGIzOWE5OWZlYzc0YTgzYmVlZjQ1Yzg1OWRlMjZlOTZkMGNhM2MxOGJiIiwiZTI5MTQ2YThhNGQxODcxOTExN2I0MDQ3NDUyYTMxMTFkY2U5ZmNkOTJhNzAzNzliZWIzNThkOWM3YzQ0YzJhMSJdLCJtYXhfNDU0IjpbIm9sZGVyXzM2aCIsImJhZDI4OTEzN2I3ZmIzNzExZjcwNmIyNjE5ZGNjYjM0Yjc2NjBlZmIwMTQ2ZWRkNmMxYTVkZjE0NDYzOTI1MjciLCJiYjlhYTUzYjA1YTg4NDA3OTU2NWFiYTIxMTIzMzY2NDE1MDYzNGJiYTY1MTVkOTA5MzVkMTUwMTc5ZWFlOTUzIl0sIm1heF80NTQ5NiI6WyJvbGRlcl8zNmgiLCI5N2IyYzYzYjljNTAzMzQ2NDc2MDRkYTdiYTk2MzA5NTAxOGY4ZWM4ZTlmOGRhNWU5ODRkMzg3NDM3NzA1NzQ5IiwiZWVhY2VlMzU4NzgzODVlZTk0YTRmMjI5ZmZhYTQ1MTJjMDNjOWE4ZWY3MjlkMTVjMzViYTVhNmJlMTM3OTNiYSJdLCJtYXhfNDkzNDIiOlsiZGVwYXJ0ZWRfb3JfdG9kYXkiLCJkZTlkZTcyZjM1NDY4YmYwMWYyYWI3YzNmNTAxM2MwOWRiODYyZDM4ZTU1NDI2YjFjNDA1YThmMzJhZDgxM2EwIiwiNDAxZWFjZjdhOGM4MDQyYzYxNWQ4MjFjNjIxYzQ1NmY5NmIzOTNjOTFlMDY3OTIyYjI3YjJhM2E4MjViZTU1OCJdLCJtYXhfNDk3IjpbIm9sZGVyXzM2aCIsIjAzZGFiNjJmNzgwMjliMTY5MTRkNzI4OTIwYzBkOGRjN2I0NGFjMDUwYTU2YjIzZWE1ZTI5YjkzOGU2YzIwOWIiLCJhMTgyM2U5YTc1MzFiZjZhOTJlYjhkODVlZjQ5ZjExZTBjMGY4NmI0NTFjMWUzYWE3MzQ1OWMyMjE5NjU0Nzc1Il0sIm1heF81MTIiOlsib2xkZXJfMzZoIiwiZjAzODcxYmIwOTA5MjBhNWQxMzdlOTYwY2ExMGIwYjYxZDBiZDU5OWM3YTIwZjZhYjg2ZDk1MmE5ODQ3MTM1NyIsIjVhYTAzYWUwMzdhMjNhNGEwNTA1N2ViYzkwMDI1YzhhMDdkYjVhNDMyODcxYzE5NjUzMjM2YmM0Mjk5NDhmNDAiXSwibWF4XzUyMzM3IjpbImRlcGFydGVkX29yX3RvZGF5IiwiMGE2ZjgwNWM4NTU4MmVlMWU2Y2UxZWM2ZTVjOTFiMTc0MWM3MzQ3M2IxYzYxZGJhYTJmYmVhY2RmYjE1YjhhOSIsImJiYTgxMzg3ZTVmMTg0NjNiNjQ0MzllYjA2YzhhNmQwOGRkZGMwM2QwN2UyNmI3YWEwNWMzNGNkMTY2MjNiYjQiXSwibWF4XzU1OTI1IjpbIm9sZGVyXzM2aCIsIjFiYTg0OGYxYmU2ZmI1Y2FkMDM0MTYwNjMyMzlkODU5ZjJjYjQ3MDUzOTE5ZmQ4YmZiMjU2ZmRhODc0NDZkODciLCIwMWZjOGFmNGZjMDc3YjlhYTEyYWM2OGM0YzgzYTM4NDk5NTFjMDczMTc3ZDYwZWI1ZWZkNTM3ZTkyZGZlNzljIl0sIm1heF82MzAiOlsiZGVwYXJ0ZWRfb3JfdG9kYXkiLCI2NTA1NTNjNTg4NzdjODRhMDNlM2M0MzkzMGJkODMzODI0ZmNhNmU0NWM1NjQwMWFjMzdmZTM0ODVhNmFmNDRjIiwiODBkYTE1YjgyYWFmOWFlZTM4MTVkZmI2OWJlNjI1NTMzMmVmMjA0NTA3MDM3ZmNhNWIzMmEzN2IxZjMwZDlkZCJdLCJtYXhfNjQ4OTUiOlsiZGVwYXJ0ZWRfb3JfdG9kYXkiLCIwMjgyZmUwZGEwMWZhNDFiYTdhNzEzODhhMDkzMDhlZDMyZDVkZjc3N2YzZTdjOTBkYjRmZDg1NDI3M2EwYWUwIiwiNTJiYTY0OGZjMTQzMTQ0Zjc4NmQyZjYxMzYxMGEyNjkxOTY3Y2VkZDM2ZjJiMWIzMDE2NDI0MzhiMjNhMTFkMCJdLCJtYXhfNjQ5MTgiOlsib2xkZXJfMzZoIiwiMDFlNDMwZTUzMDlmOTA2M2RmNTI2NGNjNzEwNzFmYmJhY2M3MWUwYTMzYWM4OWJkYzk2NDUwNmIwZGJmZGYyZSIsIjE0Nzc2MDAxZGI5ZDdmMTBlZWM3MGVmNDJjY2Y4ZTNlYmE4YjE0NzE2NDg5NTMyNzllMTFhYWQxNjRjMWMwMTYiXSwibWF4XzY2MCI6WyJvbGRlcl8zNmgiLCJkNTQwOTI5OTA1ZTBmZmQ4ODIyM2MzMzdiODc3MTI1YmJmYzAyNTdhOTYzZDY4MTU5MTFlZmZmNmUyYjQ1OTMyIiwiNjJmMWNiYjEzMmVhOTI5MDg4YmRhYzUwN2Q3ZTM4MDU4OTU1NTNiMzA1YzY3ZTQ5ODQyNjlhNTEyNTkwZDAyZiJdLCJtYXhfNjYxOTgiOlsib2xkZXJfMzZoIiwiMGMzMjYxNWQxZTBkNTlhYTE1MDlhZjc4YWI5NDMzOTgyMGMwMWMzMTQ0MWQxM2FjMDg5ODJmODMyOGVhOWZmNSIsIjdlYThhODdjM2FmYTM0NjIyYTA2NTUxMGRjODgxY2RmMmZhMTdkN2EyMWJlMTdhMzNiYzNmYTI3MTM3M2VkZDkiXSwibWF4XzY2ODYwIjpbIm9sZGVyXzM2aCIsIjFlYTU0YWI3ZDAyYmFjMmE1NTJlNDkyYWM1NzFkNjVjODEwNGFkYjZhNDVlZWFlYzYwNDBjOGRkYjg3YjI3MGYiLCI3MGNkMmViYzczY2JlZDJhYTdhNTRmMmQ0NDk1Yzk2ODk2NmM3NTI0Y2RjZGU2MmI2MDQ2OTY1Y2ZkMTUzNjhiIl0sIm1heF82Njg2MSI6WyJkZXBhcnRlZF9vcl90b2RheSIsIjVjZGVlYTNjMDRjZTJmMGY4MjcyNTNjYTBkYjJiMDUyY2JjZTI1MTNmZGI3MTViOTA5Yjk4NjAxNmJhNDM2YjEiLCIwZTNjNGViYTMwMmRjZTBmY2JjYzQ2MWQyYjM2MGY4OTQ3ZGYzNDg0ZDJiZDU5ODM0MDI3YjEyNTcxNmQ4ZTM2Il0sIm1heF82ODY2MSI6WyJkZXBhcnRlZF9vcl90b2RheSIsImM3MTNiYTViNDExYTk0MThhY2Y5MjhjMWYyNTFiYmViY2JkZDdkNGRkNDM0NjBjODljZDM4NDdmMDU5NzI3ZDMiLCI0YmFkMDMyZWM4MGJkNmYwNDliMDVlYjU2ZTU1NmEwYmY4ZGJjYTliMmMwZmM0NWU2OWYyMzU2Y2ZjNTIyNjljIl0sIm1heF82OTE3OSI6WyJvbGRlcl8zNmgiLCJlMzA1NWY2NTYxMWRjZjYxMzY0Mjk3OWY0NWE3YjlkM2Y5NTFmYjNhNTg5YjI4YzVmN2U5NThmZGUyNjZiYzY0IiwiNjMwYWU4OTcyNGZjYmE3MzM5MjhlMzkxZTViZTgyNTQwNWJjODg1ZjQ2ZTllMzFmMTg1YTk3YmU0YTE2NTgxZCJdLCJtYXhfNzMyNTciOlsib2xkZXJfMzZoIiwiYTE5Nzg5OTM0ZTZmZTA0OGUzNGZkOWJlN2M0ZjdiYTVhNWQ5ZWEwN2QwMDNjY2NhY2YyNGNlNDQ5MmU1MzBhZiIsIjQwZmNiZjA0NmQ4YzhiOWE1YWVhODI0NjU1NDRiZmM5NDNkZmZkNGI4MjQ0N2IwM2VmYTRhMmYyZmI1N2YxYTUiXSwibWF4Xzc0MjU4IjpbIm9sZGVyXzM2aCIsIjYzZGNlMWY5NjVlZTFkYjk0MDFmYjAzYjI4NDkyMTdlNDg2NzEzMjM1NWFhODM1YTRmYzE2M2YyYmYzZDNiMjMiLCI1MTcxZjRmM2I2ODg2ZGY3YTUyYTVhNTc2YzExMDczNTFlMjRmMzRjNzU2ZTFiMGUyNWIwMWM1YjNhN2ExNjI3Il0sIm1heF83NDUwMyI6WyJvbGRlcl8zNmgiLCI0OTgyOTY2ZGJmZGRjMGQ4NTU2NmQ3MmY1M2ZjZTQyYzYxNjFmZTZkMDIwZTU2NzgyMzY5NWNlNTc2ZTU1MjE0IiwiYTJlNmZiNjMyYjAwZDY3MDZkNDRjY2U1N2M5OTFhMzU3MjMwNDNmMDE2OTFhNGE3ZTRkOWYzMGMwNTNjNGQ2ZCJdLCJtYXhfNzUzNzciOlsib2xkZXJfMzZoIiwiMTlkYTA3ZDcyMWY4OGE4OGQwY2JjYTMwMWU1OThhMmNkZDg1M2UyNWQ0ZjVlN2I5OGE4NjEyOTZiYzkwZjZiOSIsIjVlYmM2YTc4YWUxMzM3MzVkMzVlNDFjM2FiYjMxMmExM2Y1YmZlMTVjNjJkNDU2ZWNjZTJlYTU4MDlmMGUxYjUiXSwibWF4Xzc4NjY5IjpbImRlcGFydGVkX29yX3RvZGF5IiwiOTIxNzc0OTkyMTc3NzY3NWZjNGJhMmU3ZjkzNzk0Nzc5OWJiOTU0YjYwMzk0ZjNkZjIzOTczNDE0MmQxMDczMCIsImQ3MWQ1NDI3NDc4OGFhMjQ3N2RjODhmOTQ5ZTNjMjliYWU1NThlYTQzYjc0MTM2M2YxODQzODJjOWY2ODM4MzIiXSwibWF4Xzc4OTciOlsiZGVwYXJ0ZWRfb3JfdG9kYXkiLCJiN2QyNzlkYjQzMDE1YzI0ZDM5NmZhMGFhOTY3ZTBhNTlkYzAxYjQ3ZDllYmFjZTg5NWM2MzI0M2QxZDc0MmU2IiwiZWJmOWZmZTY3NjYxN2ZlMmQwNDI3NjAyZmFkOTc2ZTJlMTRlMWY0MTYzMjE5NjkyZDU4ODI5ODU1MDUxNDJmYyJdLCJtYXhfNzg5OCI6WyJkZXBhcnRlZF9vcl90b2RheSIsIjc4NTZhNGE0NDE0MzJjYjM4ZTBmOGJmOGNmNzgyNjQ5MDg0NjczZjRmZjMxMjdhNGRkYTA2MWJmNDBiMWQxYzQiLCI2YTQ0NTlmOGNhYTBmZTYzMzMyNDRkYTk1OTNkODhjYmYzMTQ3YTY0NTRiZjhhMmEwMDE3OWFmMmU5ZTc2YjQ1Il0sIm1heF84MDIzMyI6WyJvbGRlcl8zNmgiLCI4YTZhYTRhMGRkZWMyOTkwMjNkNGNjYWRmMThiYzljNmYyM2U5MGFmNzNjMDEyYjQzMTYzNDRkNmY5Y2JmOTYwIiwiNGM1MzgzYzVkMjNmMjMzYzJlMWQ1YWVkY2Q5OGI3MmVhMmE0YmY3MmEzY2IyYmVhMGU5ZTBhOTgwNmM0ZmU5OSJdLCJtYXhfODEyNyI6WyJkZXBhcnRlZF9vcl90b2RheSIsIjhiNzAwNTQzNjcxNjNjNTFmNzg4NWQxMjUzMWMwM2VkMzBhMGI4OTA3YmU2YThjMDYwYTg1ZTZmNWQwNTIzMjMiLCI3NTY0OTFjNzA2NTk2ZDU4YWM3Zjc4ZDExMDFhZWU3MGVhZmVjNTQ2OTljODZhYzcwNDE2NDliNDJlMTc5ZDU5Il0sIm1heF84MjYwNiI6WyJvbGRlcl8zNmgiLCJiYzQyMTNhOTM3ZWMxNWQwZjIzNTA5Njg1MjJmZWE2ZmUxM2MxYzk5YmE5MTJlZDYzNDIzZjYxNjYyNjI1ZTdkIiwiZTE3YmQ0NGJmOTY2NDc0NjAyMTlhYzk4MzY0OGY1ZGQxYWJkNTIwNTlmZDE5OWI4OGFiZWQ0OTI0Y2M5ZDE2ZSJdLCJtYXhfODI3OTAiOlsiZGVwYXJ0ZWRfb3JfdG9kYXkiLCIyMjc2YjZlYjNlZDI4NzM5MDM4YWI4MTJhMDNiZTM5YWE1M2Q2MDRlNmQyNzRjYTc2NzRmZDhjOTdiYjA0YTExIiwiMTk1NjBmZGIyMTliOTJhMzQ5NTJkNWQ0Yzg2OGQxMzY1MmE1ODlhZGYyN2ViZjk0ZDlmNzVlZGM0ZTEwZjJhMCJdLCJtYXhfODkxOCI6WyJvbGRlcl8zNmgiLCIzM2FkYWE2YjQwZmZiZTNkNDUzYTE4ODY2MTdjMDU2NjJiY2JhYTcyZTVjNThmNmM5YjJkZTRkZjk4YTZhMjE5IiwiOGQ2MzI5YWY2NjI5ZGIyZTc2Y2FiMDNjZDk3ZjNiODkyY2Y0OWZjNjY1YTgwYzVlZTUyZjFmNDZlZTllZjBiYSJdLCJtYXhfOTMyMiI6WyJvbGRlcl8zNmgiLCJlZGIwNjJkOTdiYmU3MGQ3MmU2ZWYxYWU3YmZjYzEwNmVmYTg2MDgzNGNiMTRmYzNmMGJjMTA5YmZkMDI2M2Q5IiwiZDkzOTk2Mzk0OTk2OTBmZWZiM2JkNTMyYjAyNjk5MjZkYzg2N2MxZWFhOTY5NjNhM2JlYzg1NDk1ZDdmMWZlYSJdLCJtYXhfOTM4NSI6WyJkZXBhcnRlZF9vcl90b2RheSIsIjQwZGM2NjZkODdhM2UxM2NlOGNlNjkwNTNmNzMzMjdhOGQwNTdmNDQ0MGMzYzgyMzA0ODFlMThlOTA3MDE3NzkiLCI3NTFmODg3OTM4MDY1ZWNhODQ1M2UwOTA4OGYzZGZkYmYwNWYwZDI3YzRjYzMwNGY2M2E5MWU5NWNkMTQwNzViIl19LCJrZXB0IjpbXX0=',true),true,32,JSON_THROW_ON_ERROR),json_decode(base64_decode('eyJhcHAiOiJjMmU1ZDMyZWJiN2MwOTliMmNiNzdlN2E0MDkwM2FjMTU2MGMyNDcyIiwicHJpY2UiOiI3YTVkNmIzNGVmZTZmOGEyYmExMmNjYzZiZmI0NzJkY2I1YWNkZDc0MmFhMDg5MjI1NzhmNWFmNGNhOGIzNzJlIiwicGlucyI6eyJoYW5kbGVycy9NYXhVcGRhdGVIYW5kbGVyLnBocCI6ImMzNjI1Y2Q0YjFmZTA2NzY0NDlmYWE3NjIxYTc2Yzg2YTQyYzYyOTRhZDk0NjBjZDFmYzI0NzIxZjc2ZmZhNmIiLCJtaWdyYXRpb25zLzExOV9tYXgyX2NhdGFsb2dfZW50cmllcy5zcWwiOiI0OTllNDZkNWU1MDU4MzIwNmI2NGU0Y2RkNWM0NDZkNTk3ZTliNzFmMmU0MDVmYWE2ZDRlNWYwOGEwYzgyYWIyIiwicmVzb3VyY2VzL21heDItY29tbW9uLXYyL2NhdGFsb2ctcmVhZGVyLWFkbWlzc2lvbi5qc29uIjoiOTMwZWE5M2E2YjcxZWVmYTViZThlZDhkYmFjOTM5OTk1NGYzMmE4Yzk2MTE0MTMxMTFiOGNmNTRlMGU3N2I2MyIsInNlcnZpY2VzL01heDJDb21tb25DYXRhbG9nRXZpZGVuY2VWMi5waHAiOiIxNDJhOWZkZmMyMzkxOGI1NzFkZjAxOTNmNDc1Njc0ZWI0ZjY3OWUwMGZhOTRlZmQ4YzJhODU2MzQ4NmYyMGU2Iiwic2VydmljZXMvTWF4MkhvdGVsQ2F0YWxvZy5waHAiOiJjNmM2NzlmYTQ1N2M2OWFmNDc2ZWQ2MDJmOWVkZDc5NzM5YWI1MWI2MTYyNDY0M2RhN2NlYjk2YjkyOGY0Y2E2Iiwic2VydmljZXMvTWF4MkhvdGVsQ2F0YWxvZ1N0YXJ0LnBocCI6IjEzYmIwN2Q2MWNmZmI5OGE5MGU4NmYyOWM5ZjE2MDI1ZTk2ODk3YzgwYmJiZTI1M2E1ZjFiODIyYjZlOGIxYzciLCJzZXJ2aWNlcy9NYXgyVmFsdWVMb29rdXBQcm90b2NvbFYyLnBocCI6IjBhNjZhNDMzODZhMmFlNmU4MzBmZTA4NmM0NzFkODRmMDgzYjk3ZTdiNDBkZWU4YjIxMmE4ZTVhMGUxN2I1M2YiLCJzZXJ2aWNlcy9NYXgyVmFsdWVMb29rdXBSZXBvc2l0b3J5VjIucGhwIjoiYTA5YjUzZTY4MzVlY2ExMDM5OGU5ZDI3ZDFlYzIxOWFmMDlhYjNlMzk4MDVhMDY4MzUxOWFkMzcyNDEzZjcwOCIsIm1pZ3JhdGlvbnMvMTIwX21hbmFnZXJfZ2hvc3RfaGlzdG9yeS5zcWwiOiI4Y2ZmYjQ4ODU1NDZhM2ExZGQxMTNjMzY4Y2I4MWM1NWUwOWI3MGU3MjM1ODJkMmNiMjhjNmY0OTI5M2Q4MjRjIiwicmVzb3VyY2VzL21heDItY29tbW9uLXYyL3N1cHBsZW1lbnQtdjI2Ny5qc29uIjoiNWFmYTVkZTA0ZmQyNGU0Y2JlZjU5ZTViNGViYTY4N2UzOGY2ZGE1NDY1YzZiZDg4ZjFmYjlmNGJkM2IwZGIxZSIsImhvdGVsLXBvc3RzLW1haW4tY2hhbm5lbHMucGhwIjoiNmE0ZTljODRkM2FlOWM4ZDRiNWUyMmY1YWY4YjA3YWE3ZmFkODg5NDg2YTczODA2OGYxNjRmMzNkNzk3MDgxYSIsInNlcnZpY2VzL1Byb21vdGVkSG90ZWxQcmljZVdyaXRlci5waHAiOiI1NjllZWY5MTk1MzgxZGNiZGJhZDMzNTVkYjY0OTIyNjk2Njg3ZWFkNjUwZDRjYjFiMGU5NjAyOGMxMmMwZTgwIn0sInByaW9yIjp7Im9wZXJhdGlvbiI6ImNvbW1lcmNpYWwtY2hhbm5lbC1ob3RlbC1mZWVkcy0yMDI2MTIyMC1tYXgyLWVpZ2h0LTIxMzgxOC01MDY4MTY3ODI2MSIsInN0YWdlIjoiY2F0YWxvZzhfb25seSIsInJvbGxiYWNrIjpmYWxzZSwiYXBwIjoiNDY1NDIwMjdiZTIxNzY4NTc1NmYzNzdlMzUwMDJmOTM2MDMwNDEyNSIsInByaWNlIjoiZDVlNDg5ZTg4NzhlOGMwNDYzMGJjOGJlMGQ4YzI3YzFmNWI3NWQ1NTNmODJiOThmOTg0NTJjZGQ3OTkyMzU2NCIsInRlcm1pbmFsIjp7ImNvbGxlY3Rpb25fc3RhcnRlZF9hdCI6MTc5NzgwMDQwNSwiY29sbGVjdGlvbl9maW5pc2hlZF9hdCI6MTc5NzgwMTcyOCwiY29sbGVjdGlvbl9zaGEyNTYiOiI5NTE3MGFiZDAyNDJiMjU3MWQyNTgxMmUyOWVlNmQ5ZWI1ZDdlOGVkMmZjN2U2NGRmNjA4ODg4NTU3NWVmNDFkIn0sInRhcmdldF9jb3VudCI6OCwiaWRzIjpbIm1heF8yMjgiLCJtYXhfNTE2IiwibWF4Xzg3NyIsIm1heF8xNTU0IiwibWF4XzE2NTQiLCJtYXhfMjA3NyIsIm1heF8zNzI2IiwibWF4XzM3MzciXSwiYWZ0ZXJfY291bnRzIjp7InRlbGVncmFtIjoxNTg5LCJtYXgiOjEzMzAsImFsbCI6MjkxOX0sInNjb3BlIjoiZmVlNTM4YWRiMDM2NTMwOTM3NGVlOThlNmZkMmY4ZjMxMzllOGQzZjhiZjQ5NDllMjNjNzQ1ZWY1OTkyOWZjMyIsImV2aWRlbmNlIjoiNDQwZjgwNDFjNzFkYmNlZGQ3YWRiYjQ0ZjllZWYyZDM1MDM0MTFjMGVlYjBkYjBjYTI5NTdhYThhYjIwOWUwMiIsInByZWltYWdlX3NoYTI1NiI6eyJ0ZWxlZ3JhbSI6IjliMjhjMzU0NWJhNjI4NjI5MjhhNmU2ZWIzZGU4YjBlYTFhNzU5ODJiY2RhYjRiNzkwZGNmNzAyM2IyNmJjNTEiLCJtYXgiOiI4YjZiZGQ1ZDVjMzExMzkzZGJmMWY1YzhiZGE2MDViNWFiNzZiMDRmODA1N2ExMTU5M2ZmYzI5YmU5YTI5OTQ4IiwiYWxsIjoiODhlOTZhYmU0Nzk1ZjUxYmJkNTUwM2FiNDI1ZjU0YzkzOTI5Y2RjMGFhMDc5OTA3ZGRiYjM2N2JkYjlhYTU3ZCJ9LCJmaWxlc19zaGEyNTYiOnsidGVsZWdyYW0iOiI5YjI4YzM1NDViYTYyODYyOTI4YTZlNmViM2RlOGIwZWExYTc1OTgyYmNkYWI0Yjc5MGRjZjcwMjNiMjZiYzUxIiwibWF4IjoiNTNkOWZkODg1N2FlNDY0MDZhMDA0ZDc0ZDgwYmRiZWFkYjU3NzA3MTAwOTQ3MGM4YWY1NmU5MDg0YmVjZmZhMyIsImFsbCI6ImY2M2IzOTBhYTk0N2UwNjU4Njg2ZThiM2U5MGFkNWVmZThjMDg1MjgzOGNhMTU4N2IxNTNkOTJlNDZmMWMzYzcifX0sImZyb20iOjE3OTc4NzUxMDUsInVudGlsIjoxNzk3ODc1OTkwLCJvcGVyYXRpb24iOiJjb21tZXJjaWFsLWNoYW5uZWwtaG90ZWwtZmVlZHMtMjAyNjEyMjEtbWF4Mi1leHBpcnktZmZhYThmMGRlM2JhYWU1YiIsImFwcHJvdmFsIjoiYWFiM2Y1MzAzNmQ1ZTA4Y2MxNDUxYTg3NzJiNmFhYzFmZDg2NTk1OWZkOWJmOWIyNmY2M2ZjMmFiN2I5NzVhZSIsImluZGVwZW5kZW50IjoiMDQzYWFmY2MxNTM1NGMxZmIyYmU5OGQ1MWE4ZDcyYTcyYjYyNzA3MmZkMjc3MjUyNThkMWU3NDkzZDNmYmRkZCIsImlucHV0cyI6IjY4ZWU4Zjg5MzkxMDUxMjQ1OGYyZmY0ODA5MDY4NjY4ZGYxY2RlYTQzNDlhMmM1MGJlZjg0N2ZjMTVlYTA1MzQifQ==',true),true,32,JSON_THROW_ON_ERROR),json_decode(base64_decode('eyJvcGVyYXRpb24iOiJjb21tZXJjaWFsLWNoYW5uZWwtaG90ZWwtZmVlZHMtMjAyNjEyMjEtbWF4Mi1leHBpcnktZmZhYThmMGRlM2JhYWU1YiIsInN0YWdlIjoiZXhwaXJlX21heF9wcmljZSIsInJvbGxiYWNrIjpmYWxzZSwiYXBwIjoiYzJlNWQzMmViYjdjMDk5YjJjYjc3ZTdhNDA5MDNhYzE1NjBjMjQ3MiIsInByaWNlIjoiN2E1ZDZiMzRlZmU2ZjhhMmJhMTJjY2M2YmZiNDcyZGNiNWFjZGQ3NDJhYTA4OTIyNTc4ZjVhZjRjYThiMzcyZSIsInRlcm1pbmFsIjp7ImNvbGxlY3Rpb25fc3RhcnRlZF9hdCI6MTc5Nzg3MjQwMiwiY29sbGVjdGlvbl9maW5pc2hlZF9hdCI6MTc5Nzg3MzY4OSwiY29sbGVjdGlvbl9zaGEyNTYiOiIyMzQ3NDc1MTQ5YzQ3M2QzNzEwYTk4Yzk3MTVmYzI3YWZkZjBkMGQyNDdlODk0ZDU3MTMwZDE2YzY4ZTA5OWZmIn0sInNjb3BlIjoiMTg5ZGEyYTZiMTdjYjRhZjc2MWM0ZGUzYjg4NTZlNzc1Y2QxYWYwMDI2YjAwOTQ5N2Y1NzY0MmJiOGM4ZjA3YSIsImV2aWRlbmNlIjoiZDRmZTMzZmQzYzAwYmJhZDQzNDBlNzA0ZjczMzM0ZDM4NzJmZWFhNWE0YWFhZTIyZjY4NjQyYTgzMjdmNmMyNSIsImhlbGQiOnsibWF4XzExODM2IjoiaGVsZCIsIm1heF8xMjExMSI6ImhlbGQiLCJtYXhfMTQyMSI6ImhlbGQiLCJtYXhfMTQ3NCI6ImhlbGQiLCJtYXhfMTU4MiI6InByaW9yX3JlY292ZXJ5IiwibWF4XzE1ODkiOiJtYXBfcmV2aWV3IiwibWF4XzE3MTIiOiJoZWxkIiwibWF4XzE3NCI6ImhlbGQiLCJtYXhfMTk2MiI6ImhlbGQiLCJtYXhfMjE0NzYiOiJoZWxkIiwibWF4XzIyOTQwIjoiaGVsZCIsIm1heF8yNDAiOiJoZWxkIiwibWF4XzI0MzYiOiJoZWxkIiwibWF4XzI0NTgiOiJoZWxkIiwibWF4XzI1OTEiOiJoZWxkIiwibWF4XzI3NjQyIjoiaGVsZCIsIm1heF8yODMyNiI6ImhlbGQiLCJtYXhfMjgzMjciOiJoZWxkIiwibWF4XzM0MiI6ImhlbGQiLCJtYXhfMzcxNjUiOiJoZWxkIiwibWF4XzM3NjY4IjoiaGVsZCIsIm1heF8zODYiOiJoZWxkIiwibWF4XzQxODQiOiJoZWxkIiwibWF4XzQ1NDk2IjoiaGVsZCIsIm1heF80OTM0MiI6ImhlbGQiLCJtYXhfNDk3IjoiaGVsZCIsIm1heF81MTIiOiJoZWxkIiwibWF4XzUyMzM3IjoiaGVsZCIsIm1heF81NTkyNSI6ImhlbGQiLCJtYXhfNjMwIjoicHJpb3JfcmVjb3ZlcnkiLCJtYXhfNjQ4OTUiOiJoZWxkIiwibWF4XzY2MCI6ImhlbGQiLCJtYXhfNjYxOTgiOiJoZWxkIiwibWF4XzY2ODYwIjoicHJpb3JfcmVjb3ZlcnkiLCJtYXhfNjY4NjEiOiJoZWxkIiwibWF4XzY4NjYxIjoicHJpb3JfcmVjb3ZlcnkiLCJtYXhfNjkxNzkiOiJoZWxkIiwibWF4XzczMjU3IjoiaGVsZCIsIm1heF83NDI1OCI6ImhlbGQiLCJtYXhfNzQ1MDMiOiJoZWxkIiwibWF4Xzc1Mzc3IjoiaGVsZCIsIm1heF84MDIzMyI6ImhlbGQiLCJtYXhfODEyNyI6ImhlbGQiLCJtYXhfODI2MDYiOiJoZWxkIiwibWF4XzgyNzkwIjoiaGVsZCIsIm1heF84OTE4IjoiaGVsZCIsIm1heF85MzIyIjoiaGVsZCIsIm1heF85Mzg1IjoiaGVsZCJ9LCJ0YXJnZXRfY291bnQiOjE1LCJwcmVpbWFnZV9zaGEyNTYiOnsidGVsZWdyYW0iOiI1ODE3OWU5NjA0MDBlMzQwMDk5NTE5ZmU5YTkxNzVlNWIwNzg4MzY1NDFiMjk5NDc4ZWI0ODRjYzRmMjRlMmQ4IiwibWF4IjoiOTA5NzkxOTc5MGI5ZTYyMTBmOTEwOGYxZGZjZDg1Y2MwYTEyMTZkZThiYTAwODFmMTkzNmE0ZDY4YzYyMTU0MCIsImFsbCI6IjI5NTZlM2JmYjA4MzM5MTliN2VhYjY5YzEzMjQ3MDIzMjJlY2ZjZjM1YmYyMWRmZTFmZDczMzk1OWJkNTBlNzQifSwiZmlsZXNfc2hhMjU2Ijp7InRlbGVncmFtIjoiNTgxNzllOTYwNDAwZTM0MDA5OTUxOWZlOWE5MTc1ZTViMDc4ODM2NTQxYjI5OTQ3OGViNDg0Y2M0ZjI0ZTJkOCIsIm1heCI6IjI3NmU2YjVlNzNhNzkxZWU3Mjc4YzI0YTI2MGUyZDVhM2MzNjE0NGFlMzUxM2VlYmIwZDg0MjgyYTMzODZmMzIiLCJhbGwiOiI3ZmU1YWRkMWZlMGUyYWM4ZGZkMWI1MzcyM2Y3NDc2ZWY1ZTBjNGVjZDM2NjI5YzQ1MTg1OTBmZGRhMjMyYWVkIn0sImFmdGVyX2NvdW50cyI6eyJ0ZWxlZ3JhbSI6MTU4OSwibWF4IjoxMzMwLCJhbGwiOjI5MTl9fQ==',true),true,32,JSON_THROW_ON_ERROR));
