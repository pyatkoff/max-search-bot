<?php
declare(strict_types=1);

const PRICE_APP='/var/www/anytoour/data/www/app.anytoour.ru';
const PRICE_BASE='/var/www/anytoour/data';
const PRICE_OLD='dd4b2c4d152016490284530d95a7e23762cd5b4af92650a370e128ae81e58a39';
const PRICE_NEW='3b5aaafba1b7f3fde254b2b2f6ae8e876a53e65bbbfce749ccc13433b0dc351b';
const PRICE_APP_SHA='e7aa6930f8b39191dd74c3948fa54785a5eb1aed';
const PRICE_PENDING=[2490,2588,2610,2611,2612,2936,32322,48184,50261,64957];

function price_install_need(bool $valid,string $reason):void {
    if (!$valid) throw new RuntimeException($reason);
}

function price_install_git(array $args):array {
    $out=[]; $rc=0;
    exec('GIT_OPTIONAL_LOCKS=0 git -c core.fsmonitor=false '.implode(' ',array_map('escapeshellarg',$args)).' 2>/dev/null',$out,$rc);
    price_install_need($rc===0,'app_source_unavailable');
    return $out;
}

function price_install_lock(string $path,int $mode) {
    price_install_need(realpath($path)===$path&&!is_link($path)&&is_file($path),'shared_lock_missing');
    $f=fopen($path,'rb');
    price_install_need(is_resource($f),'shared_lock_unavailable');
    $end=hrtime(true)+45_000_000_000;
    while (!flock($f,$mode | LOCK_NB)) {
        price_install_need(hrtime(true)<$end,'shared_price_slot_busy');
        usleep(250000);
    }
    $a=fstat($f); $n=stat($path);
    price_install_need($a['ino']===$n['ino']&&$a['dev']===$n['dev'],'shared_lock_changed');
    return $f;
}

function price_install_stage(string $path,string $raw,string $dest):void {
    $stage=fopen($path,'xb');
    price_install_need(is_resource($stage),'stage_unavailable');
    try {
        price_install_need(fwrite($stage,$raw)===strlen($raw)&&fflush($stage)&&fsync($stage),'stage_short_write');
    } finally {fclose($stage);}
    price_install_need(fileowner($path)===fileowner($dest)&&filegroup($path)===filegroup($dest)
        &&chmod($path,fileperms($dest)&0777)&&hash_file('sha256',$path)===hash('sha256',$raw),'stage_integrity_changed');
}

function install_price_transferred(string $candidate,string $manifest):void {
    $renamed=false;
    try {
        price_install_need(PHP_SAPI==='cli'&&getcwd()===PRICE_APP&&realpath(PRICE_APP)===PRICE_APP,'wrong_app_directory');
        price_install_need(hash('sha256',$candidate)===PRICE_NEW,'unexpected_bundle');
        $lockTimer=price_install_lock(PRICE_BASE.'/hotel-price-monitor/timer.lock',LOCK_SH);
        $lockEditor=price_install_lock(PRICE_BASE.'/channel-post-operations/monitor-price-after-collection-v1.jsonl',LOCK_EX);
        price_install_need(price_install_git(['rev-parse','HEAD'])===[PRICE_APP_SHA]
            &&price_install_git(['status','--porcelain','--untracked-files=no'])===[],'app_runtime_changed');
        price_install_git(['merge-base','--is-ancestor','8164359eba9a633f3f25d743e534386ecffe622f','HEAD']);
        price_install_need(preg_match('/^const HOOK_RUNTIME_PINS_B64="([A-Za-z0-9+\/=]+)";$/m',$candidate,$m)===1,'bundle_runtime_pins_missing');
        $pins=json_decode(base64_decode($m[1],true),true,32,JSON_THROW_ON_ERROR);
        price_install_need(count($pins)===23&&price_install_git(array_merge(['hash-object','--'],array_keys($pins)))===array_values($pins),'app_runtime_pins_changed');
        $length=(int)fstat($lockEditor)['size'];
        price_install_need(fseek($lockEditor,max(0,$length-4000000))===0,'journal_tail_unavailable');
        $tail=stream_get_contents($lockEditor,4000000);
        price_install_need(is_string($tail)&&str_ends_with($tail,"\n"),'journal_tail_incomplete');
        $lines=explode("\n",rtrim($tail,"\n")); $last=end($lines);
        $seen=json_decode($last,true,64,JSON_THROW_ON_ERROR);
        $ids=array_map('intval',array_keys($seen['feed_batch']['pairs']??[]));sort($ids,SORT_NUMERIC);
        price_install_need($ids===PRICE_PENDING&&($seen['pending']??null)===null
            &&array_key_exists('started',$seen['feed_batch'])&&$seen['feed_batch']['started']===null,'price_recovery_state_changed');
        price_install_need(hash('sha256',$manifest)==='945b36e562ece39385012f9fa2b1abc86d1c6ccf491ace73f03bdf2f1854adf2','manifest_digest_changed');
        $rows=json_decode($manifest,true,32,JSON_THROW_ON_ERROR)['rows'];
        price_install_need(count($rows)===204,'manifest_scope_changed');
        $feedHashes=['telegram'=>'31fe7fc561c5dff02f02cb7740f1dd19b694af2dded7b954d8cd05bffbb61444',
            'all'=>'9323144788ec3da003a35c65c9b1e3cab5cbd4ed62fa5a870a868f440221a61a'];
        foreach ($feedHashes as $name=>$sha) {
            price_install_need(hash_file('sha256',PRICE_APP.'/feed/hotel-posts-'.$name.'.xml')===$sha,'public_feed_preimage_changed');
        }
        ob_start();
        try {
            require_once PRICE_APP.'/config.php';
            require_once PRICE_APP.'/services/ChannelPostRuntime.php';
            require_once PRICE_APP.'/services/ChannelPostAdminService.php';
        } finally {ob_end_clean();}
        $db=ConversationDb::connection();
        $registry=new ChannelPostRegistryService($db);
        $db->exec('START TRANSACTION READ ONLY');
        try {
            foreach ($rows as $target) {
                $post=$registry->publication($target['publication_id']);
                price_install_need(($post['state']??null)==='sent'&&($post['platform']??null)==='telegram'
                    &&($post['project_key']??null)==='anytour'&&(string)($post['channel_id']??'')==='-1001845835645'
                    &&(string)($post['external_message_id']??'')===(string)$target['mid']
                    &&($post['snapshot']['post_url']??null)===$target['target_url']
                    &&(int)($post['snapshot']['metadata']['hotel_catalog_id']??0)===$target['tvid'],'native_destination_changed');
            }
        } finally {$db->exec('ROLLBACK');}
        $dest=PRICE_BASE.'/www/anytoour.ru/data/monitor-price-hook.php';
        price_install_need(realpath($dest)===$dest&&!is_link($dest)&&is_file($dest),'publisher_path_changed');
        $old=file_get_contents($dest);
        price_install_need(is_string($old)&&hash('sha256',$old)===PRICE_OLD,'installed_publisher_changed');
        $journal=PRICE_BASE.'/channel-post-operations/install-price-204-3b5aaafb-v1';
        price_install_need(!file_exists($journal)&&!is_link($journal)&&mkdir($journal,0700),'installation_attempt_already_exists');
        price_install_need(stat($journal)['dev']===stat(dirname($dest))['dev'],'stage_filesystem_mismatch');
        price_install_stage($journal.'/previous.php',$old,$dest);
        price_install_stage($journal.'/candidate.php',$candidate,$dest);
        price_install_need(hash_file('sha256',$dest)===PRICE_OLD,'installed_publisher_changed_before_rename');
        price_install_need(rename($journal.'/candidate.php',$dest),'atomic_bundle_replace_failed');
        $renamed=true;
        price_install_need(hash_file('sha256',$dest)===PRICE_NEW,'installation_readback_uncertain');
        $receipt=['status'=>'installed','at'=>gmdate('c'),'previous_sha256'=>PRICE_OLD,'installed_sha256'=>PRICE_NEW,
          'app'=>PRICE_APP_SHA,'runtime_pins'=>count($pins),'confirmed_destination_bindings'=>count($rows),'pending_ids'=>$ids,'journal_tail_sha256'=>hash('sha256',$last),
          'provider_writes'=>0,'feeds_written'=>0,'route_writes'=>0];
        $line=json_encode($receipt,JSON_THROW_ON_ERROR)."\n";
        price_install_need(file_put_contents($journal.'/receipt.json',$line,LOCK_EX)===strlen($line),'receipt_write_uncertain');
        echo $line;
    } catch (Throwable $e) {
        echo json_encode(['status'=>$renamed?'reconcile_installation':'held_before_installation',
            'reason'=>preg_match('/\A[a-z_]+\z/D',$e->getMessage())?$e->getMessage():'unexpected_runtime_error'],JSON_THROW_ON_ERROR)."\n";
        exit(2);
    } finally {
        if (isset($lockEditor)) fclose($lockEditor);
        if (isset($lockTimer)) fclose($lockTimer);
    }
}
