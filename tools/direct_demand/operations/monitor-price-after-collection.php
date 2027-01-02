<?php
declare(strict_types=1);
// Bundled by build-monitor-price-hook.py for the existing receipt-bound publisher.
// No public handler, scheduler, supplier client, new publication or Site write.
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
ini_set('display_errors','0');ini_set('log_errors','0');
require_once __DIR__.'/monitor-price-hook-contract.php';
require_once __DIR__.'/telegram-delivery.php';
require_once __DIR__.'/monitor-price-delivery.php';
require_once __DIR__.'/monitor-price-minima.php';
require_once __DIR__.'/monitor-price-native-policy.php';
require_once __DIR__.'/monitor-price-ready-pass.php';
require_once __DIR__.'/monitor-price-journal-preparation.php';
require_once __DIR__.'/monitor-price-tv1582-manifest.php';
require_once __DIR__.'/monitor-price-tv1582-recovery.php';

function hook_need(bool $ok,string $why):void{monitor_price_require($ok,$why);}
/** Git failures must never look like an empty, clean status. */
function hook_git(array $args,string $error):string {
    $lines=[];$status=0;
    exec('GIT_OPTIONAL_LOCKS=0 git -c core.fsmonitor=false -c core.untrackedCache=false '.implode(' ',array_map('escapeshellarg',$args)).' 2>/dev/null',$lines,$status);
    hook_need($status===0,$error);return implode("\n",$lines);
}
function hook_runtime():string {
    $head=hook_git(['rev-parse','HEAD'],'hook_runtime_git_failed');
    hook_need(preg_match('/\A[a-f0-9]{40}\z/D',$head)===1
        &&hook_git(['status','--porcelain','--untracked-files=no'],'hook_runtime_git_failed')==='','hook_runtime_changed');
    hook_git(['merge-base','--is-ancestor',HOOK_ACCEPTED_BASE,'HEAD'],'hook_runtime_not_accepted_descendant');
    $pins=json_decode(base64_decode(HOOK_RUNTIME_PINS_B64,true),true,32,JSON_THROW_ON_ERROR);
    hook_need(is_array($pins)&&count($pins)===23,'hook_publishing_surface_changed');
    $hashes=explode("\n",hook_git(array_merge(['hash-object','--'],array_keys($pins)),'hook_publishing_surface_changed'));
    hook_need(count($hashes)===count($pins),'hook_publishing_surface_changed');
    foreach(array_keys($pins) as $index=>$path){
        hook_need(monitor_price_surface_blob(true,$path,$pins[$path],$hashes[$index]),'hook_publishing_surface_changed');
    }
    return $head;
}
/** Aggregate elapsed stage time, including a stage that fails. No extra I/O. */
function hook_measure(array &$out,string $stage,callable $action):mixed {
    $start=hrtime(true);
    try{return $action();}finally{
        $out['timings_ms'][$stage]=($out['timings_ms'][$stage]??0)+(int)round((hrtime(true)-$start)/1000000);
    }
}
function hook_fresh_write_permit(array &$out,callable $allow):?array {
    $permit=null;
    hook_measure($out,'writer_permit',static function()use($allow,&$permit):void{$allow($permit);});
    return $permit;
}
function hook_read(string $path,int $max=10000000):string {
    hook_need(!is_link($path)&&is_file($path)&&realpath($path)===$path&&filesize($path)<=$max,'hook_receipt_path_invalid');
    $raw=file_get_contents($path);hook_need(is_string($raw),'hook_read_failed');return $raw;
}
function hook_journal(string $op):?array {
    $typed=preg_match('/\Acommercial-monitor-price-h([1-9][0-9]*)-([a-f0-9]{64})-d[a-f0-9]{64}\z/D',$op,$match)===1;
    hook_need($typed||preg_match('/\Acommercial-monitor-price-h[1-9][0-9]*-[a-f0-9]{64}\z/D',$op)===1,'hook_operation_invalid');
    $dir='/var/www/anytoour/data/channel-post-operations/'.$op;hook_need(!is_link($dir),'hook_receipt_path_invalid');
    if(!file_exists($dir.'/receipt.jsonl')){hook_need(!$typed||(!file_exists($dir)&&!is_link($dir.'/receipt.jsonl')),'hook_journal_invalid_stop');return null;}
    if($typed){
        $child=monitor_price_reselection_read_child($op);hook_need(is_array($child)&&!isset($child['terminal'])&&is_array($child['telegram_reselection']??null)&&is_array($child['monitor_snapshot']??null),'hook_journal_invalid_stop');
        $snap=$child['monitor_snapshot'];$price=monitor_price_observation($snap,(int)$match[1],monitor_price_time($snap['generatedAt']),false);
        hook_need($price['record_id']===$match[2]&&monitor_price_reselection_identity($price,$child['telegram_reselection'])===$op,'hook_journal_invalid_stop');
        return $child;
    }
    $raw=hook_read($dir.'/receipt.jsonl');hook_need($raw!==''&&str_ends_with($raw,"\n"),'hook_incomplete_journal_stop');
    try{return monitor_hook_parse_journal($raw,$op);}catch(Throwable $e){throw new RuntimeException('hook_journal_invalid_stop',0,$e);}
}
function hook_append($lock,array $state):void {
    $raw=json_encode($state,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
    $raw=MonitorJournalWriter::physicalLine($lock,$raw);
    MonitorJournalWriter::beforeAppend($lock);
    hook_need(fseek($lock,0,SEEK_END)===0&&fwrite($lock,$raw)===strlen($raw)&&fflush($lock),'hook_journal_write_failed');
    if(function_exists('fsync'))hook_need(fsync($lock),'hook_journal_sync_failed');
    MonitorJournalWriter::appended($lock,$raw);
}
function hook_get(string $url,int $max=4000000,int $timeout=40,?string &$revision=null,?string &$telegramRevision=null,?string &$supplementRevision=null):string {
    $u=parse_url($url);hook_need(($u['scheme']??'')==='https'&&in_array($u['host']??'',['anytoour.ru','app.anytoour.ru'],true),'hook_read_host_invalid');
    $raw='';$c=curl_init($url);curl_setopt_array($c,[CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>min(10,$timeout),CURLOPT_TIMEOUT=>$timeout,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_HTTPHEADER=>['Cache-Control: no-cache'],CURLOPT_WRITEFUNCTION=>static function($c,string $chunk)use(&$raw,$max):int{if(strlen($raw)+strlen($chunk)>$max)return 0;$raw.=$chunk;return strlen($chunk);}]);
    if(func_num_args()>=4){
        $revision=$telegramRevision=$supplementRevision=null;
        curl_setopt($c,CURLOPT_HEADERFUNCTION,static function($c,string $line)use(&$revision,&$telegramRevision,&$supplementRevision):int{
            if(str_starts_with($line,'HTTP/'))$revision=$telegramRevision=$supplementRevision=null;
            if(stripos($line,'X-AnyTour-Max-Supplement-Revision:')===0){
                $supplementRevision=$supplementRevision===null?trim(explode(':',$line,2)[1]):'';
            }
            if(stripos($line,'X-AnyTour-Telegram-Revision:')===0){
                $telegramRevision=$telegramRevision===null?trim(explode(':',$line,2)[1]):'';
            }
            if(stripos($line,'X-AnyTour-Price-Revision:')===0){
                $revision=$revision===null?trim(explode(':',$line,2)[1]):'';
            }
            return strlen($line);
        });
    }
    $ok=curl_exec($c);$http=curl_getinfo($c,CURLINFO_HTTP_CODE);curl_close($c);hook_need($ok===true&&$http===200,'hook_http_read_failed');return $raw;
}
/** A transient public read may be retried without invoking the feed writer again. */
function hook_verify_public_feed(string $url,string $expected,?int $deadline):void {
    if(in_array($url,['https://app.anytoour.ru/feed/hotel-posts-max.xml',
        'https://app.anytoour.ru/feed/hotel-posts-telegram.xml',
        'https://app.anytoour.ru/feed/hotel-posts-all.xml'],true)&&monitor_price_live_feed(basename($url))){
        hook_verify_live_feed($url,$expected,$deadline??time()+40);
        return;
    }
    if($deadline===null){
        hook_need(hash('sha256',hook_get($url))===$expected,'hook_public_feed_readback_pending');
        return;
    }
    for($attempt=1;$attempt<=3;$attempt++){
        $timeout=min(12,$deadline-time()-1);
        hook_need($timeout>=1,'hook_public_feed_readback_pending');
        try {
            $contents=hook_get($url,4000000,$timeout);
        } catch(RuntimeException $error){
            if($error->getMessage()!=='hook_http_read_failed')throw $error;
            if($attempt===3||time()+$attempt+1>=$deadline){
                throw new RuntimeException('hook_public_feed_readback_pending',0,$error);
            }
            sleep($attempt);
            continue;
        }
        hook_need(hash('sha256',$contents)===$expected,'hook_public_feed_readback_pending');
        return;
    }
}
/** A new price between the two independent GETs permits a read retry only.
 * Require both the journal's exact physical bytes and the complete rendering.
 * Neither a matching HTTP header nor an unchanged static response is proof.
 */
function hook_verify_live_feed(string $url,string $expected,int $deadline,?array &$proof=null,?string &$routes=null):string {
    $proof=$routes=null;
    $pending='hook_public_feed_readback_pending';
    $file=basename($url);
    $path=getcwd().'/feed/'.$file;
    $timeout=static function()use($deadline,$pending):int {
        $limit=min(12,$deadline-time()-1);
        hook_need($limit>0,$pending);
        return $limit;
    };
    $reader=getcwd().'/services/HotelOfferFeed.php';
    $mode=monitor_price_live_mode();
    $telegram=$mode==='both'&&$file!=='hotel-posts-max.xml';
    $max=$file!=='hotel-posts-telegram.xml';
    $supplement=$max&&defined('PRICE_MAX170_ACTIVE')&&PRICE_MAX170_ACTIVE;
    // Expanded MAX reads the full READY catalogue. Its base header still
    // identifies the original MAX subset, not the Telegram revision.
    $full=$telegram||$supplement;
    // A long-running CLI cannot reload a new release of an already loaded class.
    static $loaded=null;
    hook_need($mode!=='static'&&($telegram||$max)&&($loaded===null||$loaded===$mode),$pending);
    require_once $reader;
    $loaded=$mode;
    hook_need((new \ReflectionClass(HotelOfferFeed::class))->getFileName()===$reader,$pending);
    for($attempt=1;$attempt<=3;$attempt++){
        clearstatcache(true,$path);
        $original=hook_read($path,4000000);
        hook_need(hash('sha256',$original)===$expected&&monitor_price_live_mode()===$mode,$pending);
        $revision=$telegramRevision=$supplementRevision=null;
        try{
            $public=hook_get($url,4000000,$timeout(),$revision,$telegramRevision,$supplementRevision);
            $valid=static fn($value):bool=>is_string($value)&&preg_match('/^[a-f0-9]{64}$/D',$value)===1;
            hook_need(($max?$valid($revision):$revision===null)
                &&($telegram?$valid($telegramRevision):$telegramRevision===null)
                &&($supplement?$valid($supplementRevision):$supplementRevision===null),$pending);
            $snapshot=$full?HotelOfferFeed::snapshot($timeout(),true):HotelOfferFeed::snapshot($timeout());
            hook_need($valid($snapshot['revision']??null)&&(!$full||$valid($snapshot['maxRevision']??null)),$pending);
            if(($telegram&&$telegramRevision!==$snapshot['revision'])
                ||($max&&$revision!==$snapshot[$full?'maxRevision':'revision'])
                ||($supplement&&$supplementRevision!==HotelOfferFeed::max190Revision($snapshot))){
                throw new RuntimeException('hook_public_revision_changed');
            }
            $now=time();
            hook_need(HotelOfferFeed::verify($original,$public,$file,$snapshot,$now),$pending);
            // Only the existing-post route checker needs the unpriced destinations.
            // Never replace the public bytes or their receipt with this CLI projection.
            if(func_num_args()>=5 && PRICE_ADS_PRICED_ONLY){
                $routes=HotelOfferFeed::routeXml($original,$file,$snapshot,$now);
            }
            clearstatcache(true,$path);
            hook_need($original===hook_read($path,4000000)&&monitor_price_live_mode()===$mode&&time()<$deadline,$pending);
            if(func_num_args()>=4){
                // Export evidence only after checking the whole public response and the unchanged template.
                $proof=['mode'=>$mode,'file'=>$file,'template'=>$expected,'public'=>hash('sha256',$public),
                    'max'=>$revision,'telegram'=>$telegramRevision,'at'=>gmdate('c')];
                if($supplement)$proof['supplement']=$supplementRevision;
                if($mode==='both'&&$file==='hotel-posts-all.xml')$proof['snapshot']=$snapshot;
            }
            return $public;
        }catch(Throwable $error){
            if(!in_array($error->getMessage(),['hook_http_read_failed','hook_public_revision_changed','hotel_feed_source'],true)
                ||$attempt===3||time()+$attempt+1>=$deadline)throw new RuntimeException($pending,0,$error);
            sleep($attempt);
        }
    }
}
/** Read the same retained minima locally, without public HTTPS or diagnostic queries. */
function hook_retained_source(string $url):string {
    $directory='/var/www/anytoour/data/www/anytoour.ru/data';
    foreach([$directory.'/hotel-monitor-prices-v1.php',$directory.'/db-v1.php'] as $path){
        clearstatcache(true,$path);
        hook_need(realpath($path)===$path&&!is_link($path)&&is_file($path),'hook_retained_source_path_invalid');
    }
    $prefix='https://anytoour.ru/data/hotel-monitor-prices-read-v1.php?';
    hook_need(str_starts_with($url,$prefix),'hook_retained_source_url_invalid');
    $query=substr($url,strlen($prefix));
    $code=<<<'PHP'
        require $argv[2].'/db-v1.php';
        require $argv[2].'/hotel-monitor-prices-v1.php';
        parse_str($argv[1],$request);
        $pdo=v2_data_db();
        $now=(string)$pdo->query('SELECT NOW()')->fetchColumn();
        $dbDay=substr($now,0,10);
        // The pass keeps its end date. If midnight overtook its start date,
        // move the lower bound using the same database day that validates it.
        if(($request['dateFrom']??null)===$dbDay){
            $request['dateFrom']=(new DateTimeImmutable($dbDay,new DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d');
        }
        $scope=v2_hmp_request($request,$dbDay);
        $statement=$pdo->prepare(v2_hmp_offer_sql(count($scope['tourvisorHotelIds'])));
        $statement->execute([...$scope['tourvisorHotelIds'],$scope['departureId'],$scope['dateFrom'],$scope['dateTo']]);
        $result=v2_hmp_payload($scope,$statement->fetchAll(PDO::FETCH_ASSOC),[],$now,gmdate('Y-m-d\TH:i:s\Z'),true);
        foreach($result['items'] as &$item) unset($item['coverage'],$item['diagnostic']);
        unset($item);
        echo json_encode($result,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        PHP;
    $process=proc_open(
        ['/usr/bin/timeout','--kill-after=1','12',PHP_BINARY,'-d','display_errors=0','-d','log_errors=0',
            '-r',$code,$query,$directory],
        [['file','/dev/null','r'],['pipe','w'],['file','/dev/null','w']],$pipes,$directory
    );
    hook_need(is_resource($process),'hook_http_read_failed');
    $raw=stream_get_contents($pipes[1],4000001);
    fclose($pipes[1]);
    $exit=proc_close($process);
    hook_need($exit===0&&is_string($raw)&&$raw!==''&&strlen($raw)<=4000000,'hook_http_read_failed');
    return $raw;
}
function hook_child(string $source,array $constants,?array &$failure=null):array {
    $failure=null;
    $prefix="<?php\ndeclare(strict_types=1);\n";$header='';foreach($constants as $k=>$v)$header.='const '.$k.'='.var_export($v,true).";\n";
    $script=$prefix.$header.base64_decode(HOOK_CONTRACT_B64,true)."\n".$source;
    $pipes=[];$p=proc_open([PHP_BINARY], [['pipe','r'],['pipe','w'],['pipe','w']],$pipes,getcwd(),null,['bypass_shell'=>true]);
    hook_need(is_resource($p),'hook_child_start_failed');$written=0;while($written<strlen($script)){$n=fwrite($pipes[0],substr($script,$written));hook_need(is_int($n)&&$n>0,'hook_child_input_failed');$written+=$n;}fclose($pipes[0]);
    $raw=stream_get_contents($pipes[1]);fclose($pipes[1]);$errors=stream_get_contents($pipes[2]);fclose($pipes[2]);$exit=proc_close($p);
    hook_need(is_string($raw)&&strlen($raw)<2000000,'hook_child_output_invalid');$lines=explode("\n",rtrim($raw,"\n"));$result=json_decode(end($lines),true,64,JSON_THROW_ON_ERROR);
    if($exit!==0||($result['ok']??false)!==true){
        $failure=monitor_hook_child_failure($exit,is_array($result)?$result:[]);
        throw new RuntimeException('hook_child_failed_read_original_journal');
    }return $result;
}
/** The child has exited. Append a no-write terminal only under its original lock. */
function hook_abandon_failed_preflight(string $operation,array $failure):array {
    $channelFailure=monitor_hook_channel_preflight_failure($failure);
    hook_need($channelFailure||monitor_hook_local_preflight_failure($failure),'hook_no_write_child_failure_not_admitted');
    $dir='/var/www/anytoour/data/channel-post-operations/'.$operation;$path=$dir.'/receipt.jsonl';
    hook_need(preg_match('/\Acommercial-monitor-price-h[1-9][0-9]*-[a-f0-9]{64}\z/D',$operation)===1
        &&!is_link($dir)&&realpath($dir)===$dir&&!is_link($path)&&is_file($path)&&realpath($path)===$path,'hook_no_write_journal_missing_stop');
    $journalLock=fopen($path,'r+b');hook_need(is_resource($journalLock),'hook_no_write_journal_open_failed');
    try{
        hook_need(flock($journalLock,LOCK_EX|LOCK_NB),'hook_no_write_journal_busy_stop');
        $stat=fstat($journalLock);$named=lstat($path);
        hook_need(is_array($stat)&&is_array($named)&&$stat['ino']===$named['ino']&&$stat['dev']===$named['dev']
            &&$stat['size']>0&&$stat['size']<=10000000,'hook_no_write_journal_changed_stop');
        $prefix=stream_get_contents($journalLock,10000001);hook_need(is_string($prefix)&&strlen($prefix)===$stat['size'],'hook_no_write_journal_changed_stop');
        $evidence=['preflight_error'=>$failure['error'],'child_exit_code'=>$failure['exit_code']];
        if($channelFailure)$evidence['channel_preflight']=$failure['channel_preflight'];
        $line=monitor_hook_terminal_line($prefix,$operation,gmdate('c'),
            $channelFailure?'channel_preflight_blocked_before_write':'child_preflight_failed_before_write',$evidence);
        hook_need(strlen($prefix.$line)<=10000000,'hook_no_write_journal_limit_stop');
        $terminal=monitor_hook_parse_journal($prefix.$line,$operation);
        hook_append($journalLock,json_decode($line,true,64,JSON_THROW_ON_ERROR));
        hook_need(rewind($journalLock)&&stream_get_contents($journalLock,10000001)===$prefix.$line,'hook_no_write_terminal_readback_failed');
        return $terminal;
    }finally{flock($journalLock,LOCK_UN);fclose($journalLock);}
}
/** Persist the proved stop and exit the entire pass; never turn a channel failure into a hotel hold. */
function hook_stop_channel_preflight(array &$state,$lock,array $journal,array &$out):void {
    $closed=monitor_hook_close_channel_preflight($state,$journal,time());
    hook_need($closed!==null,'hook_channel_preflight_terminal_missing_stop');hook_append($lock,$closed);$state=$closed;
    $block=$state['last_preflight_block'];$out['child_failure']=$block['child_failure'];$out['preflight_block']=$block;
    foreach(['roster_pairs','updated_pairs','unchanged_pairs','eligible_pairs','held_pairs','scanned_pairs','remaining_unscanned_pairs'] as $key)$out[$key]=$block['progress'][$key];
    $out['nightly_cycle_completed']=false;
    if($block['collector_cycle']!==null)$out['nightly_cycle']=$state['nightly_cycle'];
    throw new RuntimeException($block['child_failure']['error']);
}
/** Crash after child terminal but before global append: reconcile metadata before any new admission. */
function hook_reconcile_channel_preflight(array &$state,$lock,array &$out):void {
    $pending=$state['pending']??null;
    if(!is_array($pending)||($pending['phase']??null)!=='post_started'||!is_array($pending['child_failure']??null)
        ||!monitor_hook_channel_preflight_failure($pending['child_failure']))return;
    $journal=hook_journal($pending['operation']);
    if(!is_array($journal)||($journal['terminal']['reason']??null)!=='channel_preflight_blocked_before_write')return;
    $out['reconciled_prior_preflight']=true;hook_stop_channel_preflight($state,$lock,$journal,$out);
}
/** Original completed caption batches are read once per pass; the editor independently rechecks them. */
function hook_caption_source(array $row):array {
    static $cache=[];
    $binding=monitor_price_caption_binding($row);$source=$binding['source'];$key=$source['operation'];
    if(!isset($cache[$key])){
        $dir='/var/www/anytoour/data/channel-post-operations/'.$source['operation'];$path=$dir.'/receipt.jsonl';
        hook_need(!is_link(dirname($dir))&&!is_link($dir)&&realpath($dir)===$dir
            &&!is_link($path)&&is_file($path)&&realpath($path)===$path,'canonical_original_receipt_missing');
        $stream=fopen($path,'rb');hook_need(is_resource($stream),'canonical_original_receipt_missing');
        try{
            hook_need(flock($stream,LOCK_SH|LOCK_NB),'hook_caption_source_unresolved_stop');
            $before=fstat($stream);$named=lstat($path);
            hook_need(is_array($before)&&is_array($named)&&$before['ino']===$named['ino']&&$before['dev']===$named['dev']
                &&$before['size']>0&&$before['size']<=134217728,'hook_caption_source_incomplete_stop');
            $journal=monitor_price_caption_journal($stream,$source);
            clearstatcache(true,$path);$after=fstat($stream);$named=lstat($path);
            foreach(['ino','dev','size','mtime','ctime'] as $field)
                hook_need(($after[$field]??null)===$before[$field]&&($named[$field]??null)===$before[$field],'hook_caption_source_unresolved_stop');
            $cache[$key]=['source'=>$source,'journal'=>$journal];
        }finally{flock($stream,LOCK_UN);fclose($stream);}
    }
    hook_need($cache[$key]['source']===$source,'canonical_original_receipt_mismatch');
    return monitor_price_caption_receipts($row,$cache[$key]['journal']);
}
function hook_original_proofs(array $row,bool $telegram=false):array {
    static $manifests = [], $legacyJournals = [];
    $proofs=[];
    $legacyProofs=null;$captionProofs=null;
    if(array_key_exists('legacy_proof',$row)){
        $legacy=monitor_price_legacy_binding($row);
        $dir='/var/www/anytoour/data/channel-post-operations/'.$legacy['prior_price']['operation'];
        hook_need(!is_link(dirname($dir))&&!is_link($dir)&&realpath($dir)===$dir,'canonical_original_receipt_missing');
        $legacyProofs=monitor_price_legacy_receipts($row,$legacyJournals[$dir]??=hook_read($dir.'/receipt.jsonl'));
    }
    if(array_key_exists('caption_proof',$row))$captionProofs=hook_caption_source($row);
    foreach($telegram?['telegram']:['max','telegram'] as $platform){
        if($captionProofs!==null){$proof=$captionProofs[$platform];}elseif($legacyProofs!==null){$proof=$legacyProofs[$platform];}else{
        $dir='/var/www/anytoour/data/channel-post-operations/'.$row['original_publication_operation'];
        hook_need(!is_link($dir),'hook_original_directory_invalid');
        $path=$dir.'/'.$platform.'-'.$row['logical_id'].'-approved.json';
        $original=$manifests[$path]??=json_decode(hook_read($path,1048576),true,64,JSON_THROW_ON_ERROR);$proof=$original['receipt']??[];
        hook_need(($original['state']??'')==='confirmed'&&($original['text_sha256']??'')===$row['original_text_sha256']&&($original['photo_sha256']??'')===$row['cover_sha256']
            &&($proof['logical_id']??'')===$row['logical_id']&&(int)($proof['hotel_id']??0)===$row['hotel_id']&&($proof['platform']??'')===$platform
            &&($proof['post_url']??'')===$row['posts'][$platform]&&($proof['body_photo_button_verified']??false)===true,'hook_original_pair_mismatch');
        }
        $proofs[$platform]=$proof;
    }
    return $proofs;
}

/** Snapshot only the PRICE context. The pinned editor still reads and compares the live version. */
function hook_preload_context(array $rows,PDO $db,ChannelPostRegistryService $registry):array {
    $proofs=[];$errors=[];$ids=[];
    foreach($rows as $row){
        $tv=$row['tourvisor_hotel_id'];
        if(monitor_hook_telegram_redirect($tv)!==null)continue; // resolve the current destination at use
        try{$proofs[$tv]=hook_original_proofs($row);}
        catch(Throwable $error){$errors[$tv]=$error;continue;}
        foreach($proofs[$tv] as $proof){
            $id=(int)$proof['publication_id'];
            if($id>0)$ids[$id]=$id;
        }
    }
    $publications=[];$channels=[];
    foreach(array_chunk(array_values($ids),500) as $chunk){
        $sql="SELECT pp.id AS publication_id, pp.source_id, pp.external_message_id, pp.start_payload,
                pc.platform, pc.bot_key, pc.channel_id, p.project_key, s.source_key,
                v.id AS version_id, v.state, v.claim_token, v.claimed_at, v.snapshot_json
            FROM post_publications pp
            JOIN post_channels pc ON pc.id=pp.post_channel_id
            JOIN projects p ON p.id=pc.project_id
            JOIN conversation_sources s ON s.id=pp.source_id AND s.project_id=pc.project_id
            JOIN post_versions v ON v.id=pp.current_version_id AND v.publication_id=pp.id
            WHERE p.project_key='anytour' AND pp.id IN (".implode(',',array_fill(0,count($chunk),'?')).')';
        $query=$db->prepare($sql);
        $query->execute($chunk);
        while($p=$query->fetch(PDO::FETCH_ASSOC)){
            $channelKey=implode(':',[$p['platform'],$p['bot_key'],$p['channel_id']]);
            if(!array_key_exists($channelKey,$channels)){
                $channels[$channelKey]=$registry->channel('anytour',$p['platform'],$p['bot_key'],$p['channel_id']);
            }
            $channel=$channels[$channelKey];
            if($channel===null||(int)$p['source_id']!==(int)$channel['source_id'])continue;
            $p['channel']=$channel;
            $p['snapshot']=json_decode((string)$p['snapshot_json'],true)?:[];
            unset($p['snapshot_json']);
            $publications[(int)$p['publication_id']]=$p;
        }
    }
    return ['proofs'=>$proofs,'publications'=>$publications,'errors'=>$errors];
}

function hook_context(array $row,ChannelPostRegistryService $registry,?array $preloaded=null,bool $telegram=false,?array &$telegramJournal=null):array {
    $tv=$row['tourvisor_hotel_id'];
    if(isset($preloaded['errors'][$tv]))throw $preloaded['errors'][$tv];
    $cached=isset($preloaded['proofs'][$tv]);
    $proofs=$cached?$preloaded['proofs'][$tv]:hook_original_proofs($row,$telegram);
    $result=[];$priorJournals=[];$legacy=array_key_exists('legacy_proof',$row);$caption=array_key_exists('caption_proof',$row);
    foreach($proofs as $platform=>$proof){
        $id=(int)$proof['publication_id'];
        $p=$cached?($preloaded['publications'][$id]??null):$registry->publication($id);
        hook_need(is_array($p)&&$p['project_key']==='anytour'&&$p['platform']===$platform&&$p['state']==='sent'
            &&$p['external_message_id']===(string)$proof['message_id'],'hook_publication_changed');
        hook_route_check($platform,'registry',$row['posts'][$platform],$p['snapshot']['post_url']??null);
        if($legacy)hook_need(monitor_price_legacy_publication_matches($p,$row,$platform,ChannelPostButtonTransport::buttonUrl($p)),'existing_publication_identity_changed');
        if($caption)hook_need(monitor_price_caption_publication_matches($p,$row,$platform,ChannelPostButtonTransport::buttonUrl($p),$proof),'existing_publication_identity_changed');
        $record=$p['snapshot']['metadata']['monitor_price_record_id']??null;$prior=null;
        if($record!==null){
            hook_need(is_string($record)&&preg_match('/\A[a-f0-9]{64}\z/D',$record)===1,'hook_record_invalid');
            $operation=monitor_price_reselection_publication_operation($p,$tv,$record);
            hook_need(is_string($operation),'hook_record_invalid');
            if(!array_key_exists($operation,$priorJournals))$priorJournals[$operation]=hook_journal($operation);
            $prior=$priorJournals[$operation];
        }
        $captionAllowed=monitor_hook_telegram_caption_allowed($p,$row,$platform,$prior);
        if(!$captionAllowed&&$telegram&&$platform==='telegram'&&is_array($prior)
            &&monitor_hook_receipt_feed_binding_matches($prior['feed_binding']??null,$row)){
            // Only adapt this temporary copy's already-verified feed redirect,
            // never mutate a historical child or relax actual caption identity.
            $captionPrior=$prior;$captionPrior['feed_binding']=$row['feed_binding'];
            $captionAllowed=delivery_partial_telegram_caption_matches($p,$row,$captionPrior);
            if(!$captionAllowed){
                $lineage=delivery_same_caption_lineage_receipt($p,$row,$captionPrior,ChannelPostButtonTransport::buttonUrl($p),delivery_lineage_photo_signature($p['snapshot']));
                if($lineage!==null){
                    $q=ConversationDb::connection()->prepare('SELECT id,publication_id,state,claim_token,claimed_at,snapshot_json FROM post_versions WHERE publication_id=? AND id>=? AND id<=? ORDER BY id LIMIT 25');
                    $q->execute([$lineage['publication_id'],$lineage['from'],$lineage['to']]);$versions=[];
                    while($v=$q->fetch(PDO::FETCH_ASSOC)){$v['id']=(int)$v['id'];$v['publication_id']=(int)$v['publication_id'];$v['snapshot']=json_decode($v['snapshot_json'],true,64,JSON_THROW_ON_ERROR);unset($v['snapshot_json']);$versions[]=$v;}
                    $captionAllowed=delivery_same_caption_lineage_versions($lineage,$versions,static fn(array $s)=>delivery_lineage_photo_signature($s));
                }
            }
        }
        hook_need($captionAllowed,'hook_manual_caption_changed_hold');
        if($telegram && $platform==='telegram')$telegramJournal=$prior;
        $result[$platform]=$p;
    }return $result;
}
function hook_prepare_feed(array $journal,string $installed):array {
    $binding=$journal['feed_binding'];$binding['operation']=$journal['operation'];$binding['manifest_hash']=$journal['manifest_hash'];
    $update=monitor_price_confirmed_journal($journal,$binding,time());$at=time();$files=[];
    foreach(['hotel-posts-telegram.xml','hotel-posts-max.xml','hotel-posts-all.xml'] as $name){
        $before=hook_read(getcwd().'/feed/'.$name,4000000);
        if($journal['operation']===MONITOR_TV1582_OPERATION)monitor_tv1582_feed_before($name,$before);
        $after=monitor_price_render_feed($before,[$update],$name,$at);
        $files[]=['name'=>$name,'sha256'=>hash('sha256',$after),'bytes'=>strlen($after),'rows'=>substr_count($after,'<offer id="'),'expected_previous_sha256'=>hash('sha256',$before),'content_base64'=>base64_encode($after)];
    }
    return ['schema_version'=>3,'operation'=>monitor_hook_feed_operation($journal['operation'],gmdate('Ymd')),'files'=>$files,'generated_at'=>gmdate('Y-m-d\TH:i:s\Z',$at),'price_updates'=>[$binding]];
}

const HOOK_FEED_BATCH_SIZE = 10;

/** Move a complete editor receipt to the feed phase in the same journal append. */
function hook_stage_feed_pair(array &$state,$lock,array $journal):void {
    $pending=$state['pending'];
    $tv=$pending['tourvisor_hotel_id'];
    $binding=$journal['feed_binding']+['operation'=>$pending['operation'],'manifest_hash'=>$pending['attempt_readback']['manifest_hash']];
    monitor_price_confirmed_journal($journal,$binding,monitor_price_time($pending['at']));
    foreach($journal['posts'] as $entry)hook_need(($entry['provider_write_attempts']??null)===1,'hook_feed_batch_attempt_invalid_stop');
    $batch=$state['feed_batch']??['cycle'=>$pending['collector_cycle'],'pairs'=>[],'started'=>null];
    hook_need($batch['cycle']===$pending['collector_cycle']&&$batch['started']===null
        &&count($batch['pairs'])<HOOK_FEED_BATCH_SIZE&&!isset($batch['pairs'][$tv]),'hook_feed_batch_state_invalid_stop');
    $batch['pairs'][$tv]=['binding'=>$binding,'post_started_at'=>$pending['at'],'requires_feed55'=>$pending['requires_feed55']];
    $next=$state;$next['feed_batch']=$batch;$next['pending']=null;
    hook_append($lock,$next);
    $state=$next;
}

function hook_write_feed_batch(array $input,string $installed,?array &$failure):void {
    $raw=json_encode($input,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    hook_child(base64_decode(HOOK_WRITER_B64,true),['EXPECTED_INSTALLED_SHA'=>$installed,
        'PUBLIC_STATIC_FEED_OPERATION'=>$input['operation'],'PUBLIC_STATIC_FEED_INPUT_SHA256'=>hash('sha256',$raw),
        'PUBLIC_STATIC_FEED_INPUT_B64'=>base64_encode($raw)],$failure);
}

/**
 * Flush confirmed pairs, or read back the exact bytes of an already started
 * flush. An ambiguous writer invocation never re-enters either child.
 */
function hook_flush_feed_batch(array &$state,$lock,string $installed,array &$out,callable $allow,
    ?int $deadline,bool $recovering=false,?callable $publication=null):void {
    if(!isset($state['feed_batch']))return;
    $batch=$state['feed_batch'];
    hook_need($state['pending']===null&&count($batch['pairs'])>=1&&count($batch['pairs'])<=HOOK_FEED_BATCH_SIZE
        &&$batch['cycle']===monitor_hook_preflight_cycle_identity($state['nightly_cycle']),'hook_feed_batch_state_invalid_stop');
    $confirmed=[];$fresh=[];$deferred=[];$now=time();
    foreach($batch['pairs'] as $tv=>$pair){
        $binding=$pair['binding'];$journal=hook_journal($binding['operation']);
        hook_need(is_array($journal)&&$tv===($binding['tourvisor_hotel_id']??null),'hook_feed_batch_receipt_invalid_stop');
        $confirmed[$tv]=monitor_price_confirmed_journal($journal,$binding,monitor_price_time($pair['post_started_at']));
        if($batch['started']!==null)continue;
        if($now-monitor_price_time($confirmed[$tv]['price']['observed_at'])>=$journal['monitor_snapshot']['observationWindowHours']*3600){
            $deferred[$tv]='confirmed_posts_price_expired_before_feed';
            continue;
        }
        if($recovering){
            hook_need($publication!==null,'hook_feed_batch_current_posts_required');
            foreach($confirmed[$tv]['receipts'] as $receipt){
                $live=$publication($receipt['publication_id']);
                if(($live['state']??null)!=='sent'||(int)($live['version_id']??0)!==$receipt['version_id']
                    ||($live['external_message_id']??null)!==(string)$receipt['message_id']
                    ||($live['snapshot']['post_url']??null)!==$receipt['post_url']
                    ||hash('sha256',(string)($live['snapshot']['text']??''))!==$receipt['text_sha256']){
                    $deferred[$tv]='confirmed_post_version_changed_before_feed';
                    continue 2;
                }
            }
            $redirect=monitor_price_tv2458_recovery_binding($binding);
            if($redirect!==null){
                $canonical=$publication(4243);
                $target=$redirect['destinations']['telegram'];
                hook_need(($canonical['state']??null)==='sent'&&(int)($canonical['version_id']??0)===20085
                    &&($canonical['external_message_id']??null)==='1272'
                    &&($canonical['snapshot']['post_url']??null)===$target,'hook_tv2458_canonical_publication_changed_stop');
                foreach(['hotel-posts-telegram.xml','hotel-posts-all.xml'] as $name){
                    hook_need(monitor_hook_telegram_offer_url(hook_read(getcwd().'/feed/'.$name,4000000),'tg_2458')===$target,
                        'hook_tv2458_canonical_feed_changed_stop');
                }
                $confirmed[$tv]=monitor_price_confirmed_journal($journal,$redirect,monitor_price_time($pair['post_started_at']));
            }
            $redirect=monitor_price_tv50261_recovery_binding($binding);
            if($redirect!==null){
                $canonical=$publication(4255);
                $target=$redirect['destinations']['telegram'];
                hook_need(($canonical['state']??null)==='sent'&&(int)($canonical['version_id']??0)===22097
                    &&($canonical['external_message_id']??null)==='1725'
                    &&($canonical['snapshot']['post_url']??null)===$target
                    &&(int)($canonical['snapshot']['metadata']['hotel_catalog_id']??0)===50261,
                    'hook_tv50261_canonical_publication_changed_stop');
                foreach(['hotel-posts-telegram.xml','hotel-posts-all.xml'] as $name){
                    hook_need(monitor_hook_telegram_offer_url(hook_read(getcwd().'/feed/'.$name,4000000),'tg_50261')===$target,
                        'hook_tv50261_canonical_feed_changed_stop');
                }
                $confirmed[$tv]=monitor_price_confirmed_journal($journal,$redirect,monitor_price_time($pair['post_started_at']));
            }
            $transfer = monitor_price_pending_transfer_recovery_binding($binding);
            if ($transfer !== null) {
                $destination = $transfer['destinations']['telegram'];
                $target = monitor_hook_transferred_telegram_target($tv);
                hook_need($target !== null && $target[1] === $destination,
                    'hook_pending_transfer_target_changed');
                monitor_hook_check_transferred_telegram_target($publication($target[2]), $tv, $target);
                foreach (['hotel-posts-telegram.xml', 'hotel-posts-all.xml'] as $name) {
                    hook_need(monitor_hook_telegram_offer_url(hook_read(getcwd().'/feed/'.$name,4000000), 'tg_'.$tv) === $destination,
                        'hook_pending_transfer_feed_changed');
                }
                $confirmed[$tv] = monitor_price_confirmed_journal($journal, $transfer, monitor_price_time($pair['post_started_at']));
            }
        }
        $fresh[$tv]=$confirmed[$tv];
    }
    if($batch['started']===null&&$fresh!==[]){
        $input=hook_measure($out,'feed_prepare',static function()use($fresh,$now):array{
            $files=[];
            foreach(['hotel-posts-telegram.xml','hotel-posts-max.xml','hotel-posts-all.xml'] as $name){
                $before=hook_read(getcwd().'/feed/'.$name,4000000);
                $after=monitor_price_render_feed($before,$fresh,$name,$now);
                $files[]=['name'=>$name,'sha256'=>hash('sha256',$after),'bytes'=>strlen($after),
                    'rows'=>substr_count($after,'<offer id="'),'expected_previous_sha256'=>hash('sha256',$before),
                    'content_base64'=>base64_encode($after)];
            }
            $bindings=array_column($fresh,'binding');
            $operation=monitor_hook_feed_operation(implode("\n",array_column($bindings,'operation')),gmdate('Ymd',$now));
            return ['schema_version'=>3,'operation'=>$operation,'files'=>$files,'generated_at'=>gmdate('Y-m-d\TH:i:s\Z',$now),
                'price_updates'=>$bindings];
        });
        $permit=hook_fresh_write_permit($out,$allow);
        foreach($fresh as $tv=>$record){
            hook_need(!$batch['pairs'][$tv]['requires_feed55']||($permit['feed55_approved']??false)===true,
                'hook_feed55_scope_changed_stop');
        }
        $batch['started']=['operation'=>$input['operation'],'ids'=>array_keys($fresh),'deferred'=>$deferred,
            'files'=>array_map(static fn($file)=>array_diff_key($file,['content_base64'=>true]),$input['files'])];
        $next=$state;$next['feed_batch']=$batch;
        hook_append($lock,$next);
        $state=$next;
        $failure=null;
        $out['feed_write_batches']=($out['feed_write_batches']??0)+1;
        try{
            hook_measure($out,'feed_write',static function()use($input,$installed,&$failure):void{
                hook_write_feed_batch($input,$installed,$failure);
            });
        }catch(RuntimeException $error){
            // The pinned writer checks observation expiry before preparing any destination.
            if($error->getMessage()==='hook_child_failed_read_original_journal'
                &&($failure['exit_code']??null)===2&&($failure['error']??null)==='monitor_price_expired'){
                $next=$state;$next['feed_batch']['started']=null;
                hook_append($lock,$next);
                $state=$next;
            }
            throw $error;
        }
    }
    if($batch['started']!==null){
        hook_need(array_column($batch['started']['files'],'name')===['hotel-posts-telegram.xml','hotel-posts-max.xml','hotel-posts-all.xml']
            &&array_diff($batch['started']['ids'],array_keys($confirmed))===[],'hook_feed_batch_state_invalid_stop');
        hook_measure($out,'feed_readback',static function()use($batch,$deadline):void{
            foreach($batch['started']['files'] as $file){
                hook_need(hash('sha256',hook_read(getcwd().'/feed/'.$file['name'],4000000))===$file['sha256'],
                    'hook_feed_batch_outcome_unresolved_stop');
                hook_verify_public_feed('https://app.anytoour.ru/feed/'.$file['name'],$file['sha256'],$deadline);
            }
        });
        $deferred=$batch['started']['deferred'];
    }
    $next=$state;
    $updates=[];
    foreach($batch['started']['ids']??[] as $tv){
        $pair=$confirmed[$tv];
        $operation=$pair['binding']['operation'];$feedOperation=$batch['started']['operation'];
        $next['completed'][$tv]=['operation'=>$operation,'at'=>gmdate('c'),'feed_operation'=>$feedOperation];
        $updates[]=['tourvisor_hotel_id'=>$tv,'operation'=>$operation,'price'=>$pair['price']['price'],
            'record_id'=>$pair['price']['record_id'],'posts'=>array_values($pair['receipts']),'feed_operation'=>$feedOperation];
    }
    if($recovering&&$next['nightly_cycle']['state']==='started'){
        $next['nightly_cycle']['state']='budget_exhausted';
        $next['nightly_cycle']['finished_at']=gmdate('c');
        $next['nightly_cycle']['feed_reconciled_pairs']=count($updates);
    }
    unset($next['feed_batch']);
    hook_append($lock,$next);
    $state=$next;
    foreach($deferred as $tv=>$reason)$out['deferred'][]=['tourvisor_hotel_id'=>$tv,'reason'=>$reason];
    if($recovering){
        $out['reconciled_prior_feed_pairs']=count($updates);
        $out['reconciled_prior_feed_updates']=$updates;
    }else{
        $out['updated_pairs']+=count($updates);
        array_push($out['updates'],...$updates);
    }
    if($batch['started']!==null)$out['verified_feed_batches']=($out['verified_feed_batches']??0)+1;
}

function hook_phase_metrics(array $timings):array {
    return ['preflight_batch_ms'=>$timings['preflight_batch']??0,'admission_check_ms'=>$timings['writer_permit']??0,
        'provider_edit_ms'=>$timings['post_edit']??0,
        'feed_write_and_verify_ms'=>($timings['feed_prepare']??0)+($timings['feed_write']??0)+($timings['feed_readback']??0)];
}
/** Order publication work from the current combined feed. */
function hook_publication_order(array $rows,string $xml,DateTimeImmutable $today,int $now):array {
    $priority=[];
    hook_need(stripos($xml,'<!DOCTYPE')===false&&stripos($xml,'<!ENTITY')===false,'hook_publication_order_feed_invalid');
    $doc=new DOMDocument();$prior=libxml_use_internal_errors(true);
    try{$loaded=$doc->loadXML($xml,LIBXML_NONET);}finally{libxml_clear_errors();libxml_use_internal_errors($prior);}
    hook_need($loaded&&$doc->documentElement?->tagName==='yml_catalog','hook_publication_order_feed_invalid');
    foreach($doc->getElementsByTagName('offer') as $offer){
        $id=$offer->getAttribute('id');
        hook_need($id!==''&&!isset($priority[$id]),'hook_publication_order_feed_duplicate');
        $description=$offer->getElementsByTagName('description')->item(0)?->textContent??'';
        if(preg_match('/Вылет[^\r\n]*?(\d{2}\.\d{2}\.\d{4})/u',$description,$matches)===1){
            $departure=DateTimeImmutable::createFromFormat('!d.m.Y',$matches[1],$today->getTimezone());
            if($departure!==false&&$departure->format('d.m.Y')===$matches[1]&&$departure<$today){
                $priority[$id]=0;
                continue;
            }
        }
        $amount=$offer->getElementsByTagName('price')->item(0)?->textContent;
        if($amount===null||trim($amount)===''||(is_numeric($amount)&&(float)$amount===0.0)){
            $priority[$id]=1;
            continue;
        }
        $priority[$id]=2;
        if(preg_match('/Цена найдена мониторингом (\d{2}\.\d{2}\.\d{4}),?\s+(\d{2}:\d{2})\s+МСК/u',$description,$matches)===1){
            $stamp=$matches[1].' '.$matches[2];
            $observed=DateTimeImmutable::createFromFormat('!d.m.Y H:i',$stamp,$today->getTimezone());
            if($observed!==false&&$observed->format('d.m.Y H:i')===$stamp){
                $age=$now-$observed->getTimestamp();
                if($age>=0&&$age<36*3600)$priority[$id]=3;
            }
        }
    }
    $groups=[[],[],[],[]];
    foreach($rows as $row){
        $offers=$row['feed_binding']['offer_ids']??[];
        $rank=min($priority[$offers['max']??'']??3,$priority[$offers['telegram']??'']??3);
        $groups[$rank][]=$row;
    }
    return array_merge(...$groups);
}

/** Same saved monitor reader and identity checks for ordinary and smaller requests. */
function hook_snapshot_batch(array $ids,DateTimeImmutable $today,callable $read,bool $deferUnavailable=false):array {
    $query=['tourvisorHotelIds'=>$ids,'departureId'=>1,'dateFrom'=>$today->modify('+1 day')->format('Y-m-d'),'dateTo'=>$today->modify('first day of this month')->modify('+12 months')->modify('-1 day')->format('Y-m-d')];
    $prefix='https://anytoour.ru/data/hotel-monitor-prices-read-v1.php?';
    $url=$prefix.http_build_query($query,'','&',PHP_QUERY_RFC3986);
    try {
        $raw=$read($url);
    } catch (RuntimeException $error) {
        if (!$deferUnavailable || $error->getMessage()!=='hook_http_read_failed') throw $error;
        return array_fill_keys($ids,null);
    }
    $payload=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
    $dateFrom=$payload['scope']['dateFrom']??$query['dateFrom'];
    if($dateFrom!==$query['dateFrom']){
        hook_need($dateFrom===$today->modify('+2 days')->format('Y-m-d')
            &&($payload['scope']['dateTo']??null)===$query['dateTo'],'hook_saved_source_date_scope_changed');
        $query['dateFrom']=$dateFrom;
        $url=$prefix.http_build_query($query,'','&',PHP_QUERY_RFC3986);
    }
    $snapshots=[];
    foreach($ids as $tv)$snapshots[$tv]=monitor_hook_source($payload,$tv,$url);
    return $snapshots;
}
function hook_snapshots(array $roster,DateTimeImmutable $today,?callable $read=null,bool $deferUnavailable=false):array {
    $read??='hook_get';
    $snapshots=[];
    foreach(array_chunk(array_column($roster,'tourvisor_hotel_id'),25) as $ids){
        try{
            $snapshots+=hook_snapshot_batch($ids,$today,$read,$deferUnavailable && count($ids)<=5);
        }catch(RuntimeException $error){
            // Retry only this transport failure, once per smaller group.
            // Unavailable IDs never receive a snapshot or reach the writer.
            if($error->getMessage()!=='hook_http_read_failed'||count($ids)<=5)throw $error;
            foreach(array_chunk($ids,5) as $smaller)$snapshots+=hook_snapshot_batch($smaller,$today,$read,$deferUnavailable);
        }
    }
    return $snapshots;
}
function hook_output_and_exit(array $out,$lock=null):void {
    $out=array_replace($out,monitor_hook_result_summary($out));
    if(($out['mode']??null)==='independent_ready_publication' && ($out['ok']??false)===true && !isset($out['skipped'])){
        $out['all_pairs_applied_or_unchanged']=null;
        $out['result_status']=($out['ready_issues']??null)===[]?'completed':'partial';
    }
    if (isset($out['promoted_posts']) && $out['promoted_posts']['status'] !== 'checked_eligible'
        && $out['result_status'] === 'completed') $out['result_status'] = 'partial';
    if(is_resource($lock)){MonitorJournalWriter::finish($lock);flock($lock,LOCK_UN);fclose($lock);}
    echo 'MONITOR_POST_FEED_RESULT='.json_encode($out,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
    exit($out['ok']?0:2);
}

/** One routing index per locked pass. PRICE flushes change prices/text, never URLs. */
function hook_route_index(string $xml,?array &$amounts=null,bool $allowEmpty=false):array {
    if(func_num_args()>1)$amounts=[];
    $doc=new DOMDocument();
    hook_need($xml!=='' && stripos($xml,'<!DOCTYPE')===false && stripos($xml,'<!ENTITY')===false
        && stripos($xml,'available=')===false && @$doc->loadXML($xml,LIBXML_NONET) && $doc->documentElement?->tagName==='yml_catalog'
        && $doc->getElementsByTagName('offers')->length===1,'hook_route_xml_invalid_stop');
    $index=[];
    foreach($doc->getElementsByTagName('offer') as $offer){
        $id=$offer->getAttribute('id');
        hook_need($id!==''&&!array_key_exists($id,$index),'hook_route_xml_duplicate_stop');
        $urls=$offer->getElementsByTagName('url');
        $index[$id]=$urls->length===1?$urls->item(0)->textContent:null;
        if($amounts!==null){
            $prices=$offer->getElementsByTagName('price');
            hook_need($prices->length<=1&&$index[$id]!==null,'hook_route_xml_invalid_stop');
            if($prices->length===1)$amounts[$id]=$prices->item(0)->textContent;
        }
    }
    hook_need($allowEmpty||$index!==[],'hook_route_xml_invalid_stop');
    return $index;
}

/** Only a proven pre-write divergence gets this transient hold. Never clear a journal hold here. */
final class HookRouteMismatch extends RuntimeException {
    public function __construct(public readonly array $evidence){parent::__construct('route_mismatch_hold');}
}

function hook_route_check(string $platform,string $source,string $expected,?string $actual):void {
    hook_need($expected!=='','hook_route_binding_invalid_stop');
    if($actual===$expected)return;
    // A provider or XML may return an untrusted URL. Do not log arbitrary query strings or credentials.
    $safe=static function(?string $url):?string {
        if($url===null)return null;
        if(preg_match('~\Ahttps://[a-zA-Z0-9.-]+/[a-zA-Z0-9_./%-]{1,256}(?:\?startapp=\{yclid\}_region_\{region_id\}_campaign_\{campaign_id\}_ctx1_[A-Za-z0-9_-]{1,512})?\z~D',$url))return $url;
        return 'sha256:'.hash('sha256',$url);
    };
    throw new HookRouteMismatch(['platform'=>$platform,'source'=>$source,
        'expected_url'=>$safe($expected),'actual_url'=>$safe($actual),'write_attempts'=>0]);
}

function hook_route_feeds(array &$cache,?int $deadline,?array &$evidence=null):array {
    if($cache!==[])return $cache;
    $readbacks=[];
    $feeds=[];
    foreach(['hotel-posts-telegram.xml','hotel-posts-max.xml','hotel-posts-all.xml'] as $file){
        $timeout=$deadline===null?10:min(10,$deadline-time()-1);
        hook_need($timeout>0,'hook_route_deadline');
        try{
            $local=hook_read(getcwd().'/feed/'.$file,4000000);
            $url='https://app.anytoour.ru/feed/'.$file;
            $routes=null;
            $public=monitor_price_live_feed($file)
                ? hook_verify_live_feed($url,hash('sha256',$local),time()+$timeout+1,$readbacks[$file],$routes)
                : hook_get($url,4000000,$timeout);
        }catch(RuntimeException $e){
            throw new RuntimeException('hook_route_feed_unavailable_stop',0,$e);
        }
        $feeds['local'][$file]=hook_route_index($local);
        if($routes===null){
            $feeds['public'][$file]=$local===$public?$feeds['local'][$file]:hook_route_index($public);
            continue;
        }
        $feeds['public'][$file]=hook_route_index($public,$amounts[$file],true);
        $feeds['routes'][$file]=hook_route_index($routes,$prices);
        hook_need($amounts[$file]===$prices
            && $feeds['public'][$file]===array_intersect_key($feeds['routes'][$file],$prices),
            'hook_route_feed_unavailable_stop');
    }
    if(isset($feeds['routes'])){
        // Even when IDs or revisions stay fixed, refuse a split read across a price expiry.
        $all='hotel-posts-all.xml';$tg='hotel-posts-telegram.xml';$mx='hotel-posts-max.xml';
        hook_need(($readbacks[$all]['telegram']??null)===($readbacks[$tg]['telegram']??null)
            && ($readbacks[$all]['max']??null)===($readbacks[$mx]['max']??null),'hook_route_feed_unavailable_stop');
        foreach([$amounts,$feeds['routes']] as $view){
            hook_need(count($view)===3 && count($view[$all])===count($view[$tg])+count($view[$mx]),'hook_route_feed_unavailable_stop');
            $separate=$view[$tg]+$view[$mx];
            ksort($separate);ksort($view[$all]);
            hook_need($separate===$view[$all],'hook_route_feed_unavailable_stop');
        }
    }
    // Both the price publisher and the Telegram-only read path use these proofs.
    if(defined('PRICE_MAX170_ACTIVE')&&PRICE_MAX170_ACTIVE){
        $revision=$readbacks['hotel-posts-all.xml']['supplement']??null;
        hook_need(is_string($revision)&&($readbacks['hotel-posts-max.xml']['supplement']??null)===$revision
            &&!isset($readbacks['hotel-posts-telegram.xml']['supplement']),'hook_route_feed_unavailable_stop');
    }
    $evidence=$readbacks;
    return $cache=$feeds;
}

/** An ad destination can be a bot or a transferred post. Never substitute it for an edit target. */
function hook_route_row(array $row,array $feeds,callable $publication):array {
    $tv=$row['tourvisor_hotel_id'];
    $target=monitor_hook_transferred_telegram_target($tv);
    if(monitor_hook_telegram_redirect($tv)!==null){
        $url=$feeds['local']['hotel-posts-telegram.xml']['tg_'.$tv]??null;
        // The local binding always describes the unchanged template.
        if($target!==null||$url!==$row['feed_binding']['destinations']['telegram']){
            $row=monitor_hook_apply_telegram_redirect($row);
        }
    }
    $restored=defined('PRICE_TG_ORIGINALS') && isset(PRICE_TG_ORIGINALS[$tv]);
    if($restored){
        [$copy,$original]=PRICE_TG_ORIGINALS[$tv];
        $origin='https://t.me/any_toour/'.$original;$sealed='https://t.me/anytour/'.$copy;
        $redirect=monitor_hook_telegram_redirect($tv);
        if($redirect===null){
            // Seven historical XML-only copies have no native redirect. Check both sealed
            // maps. Keep their template on the copy, and never resolve that copy for edits.
            $xml=delivery_hotel_xml_scope()[$tv]??null;
            $ad=TelegramCopyRoster::all()[$tv]??null;
            hook_need(($ad['group']??null)==='xml' && $ad['url']===$sealed
                && ($xml['source_url']??null)===$origin && $xml['url']===$sealed
                && in_array($row['feed_binding']['destinations']['telegram']??null,[$origin,$sealed],true),
                'hook_route_binding_invalid_stop');
            $row['feed_binding']['destinations']['telegram']=$sealed;
        }else hook_need($redirect===[$origin,$sealed],'hook_route_binding_invalid_stop');
        hook_need($row['posts']['telegram']===$origin
            && $row['feed_binding']['destinations']['telegram']===$sealed,'hook_route_binding_invalid_stop');
    }
    $binding=$row['feed_binding'];
    hook_need(($binding['tourvisor_hotel_id']??null)===$tv,'hook_route_binding_invalid_stop');
    foreach(['telegram'=>'tg_','max'=>'max_'] as $platform=>$prefix){
        $id=$prefix.$tv;
        hook_need(($binding['offer_ids'][$platform]??null)===$id
            && ($binding['posts'][$platform]??null)===$row['posts'][$platform],'hook_route_binding_invalid_stop');
        foreach(['public','local'] as $copy){
            foreach(['hotel-posts-'.$platform.'.xml','hotel-posts-all.xml'] as $file){
                $expected=$restored && $platform==='telegram' && $copy==='public'
                    ? $row['posts']['telegram'] : $binding['destinations'][$platform];
                $source=$copy==='public'&&isset($feeds['routes'])?'routes':$copy;
                hook_route_check($platform,$source.'/'.$file,$expected,$feeds[$source][$file][$id]??null);
            }
        }
    }
    if($target!==null && !$restored){
        $post=$publication($target[2]);
        if(is_array($post))hook_route_check('telegram','transferred_registry',$target[1],$post['snapshot']['post_url']??null);
        monitor_hook_check_transferred_telegram_target($post,$tv,$target);
    }
    return $row;
}

function hook_route_telegram_url(string $html,string $channel,string $mid):string {
    $doc=new DOMDocument();
    hook_need(@$doc->loadHTML('<?xml encoding="UTF-8">'.$html,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING),
        'hook_route_telegram_unavailable');
    $xpath=new DOMXPath($doc);
    $posts=$xpath->query('//*[@data-post="'.$channel.'/'.$mid.'"]');
    hook_need($posts!==false&&$posts->length===1,'hook_route_telegram_unavailable');
    $links=$xpath->query('.//a[contains(concat(" ",normalize-space(@class)," ")," tgme_widget_message_date ")]/@href',$posts->item(0));
    hook_need($links!==false&&$links->length===1,'hook_route_telegram_unavailable');
    return $links->item(0)->nodeValue;
}

// A pending Telegram receipt can be read before any new route is checked.
function hook_load_telegram_reader():void {
    static $loaded=false;
    if(!$loaded){
        $reader=getcwd().'/services/PromotedHotelPriceWriter.php';
        hook_need(in_array(hook_git(['hash-object','--',$reader],'hook_runtime_changed_stop'),
        ['3f0eab4a96af1396bf45b4df6174c9514f9d4537','a2459c55163e51d28e1a01ab2c83ce3f4a15c69f'],true),
            'hook_runtime_changed_stop');
        require_once $reader;
        $loaded=true;
    }
}

function hook_route_provider_url(string $platform,array $publication):string {
    $mid=(string)$publication['external_message_id'];
    if($platform==='max'){
        hook_need(preg_match('/\Amid\.[A-Za-z0-9._-]{1,187}\z/D',$mid)===1,'hook_route_max_identity');
        $read=ChannelPostApiTransport::buttonRequest('max','GET','/messages/'.$mid,[],null);
        $message=$read['data']??null;
        hook_need(!in_array($read['http']??0,[401,403,429],true),'hook_route_provider_blocked_stop');
        hook_need(($read['transport_error']??true)===false&&($read['http']??0)===200&&is_array($message),
            'hook_route_max_unavailable');
        hook_need(($message['body']['mid']??null)===$mid && ($message['recipient']['chat_type']??null)==='channel'
            && (string)($message['recipient']['chat_id']??'')===(string)$publication['channel_id'],'hook_route_max_identity');
        hook_need(is_string($message['url']??null)&&$message['url']!=='','hook_route_max_unavailable');
        return $message['url'];
    }
    $url=$publication['snapshot']['post_url'];
    hook_need($platform==='telegram'&&preg_match('~\Ahttps://t\.me/(any_toour|anytour)/([1-9][0-9]{0,9})\z~D',$url,$match)===1
        &&$match[2]===$mid,'hook_route_telegram_identity');
    hook_load_telegram_reader();
    $html=PromotedHotelPriceWriter::publicBytes('https://t.me/s/'.$match[1].'/'.$mid);
    return hook_route_telegram_url($html,$match[1],$mid);
}

function hook_route_provider(array $row,array $context,?int $deadline):void {
    foreach(['max','telegram'] as $platform){
        $expected=$row['posts'][$platform];
        hook_need($deadline===null||time()+($platform==='max'?6:15)<$deadline,'hook_route_deadline');
        hook_route_check($platform,'provider',$expected,hook_route_provider_url($platform,$context[$platform]));
    }
    $target=$row['feed_binding']['destinations']['telegram'];
    if($target!==$row['posts']['telegram']
        && !(defined('PRICE_TG_ORIGINALS') && isset(PRICE_TG_ORIGINALS[$row['tourvisor_hotel_id']]))){
        hook_need($deadline===null||time()+15<$deadline,'hook_route_deadline');
        $post=['external_message_id'=>basename($target),'snapshot'=>['post_url'=>$target]];
        hook_route_check('telegram','provider_destination',$target,hook_route_provider_url('telegram',$post));
    }
}

/** Bind only the hotel's offer blocks; another pair can change other blocks in the same file. */
function hook_attempt_offer_hashes(string $xml, string $file, array $binding, bool $checkRoute=false): array {
    hook_need(stripos($xml,'<!DOCTYPE')===false && stripos($xml,'<!ENTITY')===false
        && str_contains($xml,'</yml_catalog>'),'hook_attempt_feed_invalid');
    $result=[];
    foreach (['max','telegram'] as $platform) {
        if ($file!=='hotel-posts-all.xml' && $file!=='hotel-posts-'.$platform.'.xml') continue;
        $id=$binding['offer_ids'][$platform]??'';
        hook_need(preg_match('/\A[A-Za-z0-9_-]+\z/D',$id)===1,'hook_attempt_feed_invalid');
        $pattern='~<offer id="'.preg_quote($id,'~').'">(?:(?!<offer\b|</offer>).)*</offer>~s';
        hook_need(preg_match_all($pattern,$xml,$matches)===1,'hook_attempt_feed_invalid');
        if($checkRoute){
            $offer=new DOMDocument();
            hook_need(@$offer->loadXML($matches[0][0],LIBXML_NONET),'hook_route_xml_invalid_stop');
            $urls=$offer->getElementsByTagName('url');
            hook_route_check($platform,'local/'.$file,$binding['destinations'][$platform],
                $urls->length===1?$urls->item(0)->textContent:null);
        }
        $result[$platform]=hash('sha256',$matches[0][0]);
    }
    return $result;
}

function hook_attempt_before(array $input, string $manifest, array $context): array {
    $binding=$input['feed_binding'];
    $posts=[];
    foreach (['max','telegram'] as $platform) {
        $p=$context[$platform];
        $text=$input['rows'][0]['channel_texts'][$platform];
        $posts[$platform]=[
            'publication_id'=>(int)$p['publication_id'],'version_id'=>(int)$p['version_id'],
            'mid'=>$p['external_message_id'],'url'=>$text['expected_post_url'],
            'old'=>$text['old_text_sha256'],'target'=>$text['new_text_sha256'],
            'photo'=>hook_attempt_photo($p['snapshot']),
            'button'=>ChannelPostButtonTransport::buttonUrl($p),
        ];
    }
    $feeds=[];
    foreach (['hotel-posts-telegram.xml','hotel-posts-max.xml','hotel-posts-all.xml'] as $file) {
        $feeds[$file]=hook_attempt_offer_hashes(hook_read(getcwd().'/feed/'.$file,4000000),$file,$binding,true);
    }
    return ['binding'=>$binding,'manifest_hash'=>$manifest,'posts'=>$posts,'before_feeds'=>$feeds];
}

function hook_attempt_photo(array $snapshot): ?array {
    $attachments=$snapshot['attachments']??[];
    $photo=$attachments[0]??[];
    $id=$photo['photo_id']??$photo['file_unique_id']??null;
    return count($attachments)===1 && ($photo['type']??null)==='image' && is_string($id) && $id!==''
        ? [$photo['provider']??null,$id] : null;
}

function hook_attempt_compare(mixed $actual, mixed $old, mixed $target): string {
    if ($actual===$old) return $actual===$target?'both':'old';
    return $actual===$target?'target':'other';
}

function hook_attempt_verified_feed_hashes(string $xml,string $file,array $binding): array {
    $hashes=hook_attempt_offer_hashes($xml,$file,$binding);
    $dom=new DOMDocument();
    hook_need(@$dom->loadXML($xml,LIBXML_NONET) && $dom->documentElement?->tagName==='yml_catalog'
        && $dom->getElementsByTagName('offers')->length===1,'hook_attempt_feed_invalid');
    return $hashes;
}

/** Telegram GET from the public copy. Match the exact message and its existing keyboard. */
function hook_attempt_telegram_caption(string $html, string $channel, string $mid, string $button,
    string $label='✈️ Узнать стоимость тура'): string {
    $dom=new DOMDocument();
    hook_need(@$dom->loadHTML('<?xml encoding="UTF-8">'.$html,LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING),'hook_attempt_telegram_read_invalid');
    $xpath=new DOMXPath($dom);
    $posts=$xpath->query('//*[@data-post="'.$channel.'/'.$mid.'"]');
    hook_need($posts!==false && $posts->length===1,'hook_attempt_telegram_read_invalid');
    $root=$posts->item(0);
    $withClass=static fn(string $class): string=>'.//*[contains(concat(" ", normalize-space(@class), " "), " '.$class.' ")]';
    $texts=$xpath->query($withClass('tgme_widget_message_text'),$root);
    $photos=$xpath->query($withClass('tgme_widget_message_photo_wrap'),$root);
    $buttons=$xpath->query($withClass('tgme_widget_message_inline_button'),$root);
    hook_need($texts->length===1 && $photos->length===1 && $buttons->length===1
        && $buttons->item(0)->getAttribute('href')===$button
        && trim($buttons->item(0)->textContent)===$label,'hook_attempt_telegram_read_invalid');
    $caption='';
    foreach ($texts->item(0)->childNodes as $node) $caption.=$dom->saveHTML($node);
    return html_entity_decode(strip_tags(preg_replace('~<br\s*/?>~i',"\n",$caption)),ENT_QUOTES | ENT_HTML5,'UTF-8');
}

/** No provider edits, registry writes or feed publishing may be reachable from this reader. */
function hook_attempt_post_readback(ChannelPostRegistryService $registry, string $platform, array $plan, string $record,
    ?int $editedVersion = null, ?int $routeUntil = null, ?array &$pages = null, ?array $observedPrior = null): string {
    $p=$registry->publication($plan['publication_id']);
    $snapshot=$p['snapshot']??[];
    hook_need(($p['project_key']??null)==='anytour' && ($p['platform']??null)===$platform
        && ($observedPrior===null ? ($p['state']??null)==='sent'
            : ($platform==='telegram' && $editedVersion===null && $routeUntil!==null && $pages===null
                && ($observedPrior['record_id']??null)===$record && $plan['old']!==$plan['target']
                && monitor_price_observed_prior($observedPrior['tourvisor_hotel_id'],$p,$observedPrior)))
        && ($p['external_message_id']??null)===$plan['mid'] && ($snapshot['post_url']??null)===$plan['url']
        && is_string($snapshot['text']??null) && $plan['button']!=='' && ChannelPostButtonTransport::buttonUrl($p)===$plan['button'],
        'hook_attempt_post_identity_changed');
    $photo=hook_attempt_photo($snapshot);
    hook_need($photo!==null && $photo===$plan['photo'],
        'hook_attempt_post_identity_changed');
    if ($platform==='max') {
        hook_need(preg_match('/\Amid\.[A-Za-z0-9._-]{1,187}\z/D',(string)$plan['mid'])===1,'hook_attempt_post_identity_changed');
        $read=ChannelPostApiTransport::buttonRequest('max','GET','/messages/'.$plan['mid'],[],null);
        hook_need(empty($read['transport_error']) && ($read['http']??0)===200 && is_array($read['data']??null),'hook_attempt_post_unavailable');
        $live=ChannelPostIncomingAdapter::maxSnapshot($read['data']);
        hook_need(($live['post_url']??null)===$plan['url'] && is_string($live['text']??null)
            && hook_attempt_photo($live)===$photo
            && ChannelPostIncomingAdapter::containsOnlyButton($live,$plan['button'],'✈️ Узнать стоимость тура'),
            'hook_attempt_post_identity_changed');
        $caption=$live['text'];
    } else {
        hook_need(preg_match('~\Ahttps://t\.me/(any_toour|anytour)/([1-9][0-9]{0,9})\z~D',$plan['url'],$match)===1
            && $match[2]===(string)$plan['mid'],'hook_attempt_post_identity_changed');
        hook_load_telegram_reader();
        if($routeUntil!==null)hook_need($platform==='telegram' && $editedVersion===null && time()+15<$routeUntil,
            'hook_route_deadline');
        // Reuse a live channel page within one verification sweep only.
        // Preflight and edit checks never consume another message's copy.
        if($pages!==null)hook_need($routeUntil===null && $editedVersion!==null,'hook_attempt_post_identity_changed');
        $page=$pages[$match[1]]??null;
        if($page!==null && time()>=$page['at'] && time()-$page['at']<5
            && str_contains($page['html'],'data-post="'.$match[1].'/'.$match[2].'"')){
            $html=$page['html'];
        }else{
            if($pages!==null)$pages['gets']=($pages['gets']??0)+1;
            $html=PromotedHotelPriceWriter::publicBytes('https://t.me/s/'.$match[1].'/'.$match[2]);
            if($pages!==null)$pages[$match[1]]=['at'=>time(),'html'=>$html];
        }
        if($routeUntil!==null){
            hook_route_check('telegram','provider',$plan['url'],hook_route_telegram_url($html,$match[1],$match[2]));
        }
        $caption=hook_attempt_telegram_caption($html,$match[1],$match[2],$plan['button']);
    }
    if ($caption!==$snapshot['text']) {
        // Only a completed Telegram edit can identify a lagging public copy.
        // Never classify it as 'old': that status also authorizes preflight.
        if ($platform==='telegram' && $editedVersion!==null && $editedVersion>($plan['version_id']??PHP_INT_MAX)
            && (int)($p['version_id']??0)===$editedVersion
            && ($snapshot['metadata']['monitor_price_record_id']??null)===$record
            && hash('sha256',$snapshot['text'])===$plan['target'] && hash('sha256',$caption)===$plan['old']) {
            return 'stale_public';
        }
        return 'other';
    }
    $hash=hash('sha256',$caption);
    if ($hash===$plan['target'] && ($snapshot['metadata']['monitor_price_record_id']??null)===$record) {
        return $editedVersion===null || ($p['version_id']??null)===$editedVersion ? 'target' : 'other';
    }
    return $hash===$plan['old'] && (int)$p['version_id']===$plan['version_id']?'old':'other';
}

function hook_attempt_readback(array $artifact, string $operation, ?int $deadline): array {
    $root=getcwd();
    foreach (['services/ChannelPostRuntime.php','services/ChannelPostAdminService.php','services/ChannelPostEntryService.php',
        'integrations/ChannelPostApiTransport.php','services/ChannelPostButtonTransport.php'] as $file) require_once $root.'/'.$file;
    $publicReader=$root.'/services/PromotedHotelPriceWriter.php';
    hook_need(in_array(hook_git(['hash-object','--',$publicReader],'hook_runtime_changed'),
        ['3f0eab4a96af1396bf45b4df6174c9514f9d4537','a2459c55163e51d28e1a01ab2c83ce3f4a15c69f'],true),'hook_runtime_changed');
    require_once $publicReader;
    $registry=new ChannelPostRegistryService(ConversationDb::connection());
    $posts=[];
    foreach (['max','telegram'] as $platform) {
        $posts[$platform]='unavailable';
        if ($deadline!==null && time()+15>=$deadline) continue;
        try {
            $posts[$platform]=hook_attempt_post_readback($registry,$platform,$artifact['posts'][$platform],substr($operation,-64));
        } catch (RuntimeException $error) {
            if ($error instanceof PDOException) throw $error;
        }
    }
    $feeds=[];
    foreach (['hotel-posts-telegram.xml','hotel-posts-max.xml','hotel-posts-all.xml'] as $file) {
        $feeds[$file]='unavailable';
        $timeout=$deadline===null?5:min(5,$deadline-time()-1);
        if ($timeout<1) continue;
        try {
            $original=hook_read($root.'/feed/'.$file,4000000);
            $local=hook_attempt_verified_feed_hashes($original,$file,$artifact['binding']);
            $url='https://app.anytoour.ru/feed/'.$file;
            if(monitor_price_live_feed($file)){
                // The old artifact identifies the on-disk XML. Compare only after
                // verifying the entire live projection of precisely those bytes.
                hook_verify_live_feed($url,hash('sha256',$original),time()+$timeout+1);
                $matches=true;
            }else{
                $matches=$local===hook_attempt_verified_feed_hashes(hook_get($url,4000000,$timeout),$file,$artifact['binding']);
            }
            if ($matches) {
                $feeds[$file]=hook_attempt_compare($local,$artifact['before_feeds'][$file],$artifact['target_feeds'][$file]??null);
            } else {
                $feeds[$file]='other';
            }
        } catch (RuntimeException $error) {
            if ($error instanceof PDOException) throw $error;
        }
    }
    return [$posts,$feeds];
}

// Only a read can be repeated. Never re-enter the editor or extend a writer lease.
function hook_telegram_after_edit(callable $read,callable $window,callable $pause,callable $clock):array {
    $unchanged=['hotel-posts-telegram.xml'=>'old','hotel-posts-max.xml'=>'old','hotel-posts-all.xml'=>'old'];
    $result=$read();
    [$posts,$feeds]=$result;
    if ($feeds!==$unchanged || ($posts['max']??null)!=='old'
        || !in_array($posts['telegram']??null,['old','unavailable'],true)) return $result;
    if ($clock()+45>=$window()) return $result;
    $pause();
    if ($clock()+40>=$window()) return $result;
    return $read();
}

/** Called only by the active standing writer, never by reconciliation or a new collection. */
function hook_continue_telegram(array $state,array $review,string $installed,callable $allow,int $deadline):array {
    $pending=$state['pending'];
    $operation=$pending['operation'];
    $artifact=$pending['attempt_readback'];
    $target=$artifact['posts']['telegram'];
    $input=json_decode($review['manifest'],true,64,JSON_THROW_ON_ERROR);
    $row=$input['rows'][0];
    $registry=new ChannelPostRegistryService(ConversationDb::connection());
    $config=['bot'=>'anyru_bot','channel'=>'-1002262666616','source'=>'tg_anytour_msk'];
    $channel=$registry->channel('anytour','telegram',$config['bot'],$config['channel']);
    hook_need(is_array($channel) && (int)$channel['id']===10 && (int)$channel['config_version']===2
        && $channel['source_key']===$config['source'],'hook_telegram_config_changed');
    $p=$registry->publication($target['publication_id']);
    $text=$row['channel_texts']['telegram']['new_text'];
    $price=monitor_price_observation($input['monitor_snapshot'],
        $pending['tourvisor_hotel_id'],time());
    $plan=['platform'=>'telegram','key'=>$row['key'],'logical_id'=>$row['logical_id'],'message_id'=>$target['mid'],
        'publication_id'=>$target['publication_id'],'old_version_id'=>$target['version_id'],'token'=>$p['start_payload'],
        'post_url'=>$target['url'],'photo_signature'=>implode(':',$target['photo']),'text'=>$text,'update_text'=>true,
        'monitor_price'=>$price,'price_link'=>monitorEditorPriceLink($text,'telegram',$target['button'])];
    $window=static function()use($installed,$allow,$review,$deadline):int{
        $until=min($allow(),$review['until'],$deadline-300);
        hook_need(hook_runtime()===$installed && time()<$until,'hook_candidate_window_closed');
        return $until;
    };
    $root='/var/www/anytoour/data/channel-post-operations';
    $path=$root.'/'.$operation.'/receipt.jsonl';
    hook_need(realpath($path)===$path && is_file($path) && filesize($path)<=10000000,'hook_receipt_path_invalid');
    $stream=fopen($path,'r+');
    hook_need(is_resource($stream),'hook_receipt_path_invalid');
    try {
        $journal=monitorEditorContinueTelegram($stream,$state,$review['manifest'],$review['native'],$plan,$config,
            $channel,$registry,new ChannelPostAutomationService($registry),
            static fn($a,$op)=>hook_attempt_readback($a,$op,$deadline),$window,$deadline);
        hook_need(rewind($stream),'hook_incomplete_journal_stop');
        $digest=hash('sha256',stream_get_contents($stream));
    } finally {fclose($stream);}
    usleep(3200000);
    [$posts,$feeds]=hook_telegram_after_edit(
        static fn()=>hook_attempt_readback($artifact,$operation,$deadline),$window,
        static fn()=>usleep(4000000),'time');
    hook_need(hook_journal($operation)===$journal,'hook_journal_changed_stop');
    $originals=[];
    foreach (array_keys($feeds) as $name)$originals[$name]=hook_read(getcwd().'/feed/'.$name,4000000);
    $input=monitor_hook_telegram_feed($journal,$artifact,$posts,$feeds,$originals,time());
    $raw=json_encode($input,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    $window();
    hook_child(base64_decode(HOOK_WRITER_B64,true),['EXPECTED_INSTALLED_SHA'=>$installed,
        'APPROVED_TELEGRAM_JOURNAL_SHA256'=>$digest,'PUBLIC_STATIC_FEED_OPERATION'=>$input['operation'],
        'PUBLIC_STATIC_FEED_INPUT_SHA256'=>hash('sha256',$raw),'PUBLIC_STATIC_FEED_INPUT_B64'=>base64_encode($raw)]);
    foreach($input['files'] as $file){
        hook_verify_public_feed('https://app.anytoour.ru/feed/'.$file['name'],$file['sha256'],$deadline);
        $artifact['target_feeds'][$file['name']]=hook_attempt_verified_feed_hashes(
            base64_decode($file['content_base64'],true),$file['name'],$artifact['binding']);
    }
    [$posts,$feeds]=hook_attempt_readback($artifact,$operation,$deadline);
    hook_need($posts===['max'=>'old','telegram'=>'target'] && $feeds===['hotel-posts-telegram.xml'=>'target',
        'hotel-posts-max.xml'=>'both','hotel-posts-all.xml'=>'target'] && hook_journal($operation)===$journal,
        'hook_telegram_delivery_unconfirmed');
    return [$journal,$posts,$feeds];
}

function hook_resolve_local_attempt(array &$state, $lock, string $installed, ?callable $allow, ?int $deadline, bool $interrupted=false, ?array &$maxAttempt=null, ?array &$channels=null,
    ?array $review=null, ?bool &$telegramCandidate=null, ?callable $continueTelegram=null): string {
    $telegramCandidate=null;
    $pending=$state['pending'];
    $operation=$pending['operation'];
    $child=hook_journal($operation);
    hook_need(is_array($child),'hook_attempt_evidence_invalid_stop');
    monitor_hook_attempt_evidence_hash($child);
    hook_need(hook_runtime()===$installed,'hook_runtime_changed');
    [$posts,$feeds]=hook_attempt_readback($pending['attempt_readback'],$operation,$deadline);
    $expiry=$allow!==null?$allow():null;
    hook_need(hook_runtime()===$installed && hook_journal($operation)===$child,'hook_journal_changed_stop');
    if (monitor_hook_attempt_outcome($posts,$feeds,($child['complete']??false)===true)==='complete') {
        $binding=$child['feed_binding']+['operation'=>$operation,'manifest_hash'=>$child['manifest_hash']];
        monitor_price_confirmed_journal($child,$binding,monitor_price_time($pending['at']));
    }
    $now=time();
    $next=monitor_hook_apply_attempt_readback($state,$child,$posts,$feeds,$now);
    $maxAttempt=monitor_price_max_attempt_summary($child);
    // Supplementary evidence cannot change the original hold or authorize a write.
    if (!$interrupted && $pending['phase']==='post_started') {
        $binding=$pending['attempt_readback']['binding']+[
            'operation'=>$operation,'manifest_hash'=>$pending['attempt_readback']['manifest_hash']];
        try {
            $channels=monitor_price_channel_status($child,$binding,$pending['attempt_readback']['posts'],$now);
        } catch (RuntimeException $error) {
            $channels=['max'=>'unverified','telegram'=>'unverified'];
        }
    }
    // Only the live standing writer has the original input. Recovery never reconstructs it.
    if (!$interrupted && $review!==null && is_int($expiry) && $pending['phase']==='post_started') {
        $telegramCandidate=false;
        try {
            monitor_hook_telegram_candidate($state,$child,$review['manifest'],$posts,$feeds,$now,
                $review['native'],min($expiry,$review['until']),$deadline);
            $telegramCandidate=true;
        } catch (RuntimeException $error) {
            // A rejected plan must preserve the same durable hold as the paired writer.
        }
    }
    if ($telegramCandidate===true && $continueTelegram!==null) {
        [$child,$posts,$feeds]=$continueTelegram($state,$review,$installed,$allow,$deadline);
        $next=monitor_hook_apply_attempt_readback($state,$child,$posts,$feeds,time());
        $channels=monitor_price_channel_status($child,$binding,$pending['attempt_readback']['posts'],time());
        hook_need($channels===['max'=>'held','telegram'=>'confirmed'] && $posts===['max'=>'old','telegram'=>'target']
            && $feeds===['hotel-posts-telegram.xml'=>'target','hotel-posts-max.xml'=>'both','hotel-posts-all.xml'=>'target'],
            'hook_telegram_delivery_unconfirmed');
    }
    $result=$next['holds'][$pending['tourvisor_hotel_id']]['reason']??'complete';
    if ($interrupted) $next=monitor_hook_close_interrupted_attempt($next,$pending,$child,$result,$now);
    hook_append($lock,$next);
    $state=$next;
    return $result;
}

function hook_has_local_attempt(array $pending): bool {
    if (!isset($pending['attempt_readback'])) return false;
    $child=hook_journal($pending['operation']);
    if (empty($child['posts'])) return false;
    monitor_hook_attempt_evidence_hash($child);
    return true;
}

/** Preserve the accepted caption and original pre-write button read failure in an addressed hold. */
function monitor_hook_telegram_button_pending(array $state): bool {
    $pending=$state['pending']??[];
    $cycle=$state['nightly_cycle']??[];
    $tv=$pending['tourvisor_hotel_id']??null;
    $operation=$pending['operation']??null;
    $receipt=$cycle['native_receipt_sha256']??null;
    if ($tv===66860) {
        // The original receipt and operation are one indivisible identity.
        if (!is_string($receipt) || !is_string($operation)
            || !preg_match('/\Acommercial-monitor-price-h66860-[a-f0-9]{64}\z/D',$operation)
            || hash('sha256',$receipt.'|'.$operation)!=='10c97f2011de1f4763060305d62440b701b7823bc7ba531226d8f545d9b9a77d'
            || ($cycle['collection_started_at']??null)!=='2026-12-14T05:30:02+00:00'
            || ($pending['at']??null)!=='2026-12-14T06:08:53+00:00' || isset($state['feed_batch'])) return false;
    } elseif ($tv!==2591 || $receipt!=='7ea916ace289cd36b918b5db929f6bd567ef7c6b82b9a1d6b3849ddff037973b'
        || ($cycle['collection_started_at']??null)!=='2026-12-11T02:30:02+00:00'
        || $operation!=='commercial-monitor-price-h2591-a791a7471d91f67b290d8698c363d96c8d574d29831fb4775009bed6d2eeba56') {
        return false;
    }
    return ($cycle['state']??null)==='started'
        && ($pending['collector_cycle']??null)===monitor_hook_preflight_cycle_identity($cycle)
        && ($pending['phase']??null)==='post_started'
        && ($pending['defer_feed']??null)===true && !isset($pending['feed_operation'])
        && ($pending['child_failure']['exit_code']??null)===2
        && ($pending['child_failure']['error']??null)==='telegram_button_outcome_not_confirmed';
}

function monitor_hook_hold_telegram_button_attempt(array $state, array $child, int $now): array {
    $reason='hook_telegram_button_evidence_changed_stop';
    $pending=$state['pending']??[];
    $artifact=$pending['attempt_readback']??[];
    monitor_price_require(monitor_hook_telegram_button_pending($state)
        && ($child['complete']??false)===false && ($child['operation']??null)===$pending['operation'],$reason);
    $tv=$pending['tourvisor_hotel_id'];
    if ($tv===66860) {
        $urls=['max'=>'https://max.ru/channel_anytour/AaHqRG4QLAY','telegram'=>'https://t.me/any_toour/827'];
        $messageId='827';
    } else {
        $urls=['max'=>'https://max.ru/channel_anytour/AaHp6rt9fyg','telegram'=>'https://t.me/any_toour/775'];
        $messageId='775';
        $siblings=array_keys($state['feed_batch']['pairs']??[]);sort($siblings);
        monitor_price_require(($state['feed_batch']['cycle']??null)===$pending['collector_cycle']
            && array_key_exists('started',$state['feed_batch']) && $state['feed_batch']['started']===null
            && $siblings===[2810,43236,50869,51238,77625],$reason);
    }
    monitor_price_require(($child['feed_binding']['posts']??null)===$urls,$reason);
    $logical='commercial-hotel-'.$tv.'-v1';
    foreach($urls as $platform=>$url){
        $post=$artifact['posts'][$platform]??[];
        $plan=$child['posts'][$platform.':'.$logical]['plan']??[];
        $photo=$post['photo']??null;
        monitor_price_require(($plan['platform']??null)===$platform && ($plan['logical_id']??null)===$logical
            && ($plan['post_url']??null)===$url && ($post['url']??null)===$url
            && is_int($post['publication_id']??null) && ($plan['publication_id']??null)===$post['publication_id']
            && is_int($post['version_id']??null) && ($plan['old_version_id']??null)===$post['version_id']
            && is_string($post['mid']??null) && ($plan['message_id']??null)===$post['mid']
            && is_string($plan['text']??null) && hash('sha256',$plan['text'])===($post['target']??null)
            && is_string($post['button']??null) && ($plan['price_link']['url']??null)===$post['button']
            && is_array($photo) && ($photo[0]??null)===$platform && is_string($photo[1]??null)
            && ($plan['photo_signature']??null)===$platform.':'.$photo[1],$reason);
    }

    $max=$child['posts']['max:'.$logical];
    $maxReceipt=$max['receipt']??[];
    $telegram=$child['posts']['telegram:'.$logical];
    $response=$telegram['provider_response']??[];
    $message=$response['data']['result']??[];
    $snapshot=is_array($message)?ChannelPostIncomingAdapter::telegramSnapshot($message):null;
    $photos=$snapshot['attachments']??[];
    $entities=$message['caption_entities']??null;
    $plannedEntities=$telegram['plan']['price_link']['telegram_entities']??null;
    $button=$telegram['button_result']??[];
    monitor_price_require(($max['state']??null)==='confirmed' && ($maxReceipt['state']??null)==='sent'
        && ($maxReceipt['platform']??null)==='max' && ($maxReceipt['body_photo_button_verified']??null)===true
        && ($maxReceipt['price_link_verified']??null)===true
        && ($maxReceipt['message_id']??null)===$max['plan']['message_id']
        && ($maxReceipt['publication_id']??null)===$max['plan']['publication_id']
        && ($maxReceipt['previous_version_id']??null)===$max['plan']['old_version_id']
        && ($telegram['state']??null)==='provider_response_recorded' && !isset($telegram['receipt'])
        && ($response['http']??null)===200 && ($response['data']['ok']??null)===true
        && (string)($message['chat']['id']??'')==='-1002262666616' && ($message['chat']['type']??null)==='channel'
        && (string)($message['message_id']??'')===$messageId && $telegram['plan']['message_id']===$messageId
        && ($snapshot['post_url']??null)===$urls['telegram'] && ($message['caption']??null)===$telegram['plan']['text']
        && count($photos)===1 && ($photos[0]['type']??null)==='image'
        && 'telegram:'.($photos[0]['file_unique_id']??'')===$telegram['plan']['photo_signature']
        && ChannelPostIncomingAdapter::containsOnlyButton($snapshot,$telegram['plan']['price_link']['url'],'✈️ Узнать стоимость тура')
        && is_array($plannedEntities) && count($plannedEntities)===1 && ($plannedEntities[0]['type']??null)==='text_link'
        && ($plannedEntities[0]['url']??null)===$telegram['plan']['price_link']['url'] && $entities==$plannedEntities
        && ($button['publication_id']??null)===$telegram['plan']['publication_id']
        && is_int($button['version_id']??null) && $button['version_id']>$telegram['plan']['old_version_id']
        && ($button['state']??null)==='requires_attention' && ($button['reconcile_only']??null)===false
        && ($button['reason']??null)==='provider_read_failed'
        && ($button['receipt']['write_attempts']??null)===0,$reason);

    return monitor_hook_close_button_hold($state,$pending,$child,$now);
}

function monitor_hook_close_button_hold(array $state,array $pending,array $child,int $now):array {
    $tv=$pending['tourvisor_hotel_id'];
    // Account for the original attempt without accepting its result or adding it to a feed batch.
    $next=monitor_hook_apply_attempt_readback($state,$child,['max'=>'unavailable','telegram'=>'unavailable'],[
        'hotel-posts-telegram.xml'=>'unavailable','hotel-posts-max.xml'=>'unavailable','hotel-posts-all.xml'=>'unavailable'],$now);
    return monitor_hook_close_interrupted_attempt($next,$pending,$child,$next['holds'][$tv]['reason'],$now);
}

// One observed MAX edit. A failed channel-rights read is never a successful button or a retry permit.
function monitor_hook_max_button_pending(array $state): bool {
    $p=$state['pending']??[];
    $c=$state['nightly_cycle']??[];
    $b=$state['feed_batch']??[];
    $op=$p['operation']??null;
    $receipt=$c['native_receipt_sha256']??null;
    return ($p['tourvisor_hotel_id']??null)===68661 && is_string($op) && is_string($receipt)
        && preg_match('/\Acommercial-monitor-price-h68661-[a-f0-9]{64}\z/D',$op)===1
        && hash('sha256',$receipt.'|'.$op)==='5a103f186a8dc05bc8bf80bfc8cfefa0a3017132f98cc039a80119e203bc0354'
        && ($c['state']??null)==='started' && ($c['night_date']??null)==='2026-12-15'
        && ($c['collection_started_at']??null)==='2026-12-15T01:00:01+00:00'
        && ($c['collector_run_id']??null)===monitor_hook_native_cycle_id($c['collection_started_at'])
        && ($c['started_at']??null)==='2026-12-15T01:24:44+00:00'
        && ($p['at']??null)==='2026-12-15T01:26:06+00:00' && ($p['phase']??null)==='post_started'
        && ($p['defer_feed']??null)===true && !isset($p['feed_operation']) && !isset($p['local_attempt_failure'])
        && ($p['child_failure']['exit_code']??null)===2 && ($p['child_failure']['error']??null)==='max_button_outcome_not_confirmed'
        && ($p['collector_cycle']??null)===monitor_hook_preflight_cycle_identity($c)
        && ($b['cycle']??null)===$p['collector_cycle'] && array_key_exists('started',$b) && $b['started']===null
        && is_array($b['pairs']??null) && array_keys($b['pairs'])===[4074,108167,4091,54193,4078,4095,23766,41149,55721];
}

function monitor_hook_hold_max_button_attempt(array $state,array $child,int $now):array {
    $pending=$state['pending']??[];
    $entry=is_array($child['posts']??null) ? (array_values($child['posts'])[0]??[]) : [];
    $plan=$entry['plan']??[];
    $button=$entry['button_result']??[];
    $original=$button['receipt']??[];
    monitor_price_require(monitor_hook_max_button_pending($state)
        && ($child['operation']??null)===$pending['operation'] && ($child['complete']??false)===false
        && !isset($child['terminal']) && is_array($child['posts']??null) && count($child['posts'])===1
        && ($entry['state']??null)==='text_edit_returned' && !isset($entry['receipt'])
        && ($entry['provider_edit_returned']??null)===true && ($entry['provider_write_attempts']??null)===1
        && ($plan['platform']??null)==='max' && ($plan['post_url']??null)==='https://max.ru/channel_anytour/AaHR2BwWCmU'
        && ($plan['monitor_price']['record_id']??null)===($child['monitor_snapshot']['item']['offers'][0]['recordId']??false)
        && ($button['state']??null)==='requires_attention' && ($button['reason']??null)==='provider_read_failed'
        && ($button['reconcile_only']??null)===false && ($original['request_count']??null)===2
        && ($original['write_attempts']??null)===0,'hook_max_button_evidence_changed_stop');
    return monitor_hook_close_button_hold($state,$pending,$child,$now);
}

function hook_reconcile_button_hold(array &$state,$lock,string $installed,callable $allow):void {
    $operation=$state['pending']['operation']??'';
    $max=monitor_hook_max_button_pending($state);
    hook_need($max || monitor_hook_telegram_button_pending($state),
        'hook_telegram_button_evidence_changed_stop');
    $path='/var/www/anytoour/data/channel-post-operations/'.$operation.'/receipt.jsonl';
    hook_need(realpath($path)===$path && is_file($path) && !is_link($path),'hook_telegram_button_receipt_unavailable_stop');
    $receipt=fopen($path,'rb');
    hook_need(is_resource($receipt),'hook_telegram_button_receipt_unavailable_stop');
    try{
        hook_need(flock($receipt,LOCK_SH|LOCK_NB),'hook_telegram_button_receipt_busy_stop');
        $opened=fstat($receipt);
        $named=lstat($path);
        hook_need($opened!==false && ($opened['dev']??null)===($named['dev']??null)
            && ($opened['ino']??null)===($named['ino']??null),'hook_telegram_button_evidence_changed_stop');
        $raw=stream_get_contents($receipt,10000001);
        hook_need(is_string($raw) && strlen($raw)<=10000000 && strlen($raw)===($opened['size']??null),
            'hook_telegram_button_receipt_unavailable_stop');
        $digest=hash('sha256',$raw);
        if ($max) {
            // hook_append's exact final line binds the untouched batch, parent and original child together.
            $tail=hash('sha256',json_encode($state,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n");
            hook_need(hash('sha256',$tail.'|'.$operation.'|'.$digest)==='e23f91e4cf0610b4dfab4ed4e1d6422d67fff01036b2b5a8e44e1b18390f2dce',
                'hook_max_button_evidence_changed_stop');
        } else {
            hook_need($state['pending']['tourvisor_hotel_id']===66860
                ? hash('sha256',$operation.'|'.$digest)==='4f41aaca1dc78b36352921264c307a616604f74f061b8c7c0b6fbc455c1d6b75'
                : $digest==='5e82812a2164b28a8fd558da078b2e0b1bbdf0812d1a638da59605f2a607edb6',
                'hook_telegram_button_evidence_changed_stop');
        }
        $child=monitor_hook_parse_journal($raw,$operation);
        $adapter='integrations/ChannelPostIncomingAdapter.php';
        hook_need(hook_git(['hash-object','--',$adapter],'hook_runtime_changed')==='1b8f343c521af8a359e5c5a4f4c4e5f5938f8d6b',
            'hook_runtime_changed');
        require_once getcwd().'/'.$adapter;
        $next=$max ? monitor_hook_hold_max_button_attempt($state,$child,time())
            : monitor_hook_hold_telegram_button_attempt($state,$child,time());
        $allow();
        clearstatcache(true,$path);
        $after=fstat($receipt);
        $named=lstat($path);
        foreach(['dev','ino','size','mtime','ctime'] as $field){
            hook_need(isset($opened[$field]) && $opened[$field]===($after[$field]??null)
                && $opened[$field]===($named[$field]??null),'hook_telegram_button_evidence_changed_stop');
        }
        hook_need(hook_runtime()===$installed,'hook_runtime_changed');
        hook_append($lock,$next);
        $state=$next;
    }finally{fclose($receipt);}
}

function hook_can_recover_interrupted_attempt(array $pending): bool {
    if (!isset($pending['attempt_readback']) || !in_array($pending['phase']??null,['post_started','feed_started'],true)) return false;
    if (isset($pending['local_attempt_failure'])) return hook_has_local_attempt($pending);
    if (isset($pending['child_failure']) && !monitor_hook_local_attempt_failure(
        $pending['phase'],'hook_child_failed_read_original_journal',$pending['child_failure'])) return false;
    return hook_has_local_attempt($pending);
}

function hook_recheck_address_hold(array &$state, $lock, int $tv, string $cycle, ?int $deadline): void {
    if ($deadline!==null && time()+45>=$deadline) return;
    $hold=$state['holds'][$tv];
    if (monitor_hook_attempt_recheck_due($hold,$cycle)) {
        [$posts,$feeds]=hook_attempt_readback($hold['readback'],$hold['operation'],$deadline);
        $outcome=monitor_hook_attempt_outcome($posts,$feeds,false);
        $hold['rechecked_at']=gmdate('c');
        if ($outcome==='partial_write_or_readback_unavailable') $hold['reason']=$outcome;
    }
    if ($hold!==$state['holds'][$tv]) {
        $state['holds'][$tv]=$hold;
        hook_append($lock,$state);
    }
}

function hook_finish_feed(array &$state,$lock,string $installed,array &$out):string {
    $pending=$state['pending'];$journal=hook_journal($pending['operation']);
    if(is_array($journal)){
        $held=monitor_hook_apply_abandonment($state,$journal);
        if($held!==null){$state=$held;hook_append($lock,$state);return 'held_before_write';}
    }
    hook_need(is_array($journal)&&($journal['complete']??false)===true,'hook_post_outcome_unresolved_stop');
    if($pending['phase']==='post_started'){
        $input=hook_measure($out,'feed_prepare',fn()=>hook_prepare_feed($journal,$installed));$raw=json_encode($input,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        $state['pending']['phase']='feed_started';$state['pending']['feed_operation']=$input['operation'];
        if (isset($pending['attempt_readback'])) {
            foreach ($input['files'] as $file) {
                $state['pending']['attempt_readback']['target_feeds'][$file['name']]=hook_attempt_offer_hashes(
                    base64_decode($file['content_base64'],true),$file['name'],$pending['attempt_readback']['binding']);
            }
        }
        $state['pending']['files']=array_map(static fn($r)=>array_intersect_key($r,array_flip(['name','sha256','bytes','rows','expected_previous_sha256'])),$input['files']);hook_append($lock,$state);
        $failure=null;
        try{hook_measure($out,'feed_write',function()use($installed,$input,$raw,&$failure){return hook_child(base64_decode(HOOK_WRITER_B64,true),['EXPECTED_INSTALLED_SHA'=>$installed,'PUBLIC_STATIC_FEED_OPERATION'=>$input['operation'],'PUBLIC_STATIC_FEED_INPUT_SHA256'=>hash('sha256',$raw),'PUBLIC_STATIC_FEED_INPUT_B64'=>base64_encode($raw)],$failure);});}
        catch(Throwable $e){if($failure!==null){$state['pending']['child_failure']=$failure;hook_append($lock,$state);}throw $e;}
    }
    // Unknown feed outcome is reconciled by exact local + public hashes only, never replayed.
    $publicReadDeadline=$out['native_receipt']['deadline']??null;
    hook_measure($out,'feed_readback',function()use($state,$publicReadDeadline):void{
        foreach($state['pending']['files'] as $file){
            hook_need(hash('sha256',hook_read(getcwd().'/feed/'.$file['name'],4000000))===$file['sha256'],'hook_feed_outcome_unresolved_stop');
            hook_verify_public_feed('https://app.anytoour.ru/feed/'.$file['name'],$file['sha256'],$publicReadDeadline);
        }
    });
    $state['completed'][$pending['tourvisor_hotel_id']]=['operation'=>$pending['operation'],'at'=>gmdate('c'),'feed_operation'=>$state['pending']['feed_operation']];
    $state['pending']=null;hook_append($lock,$state);
    return 'feed_completed';
}

/** Close the original TV109 journal after rereading the existing publications' evidence. */
function hook_reconcile_tv109_feed(array &$state,$lock,array $history,string $installed,array &$out,
    callable $checkWindow,string $collectorRunId):void {
    $files=monitor_hook_tv109_pending_files($state,$history['pin']);
    if ($files===null) return;
    $pending=$state['pending'];
    $operation=$pending['operation'];
    $proof=monitor_hook_tv109_recovery_proof();
    hook_need($collectorRunId!==$proof['collector_run_id']
        && !isset($history['attempted_runs']['run:'.$collectorRunId]),'hook_tv109_replay_stop');
    $journal=hook_journal($operation);
    $binding=$journal['feed_binding']??null;
    hook_need(is_array($journal) && is_array($binding) && !isset($journal['terminal'])
        && ($binding['tourvisor_hotel_id']??null)===109
        && is_string($journal['manifest_hash']??null),'hook_tv109_posts_unresolved_stop');
    $binding['operation']=$operation;
    $binding['manifest_hash']=$journal['manifest_hash'];
    // Evaluate the old receipt at its historical observation window. No offer is republished here.
    monitor_price_confirmed_journal($journal,$binding,monitor_price_time($pending['at']));
    $deadline=$out['native_receipt']['deadline']??null;
    $hashes=hook_measure($out,'recovery_feed_readback',static function () use ($files,$deadline):array {
        $hashes=[];
        foreach ($files as $file) {
            $name=$file['name'];
            $local=hook_read(getcwd().'/feed/'.$name,4000000);
            hook_need(strlen($local)===$file['bytes'] && hash('sha256',$local)===$file['sha256'],
                'hook_tv109_feed_evidence_changed_stop');
            hook_verify_public_feed('https://app.anytoour.ru/feed/'.$name,$file['sha256'],$deadline);
            $hashes[$name]=$file['sha256'];
        }
        return $hashes;
    });
    hook_measure($out,'writer_permit',$checkWindow);
    hook_need(hook_runtime()===$installed && hook_journal($operation)===$journal,'hook_tv109_pending_changed_stop');
    foreach ($hashes as $name=>$hash) {
        hook_need(hash('sha256',hook_read(getcwd().'/feed/'.$name,4000000))===$hash,
            'hook_tv109_feed_evidence_changed_stop');
    }
    $closed=monitor_hook_close_tv109_feed($state,$history['pin'],$hashes,time());
    hook_append($lock,$closed);
    $state=$closed;
    $out['reconciled_prior_collector']=[
        'collector_run_id'=>$proof['collector_run_id'],'operation'=>$operation,
        'feed_operation'=>$pending['feed_operation'],'state'=>'interrupted_reconciled',
        'post_writes'=>0,'feed_writes'=>0,
    ];
}

/** Close the original TV95159 journal after rereading the existing publications' evidence. */
function hook_reconcile_tv95159_feed(array &$state,$lock,array $history,string $installed,array &$out,
    callable $checkWindow,string $collectorRunId):void {
    if (!is_array($state['nightly_cycle']??null) || !monitor_hook_tv95159_original_cycle($state['nightly_cycle'])) return;
    $size = fstat($lock)['size'];
    $start = max(0,$size-4194304);
    hook_need(fseek($lock,$start)===0,'hook_tv95159_pending_changed_stop');
    $tail = stream_get_contents($lock,4194304);
    hook_need(is_string($tail) && strlen($tail)===$size-$start && str_ends_with($tail,"\n"),'hook_tv95159_pending_changed_stop');
    $last = strrpos(substr($tail,0,-1),"\n");
    hook_need($start===0 || $last!==false,'hook_tv95159_pending_changed_stop');
    $tailHash=hash('sha256',substr($tail,$last===false?0:$last+1));
    $files=monitor_hook_tv95159_pending_files($state,$tailHash);
    if ($files===null) return;
    $pending=$state['pending'];
    $operation=$pending['operation'];
    $proof=monitor_hook_tv95159_recovery_proof();
    hook_need($collectorRunId!==$proof['collector_run_id']
        && !isset($history['attempted_runs']['run:'.$collectorRunId]),'hook_tv95159_replay_stop');
    $journal=hook_journal($operation);
    $binding=$journal['feed_binding']??null;
    hook_need(is_array($journal) && is_array($binding) && !isset($journal['terminal'])
        && ($binding['tourvisor_hotel_id']??null)===95159
        && is_string($journal['manifest_hash']??null),'hook_tv95159_posts_unresolved_stop');
    $binding['operation']=$operation;
    $binding['manifest_hash']=$journal['manifest_hash'];
    // Evaluate the old receipt at its historical observation window. No offer is republished here.
    monitor_price_confirmed_journal($journal,$binding,monitor_price_time($pending['at']));
    $deadline=$out['native_receipt']['deadline']??null;
    $hashes=hook_measure($out,'recovery_feed_readback',static function () use ($files,$deadline):array {
        $hashes=[];
        foreach ($files as $file) {
            $name=$file['name'];
            $local=hook_read(getcwd().'/feed/'.$name,4000000);
            hook_need(strlen($local)===$file['bytes'] && hash('sha256',$local)===$file['sha256'],
                'hook_tv95159_feed_evidence_changed_stop');
            hook_verify_public_feed('https://app.anytoour.ru/feed/'.$name,$file['sha256'],$deadline);
            $hashes[$name]=$file['sha256'];
        }
        return $hashes;
    });
    hook_measure($out,'writer_permit',$checkWindow);
    hook_need(hook_runtime()===$installed && hook_journal($operation)===$journal,'hook_tv95159_pending_changed_stop');
    foreach ($hashes as $name=>$hash) {
        hook_need(hash('sha256',hook_read(getcwd().'/feed/'.$name,4000000))===$hash,
            'hook_tv95159_feed_evidence_changed_stop');
    }
    $closed=monitor_hook_close_tv95159_feed($state,$tailHash,$hashes,time());
    hook_append($lock,$closed);
    $state=$closed;
    $out['reconciled_prior_collector']=[
        'collector_run_id'=>$proof['collector_run_id'],'operation'=>$operation,
        'feed_operation'=>$pending['feed_operation'],'state'=>'interrupted_reconciled',
        'post_writes'=>0,'feed_writes'=>0,
    ];
}

/** An unconfirmed MAX attempt requires a persistent address hold before the next collection. */
function hook_reconcile_tv630_hold(array &$state,$lock,array $history,string $installed,array &$out,
    callable $checkWindow,string $collectorRunId):void {
    if (!is_array($state['nightly_cycle']??null) || !monitor_hook_tv630_original_cycle($state['nightly_cycle'])) return;
    $proof=monitor_hook_tv630_proof();
    hook_need($collectorRunId!==$proof['collector_run_id']
        && !isset($history['attempted_runs']['run:'.$collectorRunId]),'hook_tv630_replay_stop');
    $size=fstat($lock)['size'];
    $start=max(0,$size-4194304);
    hook_need(fseek($lock,$start)===0,'hook_tv630_original_evidence_changed');
    $tail=stream_get_contents($lock,4194304);
    hook_need(is_string($tail) && strlen($tail)===$size-$start && str_ends_with($tail,"\n"),'hook_tv630_original_evidence_changed');
    $last=strrpos(substr($tail,0,-1),"\n");
    hook_need($start===0 || $last!==false,'hook_tv630_original_evidence_changed');
    $tailHash=hash('sha256',substr($tail,$last===false?0:$last+1));
    $child=hook_journal($proof['operation']);
    hook_need(is_array($child),'hook_tv630_original_evidence_changed');
    monitor_hook_close_tv630_with_hold($state,$tailHash,$child,time());

    $root=getcwd();
    ob_start();
    try {
        foreach (['config.php','services/ChannelPostRuntime.php','services/ChannelPostAdminService.php',
            'services/ChannelPostEntryService.php','integrations/ChannelPostApiTransport.php',
            'services/ChannelPostButtonTransport.php','services/PromotedHotelPriceWriter.php'] as $file) require_once $root.'/'.$file;
    } finally { ob_end_clean(); }
    $registry=new ChannelPostRegistryService(ConversationDb::connection());
    $publication=$registry->publication($proof['max_publication_id']);
    hook_need(($publication['project_key']??null)==='anytour' && ($publication['platform']??null)==='max'
        && ($publication['state']??null)==='sent' && ($publication['snapshot']['post_url']??null)===$proof['max_url']
        && ($publication['external_message_id']??null)===$proof['max_mid'], 'hook_tv630_max_identity_changed');
    $read=ChannelPostApiTransport::buttonRequest('max','GET','/messages/'.$proof['max_mid'],[],null);
    hook_need(empty($read['transport_error']) && ($read['http']??0)===200 && is_array($read['data']??null),'hook_tv630_max_read_failed');
    $snapshot=ChannelPostIncomingAdapter::maxSnapshot($read['data']);
    hook_need(($snapshot['post_url']??null)===$proof['max_url'] && is_string($snapshot['text']??null)
        && hash('sha256',$snapshot['text'])===$proof['prior_caption'], 'hook_tv630_max_caption_changed');
    $html=PromotedHotelPriceWriter::publicBytes('https://t.me/s/any_toour/917');
    $dom=new DOMDocument();
    hook_need(@$dom->loadHTML('<?xml encoding="UTF-8">'.$html,LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING), 'hook_tv630_telegram_read_failed');
    $xpath=new DOMXPath($dom);
    $posts=$xpath->query('//*[@data-post="any_toour/917"]');
    hook_need($posts!==false && $posts->length===1,'hook_tv630_telegram_identity_changed');
    $texts=$xpath->query('.//*[contains(concat(" ", normalize-space(@class), " "), " tgme_widget_message_text ")]', $posts->item(0));
    hook_need($texts!==false && $texts->length===1,'hook_tv630_telegram_caption_missing');
    $caption='';
    foreach ($texts->item(0)->childNodes as $node) $caption.=$dom->saveHTML($node);
    $caption=html_entity_decode(strip_tags(preg_replace('~<br\s*/?>~i',"\n",$caption)),ENT_QUOTES | ENT_HTML5,'UTF-8');
    hook_need(hash('sha256',$caption)===$proof['prior_caption'],'hook_tv630_telegram_caption_changed');
    foreach ($proof['files'] as $name=>$hash) {
        hook_need(hash('sha256',hook_read($root.'/feed/'.$name,4000000))===$hash,'hook_tv630_feed_changed');
        hook_verify_public_feed('https://app.anytoour.ru/feed/'.$name,$hash,$out['native_receipt']['deadline']??null);
    }
    hook_measure($out,'writer_permit',$checkWindow);
    hook_need(hook_runtime()===$installed && hook_journal($proof['operation'])===$child,'hook_tv630_original_evidence_changed');
    foreach ($proof['files'] as $name=>$hash) {
        hook_need(hash('sha256',hook_read($root.'/feed/'.$name,4000000))===$hash,'hook_tv630_feed_changed');
    }
    $state=monitor_hook_close_tv630_with_hold($state,$tailHash,$child,time());
    hook_append($lock,$state);
    $out['reconciled_prior_collector']=['collector_run_id'=>$proof['collector_run_id'],'operation'=>$proof['operation'],
        'state'=>'interrupted_address_held','held_hotel_id'=>630,'post_writes'=>0,'feed_writes'=>0];
}


/** Claim the collector's existing advisory lock and read its private original receipt. */
function hook_native_receipt(string $expectedSha,int $now,bool $standing=false,?string &$standingRaw=null,bool $vitrine=false,?string $retainedRaw=null):array {
    $dir='/var/www/anytoour/data/hotel-price-monitor';
    $path=$dir.'/last-collection.json';
    hook_need(realpath($dir)===$dir&&(fileperms($dir)&077)===0,'hook_native_receipt_path_invalid');
    // The data site's private config also defines CONVERSATION_DB_*.
    // Open the registry using its own verified APP first. Both PDO services cache
    // their connection for this process; the collector lock stays on the data PDO.
    $app='/var/www/anytoour/data/www/app.anytoour.ru';
    hook_need(realpath($app)===$app && chdir($app),'hook_bot_root_unavailable');
    hook_need(defined('HOOK_ACCEPTED_BASE') && defined('HOOK_RUNTIME_PINS_B64'),'hook_bundle_required');
    hook_runtime();
    ob_start();
    try {
        require_once $app.'/config.php';
        require_once $app.'/services/ChannelPostRuntime.php';
        ConversationDb::connection();
    } catch (PDOException $error) {
        throw new RuntimeException('hook_native_app_database_unavailable',0,$error);
    } finally { ob_end_clean(); }
    require_once '/var/www/anytoour/data/www/anytoour.ru/data/db-v1.php';
    $pdo=v2_data_db();
    // Only the old non-standing legacy path depends on the collection lock.
    // The standing vitrine path pins the verified receipt and table generation.
    hook_need(!$vitrine||$standing,'hook_native_vitrine_scope');
    if(!$vitrine)hook_need((int)$pdo->query("SELECT GET_LOCK('anytour_top500_monthly_v1',0)")->fetchColumn()===1,'hook_native_collector_busy');
    $raw=$retainedRaw??hook_read($path,262144);
    $standingRaw=$standing?$raw:null;
    return $standing
        ? monitor_hook_standalone_receipt($raw,$expectedSha,$now)
        : monitor_hook_native_receipt($raw,$expectedSha,$now);
}

/** Read authority over the existing SSH session. GitHub credentials stay on its runner. */
function hook_native_authority(string $resource):array {
    hook_need(in_array($resource,['main','content','feed','handoff'],true),'hook_native_permit_read_stop');
    $request="PRICE_AUTHORITY_REQUEST {$resource}\n";
    hook_need(fwrite(STDOUT,$request)===strlen($request)&&fflush(STDOUT),'hook_native_permit_read_stop');
    $raw=fgets(STDIN,262145);
    hook_need(is_string($raw)&&str_ends_with($raw,"\n"),'hook_native_permit_read_stop');
    try{$value=json_decode($raw,true,32,JSON_THROW_ON_ERROR);}
    catch(JsonException){throw new RuntimeException('hook_native_permit_read_stop');}
    hook_need(is_array($value),'hook_native_permit_read_stop');
    return $value;
}
function hook_native_require_window(array $binding,callable $read,?array &$permit=null):int {
    if (isset($binding['standing_policy_sha256'])) {
        $main = $read('main');
        $feed = $read('feed');
        $handoff = $read('handoff');
        $expiry = monitor_hook_native_standing_permit($handoff, $feed, $main, $binding, time());
        $permit = monitor_hook_feed55_approved($handoff) ? ['feed55_approved'=>true] : [];
        if(TelegramDeliveryRoutes::granted($handoff))$permit['telegram_ads']=true;
        return $expiry;
    }
    // Read the lease last so a handoff changed during the other reads also stops the writer.
    $main=$read('main');$content=$read('content');$feed=$read('feed');$handoff=$read('handoff');
    $expiry = monitor_hook_native_permit($handoff,$content,$feed,$main,$binding,time());
    if (func_num_args() > 2) {
        // Read the optional scope from the very same handoff bytes that passed the original
        // verifier. That verifier authenticates the last PRICE_NATIVE_WINDOW line.
        $prefix = 'PRICE_NATIVE_WINDOW ';
        foreach (array_reverse(explode("\n", $handoff['body'])) as $line) {
            if (str_starts_with($line, $prefix)) {
                $permit = json_decode(substr($line, strlen($prefix)), true, 8, JSON_THROW_ON_ERROR);
                break;
            }
        }
    }
    return $expiry;
}

/** Use the installed large-channel writer under the same live receipt and journal lock. */
function hook_native_promoted($lock, string $root, string $installed, Closure $checkWindow, array &$out): void {
    $preflightStarted=hrtime(true);
    $out['promoted_posts'] = ['status'=>'held_before_write'];
    $permit=hook_fresh_write_permit($out,$checkWindow);
    hook_need(hook_runtime() === $installed, 'hook_runtime_changed');
    $transferBlob = '8dbaaf14cc57e928dcca346af3d46d0bdce37e2d';
    $transferred = ($permit['promoted_targets_blob'] ?? null) === $transferBlob;
    $registry = $transferred
        ? 'config/promoted_hotel_price_transfers_204.json' : 'config/promoted_hotel_price_targets.json';
    $targetBlob = hook_git(['rev-parse', $installed.':'.$registry], 'hook_promoted_app_not_installed');
    $maintenance = hook_git(['rev-parse', $installed.':services/PromotedHotelPriceMaintenance.php'], 'hook_promoted_app_not_installed');
    $expandedApp = $maintenance === '95fb94ed756cafde7404f94e0e4e827465344abe';
    $legacy = $targetBlob === '472c62f554297a7374d984a11ba3c98d87eef4e8';
    if ($expandedApp) {
        hook_need($targetBlob === ($transferred ? $transferBlob : 'f8872646c7304d74ebf0fe6bcf4fe5f9698ee093'),
            'hook_promoted_app_not_installed');
        $pins = [
            'services/PromotedHotelPriceMaintenance.php'=>$maintenance,
            'services/PromotedHotelPriceWriter.php'=>'a2459c55163e51d28e1a01ab2c83ce3f4a15c69f',
            'tools/prepare_promoted_hotel_prices.py'=>'b48ef1fa5414b3a3c62bc83f04d1d5aa676327d0',
        ];
    } elseif ($legacy) {
        $pins = [
            'services/PromotedHotelPriceMaintenance.php'=>'0f437c1c0bbff2fb3990be62fd9e094adbc746be',
            'services/PromotedHotelPriceWriter.php'=>'70625a8f83d530b3f4bb84bd411c3f7cbcde93df',
            'tools/prepare_promoted_hotel_prices.py'=>'3a378680889ed1e64bff76272c797b23bdc39cc7',
        ];
    } else {
        hook_need($targetBlob === 'f8872646c7304d74ebf0fe6bcf4fe5f9698ee093', 'hook_promoted_app_not_installed');
        $writer = hook_git(['rev-parse', $installed.':services/PromotedHotelPriceWriter.php'], 'hook_promoted_app_not_installed');
        // Admit the currently installed writer and the reviewed in-place caption update.
        hook_need(in_array($writer, [
            '96e6d20e777a84b06e64b0e585d94a5e22bf395b',
            '3f0eab4a96af1396bf45b4df6174c9514f9d4537',
        ], true), 'hook_promoted_app_not_installed');
        $pins = [
            'services/PromotedHotelPriceMaintenance.php'=>'d317d34587c69c0d24b07d2d2478ca61a3c5e37e',
            'services/PromotedHotelPriceWriter.php'=>$writer,
            'tools/prepare_promoted_hotel_prices.py'=>'15c9e8fd248d46ffe1c84a5bb28d0ef4c2e331ea',
        ];
    }
    $pins[$registry] = $targetBlob;
    hook_need(is_array($permit), 'hook_native_permit_invalid_stop');
    // An ordinary PRICE-1000 + 85 handoff keeps the original publication scope.
    // A larger roster is permitted only by an exact grant for the installed registry.
    $expanded = array_key_exists('promoted_targets_blob', $permit);
    hook_need(!$expanded || $permit['promoted_targets_blob'] === $targetBlob, 'hook_promoted_scope_mismatch');
    foreach ($pins as $file => $expected) {
        $path = $root.'/'.$file;
        hook_need(realpath($path) === $path && is_file($path)
            && hook_git(['rev-parse', $installed.':'.$file], 'hook_promoted_app_not_installed') === $expected,
            'hook_promoted_app_not_installed');
    }
    $actual = hook_git(array_merge(['hash-object','--'], array_keys($pins)), 'hook_promoted_app_changed');
    hook_need(explode("\n", $actual) === array_values($pins), 'hook_promoted_app_changed');
    require_once $root.'/services/PromotedHotelPriceMaintenance.php';
    $out['timings_ms']['preflight_batch']=max(0,(int)round((hrtime(true)-$preflightStarted)/1000000)
        -($out['timings_ms']['writer_permit']??0));
    $requireWindow = static function () use ($checkWindow, $installed, $expanded, $targetBlob, &$out): void {
        hook_need(hook_git(['rev-parse','HEAD'], 'hook_runtime_git_failed') === $installed, 'hook_runtime_changed');
        $currentPermit=hook_fresh_write_permit($out,$checkWindow);
        hook_need(is_array($currentPermit)
            && array_key_exists('promoted_targets_blob', $currentPermit) === $expanded
            && (!$expanded || $currentPermit['promoted_targets_blob'] === $targetBlob), 'hook_promoted_scope_changed');
    };
    $out['promoted_posts']['status'] = 'requires_original_receipt';
    if ($transferred) {
        $result = anytourApplyTransferredHotelPricesUnderPriceLock($lock, $requireWindow, $targetBlob);
    } else {
        $result = $legacy
            ? anytourApplyPromotedPricesUnderPriceLock($lock, $requireWindow)
            : anytourApplyPromotedPricesUnderPriceLock($lock, $requireWindow, $expanded ? $targetBlob : null);
    }
    $counts = array_count_values(array_column($result['rows'], 'result'));
    $hasDeferred = $result['source_held'] !== []
        || array_diff(array_keys($counts), ['updated','already_current']) !== [];
    $out['promoted_posts'] = ['status'=>$hasDeferred ? 'partial' : 'checked_eligible',
        'source_held_hotels'=>count($result['source_held']), 'reported_posts'=>count($result['rows']),
        'outcomes'=>$counts] + $result;
    if (isset($counts['unknown_after_write']) || isset($counts['provider_verified_public_pending'])
        || array_column($result['rows'], 'pending_result') !== []) {
        $out['promoted_posts']['status'] = 'requires_original_receipt';
        throw new RuntimeException('hook_promoted_original_readback_required');
    }
    if ($result['window_stop'] !== null) {
        $out['promoted_posts']['status'] = 'window_closed';
        throw new RuntimeException('hook_promoted_window_closed');
    }
}

/** Prior Telegram readback verifies stored post operations, never the public feed. */
function hook_ready_renderer_gate(bool $verify):void {
    if(!$verify)hook_need(monitor_price_live_mode(true)==='both','hook_ready_public_renderer_required');
}

/** Separate CLI lane. It never opens the native receipt or collector lock.
 * It uses the same durable per-post intents and exact route guards as PRICE.
 * The scheduler must supply a separately approved READY policy, not a native
 * standing grant. The verification command has no writer authority. */
function hook_ready_compact_enabled(string $path):bool {
    clearstatcache(true,$path);
    if(!is_file($path)||is_link($path)||realpath($path)!==$path)return false;
    $st=@stat($path);if(!is_array($st)||($st['mode']&0777)!==0600||$st['uid']!==@fileowner(__FILE__)||$st['size']!==35)return false;
    return @hash_file('sha256',$path)==='bb98a0c9c1a86695933e5eed7cb09bd359394580efed246c36feb65694273ea7';
}

/** READY publishes channels independently. Legacy pair counters are never advanced here.
 * Completion concerns this pass only. Pending provider receipts must still be verified. */
function hook_ready_summary(array $out,array $state):array {
    $d=$out['channel_delivery']??[];$x=$d['xml']??[];$t=$d['telegram']??[];
    $a=$out['telegram_ads']??[];$w=$out['telegram_withdrawal']??[];
    $issues=[];
    $pending=count(($state['telegram_pending']??[])+($state['telegram_verify']??[]));
    $copies=count($state['telegram_ads']['pending']??[]);
    $legacy=monitor_hook_result_summary($out);
    if($legacy['scan_complete']!==true || ($out['bounded_pass_stopped']??null)!==false
        || ($out['ready_cycle']['state']??null)!=='completed')$issues[]='scan';
    if(($out['plan_unread']??null)!==0 || !empty($out['source_unread_ids'])
        || !is_array($out['deferred']??null) || count($out['deferred'])!==$legacy['no_fresh_observation_pairs'])$issues[]='source';
    if(($out['held_pairs']??null)!==0 || !empty($out['skipped']))$issues[]='blocked';
    if(!is_array($x['confirmed']??null) || !empty($d['xml_waiting_ids']) || !empty($x['held'])
        || isset($x['expiry_deferred']) || isset($state['xml_pending']))$issues[]='xml';
    if(!is_int($d['source_records']??null) || ($d['telegram_checked_records']??null)!==$d['source_records']
        || ($d['telegram_waiting_ids']??null)!==[] || ($d['telegram_backlog_ids']??null)!==[]
        || !empty($d['telegram_unread_ids']) || !empty($d['telegram_verifying_ids'])
        || !empty($t['rate_limited']) || ($t['held']??null)!==[]
        || !empty($w['pending']) || !empty($w['unresolved']) || !empty($w['skipped'])
        || !empty($w['blocked']) || !empty($w['deferred']) || !empty($w['feed_unavailable']))$issues[]='primary';
    if(!isset($a['revision']) || !is_array($a['registered']??null) || ($a['waiting']??null)!==0
        || ($a['unread']??null)!==0 || ($a['active_held']??null)!==0 || !empty($a['unresolved'])
        || !empty($a['last_ready_deferred']) || !empty($a['skipped']) || !empty($a['unverified'])
        || !empty($a['feed_unavailable']) || !empty($a['ready_unavailable']) || !empty($a['source_unavailable'])
        || !empty($state['telegram_ads']['waiting']))$issues[]='additional';
    if($pending || $copies || ($a['pending']??null)!==0)$issues[]='verification';
    return ['ready_issues'=>$issues,'ready_primary_pending'=>$pending,'ready_additional_pending'=>$copies,
        'ready_active_held'=>$a['active_held']??null];
}

function hook_ready_cli(array $argv):void {
    $verify=($argv[1]??null)==='--verify-ready';$scoped=($argv[1]??null)==='--ready-write-native-scoped';$started=time();
    $out=['ok'=>false,'mode'=>$verify?'telegram_ready_verification':'independent_ready_publication',
        'new_posts'=>0,'supplier_calls'=>0,'site_writes'=>0,'updated_pairs'=>0,'unchanged_pairs'=>0,
        'eligible_pairs'=>0,'held_pairs'=>0,'verified_ids'=>[],'eligible_ids'=>[],'unchanged_ids'=>[],
        'held_ids'=>[],'updates'=>[],'deferred'=>[],'scanned_pairs'=>0,'native_receipt_read'=>false];
    $lock=null;
    try{
        hook_need($verify?count($argv)===2:(count($argv)===($scoped?5:4)
            &&preg_match('/\A[a-f0-9]{40}\z/D',$argv[2])===1&&price_ready_pass_sha($argv[3])&&(!$scoped||price_ready_pass_sha($argv[4]))),
            'hook_ready_argument_invalid');
        hook_need(getenv('ANYTOUR_MONITOR_COLLECTION_STARTED_AT')===false
            &&getenv('ANYTOUR_MONITOR_COLLECTOR_RUN_ID')===false,'hook_ready_native_identity_present');
        $root='/var/www/anytoour/data/www/app.anytoour.ru';
        hook_need(realpath($root)===$root&&chdir($root),'hook_bot_root_unavailable');
        $installed=hook_runtime();
        hook_ready_renderer_gate($verify);
        $private='/var/www/anytoour/data/channel-post-operations';
        $path=$private.'/monitor-price-after-collection-v1.jsonl';
        hook_need(realpath($private)===$private&&realpath($path)===$path&&!is_link($path)&&is_file($path),'hook_journal_identity_changed_stop');
        umask(0077);$lock=fopen($path,'r+b');
        hook_need(is_resource($lock)&&flock($lock,LOCK_EX|LOCK_NB),'hook_already_running');
        $opened=fstat($lock);$named=lstat($path);
        hook_need($opened['dev']===$named['dev']&&$opened['ino']===$named['ino']&&!is_link($path)
            &&hook_runtime()===$installed,'hook_journal_identity_changed_stop');
        $history=MonitorJournalWriter::read($lock,$path,hash_file('sha256',__FILE__),$out);
        $state=$history['state']??null;
        hook_need(is_array($state)&&($history['trailing_blank_lines']??null)===0,'hook_journal_incomplete_stop');
        // Independently reversible format flag: the mixed decoder stays installed when OFF.
        if(hook_ready_compact_enabled('/var/www/anytoour/data/hotel-price-monitor/ready-compact-v1.flag'))MonitorJournalWriter::enableCompact($lock);
        ob_start();try{
            require_once $root.'/config.php';
            require_once $root.'/services/ChannelPostRuntime.php';
            require_once $root.'/services/ChannelPostAdminService.php';
            if(is_file($root.'/services/AnyTourPublisherBotConnection.php'))require_once $root.'/services/AnyTourPublisherBotConnection.php';
            if(is_file($root.'/config/TelegramPriceCaption.php'))require_once $root.'/config/TelegramPriceCaption.php';
            ConversationDb::connection();
        }finally{ob_end_clean();}
        [$roster,$feed55]=price_minima_roster(true);
        hook_need(count($roster)===1043&&count($feed55)===43,'hook_ready_scope_changed');
        if($verify){
            // Exact previously stored operations only. No collection/READY
            // read and no owner publishing permit are needed to verify them.
            $out['ready_verification_only']=true;
            $verifyCopies=!empty($state['telegram_ads']['pending']);
            delivery_verify_batch($roster,$state,$lock,$out,time()+($verifyCopies?200:300),1043);
            if($verifyCopies)TelegramDelivery::verify($state,$lock,$out,$started+300);
            $out['telegram_ads']['pending']=count($state['telegram_ads']['pending']??[]);
            $out['ok']=true;hook_output_and_exit($out,$lock);
        }
        $map=TelegramDeliveryRoutes::all();
        $ids=array_values(array_diff(array_keys($map),TelegramPriceRoster::CONFLICTS));
        $routes=TelegramDeliveryRoutes::additional();
        $registered=array_values(array_unique(array_merge(array_column($roster,'tourvisor_hotel_id'),array_keys($routes))));
        hook_need(count($ids)===1581&&count($registered)===1581&&!array_diff($ids,$registered)&&!array_diff($registered,$ids)
            &&($state['telegram_ads']['scope']??null)===TelegramDeliveryRoutes::digest(),'hook_ready_scope_changed');
        $binding=['workflow_sha'=>$argv[2],'policy_sha256'=>$argv[3],
            'roster_sha256'=>price_ready_pass_scope($ids),'routes_sha256'=>TelegramDeliveryRoutes::digest()];
        if($scoped){
            $native='/var/www/anytoour/data/hotel-price-monitor/native-ready-writer';
            foreach(['native_ready_writer.py','price_ready_relay.py'] as $name){$p=$native.'/'.$name;hook_need(realpath($p)===$p&&!is_link($p)&&is_file($p),'hook_ready_native_scope');}
            $binding['source_scope_sha256']=$argv[4];
            $binding['installed_bundle']=hash_file('sha256',__FILE__);
            $binding['installed_writer']=hash_file('sha256',$native.'/native_ready_writer.py');
            $binding['installed_relay']=hash_file('sha256',$native.'/price_ready_relay.py');
        }
        $permit=static function(?array &$approval=null)use($binding):int {
            $main=hook_native_authority('main');$handoff=hook_native_authority('handoff');
            $until=price_ready_pass_permit($handoff,$main,$binding,time());
            // Preserve the exact existing write-address grants. The READY
            // policy changes when publishing may run, never where it may write.
            hook_need(monitor_hook_feed55_approved($handoff)&&TelegramDeliveryRoutes::granted($handoff),'hook_ready_scope_changed');
            $approval=['feed55_approved'=>true,'telegram_ads'=>true];return $until;
        };
        $permitExpires=$permit();
        require_once '/var/www/anytoour/data/www/anytoour.ru/data/db-v1.php';
        $db=v2_data_db();
        $plan=price_ready_pass_prepare($ids,time(),$permitExpires,static fn($ids,$now)=>price_vitrine_db_snapshot($db,$ids,$now));
        $receipt=$plan['receipt'];$entries=$plan['entries'];
        $state=price_ready_pass_begin($state,$receipt,hash_file('sha256',__FILE__),time());
        hook_append($lock,$state);
        $out['ready_receipt']=$receipt;$out['ready_plan_sha256']=$receipt['record_marks_sha256'];
        $out['vitrine_generation']=$receipt['generation'];$out['roster_pairs']=count($roster);
        $out['feed55_admitted_pairs']=count($feed55);$out['budget_seconds']=$receipt['deadline']-$started;
        $out['finish_reserve_seconds']=60;$out['plan_offers']=$plan['offers'];$out['plan_unread']=$plan['unread'];
        define('PRICE_SEPARATE_VERIFY',true);define('PRICE_TG_ADS_ENABLED',true);define('PRICE_PRIMARY_RESELECTION_ENABLED',true);
        $today=new DateTimeImmutable('today',new DateTimeZone('Europe/Moscow'));
        $policy=['pair_limit'=>1000,'admit_until'=>$receipt['admit_until'],'budget_seconds'=>$out['budget_seconds'],'finish_reserve_seconds'=>60];
        // Native UTC 01/06/... passes yield to the independent verifier at 04/09/...
        // Narrow local admission only. Do not change the receipt or renew authority.
        $slot=intdiv($started-60,300)*300+60;
        if($scoped && $started>=$slot && $started<$slot+60){
            $policy['admit_until']=min($policy['admit_until'],$slot+178);
            $policy['native_slot']=true;
        }
        $calculated=static function(array $rows)use($entries):array {
            return array_intersect_key($entries,array_fill_keys(array_column($rows,'tourvisor_hotel_id'),true));
        };
        hook_deliver_channels($roster,$today,$policy,$state,$lock,$installed,$receipt,$permit,$out,$calculated,$entries);
        $state=price_ready_pass_finish($state,$receipt,!empty($out['bounded_pass_stopped']),time());
        hook_append($lock,$state);$out['ready_cycle']=$state['ready_cycle'];
        $out['remaining_unscanned_pairs']=count($roster)-$out['scanned_pairs'];
        $out+=hook_ready_summary($out,$state);
        $out['ok']=true;
    }catch(Throwable $e){
        $message=$e->getMessage();$out['error']=preg_match('/\A[a-z0-9_]+\z/D',$message)?$message:'hook_ready_failed';
        // Never clear pending post intents or invent a terminal receipt after
        // an exception. The next cycle can recover an expired ready window.
    }
    $out['duration_seconds']=time()-$started;
    hook_output_and_exit($out,$lock);
}
if(in_array($argv[1]??null,['--ready-write','--ready-write-native-scoped','--verify-ready'],true)){
    hook_ready_cli($argv);
}

$inspect=getenv('ANYTOUR_MONITOR_HOOK_INSPECT')==='1'||($argv[1]??'')==='--inspect';
$verifyTelegram=($argv[1]??'')==='--verify-telegram';
$prepareJournal=($argv[1]??'')==='--prepare-journal';
$startedAt=time();$native=($argv[1]??'')==='--native-receipt';$nightly=($argv[1]??'')==='--nightly'||$native;
$nativeReceipt=null;$collectionStartedAt=getenv('ANYTOUR_MONITOR_COLLECTION_STARTED_AT')?:null;
$collectorRunId=getenv('ANYTOUR_MONITOR_COLLECTOR_RUN_ID')?:null;
$out=['ok'=>false,'mode'=>$inspect?'read_only_hook_inspection':'existing_monitor_post_feed_hook','new_posts'=>0,'supplier_calls'=>0,'site_writes'=>0,'updated_pairs'=>0,'unchanged_pairs'=>0,'eligible_pairs'=>0,'held_pairs'=>0,'verified_ids'=>[],'eligible_ids'=>[],'unchanged_ids'=>[],'held_ids'=>[],'updates'=>[],'deferred'=>[],'scanned_pairs'=>0];
if(($argv[1]??'')==='--prepare-minima'){
    try{
        $minima=price_minima_prepare($argv,$startedAt);
        echo 'PRICE_MINIMA_READY '.json_encode($minima,JSON_THROW_ON_ERROR)."\n";
        exit(0);
    }catch(Throwable $error){
        $reason=$error->getMessage();
        if(preg_match('/^(hook_|price_minima_|monitor_)[a-z0-9_]{1,72}$/D',$reason)!==1)$reason='price_minima_unavailable';
        fwrite(STDERR,"PRICE_MINIMA_STOP $reason\n");
        exit(2);
    }
}
try{
    if($prepareJournal){
        hook_need(count($argv)===2&&!$inspect&&defined('HOOK_ROSTER_GZIP_B64'),'hook_argument_invalid');
        $path='/var/www/anytoour/data/channel-post-operations/monitor-price-after-collection-v1.jsonl';
        hook_need(realpath($path)===$path&&!is_link($path),'hook_journal_identity_changed_stop');
        $lock=fopen($path,'rb');
        hook_need(is_resource($lock)&&flock($lock,LOCK_SH|LOCK_NB),'hook_already_running');
        umask(0077);
        $prepared=hook_measure($out,'journal_prepare',fn()=>monitor_hook_prepare_history($lock,$path,hash_file('sha256',__FILE__),null,__FILE__));
        $out['ok']=true;$out['journal_preparation']=$prepared;
        hook_output_and_exit($out,$lock);
    }
    if($verifyTelegram){
        hook_need(count($argv)===3 && !$inspect && $collectionStartedAt===null && $collectorRunId===null
            && preg_match('/^[a-f0-9]{64}$/D',$argv[2])===1,'hook_argument_invalid');
    }else hook_need($native?in_array(count($argv),[5,6],true):(count($argv)===1||(($inspect||$nightly)&&count($argv)===2)),'hook_argument_invalid');
    hook_need(!($inspect&&$nightly),'hook_argument_invalid');
    if($native){
        hook_need($collectionStartedAt===null&&$collectorRunId===null,'hook_native_conflicting_identity');
        $standing = preg_match('/\A[a-f0-9]{64}\z/D', $argv[4]) === 1;
        hook_need($standing ? (count($argv)===6 && preg_match('/^[a-f0-9]{64}$/D',$argv[5])===1) : count($argv)===5,
            'price_minima_argument_invalid');
        hook_need(preg_match('/\A[a-f0-9]{40}\z/D',$argv[3])===1 && ($standing
            || preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z\z/D',$argv[4])===1),
            'hook_native_permit_input_invalid');
        $retained=$standing?price_minima_read_retained_receipt($argv[2],$argv[5]):null;
        $nativeReceipt=hook_native_receipt($argv[2],$startedAt,$standing,$standingRaw,$standing,$retained);
        $collectionStartedAt=$nativeReceipt['collection_started_at'];$collectorRunId=$nativeReceipt['collector_run_id'];
        $out['native_receipt']=$nativeReceipt;
    }
    if($nightly){
        $nightGate=monitor_hook_nightly_gate([],$startedAt,$collectionStartedAt,$collectorRunId,[],$nativeReceipt);
        $out['run_policy']=$native?'native_timer_saved_monitor':'collector_saved_monitor';$out['night_date']=$nightGate['night_date'];$out['budget_seconds']=1800;
        if(!$nightGate['due']){
            $out['ok']=true;$out['skipped']=$nightGate['reason'];$out['nightly_cycle_completed']=false;$out['duration_seconds']=time()-$startedAt;
            hook_output_and_exit($out);
        }
    }
    hook_need(defined('HOOK_ROSTER_GZIP_B64')&&defined('HOOK_RUNTIME_PINS_B64'),'hook_bundle_required');
    $root='/var/www/anytoour/data/www/app.anytoour.ru';hook_need(realpath($root)===$root&&chdir($root),'hook_bot_root_unavailable');
    $installed=hook_measure($out,'runtime_validation',fn()=>hook_runtime());
    $private='/var/www/anytoour/data/channel-post-operations';hook_need(!is_link($private)&&realpath($private)===$private,'hook_private_root_changed');
    $path=$private.'/monitor-price-after-collection-v1.jsonl';hook_need(!is_link($path),'hook_journal_symlink');$existed=is_file($path);umask(0077);
    $history=['state'=>null,'attempted_runs'=>[],'pin'=>['sha256'=>hash('sha256',''),'bytes'=>0,'lines'=>0],'trailing_blank_lines'=>0];
    if(!$inspect||$existed){
        hook_need(!($native||$verifyTelegram) || $existed,'hook_journal_preparation_required');
        $lock=fopen($path,$inspect?'rb':(($native||$verifyTelegram)?'r+b':'c+'));hook_need(is_resource($lock)&&flock($lock,($inspect?LOCK_SH:LOCK_EX)|LOCK_NB),'hook_already_running');
        clearstatcache(true,$path);$opened=fstat($lock);$named=lstat($path);
        hook_need(!is_link($path)&&is_array($opened)&&is_array($named)&&$opened['dev']===$named['dev']&&$opened['ino']===$named['ino'],'hook_journal_identity_changed_stop');
        // A deploy may have completed between the first check and our lock. No state is appended until this check passes.
        hook_need(hook_measure($out,'runtime_validation',fn()=>hook_runtime())===$installed,'hook_runtime_changed');
        $history=($native||$verifyTelegram) ? MonitorJournalWriter::read($lock,$path,hash_file('sha256',__FILE__),$out)
            : hook_measure($out,'journal_read',fn()=>monitor_read_rotatable_history($lock,$path));
        clearstatcache(true,$path);$after=fstat($lock);$named=lstat($path);
        foreach(['dev','ino','size','mtime','ctime'] as $key)hook_need(($after[$key]??null)===$opened[$key]&&($named[$key]??null)===$opened[$key],'hook_journal_changed_stop');
        if($inspect){flock($lock,LOCK_UN);fclose($lock);$lock=null;}
    }
    hook_need(!$existed||$history['pin']['bytes']>0,'hook_journal_incomplete_stop');
    hook_need($inspect||$history['trailing_blank_lines']===0,'hook_journal_trailing_blank_stop');
    $out['journal_read']=$history['pin'];
    $state=$history['state']??['schema'=>1,'pending'=>null,'completed'=>[]];
    if($verifyTelegram){
        $last=$state['nightly_cycle']??[];
        hook_need(in_array($last['state']??null,['completed','budget_exhausted'],true)
            && ($last['native_receipt_sha256']??null)===$argv[2]
            && ($state['pending']??null)===null && !isset($state['feed_batch'])
            && ($last['verify_bundle']??null)===hash_file('sha256',__FILE__)
            && ($last['separate_verification']??false)===true,'hook_verify_terminal_required');
        $out['mode']='telegram_verification';
        $out['receipt_sha256']=$argv[2];
        ob_start();try{require_once $root.'/config.php';require_once $root.'/services/ChannelPostRuntime.php';
            require_once $root.'/services/ChannelPostAdminService.php';}finally{ob_end_clean();}
        [$scope]=price_minima_roster(($last['feed55_admitted']??false)===true);
        $verifyAds=!empty($state['telegram_ads']['pending']);
        delivery_verify_batch($scope,$state,$lock,$out,$startedAt+($verifyAds?200:300),1043);
        if($verifyAds)TelegramDelivery::verify($state,$lock,$out,$startedAt+300);
        $out['ok']=true;
        hook_output_and_exit($out,$lock);
    }
    $feed55Approved=$telegramAdsApproved=null;
    if($native){
        hook_need(is_resource($lock)&&time()+300<$nativeReceipt['deadline'],'hook_native_deadline_elapsed');
        $binding=['receipt_sha256'=>$nativeReceipt['receipt_sha256'],'workflow_sha'=>$argv[3],
            'bundle_sha256'=>hash_file('sha256',__FILE__),'app_sha'=>$installed];
        $binding += $standing
            ? ['standing_policy_sha256'=>$argv[4], 'receipt_cutoff'=>$nativeReceipt['deadline'] - 300]
            : ['handoff_updated_at'=>$argv[4]];
        $checkWindow=static function(?array &$permit=null)use($binding,$nativeReceipt,&$feed55Approved,&$telegramAdsApproved):int{
            $expiry=hook_native_require_window($binding,'hook_native_authority',$permit);
            $approved=($permit['feed55_approved']??false)===true;
            hook_need($feed55Approved===null||$feed55Approved===$approved,'hook_feed55_scope_changed_stop');
            $feed55Approved=$approved;
            $ads=($permit['telegram_ads']??false)===true;
            hook_need($telegramAdsApproved===null||$telegramAdsApproved===$ads,'telegram_scope_changed_stop');
            $telegramAdsApproved=$ads;
            hook_need(time()+300<$nativeReceipt['deadline'],'hook_native_deadline_elapsed');
            return $expiry;
        };
        $permitExpiry=hook_measure($out,'writer_permit', $checkWindow);
        if($standing){
            $vitrineGeneration=null;
            $preparedMinima=hook_measure($out,'minima_read',function()use($path,$lock,$history,$binding,$nativeReceipt,$feed55Approved,$argv,&$vitrineGeneration){
                return price_minima_open($path,$lock,$history,$binding,$nativeReceipt,$feed55Approved,$argv[5],$vitrineGeneration);
            });
            $out['minima_sha256']=$argv[5];$out['vitrine_generation']=$vitrineGeneration;
        }
    }
    if(!$nightly && !$inspect)hook_need(($state['nightly_cycle']['collector_run_id']??null)!==MONITOR_TV1582_RUN
        || ($state['nightly_cycle']['state']??null)!=='started','tv1582_regular_collector_required');
    if($history['state']===null&&!$inspect)hook_append($lock,$state);
    if(!$inspect)hook_reconcile_channel_preflight($state,$lock,$out);
    if(!$inspect){
        $expiredRecovery=monitor_hook_expired_cycle_recovery_proof();
        if(($state['nightly_cycle']['collector_run_id']??null)===$expiredRecovery['collector_run_id']&&($state['nightly_cycle']['state']??null)==='started'){
            $childRaw=hook_read($private.'/'.$expiredRecovery['operation'].'/receipt.jsonl');
            $closed=monitor_hook_close_expired_reconciled_cycle($state,$history['pin'],monitor_hook_cycle_journal_pin($childRaw),
                monitor_hook_parse_journal($childRaw,$expiredRecovery['operation']),$startedAt);
            hook_need($closed!==null,'hook_expired_cycle_recovery_terminal_missing');hook_append($lock,$closed);$state=$closed;
            $out['reconciled_prior_collector']=['collector_run_id'=>$expiredRecovery['collector_run_id'],'recovery_run_id'=>$expiredRecovery['recovery_run_id'],
                'recovery_result_sha256'=>$expiredRecovery['recovery_result_sha256'],'state'=>'interrupted_reconciled','post_writes'=>0,'feed_writes'=>0];
        }
    }
    if($nightly){
        $cycleRecovery=monitor_hook_cycle_recovery_proof();
        if(($state['nightly_cycle']['collector_run_id']??null)===$cycleRecovery['collector_run_id']&&($state['nightly_cycle']['state']??null)==='started'){
            $childRaw=hook_read($private.'/'.$cycleRecovery['operation'].'/receipt.jsonl');
            $closed=monitor_hook_close_reconciled_cycle($state,$history['pin'],monitor_hook_cycle_journal_pin($childRaw),
                monitor_hook_parse_journal($childRaw,$cycleRecovery['operation']),$startedAt);
            hook_need($closed!==null,'hook_cycle_recovery_terminal_missing');
            hook_append($lock,$closed);$state=$closed;
            $out['reconciled_prior_collector']=['collector_run_id'=>$cycleRecovery['collector_run_id'],'state'=>'interrupted_reconciled','post_writes'=>0,'feed_writes'=>0];
        }
        $closedReadFailure=monitor_hook_close_saved_read_failure($state,$history['pin'],$startedAt);
        if($closedReadFailure!==null){
            hook_append($lock,$closedReadFailure);$state=$closedReadFailure;
            $proof=monitor_hook_saved_read_failure_proof();
            $out['reconciled_prior_collector']=['collector_run_id'=>$proof['run_id'],
                'original_job_id'=>$proof['job_id'],'original_result_sha256'=>$proof['result_sha256'],
                'state'=>'interrupted_reconciled','post_writes'=>0,'feed_writes'=>0];
        }
        if ($native && $standing) {
            hook_reconcile_tv109_feed($state,$lock,$history,$installed,$out,$checkWindow,$collectorRunId);
            hook_reconcile_tv95159_feed($state,$lock,$history,$installed,$out,$checkWindow,$collectorRunId);
            hook_reconcile_tv630_hold($state,$lock,$history,$installed,$out,$checkWindow,$collectorRunId);
        }
        $attemptedRuns=$history['attempted_runs'];
        $pending=$state['pending']??[];
        $newNativeReceipt=$native&&!isset($attemptedRuns['run:'.$collectorRunId])
            &&($state['nightly_cycle']['collector_run_id']??null)!==$collectorRunId;
        if(($state['xml_pending']['kind']??null)==='max_expiry'){
            hook_need($newNativeReceipt&&$standing&&!$inspect&&$feed55Approved===true,'expiry_new_receipt_required');
            delivery_expiry_resume($state,$lock,$out,$nativeReceipt,$attemptedRuns,$installed,$checkWindow);
        }
        if($newNativeReceipt&&($pending['defer_feed']??false)===true&&!isset($pending['child_failure'])){
            $child=hook_journal($pending['operation']);
            if(($child['complete']??false)===true){
                hook_stage_feed_pair($state,$lock,$child);
                $pending=[];
            }
        }
        if ($newNativeReceipt && is_array($pending['collector_cycle']??null)) {
            $reconcileButton=monitor_hook_telegram_button_pending($state) || monitor_hook_max_button_pending($state);
            if ($reconcileButton || hook_can_recover_interrupted_attempt($pending)) {
                hook_measure($out,'writer_permit',$checkWindow);
                if ($reconcileButton) {
                    hook_reconcile_button_hold($state,$lock,$installed,$checkWindow);
                } else {
                    hook_resolve_local_attempt($state,$lock,$installed,$checkWindow,$nativeReceipt['deadline'],true);
                }
                $out['reconciled_prior_collector']=['collector_run_id'=>$state['nightly_cycle']['collector_run_id']]
                    +$state['nightly_cycle']['attempt_recovery'];
            }
        }
        if(isset($state['feed_batch'])){
            hook_need($newNativeReceipt&&$state['pending']===null,'hook_feed_batch_pending_stop');
            // Prove the new receipt would be admitted before touching a prior feed.
            $previous=$state;
            if($previous['nightly_cycle']['state']==='started')$previous['nightly_cycle']['state']='budget_exhausted';
            $recoveryGate=monitor_hook_nightly_gate($previous,time(),$collectionStartedAt,$collectorRunId,$attemptedRuns,$nativeReceipt);
            hook_need($recoveryGate['due'],'hook_feed_batch_recovery_not_due_stop');
            ob_start();
            try{
                require_once $root.'/config.php';
                require_once $root.'/services/ChannelPostRuntime.php';
                require_once $root.'/services/ChannelPostAdminService.php';
            }finally{ob_end_clean();}
            $recoveryRegistry=new ChannelPostRegistryService(ConversationDb::connection());
            hook_flush_feed_batch($state,$lock,$installed,$out,$checkWindow,$nativeReceipt['deadline'],true,$recoveryRegistry->publication(...));
        }
        $nightGate=monitor_hook_nightly_gate($state,$native?time():$startedAt,$collectionStartedAt,$collectorRunId,$attemptedRuns,$nativeReceipt);
        if($nightGate['blocked'] && ($state['nightly_cycle']['collector_run_id']??null)===MONITOR_TV1582_RUN
            && monitor_tv1582_finish_pending($state,$lock,$history,$installed,$out,$checkWindow??null,$nativeReceipt['collector_run_id']??null)){
            $nightGate=monitor_hook_nightly_gate($state,$native?time():$startedAt,$collectionStartedAt,$collectorRunId,$attemptedRuns,$nativeReceipt);
        }
        if(!$nightGate['due']){
            $out['ok']=!$nightGate['blocked'];$out['skipped']=$nightGate['reason'];$out['nightly_cycle_completed']=false;
            $out['prior_nightly_cycle']=$nightGate['cycle']??null;$out['duration_seconds']=time()-$startedAt;
            if($nightGate['blocked'])$out['error']=$nightGate['reason'];
            hook_output_and_exit($out,$lock);
        }
        $recover=false;
        if($native && $standing && !$inspect){
            $proof=priceOriginalBatchProof();
            $marker=$state['price_original_settlement']??null;
            $matches=0;
            foreach($proof['prior_telegram_children'] as $tv=>$child){
                $prior=$state['telegram_pending'][$tv]??null;
                if($prior!==null && hash('sha256',json_encode($prior,JSON_THROW_ON_ERROR))===$child['plan']['pending_sha256'])$matches++;
            }
            if($matches>0){
                hook_need($matches===3 && $marker===null && $history['state']===$state,'inspect_original_batch');
                $state=priceRecoverNativeBatch($lock,$private,$history,$standingRaw,$nativeReceipt,
                    $startedAt,$checkWindow,$nightGate['cycle']);
                $recover=true;
                $out['original_recovery']=['registry_verified'=>[949,64914],'expired_without_write'=>[1255],'provider_writes'=>0];
            }
        }
        if(!$recover){
            if($native && $standing && $telegramAdsApproved){
                hook_need($feed55Approved && !$inspect && monitor_price_live_mode()==='both'
                    && $history['state']===$state,'telegram_scope_changed_stop');
                ob_start();
                try{require_once $root.'/config.php';require_once $root.'/services/ChannelPostRuntime.php';
                    require_once $root.'/services/ChannelPostAdminService.php';}finally{ob_end_clean();}
                TelegramDelivery::prepare($lock,$state);
                define('PRICE_TG_ADS_ENABLED',true);
            }
            $state['nightly_cycle']=$nightGate['cycle'];hook_append($lock,$state);
        }
    }
    if($state['pending']!==null){
        hook_need(!$inspect,'hook_pending_operation_inspect_journal');
        if($native)hook_measure($out,'writer_permit',$checkWindow);
        if (isset($state['pending']['local_attempt_failure'])) {
            $reconciled=hook_resolve_local_attempt($state,$lock,$installed,$native?$checkWindow:null,$nativeReceipt['deadline']??null);
            $out[$reconciled==='complete'?'reconciled_prior_feed':'reconciled_prior_hold']=true;
        } else {
            $reconciled=hook_finish_feed($state,$lock,$installed,$out);
            $out[$reconciled==='held_before_write'?'reconciled_prior_hold':'reconciled_prior_feed']=true;
        }
    }
    hook_need(!isset($state['feed_batch']),'hook_feed_batch_pending_stop');
    hook_need(!isset($state['holds'])||is_array($state['holds']),'hook_hold_state_invalid');
    ob_start();try{require_once $root.'/config.php';require_once $root.'/services/ChannelPostRuntime.php';require_once $root.'/services/ChannelPostAdminService.php';}finally{ob_end_clean();}
    $split=$native && $standing && !$inspect;
    if($split && is_file($root."/services/AnyTourPublisherBotConnection.php"))require_once $root."/services/AnyTourPublisherBotConnection.php";
    if($split && is_file($root."/config/TelegramPriceCaption.php"))require_once $root."/config/TelegramPriceCaption.php";
    if(!$split){$db=ConversationDb::connection();$registry=new ChannelPostRegistryService($db);}
    [$roster,$feed55Ids]=price_minima_roster($feed55Approved===true);
    if($feed55Approved===true)$out['feed55_admitted_pairs']=count($feed55Ids);
    $today=new DateTimeImmutable('today',new DateTimeZone('Europe/Moscow'));
    $roster=monitor_hook_order($roster,$state['completed']);
    if(!$split)$roster=hook_measure($out,'publication_order_read',static function () use ($roster,$today) {
        return hook_publication_order($roster,hook_read(getcwd().'/feed/hotel-posts-all.xml',4000000),$today,time());
    });
    $policy=monitor_hook_pass_policy($nightly,count($roster),$nightly?$startedAt:time());
    if($native){
        $policy['admit_until']=min($policy['admit_until'],$nativeReceipt['deadline']-$policy['finish_reserve_seconds'],$permitExpiry);
        $policy['budget_seconds']=$nativeReceipt['deadline']-$startedAt;
    }
    $out['budget_seconds']=$policy['budget_seconds'];$out['finish_reserve_seconds']=$policy['finish_reserve_seconds'];
    $out['roster_pairs']=count($roster);
    if($split){
        // Only the independently rendered three-feed contract can release
        // Telegram from the legacy inline HOTEL settlement path.
        define('PRICE_SEPARATE_VERIFY',monitor_price_live_mode()==='both');
        $state['nightly_cycle']['separate_verification']=PRICE_SEPARATE_VERIFY;
        $state['nightly_cycle']['verify_bundle']=hash_file('sha256',__FILE__);
        $state['nightly_cycle']['feed55_admitted']=$feed55Approved===true;
        hook_deliver_channels($roster,$today,$policy,$state,$lock,$installed,$nativeReceipt,$checkWindow,$out,$preparedMinima);
    }else{
    $preloaded=$native?hook_measure($out,'preflight_batch',fn()=>hook_preload_context($roster,$db,$registry)):null;
    // Keep at least 90 seconds for each stage when the native window allows it.
    // Primary work keeps its urgency order and resumes from confirmed pairs next cycle.
    $promotedCutoff = $native && $policy['admit_until'] - time() >= 180 ? $policy['admit_until'] - 90 : null;
    $pairPolicy = $policy;
    if ($promotedCutoff !== null) $pairPolicy['admit_until'] = $promotedCutoff;
    if ($native) $out['promoted_reserved_seconds'] = $promotedCutoff === null ? 0 : $policy['admit_until'] - $promotedCutoff;
    $snapshotsFetchedAt=time();
    // Read each ordered group when we reach it and check the cutoff before every retry.
    $snapshots=$native ? [] : hook_measure($out,'monitor_read',fn()=>hook_snapshots($roster,$today));
    $out['snapshot_reads']=$native ? 0 : 1;
    $nativeRead=static function(string $url)use(&$pairPolicy):string {
        hook_need(time()<$pairPolicy['admit_until'],'hook_native_deadline_elapsed');
        return hook_retained_source($url);
    };
    $routeCache=[];
    foreach($roster as $rosterIndex=>$row){
        $admittedPairs=$out['updated_pairs']+count($state['feed_batch']['pairs']??[]);
        if(!$inspect&&!monitor_hook_can_start_pair($pairPolicy,time(),$admittedPairs)){$out['bounded_pass_stopped']=true;break;}
        $tv=$row['tourvisor_hotel_id'];
        if(($native && !array_key_exists($tv,$snapshots)) || ($nightly && monitor_hook_snapshot_refresh_due($snapshotsFetchedAt,time()))){
            $snapshotsFetchedAt=time();
            $readRows=array_slice($roster,$rosterIndex,$native ? 25 : null);
            $out['snapshot_reads']++;
            try {
                $snapshots=hook_measure($out,'monitor_read',fn()=>hook_snapshots($readRows,$today,$native ? $nativeRead : null,$native));
            } catch (RuntimeException $error) {
                if (!$native || $error->getMessage()!=='hook_native_deadline_elapsed') throw $error;
                $out['bounded_pass_stopped']=true;
                break;
            }
            if(!monitor_hook_can_start_pair($pairPolicy,time(),$admittedPairs)){$out['bounded_pass_stopped']=true;break;}
        }
        $out['scanned_pairs']++;
        if ($native && $snapshots[$tv]===null) $out['source_unread_ids'][]=$tv;
        if ($tv===630 && isset($state['tv630_hold'])) {
            $proof=monitor_hook_tv630_proof();
            $child=hook_journal($proof['operation']);
            hook_need($state['tv630_hold']===$proof && is_array($child) && monitor_hook_tv630_original_child($child),
                'hook_tv630_hold_evidence_changed');
            $out['held_pairs']++;
            $out['held_ids'][]=$tv;
            $out['deferred'][]=['tourvisor_hotel_id'=>$tv,'reason'=>'tv630_unconfirmed_provider_attempt'];
            continue;
        }
        if($tv===1582 && isset($state['tv1582_hold'])){
            $out['held_pairs']++;$out['held_ids'][]=$tv;
            $out['deferred'][]=['tourvisor_hotel_id'=>$tv,'reason'=>'tv1582_partial_operation_superseded'];continue;
        }
        if(isset($state['holds'][$tv])){
            $hold=$state['holds'][$tv];hook_need(is_array($hold)&&is_string($hold['operation']??null),'hook_hold_state_invalid');
            $journal=hook_journal($hold['operation']);
            $reason=monitor_hook_hold_reason($tv,$hold,$journal);
            if ($native && !$inspect && $reason==='unconfirmed_provider_attempt_unchanged') {
                hook_recheck_address_hold($state,$lock,$tv,$collectorRunId,$nativeReceipt['deadline']);
                $reason=$state['holds'][$tv]['reason'];
            }
            $out['held_pairs']++;$out['held_ids'][]=$tv;$out['deferred'][]=['tourvisor_hotel_id'=>$tv,'reason'=>$reason];continue;
        }
        try{
            if ($native && $snapshots[$tv]===null) {
                $out['deferred'][]=['tourvisor_hotel_id'=>$tv,'reason'=>'saved_source_transport_unavailable'];
                continue;
            }
            $snapshot=$snapshots[$tv];
            $unpriced=($snapshot['item']['state']??'')==='no_fresh_observation';
            if(!$inspect&&$unpriced){
                $out['deferred'][]=['tourvisor_hotel_id'=>$tv,'reason'=>'no_fresh_observation'];continue;
            }
            // An unresolved operation must never be hidden by a later change to its route.
            $prior=null;
            if(!$unpriced){
                $price=monitor_price_observation($snapshot,$tv,time());
                $op=monitor_price_operation($price);
                $prior=hook_journal($op);
            }
            if(is_array($prior)&&array_key_exists('terminal',$prior)){
                hook_need(($prior['terminal']['state']??null)==='abandoned_before_write'&&($prior['operation']??null)===$op
                    &&is_string($prior['_terminal_journal_sha256']??null)&&preg_match('/\A[a-f0-9]{64}\z/D',$prior['_terminal_journal_sha256'])===1
                    &&($prior['posts']??null)===[]&&($prior['configs']??null)===[]&&($prior['complete']??false)===false,'hook_record_terminal_invalid_stop');
                $out['deferred'][]=['tourvisor_hotel_id'=>$tv,'reason'=>'abandoned_before_write_record'];continue;
            }
            hook_need($prior===null||($prior['complete']??false)===true,'hook_post_outcome_unresolved_stop');
            $routeDeadline=$inspect?null:$pairPolicy['admit_until']-($promotedCutoff!==null?45:0);
            if($routeCache===[]){
                hook_measure($out,'route_feeds',static function()use(&$routeCache,$routeDeadline):void{
                    hook_route_feeds($routeCache,$routeDeadline);
                });
            }
            $row=hook_route_row($row,$routeCache,static fn(int $id)=>$registry->publication($id));
            $context=$inspect?hook_measure($out,'post_context',fn()=>hook_context($row,$registry)):null;
            if($inspect)$out['verified_ids'][]=$tv;
            if($unpriced){$out['deferred'][]=['tourvisor_hotel_id'=>$tv,'reason'=>'no_fresh_observation'];continue;}
            $context=$context??hook_measure($out,'post_context',fn()=>hook_context($row,$registry,$preloaded));
            if(!$inspect)$out['verified_ids'][]=$tv;
            $knownFailure=monitor_hook_known_failure($row,$price);hook_need($knownFailure===null,$knownFailure??'hook_known_failure');
            if($prior!==null){
                foreach($context as $p)hook_need(($p['snapshot']['metadata']['monitor_price_record_id']??null)===$price['record_id'],'hook_completed_record_no_longer_current');
                $out['unchanged_pairs']++;$out['unchanged_ids'][]=$tv;continue;
            }
            if(!$inspect)hook_measure($out,'route_provider',static fn()=>hook_route_provider($row,$context,$routeDeadline));
            $r=array_intersect_key($row,array_flip(['key','hotel_id','tourvisor_hotel_id','logical_id','original_publication_operation','cover_sha256']));$r['channel_texts']=[];
            if(array_key_exists('legacy_proof',$row)){$r['legacy_proof']=$row['legacy_proof'];$r['posts']=$row['posts'];}
            if(array_key_exists('caption_proof',$row)){$r['caption_proof']=$row['caption_proof'];$r['posts']=$row['posts'];}
            foreach($context as $channel=>$p){$text=monitor_hook_draft($row['templates'][$channel],$price);$old=$p['snapshot']['text'];
                $r['channel_texts'][$channel]=['old_text'=>$old,'old_text_sha256'=>hash('sha256',$old),'new_text'=>$text,'new_text_sha256'=>hash('sha256',$text)];
                if(!array_key_exists('legacy_proof',$row)&&!array_key_exists('caption_proof',$row))$r['channel_texts'][$channel]['original_text_sha256']=$row['original_text_sha256'];
                $r['channel_texts'][$channel]['expected_version_id']=(int)$p['version_id'];$r['channel_texts'][$channel]['expected_post_url']=$row['posts'][$channel];}
            $input=['operation'=>$op,'price_basis'=>'scheduled_monitor_result','monitor_snapshot'=>$snapshot,'button_text'=>'✈️ Узнать стоимость тура','feed_binding'=>$row['feed_binding'],'rows'=>[$r]];
            $raw=json_encode($input,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
            if(!$inspect){
                try{$attemptReadback=hook_attempt_before($input,hash('sha256',$raw),$context);}
                catch(HookRouteMismatch $conflict){throw $conflict;}
                catch(Throwable $error){throw new RuntimeException('hook_attempt_evidence_unavailable_stop',0,$error);}
            }
        }catch(HookRouteMismatch $e){
            $out['route_held_ids'][]=$tv;
            $out['deferred'][]=['tourvisor_hotel_id'=>$tv,'reason'=>'route_mismatch_hold']+$e->evidence;
            continue;
        }catch(Throwable $e){
            if(str_contains($e->getMessage(),'unresolved')||str_contains($e->getMessage(),'incomplete')||str_ends_with($e->getMessage(),'_stop'))throw $e;
            if($e->getMessage()==='hook_route_deadline'){
                if($promotedCutoff!==null)$out['primary_stopped_for_feed_flush']=true;
                $out['bounded_pass_stopped']=true;break;
            }
            $out['deferred'][]=['tourvisor_hotel_id'=>$tv,'reason'=>preg_match('/\A[a-z0-9_]+\z/D',$e->getMessage())?$e->getMessage():'hook_candidate_invalid'];continue;
        }
        $out['eligible_pairs']++;$out['eligible_ids'][]=$tv;if($inspect)continue;
        if($native){
            try{
                hook_fresh_write_permit($out,$checkWindow);
            }catch(RuntimeException $e){
                $out['admission_stop_reason']=$e->getMessage();$out['bounded_pass_stopped']=true;break;
            }
            // Leave time for the last edit and feed verification before the promoted reserve.
            $nearPromotedReserve=$promotedCutoff!==null&&time()+45>=$promotedCutoff;
            if(!monitor_hook_can_start_pair($pairPolicy,time(),$admittedPairs)||$nearPromotedReserve){
                if($nearPromotedReserve)$out['primary_stopped_for_feed_flush']=true;
                $out['bounded_pass_stopped']=true;break;
            }
        }
        $state['pending']=['tourvisor_hotel_id'=>$tv,'operation'=>$op,'phase'=>'post_started','at'=>gmdate('c'),
            'collector_cycle'=>$nightly?monitor_hook_preflight_cycle_identity($state['nightly_cycle']):null,
            'attempt_readback'=>$attemptReadback];
        if($native){
            $state['pending']['defer_feed']=true;
            $state['pending']['requires_feed55']=isset($feed55Ids[$tv]);
        }
        hook_append($lock,$state);
        $failure=null;
        $localOutcome=null;
        $maxAttempt=null;
        $channelStatus=null;
        $telegramCandidate=null;
        try{hook_measure($out,'post_edit',function()use($installed,$op,$tv,$row,$raw,$native,$pairPolicy,&$failure){return hook_child(base64_decode(HOOK_EDITOR_B64,true),['EXPECTED_INSTALLED_SHA'=>$installed,'APPROVED_UPDATE_OPERATION'=>$op,'APPROVED_UPDATE_TOURVISOR_ID'=>$tv,'APPROVED_UPDATE_HOTEL_ID'=>$row['hotel_id'],'APPROVED_UPDATE_KEY_B64'=>base64_encode($row['key']),'APPROVED_UPDATE_LOGICAL_B64'=>base64_encode($row['logical_id']),'APPROVED_MANIFEST_SHA256'=>hash('sha256',$raw),'MANIFEST_BASE64'=>base64_encode($raw),'APPROVED_PRICE_PREFLIGHT_RETRY_UNTIL'=>$native ? $pairPolicy['admit_until'] : null],$failure);});}
        catch(Throwable $e){
            if($failure!==null){
                $state['pending']['child_failure']=$failure;
                if(monitor_hook_channel_preflight_failure($failure))$state['pending']['preflight_progress']=monitor_hook_preflight_progress($out,count($roster),$startedAt,time());
                hook_append($lock,$state);
                if(monitor_hook_channel_preflight_failure($failure)){
                    $terminal=hook_abandon_failed_preflight($op,$failure);hook_stop_channel_preflight($state,$lock,$terminal,$out);
                }
                if (monitor_hook_local_attempt_failure('post_started',$e->getMessage(),$failure)
                    && hook_has_local_attempt($state['pending'])) {
                    $state['pending']['local_attempt_failure']=$failure['error'];
                    hook_append($lock,$state);
                    $localOutcome=hook_resolve_local_attempt($state,$lock,$installed,$native?$checkWindow:null,$nativeReceipt['deadline']??null,false,$maxAttempt,$channelStatus,
                        $native && $standing ? ['manifest'=>$raw,'native'=>$standingRaw,'until'=>$pairPolicy['admit_until']] : null,
                        $telegramCandidate,$native && $standing ? 'hook_continue_telegram' : null);
                } elseif(monitor_hook_local_preflight_failure($failure)){
                    $terminal=hook_abandon_failed_preflight($op,$failure);$held=monitor_hook_apply_abandonment($state,$terminal);
                    hook_need($held!==null,'hook_no_write_terminal_missing_stop');$state=$held;hook_append($lock,$state);
                    $out['held_pairs']++;$out['held_ids'][]=$tv;
                    $out['deferred'][]=['tourvisor_hotel_id'=>$tv,'reason'=>'abandoned_before_write','preflight_error'=>$failure['error']];continue;
                }
            }
            if ($localOutcome===null) throw $e;
        }
        if($native&&$localOutcome===null){
            $confirmed=hook_journal($op);
            hook_need(is_array($confirmed),'hook_post_outcome_unresolved_stop');
            hook_stage_feed_pair($state,$lock,$confirmed);
            $out['provider_confirmed_pairs']=($out['provider_confirmed_pairs']??0)+1;
            if(count($state['feed_batch']['pairs'])===HOOK_FEED_BATCH_SIZE){
                hook_flush_feed_batch($state,$lock,$installed,$out,$checkWindow,$nativeReceipt['deadline']);
            }
            continue;
        }
        if ($localOutcome===null) {
            try {
                hook_finish_feed($state,$lock,$installed,$out);
            } catch (RuntimeException $error) {
                $pending=$state['pending'];
                if (!monitor_hook_local_attempt_failure($pending['phase'],$error->getMessage(),$pending['child_failure']??null)
                    || !hook_has_local_attempt($pending)) throw $error;
                $state['pending']['local_attempt_failure']=$pending['child_failure']['error']??$error->getMessage();
                hook_append($lock,$state);
                $localOutcome=hook_resolve_local_attempt($state,$lock,$installed,$native?$checkWindow:null,$nativeReceipt['deadline']??null);
            }
        }
        if ($localOutcome!==null && $localOutcome!=='complete') {
            $out['held_pairs']++;
            $out['held_ids'][]=$tv;
            $detail=['tourvisor_hotel_id'=>$tv,'reason'=>$localOutcome];
            if ($channelStatus!==null) $detail['channel_status']=$channelStatus;
            if (($failure['error']??null)==='max_edit_window_closed' && $maxAttempt===null) $detail['max_skip']='max_edit_window_closed';
            if (isset($telegramCandidate)) $detail['telegram_candidate']=$telegramCandidate;
            if (!empty($telegramCandidate) && ($channelStatus['telegram']??null)==='confirmed') {
                $detail['telegram_delivery_verified_at']=gmdate('c');
            }
            if ($maxAttempt!==null) {
                $detail['max_edit_attempt']=$maxAttempt;
                $error=$failure['error']??null;
                if (in_array($error,['max_content_edit_readback_mismatch','max_read_failed','max_final_photo_body_button_mismatch',
                    'max_price_link_not_verified_no_retry','max_final_price_link_not_verified_no_retry'],true)) $detail['readback_error']=$error;
            }
            $out['deferred'][]=$detail;
            continue;
        }
        $out['updated_pairs']++;
        $confirmed=hook_journal($op);$postReceipts=[];
        foreach($confirmed['posts'] as $post)$postReceipts[]=$post['receipt'];
        $out['updates'][]=['tourvisor_hotel_id'=>$tv,'operation'=>$op,'price'=>$price['price'],'record_id'=>$price['record_id'],'posts'=>$postReceipts,'feed_operation'=>$state['completed'][$tv]['feed_operation']];
    }
    if($native&&isset($state['feed_batch'])){
        hook_flush_feed_batch($state,$lock,$installed,$out,$checkWindow,$nativeReceipt['deadline']);
    }
    }
    if($nightly){
        $state['nightly_cycle']['state']=!empty($out['bounded_pass_stopped'])?'budget_exhausted':'completed';
        $state['nightly_cycle']['finished_at']=gmdate('c');$state['nightly_cycle']['duration_seconds']=time()-$startedAt;
        if (!empty($out['source_unread_ids'])) $state['nightly_cycle']['source_unread_ids']=$out['source_unread_ids'];
        foreach(['updated_pairs','unchanged_pairs','eligible_pairs','held_pairs','scanned_pairs'] as $key)$state['nightly_cycle'][$key]=$out[$key];
        $state['nightly_cycle']['remaining_unscanned_pairs']=count($roster)-$out['scanned_pairs'];hook_append($lock,$state);
        $out['nightly_cycle_completed']=$state['nightly_cycle']['state']==='completed';$out['nightly_cycle']=$state['nightly_cycle'];
    }
    if(isset($out['admission_stop_reason']))throw new RuntimeException($out['admission_stop_reason']);
    if ($native) {
        // The original primary cycle is already terminal and cannot be replayed if the tail stops.
        $out['primary_cycle_completed'] = $out['nightly_cycle_completed'];
        $out['installed_sha'] = $installed;
        $out['promoted_posts'] = ['status'=>'deferred_at_primary_cutoff'];
        $now = time();
        $reservedTime = !$split && $promotedCutoff !== null && ($now >= $promotedCutoff || !empty($out['primary_stopped_for_feed_flush']))
            && $now+30 < $policy['admit_until']
            && empty($out['admission_stop_reason']);
        if($split)$out['promoted_posts']=['status'=>'outside_independent_delivery'];
        elseif ($out['primary_cycle_completed'] || $reservedTime) {
            hook_need($state['pending'] === null, 'hook_pending_operation_requires_reconciliation');
            $out['primary_yielded_for_promoted'] = !$out['primary_cycle_completed'];
            $promotedOut=[];
            try{
                hook_measure($out, 'promoted_posts', static function () use ($lock, $root, $installed, $checkWindow, &$promotedOut) {
                    hook_native_promoted($lock, $root, $installed, $checkWindow, $promotedOut);
                });
            }finally{
                $out['promoted_posts']=$promotedOut['promoted_posts']??['status'=>'held_before_write'];
                $out['phase_timings_ms']['promoted']=hook_phase_metrics($promotedOut['timings_ms']??[]);
                // The pinned APP tail combines plan, provider write and readback.
                $out['phase_timings_ms']['promoted']['provider_edit_ms']=null;
                $out['phase_timings_ms']['promoted']['total_ms']=$out['timings_ms']['promoted_posts'];
            }
        }
    }
    $out['ok']=true;$out['installed_sha']=$installed;$out['roster_pairs']=count($roster);$out['completed_at']=gmdate('c');
    $out['existing_monitor_home_matches']=realpath((string)getenv('HOME').'/www/anytoour.ru/data')==='/var/www/anytoour/data/www/anytoour.ru/data';
}catch(Throwable $e){$out['error']=preg_match('/\A[a-z0-9_]+\z/D',$e->getMessage())?$e->getMessage():'hook_failed_read_original_journal';if(is_array($state['pending']['child_failure']??null))$out['child_failure']=$state['pending']['child_failure'];}
$out['duration_seconds']=time()-$startedAt;
$out['phase_timings_ms']['primary']=hook_phase_metrics($out['timings_ms']??[]);
if(isset($state['feed_batch'])){
    $batchPending=$state['feed_batch'];
    $out['feed_batch_pending']=['phase'=>$batchPending['started']===null?'awaiting_feed_write':'awaiting_feed_readback',
        'ids'=>array_keys($batchPending['pairs']),'operation'=>$batchPending['started']['operation']??null];
}
$out['remaining_unscanned_pairs']=is_array($roster??null)?count($roster)-$out['scanned_pairs']:($out['remaining_unscanned_pairs']??null);
$out['deferred_counts']=[];$out['error_counts']=[];
foreach($out['deferred'] as $item){$reason=$item['reason'];$out['deferred_counts'][$reason]=($out['deferred_counts'][$reason]??0)+1;
    if(!in_array($reason,['no_fresh_observation','abandoned_before_write','abandoned_before_write_record'],true))$out['error_counts'][$reason]=($out['error_counts'][$reason]??0)+1;}
if(isset($out['error']))$out['error_counts'][$out['error']]=($out['error_counts'][$out['error']]??0)+1;
$out['budget_overrun_seconds']=max(0,$out['duration_seconds']-($out['budget_seconds']??480));
if($nightly&&($out['ok']??false)!==true)$out['nightly_cycle_completed']=false;
hook_output_and_exit($out,$lock??null);
