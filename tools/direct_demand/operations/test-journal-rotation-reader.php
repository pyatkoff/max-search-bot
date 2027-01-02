<?php
declare(strict_types=1);
require __DIR__.'/monitor-price-hook-contract.php';
require __DIR__.'/monitor-price-journal-preparation.php';
function refusedRotation(callable $fn):void{
    try{$fn();}catch(Throwable){return;}
    throw new RuntimeException('rotation_must_refuse');
}
umask(0077);
$dir=sys_get_temp_dir().'/cold-journal-'.bin2hex(random_bytes(6));
$journal=$dir.'/source.jsonl';
$bundle=str_repeat('a',64);
$root=$journal.'.archives';
$archive=str_repeat('b',64);
$epoch=$root.'/epoch-'.$archive;
$seedFile=$epoch.'/seed.json';
$staged=$epoch.'/next';
$cache=$journal.'.prepared-v1.json';
jdNeed(mkdir($epoch,0700,true));
try{
    $run='native-top500:'.str_repeat('c',64);
    $last=['schema'=>1,'pending'=>null,'nightly_cycle'=>['collector_run_id'=>'42','state'=>'completed'],
        'tv1582_hold'=>['reason'=>'held'],'telegram_pending'=>['1'=>['phase'=>'pending']]];
    $anchor=jdRaw($last);
    $seed=['archive'=>$archive,'bytes'=>9999,'lines'=>99,'attempted'=>['run:'.$run=>true,'run:42'=>true],
        'tv1582ClosedCycle'=>['state'=>'closed'],'tv1582Hold'=>$last['tv1582_hold'],'anchor_sha256'=>hash('sha256',$anchor)];
    $seedRaw=jdRaw($seed);
    $marker=jdRaw(['schema'=>2,'kind'=>'rotation','archive'=>$archive,'seed_sha256'=>hash('sha256',$seedRaw)]);
    file_put_contents($seedFile,$seedRaw);
    file_put_contents($staged,$marker.$anchor);
    $f=fopen($staged,'r+b');
    jdNeed(flock($f,LOCK_EX));
    $cursor=monitor_history_cursor();
    rotationScan($f,$cursor,$journal,$staged);
    jdNeed($cursor['last']===$last&&$cursor['attempted']===$seed['attempted']&&$cursor['tv1582Hold']===$seed['tv1582Hold']);
    jdNeed(rename($staged,$journal));
    $before=monitor_read_rotatable_history($f,$journal);
    jdNeed($before['pin']===['sha256'=>hash('sha256',$marker.$anchor),'bytes'=>strlen($marker.$anchor),'lines'=>2]);
    jdNeed(monitor_hook_prepare_history($f,$journal,$bundle)==='prepared');
    jdNeed(monitor_hook_prepared_history($f,$journal,$bundle)===$before);
    $next=$last;
    $next['nightly_cycle']['collector_run_id']='43';
    $nextRaw=jdRaw($next);
    $line=jdEncode($anchor,$nextRaw);
    jdNeed(fseek($f,0,SEEK_END)===0&&fwrite($f,$line)===strlen($line)&&fflush($f));
    jdNeed(monitor_hook_prepared_history($f,$journal,$bundle)===null);
    jdNeed(monitor_hook_prepare_history($f,$journal,$bundle)==='prepared');
    $history=monitor_hook_prepared_history($f,$journal,$bundle,$cursor);
    jdNeed($history===monitor_read_rotatable_history($f,$journal)&&$history['state']===$next);
    jdNeed($history['attempted_runs']===$seed['attempted']+['run:43'=>true]&&$cursor['tv1582ClosedCycle']===$seed['tv1582ClosedCycle']);
    unlink($cache);
    jdNeed(monitor_hook_prepare_history($f,$journal,$bundle)==='prepared');
    jdNeed(monitor_hook_prepared_history($f,$journal,$bundle)===$history);
    unlink($cache);
    chmod($seedFile,0644);
    refusedRotation(fn()=>monitor_hook_prepare_history($f,$journal,$bundle));
    chmod($seedFile,0600);
    file_put_contents($seedFile,$seedRaw.' ');
    refusedRotation(fn()=>monitor_hook_prepare_history($f,$journal,$bundle));
    file_put_contents($seedFile,$seedRaw);
    ftruncate($f,0);rewind($f);fwrite($f,$marker.$nextRaw);fflush($f);
    refusedRotation(fn()=>monitor_hook_prepare_history($f,$journal,$bundle));
    jdNeed(!is_file($cache));
    echo "Rotation readback, cold replay, pending and hold preservation, rejection paths OK\n";
}finally{
    if(isset($f)&&is_resource($f))fclose($f);
    foreach([$staged,$cache,$journal,$seedFile] as $path)if(is_file($path))unlink($path);
    rmdir($epoch);rmdir($root);rmdir($dir);
}
