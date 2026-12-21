<?php
declare(strict_types=1);

/**
 * Only used by the native PRICE writer under its own exclusive journal lock.
 * Keep the existing xml_pending barrier visible to every reader. No price
 * observation, channel confirmation or post retry is manufactured on removal.
 */
const EXPIRY_FEEDS=['hotel-posts-telegram.xml','hotel-posts-max.xml','hotel-posts-all.xml'];
const EXPIRY_WRITE=['hotel-posts-max.xml','hotel-posts-all.xml'];

function delivery_expiry_identity(string $file):array {
    clearstatcache(true,$file);
    $s=@lstat($file);
    hook_need(is_array($s)&&is_file($file)&&!is_link($file)&&$s['nlink']===1
        &&realpath($file)===$file,'expiry_file_identity');
    return array_intersect_key($s,array_flip(['dev','ino','size','uid','gid','mode','mtime','ctime']));
}

function delivery_expiry_root($lock):string {
    hook_need(is_resource($lock),'expiry_missing_lock');
    $file=stream_get_meta_data($lock)['uri']??'';
    $current=delivery_expiry_identity($file);
    $opened=fstat($lock);
    hook_need($opened&&$current['dev']===$opened['dev']&&$current['ino']===$opened['ino']
        &&flock($lock,LOCK_EX|LOCK_NB),'expiry_lock_changed');
    return dirname($file);
}

function delivery_expiry_paths():array {
    $root=getcwd().'/feed';
    hook_need(realpath($root)===$root&&!is_link($root),'expiry_feed_directory');
    $paths=[];
    foreach(EXPIRY_FEEDS as $name)$paths[$name]=$root.'/'.$name;
    return $paths;
}

function delivery_expiry_digests(array $files):array {
    hook_need(count($files)===3,'expiry_manifest');
    $result=[];
    foreach(EXPIRY_FEEDS as $name){
        hook_need(is_string($files[$name]??null)&&strlen($files[$name])>0&&strlen($files[$name])<=4000000,
            'expiry_file_size');
        $result[$name]=hash('sha256',$files[$name]);
    }
    return $result;
}

function delivery_expiry_snapshot(array $paths):array {
    $found=[];
    foreach($paths as $name=>$file){
        $id=delivery_expiry_identity($file);
        hook_need($id['size']>0&&$id['size']<=4000000,'expiry_file_size');
        $found[$name]=hash_file('sha256',$file);
        hook_need($id===delivery_expiry_identity($file),'expiry_read_drift');
    }
    return $found;
}

function delivery_expiry_authorize(Closure $permit,int $until,int $reserve=0):void {
    $end=$permit();
    hook_need(is_int($end)&&time()+$reserve<min($until,$end),'xml_permit_expired');
}

function delivery_expiry_verify(array $hashes,int $deadline,bool $preflight=false):void {
    foreach($hashes as $name=>$digest){
        hook_need(time()<$deadline,$preflight?'expiry_cutoff':'xml_permit_expired');
        hook_verify_public_feed('https://app.anytoour.ru/feed/'.$name,$digest,$deadline);
    }
}

function delivery_expiry_stage(string $file,string $data,array $original):array {
    $h=fopen($file,'xb');
    hook_need(is_resource($h),'expiry_stage_create');
    try{
        hook_need(fwrite($h,$data)===strlen($data)&&fflush($h)&&fsync($h),'expiry_stage_write');
    }finally{fclose($h);}
    hook_need(chmod($file,$original['mode']&0777),'expiry_stage_mode');
    $id=delivery_expiry_identity($file);
    foreach(['dev','mode','uid','gid'] as $k)hook_need($id[$k]===$original[$k],'expiry_stage_owner');
    hook_need(hash_file('sha256',$file)===hash('sha256',$data),'expiry_stage_changed');
    return $id;
}

/** A terminal record is written only after disk and independent HTTPS agree.
 * Keep private recovery bytes until durable closure, then clean only our files.
 */
function delivery_expiry_finish(array &$state,$lock,array &$out,string $outcome,int $deadline):void {
    $pending=$state['xml_pending'];
    $expected=$outcome==='confirmed'?$pending['files']:$pending['previous'];
    $paths=delivery_expiry_paths();
    hook_need(delivery_expiry_snapshot($paths)===$expected,'expiry_changed');
    delivery_expiry_verify($expected,$deadline);
    hook_need(delivery_expiry_snapshot($paths)===$expected,'expiry_changed');
    $root=delivery_expiry_root($lock);
    $record=['operation'=>$pending['operation'],'receipt_sha256'=>$pending['receipt_sha256'],
        'targets'=>$pending['targets'],'files'=>$expected,'outcome'=>$outcome,'at'=>gmdate('c')];
    $closed=$state;
    unset($closed['xml_pending']);
    $closed['xml_expiry']=$record;
    hook_append($lock,$closed);
    $state=$closed;
    $out['channel_delivery']['xml']['expiry']=$record;
    $dir=$root.'/'.$pending['operation'];
    foreach(EXPIRY_WRITE as $name){
        foreach(['before-'=>'previous','after-'=>'files'] as $prefix=>$key){
            $file=$dir.'/'.$prefix.$name;
            if(realpath($file)===$file&&!is_link($file)&&is_file($file)&&hash_file('sha256',$file)===$pending[$key][$name]){
                @unlink($file);
            }
        }
    }
    if(realpath($dir)===$dir&&!@rmdir($dir))$out['channel_delivery']['xml']['expiry_cleanup_pending']=true;
}

function delivery_expiry_operation(array $intent):string {
    return 'max-xml-expiry-'.hash('sha256',json_encode($intent,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
}

function delivery_expiry_commit(array $before,array $after,array &$state,$lock,array &$out,string $receipt,
    int $targets,Closure $permit,int $until):void {
    hook_need(array_key_exists('pending',$state)&&$state['pending']===null&&!isset($state['xml_pending'])
        &&!isset($state['feed_batch'])&&preg_match('/\A[a-f0-9]{64}\z/D',$receipt)===1
        &&$targets>0&&$targets<=1043,'expiry_context');
    $old=delivery_expiry_digests($before);
    $new=delivery_expiry_digests($after);
    hook_need(array_keys(array_diff_assoc($new,$old))===EXPIRY_WRITE,'expiry_targets');
    $paths=delivery_expiry_paths();
    $identity=array_map('delivery_expiry_identity',$paths);
    $root=delivery_expiry_root($lock);
    hook_need(delivery_expiry_snapshot($paths)===$old,'expiry_preimage');
    // A slow read may exhaust only the local XML half-window. Until
    // intent exists this must defer expiry without stranding the collector.
    delivery_expiry_verify($old,$until,true);
    hook_need(time()+30<$until,'expiry_cutoff');
    $end=$permit();
    hook_need(is_int($end)&&time()+30<$end,'xml_permit_expired');
    hook_need(time()+30<$until,'expiry_cutoff');
    $intent=['kind'=>'max_expiry','receipt_sha256'=>$receipt,'previous'=>$old,'files'=>$new,'targets'=>$targets];
    $op=delivery_expiry_operation($intent);
    $dir=$root.'/'.$op;
    hook_need(!file_exists($dir)&&!is_link($dir)&&mkdir($dir,0700)&&realpath($dir)===$dir,'expiry_prior_stage');
    // No append has been attempted here. Only clean complete, validated
    // stages created by this invocation. Never guess after a journal error.
    $owned=[];
    try{
        foreach(EXPIRY_WRITE as $name){
            $backups[$name]=$owned[$dir.'/before-'.$name]=delivery_expiry_stage($dir.'/before-'.$name,$before[$name],$identity[$name]);
            $staged[$name]=$owned[$dir.'/after-'.$name]=delivery_expiry_stage($dir.'/after-'.$name,$after[$name],$identity[$name]);
        }
        hook_need($identity===array_map('delivery_expiry_identity',$paths)&&delivery_expiry_snapshot($paths)===$old,
            'expiry_preimage');
    }catch(Throwable $error){
        foreach($owned as $path=>$created){
            if(realpath($path)===$path&&!is_link($path)&&delivery_expiry_identity($path)===$created)@unlink($path);
        }
        if(realpath($dir)===$dir)@rmdir($dir);
        throw $error;
    }
    $state['xml_pending']=$intent+['operation'=>$op];
    hook_append($lock,$state);
    foreach(EXPIRY_WRITE as $name){
        delivery_expiry_authorize($permit,$until,10);
        $next=$dir.'/after-'.$name;
        $backup=$dir.'/before-'.$name;
        hook_need(delivery_expiry_root($lock)===$root&&$identity===array_map('delivery_expiry_identity',$paths)
            &&delivery_expiry_snapshot($paths)===$old&&delivery_expiry_identity($next)===$staged[$name]
            &&hash_file('sha256',$next)===$new[$name]&&delivery_expiry_identity($backup)===$backups[$name]
            &&hash_file('sha256',$backup)===$old[$name],'expiry_preimage');
        hook_need(rename($next,$paths[$name]),'expiry_rename');
        $identity[$name]=delivery_expiry_identity($paths[$name]);
        hook_need($identity[$name]['ino']===$staged[$name]['ino'],'expiry_replaced');
        $old[$name]=$new[$name];
    }
    delivery_expiry_finish($state,$lock,$out,'confirmed',$until);
}

/** Resolve an interrupted intent without ever reissuing a removal. Only the
 * first rename can have succeeded alone. No other mixture is ours to repair.
 */
function delivery_expiry_recover(array &$state,$lock,array &$out,Closure $permit,int $until):void {
    $pending=$state['xml_pending']??null;
    if(($pending['kind']??null)!=='max_expiry')return;
    $op=$pending['operation']??null;
    unset($pending['operation']);
    hook_need($op===delivery_expiry_operation($pending)&&!isset($state['pending'])&&!isset($state['feed_batch'])
        &&array_keys($pending['previous'])===EXPIRY_FEEDS&&array_keys($pending['files'])===EXPIRY_FEEDS
        &&array_keys(array_diff_assoc($pending['files'],$pending['previous']))===EXPIRY_WRITE,'expiry_bad_intent');
    $paths=delivery_expiry_paths();
    $root=delivery_expiry_root($lock);
    $current=delivery_expiry_snapshot($paths);
    $outcome='unchanged';
    if($current===$pending['files'])$outcome='confirmed';
    elseif($current!==$pending['previous']){
        $first=EXPIRY_WRITE[0];
        $mixed=array_replace($pending['previous'],[$first=>$pending['files'][$first]]);
        hook_need($current===$mixed,'expiry_unknown_outcome');
        $backup=$root.'/'.$op.'/before-'.$first;
        $id=delivery_expiry_identity($paths[$first]);
        $saved=delivery_expiry_identity($backup);
        foreach(['dev','mode','uid','gid'] as $k)hook_need($saved[$k]===$id[$k],'expiry_backup_owner');
        delivery_expiry_authorize($permit,$until,10);
        hook_need(delivery_expiry_root($lock)===$root&&delivery_expiry_snapshot($paths)===$mixed
            &&$id===delivery_expiry_identity($paths[$first])&&$saved===delivery_expiry_identity($backup)
            &&hash_file('sha256',$backup)===$pending['previous'][$first],'expiry_backup_changed');
        hook_need(rename($backup,$paths[$first]),'expiry_restore');
        $outcome='restored';
    }
    delivery_expiry_finish($state,$lock,$out,$outcome,$until);
}
