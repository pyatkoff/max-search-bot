<?php
declare(strict_types=1);
function check(bool $valid,string $reason):void {if (!$valid) throw new RuntimeException($reason);}
$root='/var/www/anytoour/data';
$app=$root.'/www/app.anytoour.ru';
$hook=$root.'/www/anytoour.ru/data/monitor-price-hook.php';
$journal=$root.'/channel-post-operations/monitor-price-after-collection-v1.jsonl';
check(PHP_SAPI==='cli' && getcwd()===$app,'unexpected_directory');
$f=fopen($journal,'rb');
check(is_resource($f) && !is_link($journal),'journal_missing');
$deadline=hrtime(true)+25_000_000_000;
while (!flock($f,LOCK_SH | LOCK_NB)) {
    check(hrtime(true)<$deadline,'shared_price_journal_busy');
    usleep(250000);
}
$a=fstat($f); $n=stat($journal);
check($a['ino']===$n['ino'] && $a['dev']===$n['dev'],'journal_identity_changed');
$last=null;
while (($line=fgets($f,4000001))!==false) if (trim($line)!=='') $last=$line;
check($last!==null && str_ends_with($last,"\n"),'journal_tail_incomplete');
$state=json_decode($last,true,64,JSON_THROW_ON_ERROR);
check(is_array($state),'bad_journal_tail');
$ids=array_map('intval',array_keys($state['feed_batch']['pairs']??[]));sort($ids,SORT_NUMERIC);
$sha=hash_file('sha256',$hook);
check(is_string($sha) && preg_match('/\A[a-f0-9]{64}\z/D',$sha)===1,'publisher_digest_unavailable');
$feeds=[];
foreach (['telegram','max','all'] as $name) $feeds[$name]=hash_file('sha256',$app.'/feed/hotel-posts-'.$name.'.xml');
$line=[
    'at'=>gmdate('c'),'app'=>trim((string)shell_exec('git rev-parse HEAD')),
    'publisher_sha256'=>$sha,'journal_tail_sha256'=>hash('sha256',$last),
    'journal_modified_at'=>gmdate('c',$a['mtime']),
    'feed_batch_ids'=>$ids,'feed_batch_phase'=>$state['feed_batch']['phase']??null,
    'pending_hotel_id'=>$state['pending']['tourvisor_hotel_id']??null,
    'nightly_cycle_date'=>$state['nightly_cycle']['night_date']??null,
    'native_collection_receipt'=>$state['nightly_cycle']['native_receipt_sha256']??null,
    'feeds'=>$feeds,'provider_writes'=>0,'route_writes'=>0,'feed_writes'=>0,
];
fclose($f);
echo json_encode($line,JSON_THROW_ON_ERROR)."\n";
